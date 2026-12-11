<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\SerialRegistry;
use App\Models\User;
use App\Services\Crypto\SerialCryptoService;
use App\Support\NfcPayload;

class NfcPayloadService
{
    public function __construct(private readonly SerialCryptoService $crypto) {}

    /**
     * @return array{serial: array<string, mixed>, nfc: array<string, mixed>, write_instructions: string}
     */
    public function forSerial(User $user, string $serial): array
    {
        $outer = $this->crypto->normalizePayload(trim(urldecode($serial)));
        /** @var SerialRegistry|null $registry */
        $registry = SerialRegistry::query()->with('po:id,po_number,buyer_id,factory_id')->where('outer_serial', $outer)->first();

        if (! $registry) {
            throw new BusinessRuleException('serial_not_found', 'The serial was not found in the registry.', 404);
        }

        if (! $this->canView($user, $registry)) {
            throw new BusinessRuleException('forbidden', 'You cannot export NFC payloads for this serial.', 403);
        }

        $payload = NfcPayload::encode($registry->outer_serial, $registry->inner_serial);

        return [
            'serial' => [
                'outer_serial' => $registry->outer_serial,
                'inner_serial' => $registry->inner_serial,
                'po_number' => $registry->po?->po_number,
                'factory_id' => $registry->factory_id,
                'machine_id' => $registry->machine_id,
                'batch_id' => $registry->batch_id,
                'unit_number' => $registry->unit_number,
            ],
            'nfc' => NfcPayload::metadata($payload),
            'write_instructions' => 'Write the payload as an NDEF Text record (language code en) or URI record to an NTAG213/215/216 card. Use the last "|" as the separator between the signed outer serial and its Base64 Ed25519 signature.',
        ];
    }

    private function canView(User $user, SerialRegistry $registry): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isFactory()) {
            return $user->factory_id !== null
                && hash_equals(strtoupper((string) $user->factory_id), strtoupper((string) $registry->factory_id));
        }

        if ($user->isBuyer()) {
            return $registry->po !== null && (int) $registry->po->buyer_id === (int) $user->id;
        }

        return false;
    }
}
