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

1. Download `dist/triproof-ai-cpanel.zip` (or `.tar.gz`).
2. Extract into the hosting application directory. Map the document root to `public/`.
3. Create a MySQL database/user and copy `.env.example` to `.env`; set `APP_URL`, `DB_*`, `APP_KEY`, admin credentials, and the public universal key.
4. Ensure PHP 8.2+ with the extensions listed above. `vendor/` is preinstalled, so no SSH Composer access is required.
5. Make `storage/`, `storage/framework/*`, `bootstrap/cache/`, and `public/uploads/` writable.
6. Run `php artisan migrate --seed --force`, `php artisan storage:link`, `php artisan config:cache`, `php artisan route:cache`, and `php artisan view:cache` from the hosting file manager or terminal if available.
7. Schedule `* * * * * php artisan schedule:run >> /dev/null 2>&1` for daily Merkle anchoring.
8. Verify `/up`, `/.well-known/triproof-key.json`, `/downloads`, `/docs`, `/verify`, and an admin login.

`CPANEL_DEPLOY.txt` is included in the archive with the same checklist.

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
