<?php

namespace App\Services;

use App\Enums\CloudVerdict;
use App\Enums\ScanActorType;
use App\Enums\ScanMode;
use App\Exceptions\BusinessRuleException;
use App\Models\ScanLog;
use App\Models\SerialRegistry;
use App\Models\User;
use App\Services\Crypto\SerialCryptoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FactoryPairingService
{
    public function __construct(private readonly SerialCryptoService $crypto) {}

    /**
     * @return array<string, mixed>
     */
    public function pair(User $user, string $outerSerial, string $innerSerial, ?string $stationId): array
    {
        $outer = trim($outerSerial);

        if (str_starts_with($outer, 'TP1:')) {
            $payload = substr($outer, 4);
            $separator = strrpos($payload, '|');
            $outer = $separator === false ? $payload : substr($payload, 0, $separator);
        }

        $outer = $this->crypto->normalizePayload($outer);
        $inner = preg_replace('/\s+/', '', trim($innerSerial)) ?? '';

        if (str_starts_with($inner, 'TP1:')) {
            $inner = substr($inner, 4);
        }

        /** @var SerialRegistry|null $registry */
        $registry = SerialRegistry::query()
            ->with('po:id,po_number,buyer_id')
            ->where('outer_serial', $outer)
            ->first();

        if (! $registry) {
            throw new BusinessRuleException(
                'serial_not_found',
                'The outer serial was not found in the registry.',
                404
            );
        }

        $this->authorizeFactory($user, $registry);

        $signatureValid = $this->crypto->verify($outer, $inner);
        $registryMatch = hash_equals((string) $registry->inner_serial, $inner);

        if (! $signatureValid || ! $registryMatch) {
            throw new BusinessRuleException(
                'pairing_mismatch',
                'PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR',
                422,
                [
                    'outer_serial' => $outer,
                    'signature_valid' => $signatureValid,
                    'registry_match' => $registryMatch,
                    'affects_ownership' => false,
                ]
            );
        }

        $station = $this->normalizeStation($stationId);

        $event = DB::transaction(function () use ($user, $registry, $outer, $inner, $station) {
            $pairedAt = now();

            $registry->forceFill([
                'paired_at' => $pairedAt,
                'paired_by' => $user->id,
                'station_id' => $station,
            ])->save();

            // Scope 1 operational history: explicitly excluded from ownership.
            ScanLog::query()->create([
                'sync_uuid' => (string) Str::uuid(),
                'outer_serial' => $outer,
                'inner_serial' => $inner,
                'device_token' => 'pairing:'.$user->id,
                'user_role' => $user->role,
                'scan_actor_type' => ScanActorType::FactoryWorker,
                'scanner_user_id' => $user->id,
                'affects_ownership' => false,
                'station_context' => $station,
                'scan_mode' => ScanMode::OnlineLive,
                'cloud_cross_check_verdict' => CloudVerdict::VerifiedClean,
                'scanned_at' => $pairedAt,
                'synced_at' => $pairedAt,
            ]);

            return $pairedAt;
        });

        return [
            'matched' => true,
            'message' => 'PAIRING VERIFIED — MATCHED',
            'outer_serial' => $registry->outer_serial,
            'inner_serial' => $registry->inner_serial,
            'po_number' => $registry->po?->po_number,
            'factory_id' => $registry->factory_id,
            'machine_id' => $registry->machine_id,
            'batch_id' => $registry->batch_id,
            'unit_number' => (string) $registry->unit_number,
            'station_id' => $station,
            'paired_at' => $event->toIso8601String(),
            'paired_by' => $user->id,
            'affects_ownership' => false,
        ];
    }

    private function authorizeFactory(User $user, SerialRegistry $registry): void
    {
        if ($user->isAdmin()) {
            return;
        }

        if (! $user->isFactory() || $user->factory_id === null) {
            throw new BusinessRuleException(
                'forbidden',
                'Only an authenticated factory worker can pair labels.',
                403
            );
        }

        if (! hash_equals(strtoupper((string) $user->factory_id), strtoupper((string) $registry->factory_id))) {
            throw new BusinessRuleException(
                'forbidden',
                'This serial belongs to another factory.',
                403
            );
        }
    }

    private function normalizeStation(?string $stationId): ?string
    {
        $station = strtolower(trim((string) $stationId));

        return match ($station) {
            '', 'default' => null,
            'qc', 'quality', 'quality_check', 'qc_check' => 'qc_check',
            'label', 'labeling', 'labelling' => 'labeling',
            'packing', 'carton', 'carton_packing' => 'carton_packing',
            'dispatch', 'shipping' => 'dispatch',
            default => mb_substr($station, 0, 32),
        };
    }
}
