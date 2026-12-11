# TriProof AI — Project Milestone & Verification Status

## Current milestone

Enterprise V2 and the **v2.2 dual-product release** are complete. V2 was introduced in commit `d719173`; v2.2 adds the `TriProof Factory` and `TriProof Customer` Android flavors, ownership-isolated operational scans, customer accounts, IoT station verification, exact `TP1:` NFC payloads, a public bilingual `/downloads` portal, a Python desktop NFC studio, NodeMCU/PN532 firmware, combined/separate label printing, and factory outer/inner label pairing. Earlier milestones delivered full admin directory CRUD, stable dialog lifecycle, scoped validation reopening, smart packing suggestions, synchronized documentation, and the v2.1 dynamic trust sync. This checkpoint tracks the milestone state, not a release tag.

## Delivered web features

- **Admin directory:** complete Add / Edit / Remove flows for Global Buyers, Factories, and Factory QA Operators, plus Platform & Compliance Settings. Factory deletion is guarded by linked POs, serials, and users. Admin success responses redirect back with flashed `status` and `active_tab`; validation failures redirect back with errors and old input.
- **Modal lifecycle:** every `<dialog class="tp-dialog">` is closed by default; triggers use `data-open-dialog`; close buttons are `type="button"`; forms have one CSRF-protected POST, one submit button, and an exact hidden `dialog_id`. `app.js` uses null-safe element lookup, removes stale `open` attributes, supports `showModal()` with fallback, and closes on backdrop, Escape, and close controls.
- **Scoped validation:** every form defines its own `$isCurrentDialog`; inline error summaries and `old()` values render only in the failing dialog. Admin dialogs also carry hidden `active_tab` fields. No sibling dialog receives leaked input.
- **Sidebar navigation:** hash links address dashboard sections and admin tabs; active-tab state survives redirects through flashed session data.
- **Smart packing:** `#pack-dialog` consumes per-order JSON from `DashboardController::$packableSummary`, shows live remaining counts, batch chips, `#min–#max` suggestions, and a full-range shortcut. `PackingService` reports available batch ranges when a selected scope has no unpackaged units.
- **Team page:** `config/team.php`, `resources/views/about.blade.php`, local assets, and both locales agree on Feroz Mahmud (Team Lead), Shafayet Al Hossain, Remon Islam, Masrurul Hasan Maktum, and Golam Rabbani.
- **V2 core:** versioned key ring and rotation, DPP digests, carton Merkle proofs, offline Bloom warnings, device attestation and `scan_seq` replay protection, local Merkle anchor receipts, optional webhook alerts, and public `/v/{payload}` passports.
- **v2.1 public trust contract:** `/.well-known/triproof-key.json` always publishes the configured legacy `K00` key even when `signing_keys` is empty, exposing `public_key_base64` / `public_key` / `universal_public_key` aliases, `key_ring`, `active_keys`, and `verify_only_keys`; public trust endpoints allow configured CORS origins without authentication.
- **v2.1 QR hardening:** verification normalizes smart URLs and `TP1:`-prefixed inner payloads before comparing canonical outer serials; exact web/API QR payload regression coverage is in `tests/Feature/QrStickerTest.php`.
- **AI/MCP layer:** authenticated read-only `POST /api/v1/mcp` JSON-RPC server with read-only deterministic tools, stdio/HTTP bridge, `mcp.json`, and `docs/MCP.md`; grounded `POST /api/v1/ai/ask-docs` RAG endpoint with semantic chunking, BM25/dense retrieval, citations, and deterministic fallback.
- **Provenance & analytics:** Neo4j graph sync with SQL recursive-CTE fallback, contextual RAG over SOP/GS1 corpora, DuckDB snapshot export with German Tank estimates, HMAC-signed webhooks with n8n workflow, and D3/ECharts dashboard widgets.
- **Edge AI:** `AiExplanationService` supports Ollama and llama.cpp with automatic deterministic bilingual fallback for air-gapped factories.
- **v2.2 factories & customers:** factory scans are ownership-neutral (`scan_actor_type`, `affects_ownership=false`), customer accounts live under `/api/v1/auth/customer/*`, and factory/admin tokens cannot submit customer claims. `/downloads` serves both APKs and the desktop studio in EN/বাংলা.
- **v2.2 line operations:** `POST /api/v1/iot/nfc-verify` returns compact LED/beep verdicts for NodeMCU stations; `POST /api/v1/factory/pair-labels` verifies outer/inner label pairs; `GET /orders/{po}/qr-stickers?mode=combined|separate_outer|separate_inner` prints combined or separated sticker sheets.

## Delivered mobile features

- Offline Ed25519 verification in pure Dart across all cached `active` / `verify_only` keys, with the embedded universal key as fallback
- **Dynamic trust sync (v2.1):** editable server URL, automatic sync on startup/online transition, manual **Update Offline Data from Website** card, key-ring + blacklist/Bloom persistence, and bilingual status feedback
- Trust metadata persisted in SQLCipher `app_meta` (`server_base_url`, `synced_key_ring_json`, `last_trust_sync_at`) and keys provisioned into Android Keystore / iOS Keychain
- SQLCipher `triproof_scanner_v1.db` with `scan_history`, `cached_blacklist`, `notifications_inbox`, and `app_meta` (version 3; `scan_actor_type` + `station_context`)
- In-memory session-duplicate, prior-owner, blacklist, and Bloom mirrors synchronized with encrypted storage
- Per-row scan deletion and full **Clear All History** with bilingual EN/বাংলা confirmation dialogs; `deleteScanRecord` and `clearScanHistory` invalidate caches
- GPS evidence capture, anti-clock-rollback high-water mark, retroactive clone/recall alerts, and store-and-forward cloud sync
- Smart URL / `TP1:` QR normalization, canonical outer serial + unit hash persistence, and demo key provisioning aligned with the live universal key
- Flutter widget and service tests under `mobile/test/`; no native Android/JVM/Room suite exists in this repository
- **Dual Android products (v2.2):** Gradle flavors build `TriProof Factory` (`com.triproof.factory`, mandatory login, QC/Labeling/Carton Packing/Dispatch stations, ownership-neutral scans, label pairing) and `TriProof Customer` (`com.triproof.customer`, guest-first, optional account and ownership history). Database schema v3 adds `scan_actor_type` and `station_context`.
- **NFC tooling (v2.2):** Python tkinter NFC Studio under `desktop/triproof-nfc-studio/` (USB serial + Wi-Fi, local Ed25519 verification, NTAG215/216 capacity checks, read-back after write) and NodeMCU + PN532 firmware under `hardware/nodemcu-pn532/` (online verification + offline Ed25519 fallback, LEDs/buzzer, USB JSON-lines and Wi-Fi HTTP modes).

## Verification gates

- Laravel: full PHPUnit suite passing — **150+ tests**, no warnings; run with the SQLite fallback when MySQL is unavailable
- Code style: `vendor/bin/pint --test` passing
- Assets: `npm run build` passing; committed `public/build/manifest.json` refreshed before packaging
- Blade: `php artisan view:clear && php artisan view:cache` passing before packaging
- Modal contract: `tests/Feature/AllModalsVerificationTest.php` verifies markup, triggers, close buttons, CSRF, exact `dialog_id`, admin `active_tab`, success round trips, error round trips, scoped `old()` values, and body auto-open guards for every modal
- Trust contract: `tests/Feature/ApiFlowTest.php` verifies public K00 discovery with an empty key table, response aliases, and unauthenticated CORS preflight
- QR contract: `tests/Feature/QrStickerTest.php` verifies exact smart-URL and `TP1:` payloads through both web and API verification paths
- MCP contract: `tests/Feature/McpServerTest.php` verifies `mcp:read` JWT/API-key auth and tools/call for all read-only deterministic tools
- Intelligence contracts: `tests/Feature/IntelligenceServicesTest.php`, `tests/Feature/WebhookSigningTest.php`, and `tests/Unit/SerialGapAnalyticsTest.php` verify graph/RAG fallbacks, HMAC signing, and German Tank math
- Flutter: `flutter analyze --no-fatal-infos` (no errors or warnings; remaining info-level lints) and **29 tests** passing for the verifier package
- Release artifacts: `mobile/build/app/outputs/flutter-apk/app-factory-release.apk`, `app-customer-release.apk`, `public/downloads/app-factory-release.apk`, `public/downloads/app-customer-release.apk`, `public/downloads/triproof-nfc-studio.zip`. `scripts/build-cpanel-release.sh` packages committed `HEAD` into ignored `dist/triproof-cpanel-v2.2.zip`, includes both APKs + `CPANEL_DEPLOY.txt` + `.env.cpanel.example`, generated `public/build`, production `vendor`, cPanel `.htaccess`, `cpanel-public_html-bridge`, `cpanel-single-folder`, and `MIGRATIONS_MYSQL_PREVIEW.sql`.

## Bloom / offline-package constraint

The offline blacklist package remains below 50 KB. The configured Bloom cap is `OFFLINE_BLOOM_MAX_BITS=240000`; at the 30,000-entry target this yields roughly 2% false-positive rate, not 0.1%. A 0.1% filter would need about 431,000 bits (~54 KB) before Base64 and cannot fit the wire budget. Bloom hits are warnings only; exact cached blacklist checks decide.

## Production follow-ups

- Physical handset camera and latency acceptance for the v2.1 APK
- Confirm a clean install syncs from `https://triproofai.xyz` and retains the key ring/blacklist across restart and Airplane Mode
- Secure release signing key and store upload credentials handled outside source control
- Production HTTPS/public-key pin verification after cPanel setup
- Real external anchor provider and `ALERT_WEBHOOK_URL` credentials if enabled
- Confirm API `anchoring_status` compatibility value is acceptable before Phase-2 clients rely on it
