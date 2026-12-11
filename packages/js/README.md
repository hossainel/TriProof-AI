# @hossainel/triproof-sdk

Node 18+ SDK for TriProof AI. ESM + CommonJS + TypeScript. Zero native binary dependencies; uses `node:crypto`. Default `baseUrl=https://triproofai.xyz`. License MIT.

```bash
npm install @hossainel/triproof-sdk
```

GitHub Packages (`.npmrc` shown in `packages/DEVELOPER_GUIDE.md`) uses `https://npm.pkg.github.com`. Publish tag `sdk-js-v1.0.0`.

```ts
import { TriProofClient, verifyWebhookSignature } from '@hossainel/triproof-sdk';

const client = new TriProofClient({
  token: process.env.TRIPROOF_JWT,       // Bearer token
  apiKey: process.env.TRIPROOF_MCP_API_KEY, // X-TriProof-Api-Key for MCP
  iotDeviceKey: process.env.TRIPROOF_IOT_DEVICE_KEY,
});

const payload = 'TP1:<outer_serial>|<inner_signature>';
const parsed = client.parsePayload(payload); // split at last |

// Offline Ed25519. Caches /.well-known/triproof-key.json for keyRingTtlMs.
const ok = await client.verifyOffline(payload); // or explicit 32-byte key:
const explicit = await client.verifyOffline(payload, '<public_key_base64>');

await client.health();

// Backend verification. Factory scans require factory Bearer auth.
await client.verifyOnline({
  payload,
  scan_actor_type: 'factory_worker',   // affects_ownership=false
  station_context: 'qc_check',         // qc_check | labeling | carton_packing | dispatch
  scan_mode: 'online_live',
  sync_uuid: 'reuse-this-on-retry',
});

// Or customer claims: scan_actor_type='customer_guest' | 'customer_registered'.
// Batch: client.verifyOnline({ logs: [...] }).

// NodeMCU + PN532 station; Scope 1 factory station does not claim ownership.
await client.verifyNfcStation({
  payload,                            // TP1:<outer>|<inner>
  device_id: 'nodemcu-line-01',
  mode: 'factory_station',            // or retail_kiosk
  station_context: 'labeling',
});                                    // X-TriProof-Device-Key

// Scope 1 outer + inner label check (factory Bearer token); no ownership change.
await client.pairLabels({ payload, station_id: 'labeling' });

// Read-only product passport; requires MCP `mcp:read`, X-TriProof-Api-Key or Bearer.
const passport = await client.getPassport(parsed.outer_serial);
```

`PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR` is returned by the backend on failed pairing. Factory/IoT `affects_ownership` is `false`; only customer scans can claim according to backend grace/clone rules.

See `packages/DEVELOPER_GUIDE.md` for HMAC webhooks, errors, retries, headers and complete recipes.
