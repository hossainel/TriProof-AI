# TriProof AI

**Enterprise Supply-Chain Integrity & Anti-Counterfeiting Platform**

**Current release: v2.2.0** — dual Android products (`TriProof Factory` + `TriProof Customer`), ownership-isolated operational scans, customer accounts, NodeMCU/PN532 NFC stations, a Python desktop NFC studio, a public `/downloads` portal, and combined/separate label printing with factory pairing.

TriProof AI protects high-risk consumer supply chains with quota-locked purchase orders, Ed25519-signed unit labels, offline-first verification, deterministic bilingual anomaly detection, precision recalls, rework lineage, and auditable Merkle roots. The platform serves global buyers, Bangladeshi factories, administrators, station verifiers, and end consumers across a Laravel web console, a versioned JSON API, two installable Flutter Android apps, a desktop NFC tool, and ESP8266 line-side stations.

Documentation: [Architecture](ARCHITECTURE.md) · [API reference](docs/API.md) · [MCP server](docs/MCP.md) · [Setup & deployment](docs/DEPLOYMENT.md) · [Factory SOPs](docs/SOP.md) · [GS1 compliance](docs/GS1-COMPLIANCE.md) · [Checkpoint](CHECKPOINT.md) · [Mobile client](mobile/README.md) · [NFC hardware](hardware/nodemcu-pn532/README.md) · [Desktop NFC Studio](desktop/triproof-nfc-studio/README.md) · [Database schema](schema.sql) · [Environment template](.env.example)

## Cryptographic core

- Ed25519 detached signatures over a canonical outer serial:
  `{FACTORY}-{MACHINE}-{BATCH}-{UNIT:06d}|{PROD_DATE}|{EXP_DATE}`
- Versioned key ring (`K00` legacy plus `K01+` active/verify-only keys), key rotation, buyer-scoped keys, and encrypted private material in `signing_keys`
- Universal public key discovery at `/.well-known/triproof-key.json`; the endpoint always publishes the configured legacy `K00` key, even when `signing_keys` is empty
- Dynamic mobile trust sync from any TriProof website: key ring + blacklist delta, persisted in SQLCipher/Keystore, usable fully offline
- SHA-256 unit hashes and deterministic binary Merkle roots with `0x01` domain separation and odd-node promotion
- Daily local Merkle anchor receipts via `php artisan triproof:anchor-merkle`
- `paragonie/sodium_compat` provides universal PHP 8.2+/8.4+ and cPanel compatibility; native `ext-sodium` is used when available
- V2 serials append `|DPP:{8-HEX-DIGEST}` and may carry a `KNN-` prefix; legacy `K00` serials remain verifiable

## Dynamic trust sync (v2.1)

The Flutter verifier can point at any deployed TriProof website without rebuilding the APK:

1. Enter or confirm the website URL in the **Update Offline Data from Website** card on the Home screen.
2. The app fetches `/.well-known/triproof-key.json` and `/api/v1/blacklist/delta`.
3. Active and verify-only Ed25519 keys are persisted in SQLCipher `app_meta` and provisioned into Android Keystore / iOS Keychain.
4. Exact blacklist entries and the Bloom filter are replaced locally, then `last_trust_sync_at` is updated.
5. Sync runs automatically on app initialization and when connectivity returns; the same operation is available manually from the card and verification-result screen.

No JWT is required for the public trust endpoints. If no dynamic key matches a label, mobile verification still tries the compiled-in `UNIVERSAL_PUBLIC_KEY` fallback.

## Feature matrix

| Surface | Capabilities |
|---|---|
| **Administrator** (`/admin/manage`, `/dashboard`) | Add / edit / remove Global Buyers, Factories, and Factory QA Operators; Factory deletion guardrails for linked POs, serials, and users; Platform & Compliance Settings in `system_settings`; network KPIs; Chart.js unit-state analytics; Leaflet GPS risk geography; key ring and anchor audit cards |
| **Global Buyer** | Quota-locked PO creation with factory packing window and retail expiry; signed batch generation; batch intelligence; deterministic English/বাংলা anomaly explanations; Merkle audit; precision recall; CSV/PDF exports |
| **Factory QA** | Row-locked atomic serial signing (`generate`); smart unit packing through `#pack-dialog` with live unpackaged counts and `#min–#max` range suggestions; QR sticker sheets; CSV/PDF manifests; parent-child rework lineage reconciliation |
| **Verifier / Public** | `/verify` station verification, `GET /v/{payload}` smart-URL product passport pages, and a bilingual `/downloads` portal for both APKs + the desktop studio |
| **Factory app** (`com.triproof.factory`) | Mandatory worker/admin login; operational QC, Labeling, Carton Packing and Dispatch stations; ownership-neutral scans; outer + inner label pairing; never claims customer ownership |
| **Customer app** (`com.triproof.customer`) | Guest-first verification with optional registration/login, ownership history, offline Ed25519 checks and clone/recall alerts |
| **IoT stations** | NodeMCU + PN532 USB serial and Wi-Fi HTTP reader/writer, online verification with offline Ed25519 fallback, LEDs/buzzer |
| **Desktop NFC Studio** | Python tkinter reader/writer over USB serial or Wi-Fi/IP, local Ed25519 verification, NTAG215/216 capacity checks, read-back verification |
| **API** | `/api/v1` JWT API for login, customer auth, orders, signing, packing, verification, IoT station checks, NFC payloads, label pairing, blacklist deltas, notifications, cartons, rework, recalls, AI analysis, and health |
| **Mobile core** | Offline Ed25519 multi-key verification with embedded fallback key; editable website URL; auto/manual key-ring + blacklist sync; SQLCipher-encrypted `scan_history`; duplicate/prior-owner caches; individual deletion and full Clear History with bilingual confirmations; GPS evidence; background cloud sync |

### Dual Android apps, desktop studio and NFC stations

| Product | Application ID | Entrypoint | Behavior |
|---|---|---|---|
| TriProof Factory | `com.triproof.factory` | `mobile/lib/main_factory.dart` | Mandatory factory login; QC/Labeling/Carton Packing/Dispatch; operational scans with "Operational Scan — Does Not Claim Customer Ownership" |
| TriProof Customer | `com.triproof.customer` | `mobile/lib/main_customer.dart` | Guest-first scanning; optional registration/login; ownership history |
| Desktop NFC Studio | Python app | `desktop/triproof-nfc-studio/run.py` | USB serial or Wi-Fi/IP read/write with local Ed25519 verification |
| NodeMCU station | ESP8266 firmware | `hardware/nodemcu-pn532/triproof_nfc_verifier/triproof_nfc_verifier.ino` | Auto-verify on tap, online + offline Ed25519 verification, LEDs/buzzer, USB JSON-lines + Wi-Fi HTTP control; separate `nfc_card_writer/nfc_card_writer.ino` |

Build both APKs against the production domain:

```bash
cd mobile
flutter pub get
APP_URL=https://triproofai.xyz
PUB_KEY=$(curl -fsSL "$APP_URL/.well-known/triproof-key.json" \
  | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["public_key_base64"])')

flutter build apk --release --flavor factory -t lib/main_factory.dart --no-tree-shake-icons \
  --build-name=2.2.0 --build-number=4 \
  --dart-define=API_BASE_URL="$APP_URL" \
  --dart-define=UNIVERSAL_PUBLIC_KEY="$PUB_KEY"

flutter build apk --release --flavor customer -t lib/main_customer.dart --no-tree-shake-icons \
  --build-name=2.2.0 --build-number=4 \
  --dart-define=API_BASE_URL="$APP_URL" \
  --dart-define=UNIVERSAL_PUBLIC_KEY="$PUB_KEY"
```

Outputs: `mobile/build/app/outputs/flutter-apk/app-factory-release.apk` and `app-customer-release.apk`. Copy them to `public/downloads/` or point `TRIPROOF_FACTORY_APK` / `TRIPROOF_CUSTOMER_APK*` at an external release URL. `MaterialIcons` must remain bundled: keep `uses-material-design: true` and always build with `--no-tree-shake-icons`.

### Ownership isolation

Scans carry `scan_actor_type`. `factory_worker` and `iot_station` scans run the full signature/recall/expiry checks but set `affects_ownership=false`; they never claim a device, set `owner_user_id`, or flag clones. `customer_guest` claims the scanning device token; `customer_registered` also records the authenticated customer as `owner_user_id`. Factory/admin tokens are rejected if they try to submit customer actor types, and anonymous callers cannot submit factory or registered-customer actor types.

## What it solves

- Prevents ghost overproduction with row-locked quota enforcement and unique serial constraints
- Verifies labels without connectivity and detects forged signatures, expiry, recalls, repeat owners, and clone scans
- Limits recalls to exact factory / machine / batch scopes and notifies affected devices
- Reconstructs rework lineage after replacement labels are issued
- Produces bilingual compliance guidance without requiring an external AI provider
- Keeps evidence auditable through scan logs, recall events, anomaly reports, Merkle roots, and anchor receipts

## Technology stack

| Layer | Choice |
|---|---|
| Backend | Laravel 12, PHP 8.2+ (validated on 8.4), Eloquent, queueable services |
| Frontend | Blade, Tailwind CSS 4, Vite 7, vanilla JS, Chart.js, Leaflet |
| Database | MySQL 8+ / MariaDB 10.6+ with `utf8mb4`; migrations are authoritative, `schema.sql` mirrors them |
| Crypto | Ed25519 (`paragonie/sodium_compat`), SHA-256 Merkle trees, HS256 JWT |
| Exports | Dompdf CSV/PDF manifests and `chillerlan/php-qrcode` QR sticker sheets |
| Mobile | Flutter 3.50+, Dart 3.12+, SQLCipher, ML Kit barcode/OCR, GPS, background sync; Gradle `factory` / `customer` flavors |
| Desktop | Python 3.11+, tkinter/ttk, pyserial, requests, PyNaCl |
| Hardware | ESP8266 NodeMCU + PN532 (I2C or SPI), ArduinoJson, rweather/Crypto |
| Hosting | cPanel shared hosting, VPS, or managed MySQL; zero-SSH web installer included |

## Quick start (local)

```bash
git clone https://github.com/hossainel/TriProof-AI.git
cd TriProof-AI
composer install
cp .env.example .env
php artisan key:generate
php artisan triproof:keys --write
```

Create a MySQL database and configure `DB_*` in `.env`, then:

```bash
php artisan migrate --force
php artisan db:seed --force
npm install && npm run build
php artisan test
vendor/bin/pint --test
```

Start the app:

```bash
php artisan serve --host=127.0.0.1 --port=8000
npm run dev
```

Open `http://127.0.0.1:8000`. Health is available at `/api/v1/health` and public key metadata at `/.well-known/triproof-key.json`.

Demo data is created only in `local` when `TRIPROOF_DEMO_SEED=true` and `TRIPROOF_DEMO_PASSWORD` is at least 12 characters. Never enable demo seeding or hints in production.

## Environment

Start from [.env.example](.env.example). Use placeholders in documentation; never commit real passwords, private keys, JWT secrets, or tokens.

| Variable | Purpose |
|---|---|
| `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_TIMEZONE` | Deployment identity and `Asia/Dhaka` display timezone |
| `DB_CONNECTION`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL/MariaDB connection |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | Database-backed sessions, cache, and queue by default |
| `HQ_PRIVATE_SIGNING_KEY` | Base64 Ed25519 secret; `.env` only |
| `UNIVERSAL_PUBLIC_VERIFICATION_KEY` | Base64 public key; safe for clients and documentation placeholders |
| `JWT_SECRET`, `JWT_TTL_MINUTES`, `JWT_ISSUER`, `JWT_AUDIENCE` | API token signing and claims |
| `KEY_ROTATION_MONTHS` | Key lifecycle advisory metadata |
| `OFFLINE_BLACKLIST_MAX_BYTES` | Offline package cap (default 50,000 bytes) |
| `OFFLINE_BLACKLIST_MAX_CLONED`, `OFFLINE_BLOOM_TARGET_ENTRIES`, `OFFLINE_BLOOM_MAX_BITS` | Offline cache and Bloom filter sizing |
| `VERIFICATION_GRACE_SECONDS`, `VERIFICATION_GRACE_METERS` | Store-checkout grace window |
| `MAX_BATCH_GENERATE`, `MAX_PDF_UNITS`, `QR_PREVIEW_PAIRS` | Generation, print, and preview limits |
| `AI_PROVIDER`, `AI_API_KEY`, `AI_BASE_URL`, `AI_MODEL`, `AI_VISION_MODEL` | `none`, `openai` compatible, or `gemini` |
| `ANCHOR_PROVIDER`, `ALERT_WEBHOOK_URL` | Merkle anchor provider and optional alert webhook |
| `CORS_ALLOWED_ORIGINS`, `RATE_LIMIT_*` | Exact allowed origins and throttle overrides |
| `TRIPROOF_IOT_DEVICE_KEY` | Shared secret for `X-TriProof-Device-Key` on `/api/v1/iot/nfc-verify` and station HTTP control |
| `TRIPROOF_CUSTOMER_APK`, `TRIPROOF_CUSTOMER_APK_ARM64`, `TRIPROOF_CUSTOMER_APK_ARMEABI` | Customer APK URLs shown on `/downloads` |
| `TRIPROOF_FACTORY_APK`, `TRIPROOF_DESKTOP_DOWNLOAD`, `TRIPROOF_RELEASE_NOTES_URL` | Factory APK, desktop bundle and release-notes links |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | Production administrator bootstrap |
| `TRIPROOF_DEMO_*` | Local-only demo data and login hints |

With `AI_PROVIDER=none` or invalid credentials, compliance workflows continue with deterministic bilingual fallbacks. Vision OCR is the only feature that returns `vision_ai_unavailable` without a configured provider.

## Tests and quality gates

```bash
php artisan test
vendor/bin/pint --test
npm run build
php artisan view:clear && php artisan view:cache
```

Use a dedicated MySQL-compatible test database (default `triproof_testing`). The suite covers signing, quota transactions, verification state transitions, admin CRUD, all modal round trips, packing suggestions, rework, AI fallback, QR normalization, public trust key discovery/CORS, API flows, and web authorization. Current gates: **118 PHP tests / 1,006 assertions**, **29 Flutter tests**, Pint, Vite build, and Blade cache.

## Zero-SSH cPanel deployment

Repeatable cPanel package from **committed `HEAD`**, with fresh Vite assets, production-only Composer `vendor/`, and both built v2.2 Android release APKs. Local `.env`, dev `vendor/`, caches, `mobile/`, `hardware/`, `desktop/`, `mcp-server/`, `n8n/`, `tests/`, `.github/`, `node_modules/`, and SQLite test DBs are not packaged.

```bash
# Build Factory + Customer release APKs first, then commit source changes.
./scripts/build-cpanel-release.sh
# output: dist/triproof-cpanel-v2.2.zip
```

1. Upload `dist/triproof-cpanel-v2.2.zip`; extract into `/home/YOUR_USER/triproof-app`. **Do not overwrite an existing live `.env`.**
2. **Fresh install:** copy `.env.cpanel.example` to `.env`, preserve generated keys on upgrades; `APP_URL=https://triproofai.xyz`, `APP_ENV=production`, `APP_DEBUG=false`, MySQL `DB_*`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `CORS_ALLOWED_ORIGINS=https://triproofai.xyz`. Downloads defaults `/downloads/app-factory-release.apk` + `/downloads/app-customer-release.apk`; `TRIPROOF_FACTORY_APK`, `TRIPROOF_CUSTOMER_APK*`, `TRIPROOF_DESKTOP_DOWNLOAD`, `TRIPROOF_RELEASE_NOTES_URL`, `MCP_API_KEY`, `TRIPROOF_IOT_DEVICE_KEY`, optional Neo4j/Qdrant/DuckDB variables are supported.
3. Set PHP **8.2 / 8.3 / 8.4** in cPanel MultiPHP; verify required extensions. Runtime dirs `storage/`, `storage/framework/*`, `bootstrap/cache/`, `public/uploads/`, `public/downloads/` need web-server write permission. Never overwrite production Ed25519 keys or DB settings. Fresh installs only: `php artisan key:generate`, `php artisan triproof:keys --write`, `php artisan db:seed --force`. Prebuilt APKs match the live key; rebuild with `UNIVERSAL_PUBLIC_KEY=<live-public-key>` if it differs.
4. **Document root:** `/home/YOUR_USER/triproof-app/public`. **If Document Root cannot change:** use included `cpanel-public_html-bridge/` + `cpanel-single-folder/`; `CPANEL_DEPLOY.txt`. In bridge layout, copy `cpanel-public_html-bridge/` into `public_html`, place app in `/home/YOUR_USER/triproof-app`, serve `public_html`, not `triproof-app`.
5. Terminal/cPanel helper: `php artisan migrate --force`, `php artisan storage:link`, `php artisan optimize:clear`, `php artisan optimize`. Review `dist/MIGRATIONS_MYSQL_PREVIEW.sql`. Rollback steps + full checklist in `CPANEL_DEPLOY.txt`. Scheduler cron:

```cron
* * * * * php /home/YOUR_USER/triproof-app/artisan schedule:run >> /dev/null 2>&1
```

Verify `/up`, `/api/v1/health`, `/.well-known/triproof-key.json`, `/downloads`, `/docs`, `/verify`, admin login, `GET /downloads/app-factory-release.apk`, `GET /downloads/app-customer-release.apk`. **One-click zero-SSH fresh install:** upload the zip, create `.env`, then `https://triproofai.xyz/cpanel-setup.php`; it prepares dirs/caches/keys, runs migrations + seed, self-deletes. Delete `public/cpanel-setup.php` manually if blocked. Never leave it on an upgraded production install.

For manual VPS deployment, run `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`, `php artisan key:generate`, `php artisan triproof:keys --write`, `php artisan migrate --force`, `php artisan db:seed --force`, `php artisan optimize`, and configure TLS plus secure cookies.

Key rotation is non-disruptive:

```bash
php artisan triproof:keys:rotate --key-version=K02 [--buyer=ID]
```

The previous key remains `verify_only` so existing inventory stays verifiable. Back up the private key and `JWT_SECRET` securely; never place them in Markdown, ZIP metadata, or source control.

## Database

Migrations in `database/migrations/` are the source of truth. [schema.sql](schema.sql) is the DBA-facing DDL mirror. Current domain tables include `users`, `factories`, `purchase_orders`, `serial_registry`, `scan_logs`, `notifications`, `recall_events`, `ai_anomaly_reports`, `system_settings`, `signing_keys`, `carton_aggregations`, `carton_units`, `blockchain_anchors`, and `device_attestations`.

## Mobile client

The offline verifier lives in [`mobile/`](mobile/README.md). It is a Flutter application (package `tripoof_ai_scanner`) for Android and iOS, not a native Kotlin project. **v2.2** ships two Android flavors, `factory` (`com.triproof.factory`, `lib/main_factory.dart`) and `customer` (`com.triproof.customer`, `lib/main_customer.dart`), over the shared Ed25519 / QR / SQLCipher core. See [Dual Android apps](#dual-android-apps-desktop-studio-and-nfc-stations) above for the full `flutter build apk --release ... --no-tree-shake-icons` commands against `https://triproofai.xyz`, Android Studio run configs in `mobile/.run/`, and artifact paths.

Release outputs are written to `mobile/build/app/outputs/flutter-apk/app-factory-release.apk` and `app-customer-release.apk`. Split-ABI customer builds are `app-customer-arm64-v8a-release.apk`, `app-customer-armeabi-v7a-release.apk`, `app-customer-x86_64-release.apk`. Copy APKs to `public/downloads/` or point `TRIPROOF_FACTORY_APK` / `TRIPROOF_CUSTOMER_APK*` at external release URLs.

## Repository structure

```text
app/                                  Laravel controllers, services, policies, enums, models
  Services/Crypto/                    Ed25519 signing + verification
  Services/Ai/                        Contextual + hybrid + multi-hop Graph RAG
  Services/Mcp/                       read-only MCP tool backing services
  Services/FactoryPairingService.php  outer + inner pairing
routes/                               web + versioned API routes
resources/views/                      Blade public, factory, dashboard, print, downloads views
database/migrations/                  Laravel migrations; schema.sql mirrors DDL
mobile/
  lib/main_factory.dart               TriProof Factory entrypoint
  lib/main_customer.dart              TriProof Customer entrypoint
  lib/ui/                             shared scan core + app-specific UI
  android/app/build.gradle.kts        factory / customer flavors
  .run/                               ready Android Studio run configurations
desktop/triproof-nfc-studio/
  triproof_nfc_studio/                tkinter GUI + USB/Wi-Fi + Ed25519 + TP1 tools
  tests/                              Python unit tests
  run.py run.sh run.bat settings.json launch + defaults
hardware/nodemcu-pn532/
  triproof_nfc_verifier/              NodeMCU + PN532 verifier + safe config.h
  nfc_card_writer/                    NTAG213/215/216 writer + read-back
  include/config.example.h            station configuration template
  platformio.ini                      verifier + writer environments
mcp-server/
  bridge.js                           original stdio + HTTP bridge
  triproof-provenance-mcp.js          focused provenance server
  triproof-graph-rag-mcp.js           focused Graph RAG server
  triproof-factory-iot-mcp.js         factory QC + pairing + IoT server
  domain-server.js client.js          shared read-only transport + schema filter
mcp.json                              ready MCP client config
docs/                                 API, MCP, architecture deployment, SOP, compliance
tests/                                Laravel feature + unit tests
```

## Project Team

| Member | Role |
|---|---|
| **Feroz Mahmud** | Team Lead |
| **Shafayet Al Hossain** | Full Stack Developer & Domain Expert |
| **Remon Islam** | AI & ML Engineer |
| **Masrurul Hasan Maktum** | Developer & Tester |
| **Golam Rabbani** | DevOps Engineer |

## AI, MCP & grounded documentation

- `POST /api/v1/mcp` exposes a read-only JSON-RPC 2.0 MCP server with five tools: 7-stage `verify_serial`, `get_batch_anomalies`, `trace_rework_lineage`, `check_recall_status`, and `get_merkle_proof`. A stdio/Streamable HTTP bridge and `mcp.json` are included.
- `POST /api/v1/ai/ask-docs` answers documentation and compliance questions using contextual, semantically chunked retrieval over README, architecture, API reference, live docs sections, and recent operational records.
- `ComplianceRagService` uses TF-IDF/keyword overlap with metadata boosting; `ContextualRagService` adds Anthropic-style context headers, semantic chunking, BM25 + dense retrieval over factory SOPs and GS1 guidelines; `ProvenanceGraphService` contributes multi-hop Graph RAG provenance.
- `ProvenanceGraphService` mirrors provenance to Neo4j when configured and falls back to SQL recursive CTEs; `SerialGapAnalyticsService` exports snapshots for DuckDB and computes German Tank estimates without locking MySQL.
- `AiExplanationService` supports Ollama, llama.cpp, and deterministic bilingual fallback; alert webhooks are HMAC-SHA256 signed and an n8n workflow template is provided.
- MCP requires `mcp:read` scope via JWT or API key; all services remain deterministic when external AI/graph/vector/OLAP systems are disabled. Private signing keys are never returned.

## Security notes

- Private key material never appears in API responses, logs, exports, or documentation.
- API and web flows share services and authorization policies; role gates are enforced server-side.
- JWT logout revokes the token ID until expiry; role and account changes invalidate stale tokens.
- Serial generation uses `SELECT ... FOR UPDATE`, exact-N inserts, and unique constraints.
- Web forms use CSRF, validation, hashed passwords, role middleware, and scoped `old()` modal reopening.
- Offline packages are capped, and verification endpoints are rate limited.
- Error responses hide internals; detailed exceptions are logged server-side.
