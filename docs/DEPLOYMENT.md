# TriProof AI — Setup, Testing & Deployment

This document is the canonical operations runbook for v2.2.0. All commands assume the repository root unless stated otherwise.

## 1. Prerequisites

- PHP 8.2+ with `pdo_sqlite`, `openssl`, `mbstring`, `gd`, `sodium`, `json`, `curl`, `zip`
- Composer 2.x
- Node.js 20+ and npm
- PHPUnit and Laravel Pint for backend gates
- Flutter 3.50+ / Dart 3.14+ with Android SDK for mobile builds
- Android SDK 33+ and `aapt` for launcher-icon verification
- Optional: Neo4j, Qdrant/pgvector-compatible HTTP endpoint, DuckDB CLI, Ollama, llama.cpp

## 2. Local setup

```bash
composer install --no-interaction
cp .env.example .env
php artisan key:generate
# Set DB_* and APP_URL in .env
php artisan migrate --seed
npm install
npm run build
php artisan storage:link
php artisan serve
```

The seeded defaults publish `/.well-known/triproof-key.json`, the admin docs sections, and the operational team cards. Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` before seeding to create the administrator account.

## 3. Quality gates

```bash
php artisan config:clear && php artisan route:clear && php artisan view:clear
./vendor/bin/pint --test
php artisan test
php artisan view:cache
npm run build
```

The suite covers cryptographic signing, quota locks, QR normalization, seven-stage verification, MCP tools, docs publishing, RAG fallbacks, HMAC webhooks, and German Tank analytics. Optional services are disabled in tests, so gates pass without Neo4j, vector DBs, DuckDB, Ollama, llama.cpp, or webhooks.

## 4. Flutter dual-flavor APK build

```bash
cd mobile
flutter pub get
flutter analyze --no-fatal-infos
flutter test

APP_URL=https://triproofai.xyz
PUB_KEY=$(curl -fsSL "$APP_URL/.well-known/triproof-key.json" \
  | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["public_key_base64"])')
BUILD_MS=$(date +%s000)

flutter build apk --release --flavor factory -t lib/main_factory.dart --no-tree-shake-icons \
  --build-name=2.2.0 --build-number=4 \
  --dart-define=API_BASE_URL="$APP_URL" \
  --dart-define=UNIVERSAL_PUBLIC_KEY="$PUB_KEY" \
  --dart-define=BUILD_EPOCH_MS="$BUILD_MS"

flutter build apk --release --flavor customer -t lib/main_customer.dart --no-tree-shake-icons \
  --build-name=2.2.0 --build-number=4 \
  --dart-define=API_BASE_URL="$APP_URL" \
  --dart-define=UNIVERSAL_PUBLIC_KEY="$PUB_KEY" \
  --dart-define=BUILD_EPOCH_MS="$BUILD_MS"
```

Outputs are `mobile/build/app/outputs/flutter-apk/app-factory-release.apk` (`com.triproof.factory`) and `app-customer-release.apk` (`com.triproof.customer`). Add `--split-per-abi` for customer split APKs. The universal public key is not a secret, but verify it is 32 bytes after Base64-decoding. If Material icon tree-shaking fails because of a font-cache mismatch, `--no-tree-shake-icons` is required.

Publish the APKs by copying them to `public/downloads/app-factory-release.apk` / `app-customer-release.apk`, or point `TRIPROOF_FACTORY_APK` and `TRIPROOF_CUSTOMER_APK*` at GitHub Releases. The public `/downloads` page is linked from the navbar and footer.

Desktop studio and NodeMCU firmware are optional station tooling. The desktop
GUI needs the OS tkinter package (`python3-tk` / `python3-tkinter`); its pytest
suite does not require a display:

```bash
cd desktop/triproof-nfc-studio
python -m venv .venv && .venv/bin/pip install -r requirements.txt
.venv/bin/python -m pytest -q
.venv/bin/python run.py
```

Flash the ESP8266 with PlatformIO from `hardware/nodemcu-pn532/`. Put `config.h` inside the sketch folder (copy `include/config.example.h`, or keep safe defaults), then `pio run -e verifier -t upload` or `pio run -e writer -t upload`. Arduino IDE works too: open `triproof_nfc_verifier/triproof_nfc_verifier.ino` or `nfc_card_writer/nfc_card_writer.ino` (each `.ino` sits in its own identically named folder) on a `NodeMCU 1.0 (ESP-12E Module)` with ESP8266 core + `Adafruit PN532`, `ArduinoJson` (7.x) and `Crypto` (Rhys Weatherley); it ships safe per-sketch `config.h` defaults for first click. Set `TRIPROOF_IOT_DEVICE_KEY` on the server and the same key as `IOT_DEVICE_KEY` in `config.h`.

## 5. Zero-SSH cPanel deployment

```bash
# Build Factory + Customer APKs first; package committed HEAD only.
./scripts/build-cpanel-release.sh
# output: dist/triproof-cpanel-v2.2.zip
```

1. Download/upload `dist/triproof-cpanel-v2.2.zip`; extract into application dir. Local `.env`, `vendor/`, `node_modules/`, tests/dev folders, `.git*`, caches, SQLite test DBs, `mobile/`, `hardware/`, `desktop/`, `mcp-server/`, `n8n/`, `.github/` are excluded. No `.env` is shipped.
2. Fresh `.env` from `.env.cpanel.example`; on upgrades **keep production `.env`** and preserve `APP_KEY`, `JWT_SECRET`, Ed25519 `HQ_PRIVATE_SIGNING_KEY`, `UNIVERSAL_PUBLIC_VERIFICATION_KEY`, DB + secrets. `APP_URL=https://triproofai.xyz`, `APP_URL`, `DB_*`, `APP_KEY`, admin credentials, `CORS_ALLOWED_ORIGINS=https://triproofai.xyz`. v2.2 `TRIPROOF_*`, `MCP_*`, `TRIPROOF_IOT_DEVICE_KEY`, optional `NEO4J_*`, `VECTOR_DB_*`, `DUCKDB_PATH`, `ANALYTICS_SNAPSHOT_DIR`, `LOCAL_AI_*`, `AI_*` settings included.
3. PHP 8.2/8.3/8.4 + listed extensions; `vendor/` preinstalled. Map `public/` document root. Included `public/.htaccess`, `cpanel-public_html-bridge/`, `cpanel-single-folder/`. Use `cpanel-public_html-bridge` into `public_html` + app at `/home/YOUR_USER/triproof-app` when Document Root cannot change; use `cpanel-single-folder/.htaccess` for single-domain layout. Public `.htaccess` enforces HTTPS, blocks dot/sensitive paths, serves `.apk`, rewrites Laravel.
4. `storage/`, `storage/framework/*`, `bootstrap/cache/`, `public/uploads/`, `public/downloads/` writable; safe `.gitignore` placeholders retained; caches/logs cleared. `/downloads/app-factory-release.apk`, `/downloads/app-customer-release.apk`, `TRIPROOF_FACTORY_APK`, `TRIPROOF_CUSTOMER_APK*`, `TRIPROOF_DESKTOP_DOWNLOAD`, `TRIPROOF_RELEASE_NOTES_URL`. Apps may need rebuild or trust sync if production key differs from bundled key.
5. Run `php artisan migrate --force`, `php artisan storage:link`, `php artisan optimize:clear`, `php artisan optimize`. Fresh seeding only `php artisan db:seed --force`. Review `MIGRATIONS_MYSQL_PREVIEW.sql`. MySQL 8 / MariaDB 10.6+; backup first. Schedule `* * * * * php artisan schedule:run >> /dev/null 2>&1`. **Rollback + File Manager + MultiPHP + Terminal instructions in `CPANEL_DEPLOY.txt`.**
6. Verify `/up`, `/api/v1/health`, `/.well-known/triproof-key.json`, `/downloads`, `/docs`, `/verify`, admin login, both APK `curl -fsSI`, and verification script. No production check should claim pass unless run.

**One-click fresh install:** `public/cpanel-setup.php`, which checks PHP/extensions, prepares dirs, clears caches, creates keys + `.env`, runs migrate + seed, self-deletes; remove it manually if blocked. Do not use it over an existing production `.env`.

## 6. Optional services

All optional integrations fail open and never affect deterministic verification:

| Service | Environment | Fallback |
|---|---|---|
| Neo4j provenance graph | `NEO4J_URI`, `NEO4J_USER`, `NEO4J_PASSWORD` | SQL recursive CTE |
| Vector search | `VECTOR_DB_URL`, `VECTOR_DB_COLLECTION` | Local BM25 + dense vectors |
| DuckDB analytics | `DUCKDB_PATH`, `ANALYTICS_SNAPSHOT_DIR` | JSON snapshots + SQL script |
| Ollama / llama.cpp | `LOCAL_AI_PROVIDER`, `OLLAMA_URL`, `LLAMA_CPP_URL`, `LOCAL_AI_MODEL` | Deterministic bilingual templates |
| Webhooks | `ALERT_WEBHOOK_URL`, `ALERT_WEBHOOK_SECRET` | Skipped silently |
| MCP | `MCP_API_KEY`, `MCP_API_KEY_USER_ID`, `RATE_LIMIT_MCP` | JWT with `mcp:read` scope |
