# TriProof AI MCP Server

TriProof AI exposes a read-only Model Context Protocol (MCP) surface for agents, judges, and partner systems. All tools are deterministic and backed by existing transactional services; private signing keys are never returned.

## Authentication & scope

Every request must carry either:

- `Authorization: Bearer <JWT>` issued by `POST /api/v1/auth/login`, with the `mcp:read` scope claim, or
- `X-TriProof-Api-Key: <key>` matching `MCP_API_KEY`, mapped to `MCP_API_KEY_USER_ID` (or the first admin account).

Requests are rate limited by `RATE_LIMIT_MCP` (default 60/min).

## Transports

### HTTP / Streamable HTTP

```text
POST {APP_URL}/api/v1/mcp
Content-Type: application/json
```

The Laravel endpoint implements JSON-RPC 2.0 methods `initialize`, `tools/list`, and `tools/call`. A lightweight bridge is also provided for clients that prefer a local process:

```bash
MCP_TRANSPORT=stdio TRIPROOF_BASE_URL=https://... TRIPROOF_MCP_API_KEY=... node mcp-server/bridge.js
MCP_TRANSPORT=http MCP_HTTP_PORT=8787 TRIPROOF_BASE_URL=https://... TRIPROOF_MCP_API_KEY=... node mcp-server/bridge.js
```

`mcp.json` contains ready-to-use Claude Desktop / Cursor / OpenCode client entries.

## Tools (read-only)

### Unified server (all read-only tools)

**Original v1 tools**

| Tool | Arguments | Returns |
|---|---|---|
| `verify_serial` | `payload_or_serial` | 7-stage forensic state machine, key ID, authenticity verdict, scan count; accepts raw serial, smart URL, `TP1:` payload |
| `get_batch_anomalies` | `batch_id`, optional `severity` | Detector findings, severity, English/Bangla summaries, recommended actions |
| `trace_rework_lineage` | `serial` | Parent-child rework nodes/edges plus carton containment |
| `check_recall_status` | `batch_id_or_serial` | Active recall events, blacklist flag, recalled/cloned serial counts |
| `get_merkle_proof` | `scan_log_id` | SHA-256 inclusion proof, verification result, daily anchor receipt |

**v2.2 additions**

| Tool | Arguments | Returns |
|---|---|---|
| `product_passport` | `payload_or_serial` | Unit product passport, verification verdict, recall/clone, claims, rework, pairing |
| `batch_quota` | `po_or_batch` | Authorized/generated/remaining quota + per-batch serial counts |
| `serial_gap_analysis` | `po_or_batch` | German Tank serial-gap estimate, observed + missing unit numbers |
| `recall_blast_radius` | `batch_id_or_serial`, optional `hops` (1-12) | Multi-hop Factory/PO/Batch/Carton/Rework/Clone graph |
| `clone_cluster_subgraph` | `serial` | Cloned serials + shared-device scan links |
| `retrieve_contextual_rag` | `query`, optional `limit` | Hybrid BM25 + dense + contextual chunks merged with multi-hop Graph RAG |
| `retrieve_sop_gs1_compliance` | `query`, optional `limit` | SOP + GS1 + contextual chunks; Graph RAG when serial/batch named |
| `factory_qc_scans` | optional `serial`, `batch_id`, `station`, `limit` | Factory QC/operational scan logs; `affects_ownership=false` |
| `label_pairing_audit` | `serial_or_batch` | Outer + inner pairing history, `paired_at`, `paired_by`, `station_id`; no mutation |
| `iot_station_status` | optional `device_id`, `limit` | NodeMCU + PN532 / IoT station scan status; `affects_ownership=false` |

All tools are read-only. Factory/IoT results explicitly report `affects_ownership=false`. Graph retrieval tries Neo4j and falls back to deterministic SQL recursive CTE; Contextual retrieval retains BM25 + dense + contextual headers and appends matching Graph RAG.

## Focused domain MCP servers

Three focused servers are provided in addition to `triproof-ai-mcp`. They share the same read-only upstream client and JSON-RPC schemas, forward only listed tools, reject all unknown/write tool calls, require no signing-key access, and support **stdio**, **Streamable HTTP**, and **SSE** output.

| Server | Command | Exposed tools |
|---|---|---|
| `triproof-provenance-mcp` | `node mcp-server/triproof-provenance-mcp.js` | `verify_serial`, `product_passport`, `batch_quota`, `serial_gap_analysis` |
| `triproof-graph-rag-mcp` | `node mcp-server/triproof-graph-rag-mcp.js` | `recall_blast_radius`, `clone_cluster_subgraph`, `retrieve_contextual_rag`, `retrieve_sop_gs1_compliance`, `trace_rework_lineage` |
| `triproof-factory-iot-mcp` | `node mcp-server/triproof-factory-iot-mcp.js` | `factory_qc_scans`, `label_pairing_audit`, `iot_station_status` |

**stdio**

```bash
TRIPROOF_BASE_URL=https://triproofai.xyz TRIPROOF_MCP_API_KEY=... node mcp-server/triproof-provenance-mcp.js
```

**Streamable HTTP**

```bash
MCP_TRANSPORT=http MCP_HTTP_PORT=8787 \
TRIPROOF_BASE_URL=https://triproofai.xyz TRIPROOF_MCP_API_KEY=... \
node mcp-server/triproof-graph-rag-mcp.js
# POST JSON-RPC to http://127.0.0.1:8787/mcp
```

**SSE output** uses `MCP_TRANSPORT=sse`; POST `/mcp` returns `Content-Type: text/event-stream`, `event: message`, `data: <json-rpc-response>`. `GET /sse` returns an endpoint event.

`mcp.json` contains ready-to-use Claude Desktop / Cursor / OpenCode client entries for the unified + three focused servers + Streamable HTTP endpoint. Node MCP servers are CommonJS inside `mcp-server/package.json` even when the Laravel/Vite app uses ESM.

Example:

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "method": "tools/call",
  "params": {
    "name": "verify_serial",
    "arguments": { "payload_or_serial": "K00-DHK04-M01-B01-000001|20261120|20271120" }
  }
}
```

The response content is an MCP text item containing pretty-printed JSON, with `isError: false` on success.

## Permissions

- No tool mutates state, claims ownership, rotates keys, or triggers recalls.
- Purchase-order data is filtered with `visibleTo()` for the authenticated principal.
- Cryptographic verification remains deterministic when AI, Neo4j, vector, or DuckDB services are unavailable.
