# TriProof AI — Third-Party Developer Onboarding

Build consumer, e-commerce, ERP, factory, logistics, IoT and kiosk integrations against **`https://triproofai.xyz`**. The JavaScript and Python SDKs are read-only where possible; operational scans are explicitly ownership-neutral for factory/IoT. Customer claim scans follow backend policy. No private Ed25519 signing key is exposed or required for verification.

Production key discovery:

```http
GET https://triproofai.xyz/.well-known/triproof-key.json
```

- **Ed25519** detached signatures; 32-byte public keys; 64-byte signatures; Base64 (URL-safe Base64 accepted by SDK offline decoding; backend uses standard Base64).
- Payload: `TP1:<outer_serial>|<inner_signature>`. Split at the **last `|`**. Outer serial itself contains `|`; some serials include `|DPP:...`. Do not `split('|')[1]`. `TP1` + outer + inner can come from QR, NFC NDEF text, web print or `GET /api/v1/serials/{serial}/nfc-payload`.
- Key version `K00` or `KNN-`, active + verify-only key ring, `public_key_base64`, `key_ring`, `active_keys`, `verify_only_keys`. Cache; refresh on `key_id` change or periodic TTL; keep verify-only old keys for existing serials.
- Full cloud checks `recall`, `clone`, `expired`, `forged`, `recall`, expiry, key-version, registry checks still happen after local signature verification. **Offline verification cannot prove claim/clone/recall status without cloud/blacklist sync.**

## Installation

### JavaScript / TypeScript

**GitHub Packages** — `@hossainel` scope, `https://npm.pkg.github.com`, repo `hossainel/TriProof-AI`, package `@hossainel/triproof-sdk`:

`.npmrc` for consumers:
```ini
@hossainel:registry=https://npm.pkg.github.com
//npm.pkg.github.com/:_authToken=${GITHUB_TOKEN}
```
GitHub token with `read:packages`. Then:
```bash
npm install @hossainel/triproof-sdk
```

**Publish tag:** `git tag sdk-js-v1.0.0 && git push origin sdk-js-v1.0.0`.
**Package name:** `@hossainel/triproof-sdk`, `version=1.0.0`, MIT, repository directory `packages/js`.
Node **18+**, no native dependencies. Dual ESM + CJS + TypeScript types.

```ts
import TriProofClient, { verifyWebhookSignature } from '@hossainel/triproof-sdk';
```
CJS:
```js
const { TriProofClient } = require('@hossainel/triproof-sdk');
```

### Python

```bash
# Direct GitHub subdirectory, no GitHub Packages/PyPI account required:
pip install "git+https://github.com/hossainel/TriProof-AI.git#subdirectory=packages/python"

# If you have a private GitHub repo:
pip install "git+https://${GITHUB_TOKEN}@github.com/hossainel/TriProof-AI.git#subdirectory=packages/python"
```
Package `triproof-sdk`, `version=1.0.0`, Python `>=3.10`, `PyNaCl`, `requests`, MIT.
**Publish tag:** `git tag sdk-py-v1.0.0 && git push origin sdk-py-v1.0.0`; GitHub Release attaches `triproof_sdk-1.0.0-py3-none-any.whl` + `.tar.gz`. (PyPI `pip install triproof-sdk` only applies if separately published to PyPI.)

```python
from triproof_sdk import TriProofClient, verify_webhook_signature
```

## API map

| Concept | JS | Python |
|---|---|---|
| Parse `TP1` | `client.parsePayload(raw)` / `parsePayload` | `client.parse_payload(raw)` / `parse_payload` |
| Key ring | `fetchPublicKeyRing()` cache | `fetch_public_key_ring()` cache |
| Offline Ed25519 | `verifyOffline(raw, publicKeyBase64?)` | `verify_offline(raw, public_key_base64=None)` |
| Health | `health()` | `health()` |
| Online crosscheck | `verifyOnline(params)` | `verify_online(params)` |
| NFC station | `verifyNfcStation(params)` | `verify_nfc_station(...)` |
| Pairing | `pairLabels(params)` | `pair_labels(...)` |
| Product Passport | `getPassport(serial)` | `get_passport(serial)` |
| HMAC webhook | `verifyWebhookSignature(rawBody, signatureHeader, secret)` | `verify_webhook_signature(raw_body, signature_header, secret)` |

Online endpoint: `POST /api/v1/verify/online-crosscheck`, not an unclaim scan unless choose `factory_worker` / `iot_station`. Validation includes `sync_uuid`, `device_token`, `outer_serial`, `inner_serial`, `scan_mode`, `scan_actor_type`, `station_context`, `scanned_at`, `gps_lat`, `gps_lng`. Batch `logs` max 500 with unique `sync_uuid`. Replay `sync_uuid` returns duplicate.

- `scan_mode`: `online_live` / `offline_synced`.
- `scan_actor_type`: `factory_worker`, `iot_station`, `customer_guest`, `customer_registered`.
- `station_context`: `qc_check`, `labeling`, `carton_packing`, `dispatch`.
- `factory_worker`, `iot_station`: `affects_ownership=false`. **Never** `owner_user_id`, `claimed_device_token`, `cloned`, `claimed`, recall, expiry or ownership transfer changes. Full crypto + recall + expiry checks still run. Factory roles `factory_qa`, `factory_worker`, `factory_admin`, `admin`; factory tokens cannot submit customer claims; anonymous customers cannot submit factory scans.
- `customer_guest`: customer check with scan `device_token`; `customer_registered`: optional customer Bearer; registered owner attached on claim; Store Checkout Grace Period and clone protection unchanged.
- Product Passport `getPassport` uses read-only **MCP `product_passport`**, not a webhook or mutation. Requires `mcp:read`, Bearer token, or `X-TriProof-Api-Key` matching `MCP_API_KEY`. Public `GET /v/{payload}` renders HTML public passport but cannot replace authenticated API read for machine clients.
- Factory pairing `POST /api/v1/factory/pair-labels`, factory Bearer + role. `outer_serial`, `inner_serial`, optional `station_id`. Inner must be exact Ed25519 signature for outer + registry `inner_serial`. Records `paired_at`, `paired_by`, `station_id`, operational `scan_logs`, `affects_ownership=false`. Never claims/transfers/flags ownership. Success `PAIRING VERIFIED — MATCHED`; mismatch `422 PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR`.
- NFC `POST /api/v1/iot/nfc-verify`. `X-TriProof-Device-Key` or `X-TriProof-Api-Key` matching `TRIPROOF_IOT_DEVICE_KEY`. `payload`, `device_id`, `mode=factory_station|retail_kiosk`, `station_context`. Compact `ok`, `status`, `led`, `beeps`, `serial`, `affects_ownership`. `factory_station` = `iot_station`, ownership false; `retail_kiosk` = `customer_guest`. Factory-station NFC is not a Customer app claim. NTAG215/216, exact NDEF Text `TP1`.
- Print modes web console: `mode=combined`, `mode=separate_outer`, `mode=separate_inner`, optional `limit`,`batch`,`po`. **Combined:** outer + inner on one unit. **Separate:** print one QR type. Verify separated labels with `pairLabels` before shipping.

## Authentication

```http
Authorization: Bearer <JWT>
X-TriProof-Api-Key: <MCP_API_KEY>      # MCP read-only key where documented
X-TriProof-Device-Key: <IOT_KEY>       # NodeMCU station
X-TriProof-Signature: sha256=<hex>     # webhook inbound, not outbound API key
```
- Factory login `POST /api/v1/auth/login`. Customer `POST /api/v1/auth/customer/register` + `/login`, `GET /auth/customer/me`, `GET /auth/customer/scans`. Customer tokens are rejected from factory accounts; generic login rejects customer accounts.
- JWT claims include `mcp:read` for MCP when using Bearer; API key `MCP_API_KEY_USER_ID`. `X-TriProof-Api-Key` vs `X-TriProof-Device-Key` are separate secrets. Never send HQ signing key, JWT secret, DB password, webhook secret or IoT key to clients/mobile apps. Public key is not secret.
- `apiKey`, `token`, `iotDeviceKey` JS; `api_key`, `token`, `iot_device_key` Python. Per-call NFC `device_key` / `deviceKey` takes precedence. Explicit per-call headers are not overwritten.

## Full offline Ed25519 examples

### JS

```ts
import { readFile } from 'node:fs/promises';
import { TriProofClient } from '@hossainel/triproof-sdk';

const client = new TriProofClient();
const raw = (await readFile(process.argv[2], 'utf8')).trim();
const parsed = client.parsePayload(raw);
const verified = await client.verifyOffline(raw); // key ring K00/KNN matching key version
console.log({ verified, ...parsed });

// Fully air-gapped + explicit key:
const publicKeyBase64 = process.env.TRIPROOF_PUBLIC_KEY_BASE64!;
const localOnly = new TriProofClient({ baseUrl: 'http://127.0.0.1', fetchImpl: async () => { throw new Error(); } });
const ok = await localOnly.verifyOffline(raw, publicKeyBase64); // explicit key skips key-ring fetch
```
### Python

```python
from pathlib import Path
from triproof_sdk import TriProofClient

client = TriProofClient()
raw = Path("scan.tp1").read_text().strip()
parsed = client.parse_payload(raw)
print(client.verify_offline(raw))           # cached key ring
print(client.verify_offline(raw, "<32-byte-public-key-base64>"))
```

### Factory scan + pairing

```ts
const scan = await client.verifyOnline({
  payload: raw,
  scan_actor_type: 'factory_worker',
  station_context: 'carton_packing',
  scan_mode: 'online_live',
  sync_uuid: crypto.randomUUID(),
  device_token: 'factory-packing-terminal-01',
});
const pairing = await client.pairLabels({ payload: raw, station_id: 'carton_packing' });
```

```python
scan = client.verify_online({
    "payload": raw,
    "scan_actor_type": "factory_worker",
    "station_context": "carton_packing",
    "sync_uuid": str(uuid.uuid4()),
    "device_token": "factory-packing-terminal-01",
})
pairing = client.pair_labels(payload=raw, station_id="carton_packing")
```

## HMAC-SHA256 webhooks

Backend `AlertWebhookService` sends JSON **unescaped Unicode + unescaped slashes**, `Content-Type: application/json`, `X-TriProof-Signature: sha256=<lowercase-hex>`. Signature = `HMAC-SHA256(secret, raw_body_bytes)`. Secret = `ALERT_WEBHOOK_SECRET`, fallback `APP_KEY` only when no webhook secret configured on server. Event shape:
```json
{"event":"clone_detected","occurred_at":"...","context":{"batch_id":"B01","summary_bn":"..."}}
```
Other events include recall/clone/recall_alert/clone_detected. Read raw body **before JSON parsing**; no added whitespace; compare `sha256=<hex>` with constant-time `timingSafeEqual` / `hmac.compare_digest`. Reject missing/invalid `sha256=`, timestamp replay if your receiver adds it, or secret mismatch. **No HMAC secret in browser clients.**

### Express (Node)

```js
import express from 'express';
import { verifyWebhookSignature } from '@hossainel/triproof-sdk';
const app = express();
app.post('/triproof/webhooks', express.raw({ type: 'application/json' }), (req, res) => {
  const ok = verifyWebhookSignature(req.body, req.header('x-triproof-signature') ?? '', process.env.TRIPROOF_WEBHOOK_SECRET ?? '');
  if (!ok) return res.sendStatus(401);
  const event = JSON.parse(req.body.toString('utf8'));
  console.log(event.event, event.context);
  return res.sendStatus(204);
});
```
### FastAPI

```python
from fastapi import Request, HTTPException
from triproof_sdk import verify_webhook_signature

@app.post("/triproof/webhooks")
async def triproof_webhook(request: Request):
    raw = await request.body()
    if not verify_webhook_signature(raw, request.headers.get("x-triproof-signature", ""), WEBHOOK_SECRET):
        raise HTTPException(401, "Bad signature")
    event = await request.json()  # only after verifying raw
    ...
```
### Flask
```python
raw = request.get_data()  # before request.get_json()
ok = verify_webhook_signature(raw, request.headers.get("X-TriProof-Signature", ""), WEBHOOK_SECRET)
```
## Errors, rate limits, retries

- JS `TriProofError.status`, `.body`, `.message`; Python `TriProofError.status`, `.body`, `.message`. Invalid `TP1`, malformed Base64/key/signature, missing auth, insufficient scope, `401`, `403`, `404`, `422`, server `5xx`, `429`, network timeout.
- `422` `pairing_mismatch`, `factory_auth_required`, `actor_role_mismatch`, `customer_auth_required`, `forged_signature`, `expired`, `clone_detected`, `recalled_batch`, `invalid_payload`, `serial_not_found`. Pairing exact mismatch text above.
- Backend rate-limited `triproof-login`, `triproof-api`, `triproof-verify`, `triproof-ai`, `triproof-export`, `triproof-mcp`, `triproof-factory-iot-mcp` if proxied; `RATE_LIMIT_*`, default MCP 60/min. Honor `Retry-After`; exponential backoff + jitter; max attempts; don’t hammer `retail_kiosk` scans or create duplicate customer claims.
- **Idempotency:** always retain `sync_uuid`; retry `verifyOnline` / `verify_online`, `verifyNfcStation`, `pairLabels`, MCP reads with same ids. Replayed `sync_uuid` returns duplicate, not a new ownership event. Don’t auto-retry `customer_guest` with a new `sync_uuid` or new `device_token`. Factory `station_context`. **Store Checkout Grace Period** remains `VERIFICATION_GRACE_SECONDS`, `VERIFICATION_GRACE_METERS`.
- Offline queue stores scan, not credentials; signatures/public keys can be checked air-gapped; recall/claim sync needs network. `sync_uuid` uniqueness.

## Security + release checks

Run:
```bash
cd packages/js && npm install && npm run build && npm test
cd packages/python
python -m venv .venv && .venv/bin/pip install -e '.[dev]' && .venv/bin/pytest
ruff check src tests 2>/dev/null || true
```
Repo checks: `php artisan test`, `vendor/bin/pint --test`, `npm run build`, domain scan, secret scan. Build packages excludes them from cPanel. Rotate any accidentally exposed secret; don’t put secrets in `.env.example`, git history, generated package, logs, source, docs. Public Ed25519 key + fingerprint + key id safe to cache; private key remains server HQ only. Never expose `HQ_PRIVATE_SIGNING_KEY`, `JWT_SECRET`, `APP_KEY`, `MCP_API_KEY`, `TRIPROOF_IOT_DEVICE_KEY`, `ALERT_WEBHOOK_SECRET`, DB password.
Publishing tags `sdk-js-v1.0.0`, `sdk-py-v1.0.0`, `apk-v2.2.0`. Android build `./scripts/build-apks.sh`; cPanel `./scripts/build-cpanel-release.sh`.
