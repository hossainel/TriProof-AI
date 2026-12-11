<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\ContextualRagService;
use App\Services\Mcp\McpToolService;
use App\Services\ProvenanceGraphService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class McpController extends Controller
{
    public function __construct(
        private readonly McpToolService $tools,
        private readonly ProvenanceGraphService $provenanceGraph,
        private readonly ContextualRagService $contextualRag,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $id = $request->input('id');

        if ($request->input('jsonrpc') !== '2.0') {
            return $this->rpcError($id, -32600, 'Invalid Request: jsonrpc must be 2.0.');
        }

        $method = $request->input('method');
        if (! is_string($method)) {
            return $this->rpcError($id, -32600, 'Invalid Request: method is required.');
        }

        return match ($method) {
            'initialize' => $this->rpcSuccess($id, [
                'protocolVersion' => '2025-03-26',
                'capabilities' => [
                    'tools' => ['listChanged' => false],
                ],
                'serverInfo' => [
                    'name' => 'triproof-ai-mcp',
                    'version' => '2.2.0',
                ],
            ]),
            'tools/list' => $this->rpcSuccess($id, ['tools' => $this->toolDefinitions()]),
            'tools/call' => $this->handleToolCall($request, $id),
            default => $this->rpcError($id, -32601, 'Method not found.'),
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'verify_serial',
                'description' => 'Run the deterministic 7-stage verification state machine and return authenticity, key ID and scan count.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'payload_or_serial' => ['type' => 'string', 'description' => 'Raw serial, smart URL, or TP1 payload.'],
                    ],
                    'required' => ['payload_or_serial'],
                ],
            ],
            [
                'name' => 'get_batch_anomalies',
                'description' => 'Return deterministic detector findings and bilingual summaries for a batch.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'batch_id' => ['type' => 'string'],
                        'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                    ],
                    'required' => ['batch_id'],
                ],
            ],
            [
                'name' => 'trace_rework_lineage',
                'description' => 'Traverse parent-child rework serials and carton containment into a full unit tree.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'serial' => ['type' => 'string'],
                    ],
                    'required' => ['serial'],
                ],
            ],
            [
                'name' => 'check_recall_status',
                'description' => 'Check active recall events and blacklist status for a batch or serial.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'batch_id_or_serial' => ['type' => 'string'],
                    ],
                    'required' => ['batch_id_or_serial'],
                ],
            ],
            [
                'name' => 'get_merkle_proof',
                'description' => 'Return the SHA-256 Merkle inclusion proof and daily anchor receipt for a scan log.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'scan_log_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['scan_log_id'],
                ],
            ],
            [
                'name' => 'product_passport',
                'description' => 'Inspect a signed unit product passport, verification verdict, recall/clone state, pairing and rework provenance.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'payload_or_serial' => ['type' => 'string', 'description' => 'Raw serial, smart URL, or TP1 payload.'],
                    ],
                    'required' => ['payload_or_serial'],
                ],
            ],
            [
                'name' => 'batch_quota',
                'description' => 'Return authorized/generated/remaining quota and per-batch serial counts for a PO number, PO id, batch id, or serial.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['po_or_batch' => ['type' => 'string']],
                    'required' => ['po_or_batch'],
                ],
            ],
            [
                'name' => 'serial_gap_analysis',
                'description' => 'German Tank serial-gap analysis with observed/missing unit numbers for a PO or batch.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['po_or_batch' => ['type' => 'string']],
                    'required' => ['po_or_batch'],
                ],
            ],
            [
                'name' => 'recall_blast_radius',
                'description' => 'Multi-hop recall blast-radius traversal over Factory/PO/Batch/Carton/Rework/Clone provenance.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'batch_id_or_serial' => ['type' => 'string'],
                        'hops' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                    ],
                    'required' => ['batch_id_or_serial'],
                ],
            ],
            [
                'name' => 'clone_cluster_subgraph',
                'description' => 'Return cloned serials and shared-device scan links for a seed serial.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['serial' => ['type' => 'string']],
                    'required' => ['serial'],
                ],
            ],
            [
                'name' => 'retrieve_contextual_rag',
                'description' => 'Retrieve hybrid BM25 + dense Contextual RAG chunks merged with multi-hop provenance Graph RAG.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'retrieve_sop_gs1_compliance',
                'description' => 'Retrieve SOP and GS1 compliance context chunks with contextual headers; merges Graph RAG when a serial/batch is named.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'factory_qc_scans',
                'description' => 'Read-only Scope 1 factory QC/operational scan logs (affects_ownership=false).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'serial' => ['type' => 'string'],
                        'batch_id' => ['type' => 'string'],
                        'station' => ['type' => 'string', 'enum' => ['qc_check', 'labeling', 'carton_packing', 'dispatch']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                ],
            ],
            [
                'name' => 'label_pairing_audit',
                'description' => 'Audit outer + inner label pairing history for a serial or batch. Never mutates pairing.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['serial_or_batch' => ['type' => 'string']],
                    'required' => ['serial_or_batch'],
                ],
            ],
            [
                'name' => 'iot_station_status',
                'description' => 'Read-only NodeMCU + PN532 IoT station status from recent factory-station scans.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'string'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                ],
            ],
        ];
    }

    private function handleToolCall(Request $request, mixed $id): JsonResponse
    {
        $params = $request->input('params');

        if (! is_array($params) || ! isset($params['name']) || ! is_string($params['name'])) {
            return $this->rpcError($id, -32602, 'Invalid params: params.name is required.');
        }

        $arguments = $params['arguments'] ?? [];
        if (! is_array($arguments)) {
            return $this->rpcError($id, -32602, 'Invalid params: params.arguments must be an object.');
        }

        return $this->rpcSuccess($id, $this->callTool($params['name'], $arguments));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(string $name, array $arguments): array
    {
        try {
            $result = match ($name) {
                'verify_serial' => $this->verifySerial($arguments),
                'get_batch_anomalies' => $this->batchAnomalies($arguments),
                'trace_rework_lineage' => $this->reworkLineage($arguments),
                'check_recall_status' => $this->recallStatus($arguments),
                'get_merkle_proof' => $this->merkleProof($arguments),
                'product_passport' => $this->productPassport($arguments),
                'batch_quota' => $this->batchQuota($arguments),
                'serial_gap_analysis' => $this->serialGapAnalysis($arguments),
                'recall_blast_radius' => $this->recallBlastRadius($arguments),
                'clone_cluster_subgraph' => $this->cloneClusterSubgraph($arguments),
                'retrieve_contextual_rag' => $this->retrieveContextualRag($arguments),
                'retrieve_sop_gs1_compliance' => $this->retrieveSopGs1Compliance($arguments),
                'factory_qc_scans' => $this->factoryQcScans($arguments),
                'label_pairing_audit' => $this->labelPairingAudit($arguments),
                'iot_station_status' => $this->iotStationStatus($arguments),
                default => $this->toolError("Unknown tool: {$name}"),
            };
        } catch (Throwable) {
            return $this->toolError('The requested tool could not complete.');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function verifySerial(array $arguments): array
    {
        $value = $arguments['payload_or_serial'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 1000) {
            return $this->toolError('payload_or_serial is required (max 1000 characters).');
        }

        return $this->toolResult($this->tools->verifySerial(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function batchAnomalies(array $arguments): array
    {
        $batch = $arguments['batch_id'] ?? null;
        if (! is_string($batch) || trim($batch) === '' || mb_strlen($batch) > 64) {
            return $this->toolError('batch_id is required (max 64 characters).');
        }

        $severity = $arguments['severity'] ?? null;
        if ($severity !== null && (! is_string($severity) || ! in_array(strtolower($severity), ['low', 'medium', 'high'], true))) {
            return $this->toolError('severity must be low, medium, or high.');
        }

        return $this->toolResult($this->tools->getBatchAnomalies(trim($batch), $severity ? strtolower($severity) : null));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function reworkLineage(array $arguments): array
    {
        $serial = $arguments['serial'] ?? null;
        if (! is_string($serial) || trim($serial) === '' || mb_strlen($serial) > 255) {
            return $this->toolError('serial is required (max 255 characters).');
        }

        return $this->toolResult($this->tools->traceReworkLineage(trim($serial)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function recallStatus(array $arguments): array
    {
        $value = $arguments['batch_id_or_serial'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            return $this->toolError('batch_id_or_serial is required (max 255 characters).');
        }

        return $this->toolResult($this->tools->checkRecallStatus(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function merkleProof(array $arguments): array
    {
        $scanLogId = $arguments['scan_log_id'] ?? null;
        if (! is_numeric($scanLogId) || (int) $scanLogId < 1) {
            return $this->toolError('scan_log_id must be a positive integer.');
        }

        return $this->toolResult($this->tools->getMerkleProof((int) $scanLogId));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function productPassport(array $arguments): array
    {
        $value = $arguments['payload_or_serial'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 1000) {
            return $this->toolError('payload_or_serial is required (max 1000 characters).');
        }

        return $this->toolResult($this->tools->productPassport(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function batchQuota(array $arguments): array
    {
        $value = $arguments['po_or_batch'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            return $this->toolError('po_or_batch is required (max 255 characters).');
        }

        return $this->toolResult($this->tools->batchQuota(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function serialGapAnalysis(array $arguments): array
    {
        $value = $arguments['po_or_batch'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            return $this->toolError('po_or_batch is required (max 255 characters).');
        }

        return $this->toolResult($this->tools->serialGapAnalysis(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function recallBlastRadius(array $arguments): array
    {
        $value = $arguments['batch_id_or_serial'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            return $this->toolError('batch_id_or_serial is required (max 255 characters).');
        }

        $hops = $arguments['hops'] ?? 3;
        if (! is_numeric($hops)) {
            return $this->toolError('hops must be an integer.');
        }

        return $this->toolResult(
            $this->provenanceGraph->recallBlastRadius(trim($value), (int) $hops)
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function cloneClusterSubgraph(array $arguments): array
    {
        $value = $arguments['serial'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            return $this->toolError('serial is required (max 255 characters).');
        }

        return $this->toolResult($this->provenanceGraph->cloneClusterSubgraph(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function retrieveContextualRag(array $arguments): array
    {
        return $this->retrieveRag($arguments, sopGs1Only: false);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function retrieveSopGs1Compliance(array $arguments): array
    {
        return $this->retrieveRag($arguments, sopGs1Only: true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function retrieveRag(array $arguments, bool $sopGs1Only): array
    {
        $query = $arguments['query'] ?? null;
        if (! is_string($query) || trim($query) === '' || mb_strlen($query) > 1000) {
            return $this->toolError('query is required (max 1000 characters).');
        }

        $limit = $arguments['limit'] ?? 5;
        if (! is_numeric($limit)) {
            return $this->toolError('limit must be an integer.');
        }

        $chunks = $this->contextualRag->retrieve(trim($query), (int) $limit);

        if ($sopGs1Only) {
            // Keep SOP/GS1 + Graph RAG; drop unrelated anomaly-only chunks.
            $chunks = array_values(array_filter($chunks, function (array $chunk): bool {
                $source = (string) ($chunk['source'] ?? '');
                $type = (string) ($chunk['metadata']['type'] ?? '');

                return in_array($source, ['factory_sop', 'gs1_compliance', 'provenance_graph'], true)
                    || $type === 'graph_rag';
            }));
        }

        return $this->toolResult([
            'query' => trim($query),
            'chunks' => $chunks,
            'count' => count($chunks),
            'multi_hop_graph_rag' => collect($chunks)->contains(
                fn (array $chunk): bool => ($chunk['metadata']['type'] ?? '') === 'graph_rag'
            ),
            'sop_gs1' => $sopGs1Only,
            'hybrid_bm25_dense_contextual' => true,
            'deterministic' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function factoryQcScans(array $arguments): array
    {
        $serial = $arguments['serial'] ?? null;
        $batchId = $arguments['batch_id'] ?? null;
        $station = $arguments['station'] ?? null;
        $limit = is_numeric($arguments['limit'] ?? 50) ? (int) ($arguments['limit'] ?? 50) : 50;

        return $this->toolResult($this->tools->factoryQcScans(
            is_string($serial) ? trim($serial) : null,
            is_string($batchId) ? trim($batchId) : null,
            is_string($station) ? trim($station) : null,
            $limit,
        ));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function labelPairingAudit(array $arguments): array
    {
        $value = $arguments['serial_or_batch'] ?? null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            return $this->toolError('serial_or_batch is required (max 255 characters).');
        }

        return $this->toolResult($this->tools->labelPairingAudit(trim($value)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function iotStationStatus(array $arguments): array
    {
        $deviceId = $arguments['device_id'] ?? null;
        $limit = is_numeric($arguments['limit'] ?? 25) ? (int) ($arguments['limit'] ?? 25) : 25;

        return $this->toolResult($this->tools->iotStationStatus(
            is_string($deviceId) ? trim($deviceId) : null,
            $limit,
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function toolResult(array $data): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}',
            ]],
            'isError' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolError(string $message): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ]],
            'isError' => true,
        ];
    }

    private function rpcSuccess(mixed $id, array $result): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function rpcError(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
