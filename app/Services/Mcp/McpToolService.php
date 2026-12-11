<?php

namespace App\Services\Mcp;

use App\Enums\SerialStatus;
use App\Models\AiAnomalyReport;
use App\Models\BlockchainAnchor;
use App\Models\CartonUnit;
use App\Models\PurchaseOrder;
use App\Models\RecallEvent;
use App\Models\ScanLog;
use App\Models\SerialRegistry;
use App\Services\Crypto\MerkleService;
use App\Services\Crypto\SerialCryptoService;
use App\Services\SerialGapAnalyticsService;
use App\Support\NfcPayload;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class McpToolService
{
    public function __construct(
        private readonly SerialCryptoService $crypto,
        private readonly MerkleService $merkle,
        private readonly SerialGapAnalyticsService $serialGap,
    ) {}

    /**
     * Deterministic 7-stage forensic state machine. No external AI is used.
     *
     * @return array<string, mixed>
     */
    public function verifySerial(string $payloadOrSerial): array
    {
        $raw = trim(urldecode($payloadOrSerial));
        $nfc = NfcPayload::decode($raw);
        $outer = $this->crypto->normalizePayload(trim($nfc['outer_serial'] ?? $raw));
        $parsed = $this->crypto->parseOuterSerial($outer);
        $keyVersion = $parsed['key_version'] ?? $this->crypto->keyVersionOf($outer);
        $keyId = hash('sha256', $keyVersion);

        $registry = SerialRegistry::query()->where('outer_serial', $outer)->first();
        $signatureValid = $registry && $registry->inner_serial
            ? $this->crypto->verify($outer, $registry->inner_serial)
            : false;

        $recalled = $registry?->status === SerialStatus::Recalled;
        $cloned = $registry?->status === SerialStatus::ClonedFlagged;
        $expired = $parsed !== null && $parsed['exp_date'] < now()->toDateString();
        $scanCount = ScanLog::query()->where('outer_serial', $outer)->count();

        if (! $signatureValid) {
            $verdict = 'forged_signature';
        } elseif ($recalled) {
            $verdict = 'recalled_batch';
        } elseif ($expired) {
            $verdict = 'expired';
        } elseif ($cloned) {
            $verdict = 'clone_detected';
        } elseif ($registry) {
            $verdict = 'verified_clean';
        } else {
            $verdict = 'unknown_unsigned';
        }

        $stages = [
            ['stage' => 1, 'name' => 'normalize', 'status' => $outer !== '' ? 'pass' : 'fail'],
            ['stage' => 2, 'name' => 'parse_serial', 'status' => $parsed !== null ? 'pass' : 'fail'],
            ['stage' => 3, 'name' => 'resolve_key', 'status' => $keyVersion !== '' ? 'pass' : 'fail', 'key_version' => $keyVersion],
            ['stage' => 4, 'name' => 'verify_signature', 'status' => $signatureValid ? 'pass' : 'fail'],
            ['stage' => 5, 'name' => 'registry_lookup', 'status' => $registry ? 'pass' : 'skip'],
            ['stage' => 6, 'name' => 'recall_expiry_clone', 'status' => ($recalled || $expired || $cloned) ? 'flag' : 'pass'],
            ['stage' => 7, 'name' => 'scan_history', 'status' => 'pass', 'scan_count' => $scanCount],
        ];

        return [
            'payload' => $payloadOrSerial,
            'outer_serial' => $outer,
            'parsed' => $parsed,
            'key_version' => $keyVersion,
            'key_id' => $keyId,
            'signature_valid' => $signatureValid,
            'registry_signature_valid' => $signatureValid,
            'provided_signature_valid' => array_key_exists('inner_serial', $nfc ?? [])
                ? $this->crypto->verify($outer, (string) $nfc['inner_serial'])
                : null,
            'registered' => $registry !== null,
            'status' => $registry?->status?->value,
            'verdict' => $verdict,
            'authentic' => $signatureValid && $registry !== null && ! $recalled && ! $expired && ! $cloned,
            'scan_count' => $scanCount,
            'stages' => $stages,
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getBatchAnomalies(string $batchId, ?string $severity = null): array
    {
        $query = AiAnomalyReport::query()->where('batch_id', $batchId)->latest();

        if ($severity !== null && in_array(strtolower($severity), ['low', 'medium', 'high'], true)) {
            $wanted = strtolower($severity);
            $query->where(function ($builder) use ($wanted): void {
                $builder->whereJsonContains('affected_units_json->ai_severity', $wanted)
                    ->orWhere('explanation_en', 'like', '%'.$wanted.'%');
            });
        }

        $reports = $query->limit(50)->get()->map(function (AiAnomalyReport $report): array {
            $affected = $report->affected_units_json ?? [];
            $aiSeverity = is_array($affected) ? ($affected['ai_severity'] ?? null) : null;

            return [
                'id' => $report->id,
                'detector' => $report->anomaly_type->value,
                'severity' => is_string($aiSeverity) ? strtolower($aiSeverity) : 'medium',
                'status' => $report->status,
                'batch_id' => $report->batch_id,
                'po_id' => $report->po_id,
                'summary_en' => $report->explanation_en,
                'summary_bn' => $report->explanation_bn,
                'action_en' => is_array($affected) ? ($affected['recommended_action_en'] ?? null) : null,
                'action_bn' => is_array($affected) ? ($affected['recommended_action_bn'] ?? null) : null,
            ];
        })->all();

        return [
            'batch_id' => $batchId,
            'severity_filter' => $severity,
            'count' => count($reports),
            'reports' => $reports,
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function traceReworkLineage(string $serial): array
    {
        $seed = SerialRegistry::query()->where('outer_serial', $serial)->first();

        if (! $seed) {
            return ['root' => $serial, 'nodes' => [], 'edges' => [], 'truncated' => false];
        }

        $nodes = [];
        $edges = [];

        $addNode = function (SerialRegistry $row, string $relation) use (&$nodes): void {
            $nodes[$row->outer_serial] = [
                'id' => $row->outer_serial,
                'type' => 'serial',
                'relation' => $relation,
                'status' => $row->status?->value,
                'po_id' => $row->po_id,
                'unit_number' => $row->unit_number,
            ];
        };

        $addNode($seed, 'root');

        $cursor = $seed;
        $ancestorSteps = 0;
        while ($cursor->rework_parent_serial && $ancestorSteps < 50) {
            $parent = SerialRegistry::query()->where('outer_serial', $cursor->rework_parent_serial)->first();
            if (! $parent) {
                break;
            }
            $addNode($parent, 'ancestor');
            $edges[] = ['from' => $parent->outer_serial, 'to' => $cursor->outer_serial, 'type' => 'rework'];
            $cursor = $parent;
            $ancestorSteps++;
        }

        $queue = [$seed->outer_serial];
        $visited = [$seed->outer_serial => true];
        $childCount = 0;

        while ($queue !== [] && $childCount < 200) {
            $current = array_shift($queue);
            $children = SerialRegistry::query()->where('rework_parent_serial', $current)->limit(100)->get();

            foreach ($children as $child) {
                if (isset($visited[$child->outer_serial])) {
                    continue;
                }
                $visited[$child->outer_serial] = true;
                $addNode($child, 'descendant');
                $edges[] = ['from' => $current, 'to' => $child->outer_serial, 'type' => 'rework'];
                $queue[] = $child->outer_serial;
                $childCount++;
            }
        }

        $cartons = CartonUnit::query()
            ->whereIn('serial_registry_id', array_map(
                fn (SerialRegistry $row) => $row->id,
                SerialRegistry::query()->whereIn('outer_serial', array_keys($nodes))->get(['id'])->all()
            ))
            ->with('carton')
            ->limit(100)
            ->get();

        foreach ($cartons as $unit) {
            $carton = $unit->carton;
            if (! $carton) {
                continue;
            }
            $nodes['carton:'.$carton->carton_serial] = [
                'id' => 'carton:'.$carton->carton_serial,
                'type' => 'carton',
                'relation' => 'container',
                'status' => $carton->status,
                'unit_count' => $carton->unit_count,
            ];
            $edges[] = [
                'from' => 'carton:'.$carton->carton_serial,
                'to' => $unit->serial?->outer_serial ?? $serial,
                'type' => 'contained_in',
            ];
        }

        return [
            'root' => $seed->outer_serial,
            'nodes' => array_values($nodes),
            'edges' => $edges,
            'truncated' => $ancestorSteps >= 50 || $childCount >= 200,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function checkRecallStatus(string $batchIdOrSerial): array
    {
        $parsed = $this->crypto->parseOuterSerial($batchIdOrSerial);
        $batchId = $parsed['batch_id'] ?? $batchIdOrSerial;

        $recalls = RecallEvent::query()
            ->where('batch_id', $batchId)
            ->when($parsed !== null, fn ($query) => $query
                ->where('factory_id', $parsed['factory_id'])
                ->where('machine_id', $parsed['machine_id']))
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (RecallEvent $event) => [
                'id' => $event->id,
                'po_id' => $event->po_id,
                'batch_id' => $event->batch_id,
                'affected_count' => $event->affected_count,
                'reason' => $event->reason,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->all();

        $serials = SerialRegistry::query()
            ->when($parsed !== null, fn ($query) => $query->where('outer_serial', $this->crypto->normalizePayload($batchIdOrSerial)))
            ->when($parsed === null, fn ($query) => $query->where('batch_id', $batchId))
            ->limit(5000)
            ->get(['outer_serial', 'status']);

        $recalled = $serials->where('status', SerialStatus::Recalled)->count();
        $cloned = $serials->where('status', SerialStatus::ClonedFlagged)->count();

        return [
            'query' => $batchIdOrSerial,
            'batch_id' => $batchId,
            'active' => $recalls !== [] || $recalled > 0,
            'blacklisted' => $recalled > 0 || $cloned > 0,
            'recalled_serials' => $recalled,
            'cloned_serials' => $cloned,
            'recall_events' => $recalls,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getMerkleProof(int $scanLogId): array
    {
        $scan = ScanLog::query()->find($scanLogId);

        if (! $scan) {
            return ['found' => false, 'error' => 'Scan log not found.'];
        }

        $serial = SerialRegistry::query()->where('outer_serial', $scan->outer_serial)->first();
        if (! $serial || ! $serial->po_id) {
            return ['found' => false, 'error' => 'The scanned serial is not linked to a purchase order.'];
        }

        $order = PurchaseOrder::query()->find($serial->po_id);
        if (! $order) {
            return ['found' => false, 'error' => 'Purchase order not found.'];
        }

        $rows = $order->serials()->orderBy('id')->get(['id', 'unit_hash']);
        $hashes = $rows->pluck('unit_hash')->all();
        $index = $rows->search(fn ($row) => (int) $row->id === (int) $serial->id);

        if ($index === false || $hashes === []) {
            return ['found' => false, 'error' => 'Serial is not part of the order Merkle tree.'];
        }

        try {
            $proof = $this->merkle->proof($hashes, (int) $index);
            $root = $this->merkle->root($hashes);
        } catch (Throwable) {
            return ['found' => false, 'error' => 'The Merkle proof could not be computed.'];
        }

        $anchor = BlockchainAnchor::query()
            ->where('batch_merkle_root', $root)
            ->latest('anchor_date')
            ->first();

        return [
            'found' => true,
            'scan_log_id' => $scan->id,
            'outer_serial' => $scan->outer_serial,
            'po_number' => $order->po_number,
            'leaf_index' => (int) $index,
            'leaf_hash' => $hashes[$index],
            'proof' => $proof,
            'merkle_root' => $root,
            'proof_valid' => $root !== null && $this->merkle->verifyProof((string) $hashes[$index], $proof, $root),
            'proof_verified_at' => now()->toIso8601String(),
            'anchor' => $anchor ? [
                'anchor_date' => $anchor->anchor_date?->toDateString(),
                'provider' => $anchor->provider,
                'receipt' => $anchor->tx_hash_or_receipt,
                'status' => $anchor->status,
            ] : null,
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function productPassport(string $payloadOrSerial): array
    {
        $raw = trim(urldecode($payloadOrSerial));
        $nfc = NfcPayload::decode($raw);
        $outer = $this->crypto->normalizePayload(trim($nfc['outer_serial'] ?? $raw));
        $outer = str_starts_with($outer, 'TP1:') ? substr($outer, 4) : $outer;

        /** @var SerialRegistry|null $registry */
        $registry = SerialRegistry::query()
            ->with('po:id,po_number,buyer_id,factory_id')
            ->where('outer_serial', $outer)
            ->first();

        $verification = $this->verifySerial($payloadOrSerial);

        if (! $registry) {
            return [
                'outer_serial' => $outer,
                'found' => false,
                'verification' => $verification,
                'message' => 'The serial was not found in the registry.',
            ];
        }

        $cloneScans = ScanLog::query()
            ->where('outer_serial', $outer)
            ->where('cloud_cross_check_verdict', 'clone_detected')
            ->count();

        return [
            'outer_serial' => $registry->outer_serial,
            'found' => true,
            'po_number' => $registry->po?->po_number,
            'factory_id' => $registry->factory_id,
            'machine_id' => $registry->machine_id,
            'batch_id' => $registry->batch_id,
            'unit_number' => $registry->unit_number,
            'prod_date' => $registry->prod_date?->toDateString() ?? $registry->prod_date,
            'exp_date' => $registry->exp_date?->toDateString() ?? $registry->exp_date,
            'status' => $registry->status?->value,
            'claimed' => $registry->claimed_device_token !== null,
            'owner_attached' => $registry->owner_user_id !== null,
            'rework_parent_serial' => $registry->rework_parent_serial,
            'paired_at' => $registry->paired_at?->toIso8601String(),
            'paired_by' => $registry->paired_by,
            'station_id' => $registry->station_id,
            'scan_count' => ScanLog::query()->where('outer_serial', $outer)->count(),
            'clone_scan_count' => $cloneScans,
            'verification' => $verification,
            'recall' => $this->checkRecallStatus($outer),
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function batchQuota(string $poOrBatch): array
    {
        $value = trim($poOrBatch);
        /** @var PurchaseOrder|null $order */
        $order = PurchaseOrder::query()
            ->where('po_number', $value)
            ->when(ctype_digit($value), fn ($query) => $query->orWhere('id', (int) $value))
            ->first();

        $serialQuery = SerialRegistry::query();
        if ($order !== null) {
            $serialQuery->where('po_id', $order->id);
        } elseif ($value !== '') {
            $serialQuery->where('batch_id', strtoupper($value));
        }

        $serialCount = (clone $serialQuery)->count();

        if ($order === null && $value !== '') {
            /** @var SerialRegistry|null $firstSerial */
            $firstSerial = (clone $serialQuery)->first(['po_id', 'factory_id', 'machine_id', 'batch_id']);
            if ($firstSerial !== null && $firstSerial->po_id !== null) {
                $order = PurchaseOrder::query()->find($firstSerial->po_id);
            }
        }

        $batchCounts = (clone $serialQuery)
            ->selectRaw('batch_id, count(*) as total')
            ->groupBy('batch_id')
            ->pluck('total', 'batch_id')
            ->all();

        if ($order !== null) {
            $authorized = (int) $order->authorized_quota;
            $generatedDb = (int) $order->generated_count;
            $remaining = max(0, $authorized - $generatedDb);

            return [
                'po_id' => $order->id,
                'po_number' => $order->po_number,
                'factory_id' => $order->factory_id,
                'authorized_quota' => $authorized,
                'generated_count' => $generatedDb,
                'serial_count' => $serialCount,
                'remaining' => $remaining,
                'remaining_quota' => $remaining,
                'batch_counts' => $batchCounts,
                'query' => $value,
                'deterministic' => true,
            ];
        }

        return [
            'query' => $value,
            'authorized_quota' => null,
            'generated_count' => null,
            'serial_count' => $serialCount,
            'remaining' => null,
            'batch_counts' => $batchCounts,
            'message' => 'No matching purchase order or batch was found.',
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serialGapAnalysis(string $poOrBatch): array
    {
        $value = trim($poOrBatch);
        /** @var PurchaseOrder|null $order */
        $order = PurchaseOrder::query()
            ->where('po_number', $value)
            ->when(ctype_digit($value), fn ($query) => $query->orWhere('id', (int) $value))
            ->first();

        $query = SerialRegistry::query();
        if ($order !== null) {
            $query->where('po_id', $order->id);
        } elseif ($value !== '') {
            $query->where('batch_id', strtoupper($value));
        }

        /** @var list<int> $unitNumbers */
        $unitNumbers = $query
            ->pluck('unit_number')
            ->filter(fn ($number): bool => is_numeric($number) && (int) $number > 0)
            ->map(fn ($number): int => (int) $number)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $estimate = $this->serialGap->estimate($unitNumbers);
        $maxUnit = $estimate['max'];
        $missing = [];

        if (is_int($maxUnit) && $maxUnit > 0 && $maxUnit <= 10000) {
            $missing = array_values(array_diff(range(1, $maxUnit), $unitNumbers));
        }

        return [
            'query' => $value,
            'po_number' => $order?->po_number,
            'po_id' => $order?->id,
            'unit_numbers_observed' => $unitNumbers,
            'missing_unit_numbers' => array_slice($missing, 0, 500),
            'missing_count' => count($missing),
            'gap_estimate' => $estimate,
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function factoryQcScans(?string $serial = null, ?string $batchId = null, ?string $station = null, int $limit = 50): array
    {
        $query = ScanLog::query()
            ->where('scan_actor_type', 'factory_worker')
            ->orderByDesc('id');

        if ($serial !== null && trim($serial) !== '') {
            $query->where('outer_serial', $this->crypto->normalizePayload(trim($serial)));
        }
        if ($batchId !== null && trim($batchId) !== '') {
            $query->whereExists(function ($builder) use ($batchId): void {
                $builder->selectRaw('1')
                    ->from('serial_registry')
                    ->whereColumn('serial_registry.outer_serial', 'scan_logs.outer_serial')
                    ->where('serial_registry.batch_id', strtoupper(trim($batchId)));
            });
        }
        if ($station !== null && trim($station) !== '') {
            $query->where('station_context', trim($station));
        }

        $scans = $query->limit(max(1, min(100, $limit)))->get()->map(function (ScanLog $scan): array {
            return [
                'id' => $scan->id,
                'sync_uuid' => $scan->sync_uuid,
                'outer_serial' => $scan->outer_serial,
                'cloud_cross_check_verdict' => $scan->cloud_cross_check_verdict?->value,
                'offline_verdict' => $scan->offline_verdict,
                'scan_mode' => $scan->scan_mode?->value,
                'station_context' => $scan->station_context,
                'scanner_user_id' => $scan->scanner_user_id,
                'affects_ownership' => false,
                'scanned_at' => $scan->scanned_at?->toIso8601String(),
                'synced_at' => $scan->synced_at?->toIso8601String(),
            ];
        })->all();

        return [
            'count' => count($scans),
            'filters' => ['serial' => $serial, 'batch_id' => $batchId, 'station' => $station],
            'scans' => $scans,
            'affects_ownership' => false,
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function labelPairingAudit(string $serialOrBatch): array
    {
        $value = trim($serialOrBatch);
        $query = SerialRegistry::query();

        if (str_contains($value, '-') && (str_contains($value, '|') || str_contains($value, 'DHK'))) {
            $query->where('outer_serial', $this->crypto->normalizePayload($value));
        } elseif ($value !== '') {
            $query->where('outer_serial', $value)->orWhere('batch_id', strtoupper($value));
        } else {
            $query->whereRaw('1 = 0');
        }

        /** @var Collection<int, SerialRegistry> $serials */
        $serials = $query->limit(500)->get();
        $serialIds = $serials->pluck('outer_serial')->all();

        $pairingScans = $serialIds === []
            ? collect()
            : ScanLog::query()
                ->whereIn('outer_serial', $serialIds)
                ->where('device_token', 'like', 'pairing:%')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

        return [
            'query' => $value,
            'paired_count' => $serials->whereNotNull('paired_at')->count(),
            'unpaired_count' => $serials->whereNull('paired_at')->count(),
            'pairing_mismatch_count' => null,  // Rejected mismatches are returned to callers, not persisted.
            'serials' => $serials->map(fn (SerialRegistry $serial): array => [
                'outer_serial' => $serial->outer_serial,
                'factory_id' => $serial->factory_id,
                'machine_id' => $serial->machine_id,
                'batch_id' => $serial->batch_id,
                'unit_number' => $serial->unit_number,
                'paired' => $serial->paired_at !== null,
                'paired_at' => $serial->paired_at?->toIso8601String(),
                'paired_by' => $serial->paired_by,
                'station_id' => $serial->station_id,
                'affects_ownership' => false,
            ])->values()->all(),
            'pairing_scans' => $pairingScans->map(fn (ScanLog $scan): array => [
                'id' => $scan->id,
                'outer_serial' => $scan->outer_serial,
                'station_context' => $scan->station_context,
                'cloud_cross_check_verdict' => $scan->cloud_cross_check_verdict?->value,
                'scanner_user_id' => $scan->scanner_user_id,
                'scanned_at' => $scan->scanned_at?->toIso8601String(),
                'affects_ownership' => false,
            ])->values()->all(),
            'deterministic' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function iotStationStatus(?string $deviceId = null, int $limit = 25): array
    {
        $query = ScanLog::query()
            ->where('scan_actor_type', 'iot_station')
            ->orderByDesc('id');

        if ($deviceId !== null && trim($deviceId) !== '') {
            $device = trim($deviceId);
            $query->where('device_token', str_starts_with($device, 'iot:') ? $device : 'iot:'.$device);
        }

        $scans = $query->limit(max(1, min(100, $limit)))->get();
        $latest = $scans->first();
        $lastScanAt = $latest?->scanned_at ?? $latest?->synced_at;
        $recent = $lastScanAt !== null && $lastScanAt->greaterThan(now()->subMinutes(5));

        $recentScans = $scans->map(function (ScanLog $scan): array {
            return [
                'id' => $scan->id,
                'device_token' => $scan->device_token,
                'outer_serial' => $scan->outer_serial,
                'cloud_cross_check_verdict' => $scan->cloud_cross_check_verdict?->value,
                'station_context' => $scan->station_context,
                'scanned_at' => $scan->scanned_at?->toIso8601String(),
                'synced_at' => $scan->synced_at?->toIso8601String(),
                'affects_ownership' => false,
            ];
        })->values()->all();

        return [
            'device_id' => $deviceId,
            'status' => $recent ? 'recently_active' : ($scans->isEmpty() ? 'no_scans' : 'idle'),
            'last_status' => $latest?->cloud_cross_check_verdict?->value,
            'last_station' => $latest?->station_context,
            'last_scan_at' => $latest?->scanned_at?->toIso8601String(),
            'scan_count' => $scans->count(),
            'affects_ownership' => false,
            'scans' => $recentScans,
            'deterministic' => true,
        ];
    }
}
