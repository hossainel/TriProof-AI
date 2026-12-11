#!/usr/bin/env bash
# Build a clean cPanel production release from committed HEAD.
# Does not read/write local .env, local vendor/, mobile/build outputs except APKs,
# does not commit anything, and does not modify repo node_modules/.
set -Eeuo pipefail

APP_NAME="${APP_NAME:-triproof-cpanel}"
# Optional version name; output remains dist/triproof-cpanel-${VERSION}.zip.
if [[ "${1:-}" == "--skip-apks" || -z "${1:-}" ]]; then
  VERSION="v2.2"
else
  VERSION="$1"
fi
SKIP_APKS=0
if [[ "${1:-}" == "--skip-apks" || "${2:-}" == "--skip-apks" ]]; then
  SKIP_APKS=1
fi
RELEASE_NAME="${RELEASE_NAME:-triproof-cpanel-$VERSION}"
APP_URL="${APP_URL:-https://triproofai.xyz}"
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STAGE="${STAGE:-/tmp/triproof-cpanel-stage}"
DIST="${DIST:-$REPO_ROOT/dist}"
ZIP_PATH="$DIST/$RELEASE_NAME.zip"
PREVIEW_PATH="$DIST/MIGRATIONS_MYSQL_PREVIEW.sql"
LOG_PREFIX="[build-cpanel-release]"

# Optional but useful verification helpers.
ANDROID_HOME="${ANDROID_HOME:-${ANDROID_SDK_ROOT:-$HOME/Android/Sdk}}"

log() { printf '%s %s\n' "$LOG_PREFIX" "$*"; }
warn() { printf '%s WARNING: %s\n' "$LOG_PREFIX" "$*" >&2; }
die() { printf '%s ERROR: %s\n' "$LOG_PREFIX" "$*" >&2; exit 1; }

require_cmd() { command -v "$1" >/dev/null 2>&1 || die "Required command not found: $1"; }

cleanup() {
  local status=$?
  if [[ "${KEEP_STAGE:-0}" != "1" ]]; then
    [[ -n "${STAGE:-}" && -d "$STAGE" ]] && rm -rf "$STAGE"
  fi
  exit "$status"
}
trap cleanup EXIT

require_cmd git
require_cmd tar
require_cmd zip
require_cmd php
require_cmd composer
require_cmd npm
require_cmd unzip

[[ "$APP_URL" == "https://triproofai.xyz" ]] || warn "APP_URL is $APP_URL (requested production URL is https://triproofai.xyz)"

php_version="$(php -r 'echo PHP_VERSION;')"
log "Local PHP version: $php_version"
case "$php_version" in
  8.2*|8.3*|8.4*) : ;;
  *) warn "Local PHP is $php_version; cPanel shared hosting should use PHP 8.2/8.3/8.4. composer.json requires PHP ^8.2." ;;
esac

php -r 'exit(extension_loaded("sodium") ? 0 : 1);' || warn "PHP sodium extension is not loaded locally; verify it in cPanel MultiPHP."
php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);' || warn "PHP pdo_mysql is not loaded locally; verify it in cPanel."

[[ -f "$REPO_ROOT/composer.json" ]] || die "composer.json not found in $REPO_ROOT"
[[ -f "$REPO_ROOT/package.json" ]] || die "package.json not found in $REPO_ROOT"
[[ -f "$REPO_ROOT/package-lock.json" ]] || die "package-lock.json is required for npm ci. Run npm install and commit package-lock.json first."

cd "$REPO_ROOT"
git rev-parse --is-inside-work-tree >/dev/null
git rev-parse --verify HEAD >/dev/null || die "No committed HEAD to archive."

commit_sha="$(git rev-parse HEAD)"
commit_short="$(git rev-parse --short HEAD)"
log "Archiving committed HEAD $commit_sha (working-tree changes are not packaged)."

factory_apk="$REPO_ROOT/mobile/build/app/outputs/flutter-apk/app-factory-release.apk"
customer_apk="$REPO_ROOT/mobile/build/app/outputs/flutter-apk/app-customer-release.apk"
if [[ "$SKIP_APKS" == "0" ]]; then
  [[ -f "$factory_apk" ]] || die "Missing Factory APK: $factory_apk. Build flavor factory with --no-tree-shake-icons first. Run ./scripts/build-apks.sh (unless --skip-apks)."
  [[ -f "$customer_apk" ]] || die "Missing Customer APK: $customer_apk. Build flavor customer with --no-tree-shake-icons first. Run ./scripts/build-apks.sh (unless --skip-apks)."
fi

verify_apk() {
  local apk="$1" app_id="$2" label="$3" version_name="${4:-}" version_code="${5:-}"
  [[ -s "$apk" ]] || die "Empty APK: $apk"
  unzip -p "$apk" assets/flutter_assets/fonts/MaterialIcons-Regular.otf >/dev/null 2>&1 \
    || die "MaterialIcons-Regular.otf is missing inside $apk. Rebuild with --no-tree-shake-icons."
  if ! unzip -l "$apk" | grep -F 'assets/flutter_assets/fonts/MaterialIcons-Regular.otf' >/dev/null; then
    die "MaterialIcons-Regular.otf listing check failed for $apk"
  fi

  local aapt=""
  if command -v aapt >/dev/null 2>&1; then
    aapt="$(command -v aapt)"
  elif [[ -x "$ANDROID_HOME/build-tools/36.0.0/aapt" ]]; then
    aapt="$ANDROID_HOME/build-tools/36.0.0/aapt"
  elif [[ -d "$ANDROID_HOME/build-tools" ]]; then
    aapt="$(find "$ANDROID_HOME/build-tools" -maxdepth 2 -type f -name aapt -executable 2>/dev/null | sort -V | tail -n1 || true)"
  fi

  if [[ -n "$aapt" ]]; then
    local badging
    badging="$("$aapt" dump badging "$apk")"
    printf '%s' "$badging" | grep -Fq "package: name='$app_id'" || die "Application ID check failed for $apk (expected $app_id)"
    printf '%s' "$badging" | grep -Fq "application-label:'$label'" || die "Application label check failed for $apk (expected $label)"
    [[ -z "$version_name" ]] || printf '%s' "$badging" | grep -Fq "versionName='$version_name'" || die "versionName check failed for $apk"
    [[ -z "$version_code" ]] || printf '%s' "$badging" | grep -Fq "versionCode='$version_code'" || die "versionCode check failed for $apk"
  else
    warn "aapt not found; verified APK exists + bundled MaterialIcons, but not applicationId/label."
  fi

  log "Verified APK: $apk"
  sha256sum "$apk"
}

if [[ "$SKIP_APKS" == "0" ]]; then
  verify_apk "$factory_apk" com.triproof.factory 'TriProof Factory' '2.2.0' '4'
  verify_apk "$customer_apk" com.triproof.customer 'TriProof Customer' '2.2.0' '4'
else
  warn "--skip-apks: not verifying or bundling release APKs."
fi

# Clean staging. No .git contents, local .env, dev caches or SQLite test DBs.
[[ "$STAGE" != "/" && "$STAGE" != "$REPO_ROOT" && "$STAGE" != "$HOME" ]] || die "Unsafe STAGE=$STAGE"
if [[ -e "$STAGE" ]]; then rm -rf "$STAGE"; fi
mkdir -p "$STAGE"
git archive HEAD | tar -x -C "$STAGE"

# Remove non-web / development / CI / generated artifacts from staging.
rm -rf \
  "$STAGE/packages" \
  "$STAGE/mobile" \
  "$STAGE/hardware" \
  "$STAGE/desktop" \
  "$STAGE/mcp-server" \
  "$STAGE/n8n" \
  "$STAGE/tests" \
  "$STAGE/.github" \
  "$STAGE/.git" \
  "$STAGE/.gitignore" \
  "$STAGE/scripts" \
  "$STAGE/phpunit.xml" \
  "$STAGE/node_modules" \
  "$STAGE/dist" \
  "$STAGE/opencode.json"

find "$STAGE" -maxdepth 1 -name '.git*' -not -name '.gitignore' -exec rm -rf {} + 2>/dev/null || true
# No local environment file; keep .env.example and .env.cpanel.example only.
rm -f "$STAGE/.env" "$STAGE/.env.backup" "$STAGE/.env.production" "$STAGE/.env.testing" "$STAGE/.env.local"
find "$STAGE" -type d -name node_modules -prune -exec rm -rf {} + 2>/dev/null || true
find "$STAGE" -type d -name .git -prune -exec rm -rf {} + 2>/dev/null || true
find "$STAGE" -type f \( -name '*.sqlite' -o -name '*.sqlite-journal' -o -name '*.sqlite-wal' -o -name '*.sqlite-shm' -o -name '*.sqlite3' \) -delete

# Fresh production assets in staging only.
if [[ -d "$STAGE/public/build" ]]; then rm -rf "$STAGE/public/build"; fi
mkdir -p "$STAGE/public/build"

(
  cd "$STAGE"
  npm ci --no-audit --no-fund
  npm run build
  # Keep zip lightweight; cPanel needs no Node.
  rm -rf node_modules package-lock.json
  composer install --no-dev --optimize-autoloader --no-interaction
)

# Bundle both built Android release apps for /downloads.
mkdir -p "$STAGE/public/downloads"
if [[ "$SKIP_APKS" == "0" ]]; then
  cp "$factory_apk" "$STAGE/public/downloads/app-factory-release.apk"
  cp "$customer_apk" "$STAGE/public/downloads/app-customer-release.apk"
fi

# Verify download defaults + override support remain wired.
grep -q "'factory_universal' => env('TRIPROOF_FACTORY_APK', '/downloads/app-factory-release.apk')" "$STAGE/config/triproof.php" \
  || die "Factory /downloads default or TRIPROOF_FACTORY_APK override missing."
grep -q "'customer_universal' => env('TRIPROOF_CUSTOMER_APK', '/downloads/app-customer-release.apk')" "$STAGE/config/triproof.php" \
  || die "Customer /downloads default or TRIPROOF_CUSTOMER_APK override missing."
grep -q 'factory_universal' "$STAGE/app/Http/Controllers/Web/DownloadController.php" \
  || die "DownloadController factory_universal mapping missing."
grep -q 'customer_universal' "$STAGE/app/Http/Controllers/Web/DownloadController.php" \
  || die "DownloadController customer_universal mapping missing."
test -f "$STAGE/resources/views/downloads/index.blade.php" || die "resources/views/downloads/index.blade.php missing."

# cPanel helper templates are copied even if HEAD did not yet track them.
if [[ -d "$REPO_ROOT/deploy/cpanel-public_html-bridge" ]]; then
  mkdir -p "$STAGE/cpanel-public_html-bridge"
  cp -R "$REPO_ROOT/deploy/cpanel-public_html-bridge/." "$STAGE/cpanel-public_html-bridge/"
fi
if [[ -d "$REPO_ROOT/deploy/cpanel-single-folder" ]]; then
  mkdir -p "$STAGE/cpanel-single-folder"
  cp -R "$REPO_ROOT/deploy/cpanel-single-folder/." "$STAGE/cpanel-single-folder/"
fi
if [[ -f "$REPO_ROOT/.env.cpanel.example" ]]; then
  cp "$REPO_ROOT/.env.cpanel.example" "$STAGE/.env.cpanel.example"
fi
if [[ -f "$REPO_ROOT/CPANEL_DEPLOY.txt" ]]; then
  cp "$REPO_ROOT/CPANEL_DEPLOY.txt" "$STAGE/CPANEL_DEPLOY.txt"
fi
if [[ ! -f "$STAGE/public/.htaccess" ]]; then
  die "public/.htaccess missing from staged release."
fi

# Required empty directory structure + .gitignore placeholders. Clear stale caches.
runtime_dirs=(
  bootstrap/cache
  storage
  storage/app
  storage/app/private
  storage/app/public
  storage/framework
  storage/framework/cache
  storage/framework/cache/data
  storage/framework/sessions
  storage/framework/views
  storage/logs
  public/uploads
)
for dir in "${runtime_dirs[@]}"; do
  mkdir -p "$STAGE/$dir"
done

# Clear generated caches/logs while preserving .gitignore placeholders.
find "$STAGE/bootstrap/cache" -maxdepth 1 -type f -name '*.php' -delete
find "$STAGE/bootstrap/cache" -maxdepth 1 -type f \( -name '*.cache' -o -name '*.json' -o -name '*.tmp' \) -delete
find "$STAGE/storage/logs" -type f -not -name '.gitignore' -delete
find "$STAGE/storage/framework/cache/data" -mindepth 1 -not -name '.gitignore' -exec rm -rf {} + 2>/dev/null || true
find "$STAGE/storage/framework/sessions" -mindepth 1 -not -name '.gitignore' -exec rm -rf {} + 2>/dev/null || true
find "$STAGE/storage/framework/views" -mindepth 1 -not -name '.gitignore' -exec rm -rf {} + 2>/dev/null || true
# Re-create cached package discovery placeholders generated by composer; clear actual compiled files.
find "$STAGE/bootstrap/cache" -maxdepth 1 -type f -name '*.php' -delete

# Safe placeholders.
for dir in "${runtime_dirs[@]}"; do
  [[ -e "$STAGE/$dir/.gitignore" ]] || : > "$STAGE/$dir/.gitignore"
done
[[ -e "$STAGE/bootstrap/cache/.gitignore" ]] || : > "$STAGE/bootstrap/cache/.gitignore"
[[ -e "$STAGE/storage/logs/.gitignore" ]] || printf '*\n!.gitignore\n' > "$STAGE/storage/logs/.gitignore"
[[ -e "$STAGE/public/downloads/.gitignore" ]] || : > "$STAGE/public/downloads/.gitignore"

# Permissions. cPanel shared hosts often prefer 755 dirs + 775 writable runtime;
# use 775 only on writable dirs; keep .env absent. PHP files remain readable.
find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +
find "$STAGE" -type f -name '*.sh' -exec chmod 775 {} + 2>/dev/null || true
chmod 775 "$STAGE/artisan" 2>/dev/null || true
for dir in bootstrap/cache storage storage/app storage/app/private storage/app/public \
           storage/framework storage/framework/cache storage/framework/cache/data \
           storage/framework/sessions storage/framework/views storage/logs public/uploads public/downloads; do
  mkdir -p "$STAGE/$dir"
  chmod 775 "$STAGE/$dir"
  find "$STAGE/$dir" -type d -exec chmod 775 {} + 2>/dev/null || true
done
find "$STAGE/bootstrap/cache" -maxdepth 1 -type f -name '*.php' -delete
find "$STAGE/storage/logs" -type f -not -name '.gitignore' -delete

# Secrets hygiene in staged app.
[[ ! -e "$STAGE/.env" ]] || die ".env leaked into staging."
if find "$STAGE" -name '.env' -print -quit | grep -q .; then die ".env leaked into staging."; fi
if find "$STAGE" -type d -name .git -print -quit | grep -q .; then die ".git leaked into staging."; fi

# MySQL/MariaDB v2.2 migration audit. Fail on SQLite-only syntax.
python3 - "$STAGE/database/migrations" <<'PY'
import re, sys
from pathlib import Path
root = Path(sys.argv[1])
errors = []
for p in root.glob('*.php'):
    s = p.read_text(encoding='utf-8')
    for pattern in [r'\bPRAGMA\b', r'\bAUTOINCREMENT\b', r'without\s+rowid\b']:
        if re.search(pattern, s, re.I):
            errors.append(f'{p.name}: SQLite-only {pattern}')
    # Fail unusually long string keys in v2.2 additive migrations unless known non-key.
    if p.name.startswith('2026_12_11_'):
        for match in re.finditer(r'->\s*string\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*(\d+)', s):
            length = int(match.group(2))
            if length > 191 and re.search(r'unique\s*\(|index\s*\(|foreign', s, re.I):
                errors.append(f'{p.name}: possible utf8mb4 key length {length}')
if errors:
    print('\n'.join(errors), file=sys.stderr)
    sys.exit(1)
print('MySQL/MariaDB static migration audit: no SQLite-only syntax; short keys checked.')
PY

# Required short keys actually added by v2.2 are short; inspect no accidental DB:: raw SQLite.
if grep -RniE 'DB::(statement|unprepared|select|insert|update)\([^;]*(PRAGMA|sqlite|AUTOINCREMENT)' "$STAGE/database/migrations"; then
  die "SQLite-only raw SQL found in migrations."
fi

# SQL preview. Prefer actual server-generated Laravel output when MySQL is
# available; otherwise emit the committed read-only v2.2 preview.
mkdir -p "$DIST"
PREVIEW_RAW="$STAGE/MIGRATIONS_MYSQL_PREVIEW.raw.txt"
PREVIEW_OK=0
if [[ "${DB_CONNECTION:-}" == mysql || "${MYSQL_PREVIEW:-0}" == 1 ]]; then
  if (cd "$STAGE" && php artisan migrate --pretend --no-ansi > "$PREVIEW_RAW" 2>&1); then
    PREVIEW_OK=1
  else
    warn "Could not run php artisan migrate --pretend against MySQL; using committed v2.2 preview. Raw attempt was removed."
  fi
fi

if [[ "$PREVIEW_OK" == 1 ]]; then
  {
    echo "-- Generated by php artisan migrate --pretend inside clean staged app."
    echo "-- Human-readable; no migration was executed."
    echo
    cat "$PREVIEW_RAW"
  } > "$PREVIEW_PATH"
else
  {
    echo "-- No live MySQL/MariaDB server was available on packager host."
    echo "-- Static MySQL/MariaDB-compatible preview + Laravel guards in actual migration."
    echo "-- On server, run: php artisan migrate --pretend --force"
    echo
    if [[ -f "$REPO_ROOT/scripts/cpanel-migrations-mysql-preview.sql" ]]; then
      cat "$REPO_ROOT/scripts/cpanel-migrations-mysql-preview.sql"
    else
      echo "-- v2.2 additive migration preview template unavailable."
    fi
  } > "$PREVIEW_PATH"
fi
rm -f "$PREVIEW_RAW"

# Copy human-readable SQL preview into package root as well as dist/.
cp "$PREVIEW_PATH" "$STAGE/MIGRATIONS_MYSQL_PREVIEW.sql"

# Fresh zip. No Git history. Keep zip outside staging.
rm -f "$ZIP_PATH"
(cd "$STAGE" && zip -rq "$ZIP_PATH" . -x '.git/*' 'node_modules/*' '*.sqlite' '*.sqlite-journal' '.env')

zip_size="$(stat -c %s "$ZIP_PATH" 2>/dev/null || wc -c < "$ZIP_PATH")"
zip_sha="$(sha256sum "$ZIP_PATH" | awk '{print $1}')"

# Verify final artifact itself. Materialize listing once (avoids pipeline issues).
unzip -tq "$ZIP_PATH" >/dev/null
zip_list="$(mktemp)"
unzip -Z1 "$ZIP_PATH" > "$zip_list"
if grep -E '(^|/)\.env$' "$zip_list"; then die ".env found in zip."; fi
if grep -E '(^|/)\.git(/|$)|(^|/)node_modules/|(^|/)packages/|(^|/)scripts/|(^|/)mobile/|(^|/)hardware/|(^|/)desktop/|(^|/)tests/|(^|/)mcp-server/|(^|/)n8n/|(^|/)\.github/' "$zip_list"; then
  echo "First forbidden lines:" >&2
  grep -E '(^|/)\.git(/|$)|(^|/)node_modules/|(^|/)packages/|(^|/)scripts/|(^|/)mobile/|(^|/)hardware/|(^|/)desktop/|(^|/)tests/|(^|/)mcp-server/|(^|/)n8n/|(^|/)\.github/' "$zip_list" | head -n5 >&2
  die "Forbidden development files found in zip."
fi
required=(artisan vendor/autoload.php public/index.php public/.htaccess public/build/manifest.json \
          .env.cpanel.example CPANEL_DEPLOY.txt MIGRATIONS_MYSQL_PREVIEW.sql)
if [[ "$SKIP_APKS" == "0" ]]; then
  required+=(public/downloads/app-factory-release.apk public/downloads/app-customer-release.apk)
fi
for required_entry in "${required[@]}"; do
  if ! grep -Fxq "$required_entry" "$zip_list"; then
    echo "Available top-level + key entries:" >&2
    grep -E '^(artisan|public/|vendor/autoload|CPANEL|MIGRATIONS|\.env)' "$zip_list" | head -n20 >&2 || true
    echo "Listing lines: $(wc -l < "$zip_list")" >&2
    die "Required zip entry missing: $required_entry"
  fi
done
if grep -E '(^|/)\.env$' "$zip_list"; then die ".env found in zip."; fi
rm -f "$zip_list"

if [[ "$SKIP_APKS" == "0" ]]; then
  factory_zip_sha="$(unzip -p "$ZIP_PATH" public/downloads/app-factory-release.apk | sha256sum | awk '{print $1}')"
  customer_zip_sha="$(unzip -p "$ZIP_PATH" public/downloads/app-customer-release.apk | sha256sum | awk '{print $1}')"
  [[ "$(sha256sum "$factory_apk" | awk '{print $1}')" == "$factory_zip_sha" ]] || die "Factory APK checksum mismatch in zip."
  [[ "$(sha256sum "$customer_apk" | awk '{print $1}')" == "$customer_zip_sha" ]] || die "Customer APK checksum mismatch in zip."
  unzip -p "$ZIP_PATH" public/downloads/app-factory-release.apk > /tmp/triproof-factory-check.apk
  unzip -p "$ZIP_PATH" public/downloads/app-customer-release.apk > /tmp/triproof-customer-check.apk
  unzip -p /tmp/triproof-factory-check.apk assets/flutter_assets/fonts/MaterialIcons-Regular.otf >/dev/null || die "Factory MaterialIcons check from zip failed."
  unzip -p /tmp/triproof-customer-check.apk assets/flutter_assets/fonts/MaterialIcons-Regular.otf >/dev/null || die "Customer MaterialIcons check from zip failed."
  rm -f /tmp/triproof-factory-check.apk /tmp/triproof-customer-check.apk
else
  factory_zip_sha="skipped"
  customer_zip_sha="skipped"
fi

# Confirm packager didn't mutate local dev vendor or tracked files. We only read
# local vendor; staging vendor is temporary. Print git status for caller.
echo
log "Zip path:    $ZIP_PATH"
log "Zip size:    $zip_size bytes ($(du -h "$ZIP_PATH" | awk '{print $1}'))"
log "SHA-256:     $zip_sha"
log "Commit:      $commit_sha ($commit_short)"
log "App URL:     $APP_URL"
log "PHP local:   $php_version (cPanel MultiPHP should match standard PHP 8.2/8.3/8.4; composer requires ^8.2)"
log "APK factory: $factory_zip_sha"
log "APK customer:$customer_zip_sha"
if [[ "$SKIP_APKS" == "0" ]]; then
  log "MaterialIcons-Regular.otf bundled in Factory + Customer."
else
  log "APK verification + bundling skipped (--skip-apks)."
fi
log "No .env, .git, node_modules, SQLite test DBs, packages/, scripts/, mobile/, hardware/, desktop/, mcp-server/, n8n/, tests/, .github/."
log "MIGRATIONS_MYSQL_PREVIEW.sql + CPANEL_DEPLOY.txt + cPanel bridge/root templates included."
if [[ -f "$DIST/.gitignore" || -f "$REPO_ROOT/.gitignore" ]]; then
  if grep -qE '(^|/)dist/?$|(^|/)dist/\*' "$REPO_ROOT/.gitignore"; then
    log "dist/ is git-ignored."
  else
    warn "Could not confirm dist/ in .gitignore."
  fi
fi

if git -C "$REPO_ROOT" check-ignore -q "$ZIP_PATH"; then
  log "git check-ignore confirms zip is ignored."
else
  warn "git check-ignore did not confirm zip ignored."
fi
echo
echo "Final repo git status (no packaging artifacts should be staged):"
git -C "$REPO_ROOT" status --short
echo
echo "Final outputs:"
echo "  ZIP=$ZIP_PATH"
echo "  SHA256=$zip_sha"
echo "  PREVIEW=$PREVIEW_PATH"
