# Factory SOPs (TriProof AI)

## Serial generation

Every unit label is generated inside a database transaction. The purchase order row is locked with `SELECT ... FOR UPDATE`, the remaining quota is verified, and exactly `count` unit hashes are inserted with unique constraints. No partial generation is permitted.

## Label sealing

Factory QA prints the outer serial and inner Ed25519 signature together. The outer serial carries factory, machine, batch, unit number, production date, expiry date and optional DPP digest. Apply the label before carton sealing and never reprint a label for a consumed unit.

## Rework reconciliation

When a unit is reworked, the child serial must reference the certified parent via `rework_parent_serial`. Rework is idempotent; a cycle or a parent from another factory is rejected. The resulting lineage is synchronized into the carton Merkle tree.

## Offline verification

Verifiers may operate without connectivity. The offline package contains a 50 KB blacklist and a 240K-bit Bloom filter. Raw `/v/{OUTER_SERIAL}` smart URLs and `TP1:`-prefixed inner payloads are normalized to the canonical outer serial before Ed25519 verification. The 7-stage deterministic state machine is: normalize, parse, resolve key ring, verify signature, registry lookup, recall/expiry/clone flags, and scan-history replay check. Verdict precedence is forged signature, recall, expiry, clone, then clean. Sync trust keys and blacklist deltas when connectivity returns.

## Provenance and analytics

Rework serials and carton containment are synchronized into the provenance graph (Neo4j when configured, SQL recursive CTE otherwise) to compute multi-hop recall blast radius. Daily serial snapshots feed German Tank gap estimation without locking transactional tables. Agents may inspect all of this through the read-only MCP tools with the `mcp:read` scope.

## Bilingual incident reporting

All anomalies are recorded with English and Bangla explanations. Factory operators must acknowledge critical clone alerts before the affected carton is released. Deterministic templates are authoritative when no AI provider is configured.

## Factory station scans (v2.2)

TriProof Factory operators log in with a factory account and choose one station: **QC Check**, **Labeling**, **Carton Packing**, or **Dispatch**. Every scan is sent with `scan_actor_type=factory_worker` and the selected `station_context`. The server still runs the full signature, key-ring, recall, expiry and registry checks, but operational scans never claim a device, set `owner_user_id`, or raise a clone flag. The app displays the badge **Operational Scan — Does Not Claim Customer Ownership**; supervisors must not use the factory app for consumer claim tests.

## Label printing and pairing (v2.2)

The web console prints sticker sheets in three modes: `combined` (outer + inner pair per unit), `separate_outer` (outer QR only) and `separate_inner` (inner signature QR only). Separately printed inner stickers must be paired to the correct outer label before carton sealing. Factory workers use **Pair Labels** in the factory app or dashboard: scan/enter the outer serial and the inner signature, and the server verifies the inner Ed25519 signature belongs to the exact outer serial and matches the registry hash. A successful check records `paired_at`, `paired_by`, `station_id` and an operational scan-log row. A failure reads exactly `PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR`; re-scan both labels and never force a mismatched pair.

## NFC cards and line stations (v2.2)

NTAG215/216 cards are written with the exact payload `TP1:<outer_serial>|<inner_signature>`. Use the desktop **TriProof NFC Studio** or the NodeMCU writer sketch; always perform a read-back verification after writing. NodeMCU/PN532 line stations auto-verify on tap, show green/yellow/red LEDs and beeps, and post to `/api/v1/iot/nfc-verify` with `X-TriProof-Device-Key`. Offline mode falls back to local Ed25519 verification and spools results for later sync. IoT factory-station scans are operational and never claim customer ownership; only `retail_kiosk` mode follows customer claim rules.
