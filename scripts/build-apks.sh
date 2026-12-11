#!/usr/bin/env bash
# Build verified TriProof Factory + Customer release APKs.
set -Eeuo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION_NAME="${1:-${VERSION_NAME:-2.2.0}}"
BUILD_NUMBER="${2:-${BUILD_NUMBER:-4}}"
API_BASE_URL="${3:-${API_BASE_URL:-https://triproofai.xyz}}"
API_BASE_URL="${API_BASE_URL%/}"
FLUTTER="${FLUTTER:-flutter}"
MOBILE_DIR="$REPO_ROOT/mobile"
APK_DIR="$MOBILE_DIR/build/app/outputs/flutter-apk"
FACTORY_APK="$APK_DIR/app-factory-release.apk"
CUSTOMER_APK="$APK_DIR/app-customer-release.apk"
MATERIAL_ICONS='assets/flutter_assets/fonts/MaterialIcons-Regular.otf'
BUILD_EPOCH_MS="${BUILD_EPOCH_MS:-$(date +%s000)}"

log() { printf '[build-apks] %s\n' "$*"; }
die() { printf '[build-apks] ERROR: %s\n' "$*" >&2; exit 1; }

command -v "$FLUTTER" >/dev/null 2>&1 || die "Flutter not found: $FLUTTER. Install Flutter 3.50+; set FLUTTER=/path/to/flutter."
command -v unzip >/dev/null 2>&1 || die "unzip is required."
[[ -f "$MOBILE_DIR/pubspec.yaml" ]] || die "Mobile app not found at $MOBILE_DIR."
[[ -n "$VERSION_NAME" ]] || die "version_name cannot be empty."
[[ "$BUILD_NUMBER" =~ ^[1-9][0-9]*$ ]] || die "build_number must be a positive integer."
[[ "$API_BASE_URL" == https://* || "$API_BASE_URL" == http://* ]] || die "api_base_url must include http:// or https://."

PUB_KEY="${UNIVERSAL_PUBLIC_KEY:-${TRIPROOF_PUBLIC_KEY:-${UNIVERSAL_PUBLIC_VERIFICATION_KEY:-}}}"

if [[ -z "$PUB_KEY" ]]; then
  if KEY_DOC="$(curl -fsSL --max-time 20 "$API_BASE_URL/.well-known/triproof-key.json" 2>/dev/null)"; then
    PUB_KEY="$(printf '%s' "$KEY_DOC" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["public_key_base64"])' 2>/dev/null || true)"
  fi
fi

if [[ -z "$PUB_KEY" && -f "$REPO_ROOT/.env" ]]; then
  while IFS= read -r line || [[ -n "$line" ]]; do
    case "$line" in
      UNIVERSAL_PUBLIC_VERIFICATION_KEY=*) PUB_KEY="${line#UNIVERSAL_PUBLIC_VERIFICATION_KEY=}"; break ;;
      UNIVERSAL_PUBLIC_KEY=*) PUB_KEY="${line#UNIVERSAL_PUBLIC_KEY=}"; break ;;
    esac
  done < "$REPO_ROOT/.env"
  PUB_KEY="${PUB_KEY%$'\r'}"
  PUB_KEY="${PUB_KEY#\"}"; PUB_KEY="${PUB_KEY%\"}"
  PUB_KEY="${PUB_KEY#\'}"; PUB_KEY="${PUB_KEY%\'}"
fi

if [[ -z "$PUB_KEY" ]]; then
  log "WARNING: no UNIVERSAL_PUBLIC_KEY found; relying on embedded key + runtime trust sync. For production pin it explicitly."
fi

log "Building Factory + Customer $VERSION_NAME+$BUILD_NUMBER; API=$API_BASE_URL; MaterialIcons always bundled."

cd "$MOBILE_DIR"
"$FLUTTER" pub get

COMMON=(
  --release
  --no-tree-shake-icons
  --build-name="$VERSION_NAME"
  --build-number="$BUILD_NUMBER"
  --dart-define=API_BASE_URL="$API_BASE_URL"
  --dart-define=UNIVERSAL_PUBLIC_KEY="$PUB_KEY"
  --dart-define=BUILD_EPOCH_MS="$BUILD_EPOCH_MS"
)

"$FLUTTER" build apk "${COMMON[@]}" --flavor factory -t lib/main_factory.dart
"$FLUTTER" build apk "${COMMON[@]}" --flavor customer -t lib/main_customer.dart

[[ -s "$FACTORY_APK" ]] || die "Missing Factory APK: $FACTORY_APK"
[[ -s "$CUSTOMER_APK" ]] || die "Missing Customer APK: $CUSTOMER_APK"

for apk in "$FACTORY_APK" "$CUSTOMER_APK"; do
  unzip -p "$apk" "$MATERIAL_ICONS" >/dev/null || die "MaterialIcons-Regular.otf missing inside $apk."
  if unzip -Z1 "$apk" | grep -Fx "$MATERIAL_ICONS" >/dev/null; then
    log "MaterialIcons verified: $apk"
  else
    die "MaterialIcons-Regular.otf listing check failed: $apk"
  fi
done

echo
echo "==================== TriProof APKs ===================="
echo "Factory APK : $FACTORY_APK"
echo "Customer APK: $CUSTOMER_APK"
echo
echo "Version     : $VERSION_NAME+$BUILD_NUMBER"
echo "API base    : $API_BASE_URL"
echo "Flutter     : $("$FLUTTER" --version 2>/dev/null | head -n1 || true)"
echo
sha256sum "$FACTORY_APK" "$CUSTOMER_APK"
echo
echo "Flavor IDs  : com.triproof.factory | com.triproof.customer"
echo "Entrypoints : lib/main_factory.dart | lib/main_customer.dart"
echo "App labels  : TriProof Factory | TriProof Customer"
echo "Flag        : --no-tree-shake-icons"
