# TriProof third-party packages

Two independent SDKs share the live TriProof contracts. **No app structure, Laravel, Flutter, desktop, hardware, MCP-server, test, config, database or route files are modified.**

```text
packages/
  DEVELOPER_GUIDE.md   complete ERP / e-commerce / IoT onboarding
  js/                  @hossainel/triproof-sdk — Node 18+, ESM + CJS + TS
  python/              triproof-sdk — Python 3.10+, PyNaCl + requests
  README.md
```

- **JS:** `cd packages/js && npm install && npm run build && npm test`
- **Python:** `cd packages/python && python -m venv .venv && .venv/bin/pip install -e '.[dev]' && .venv/bin/pytest`
- **Releases:** `sdk-js-v1.0.0`, `sdk-py-v1.0.0`; separately Android `apk-v2.2.0`, cPanel `./scripts/build-cpanel-release.sh`.
- **Live:** `https://triproofai.xyz`, `/.well-known/triproof-key.json`, `/api/v1`, `/docs`.
- **Security:** verification-only public key; private Ed25519 never shipped. Bearer/API keys are server-side secrets. No native binary dependency in JS. No real customer scan is performed by unit tests.
- **CI:** `.github/workflows/sdks.yml`. JavaScript tag publish `@hossainel/triproof-sdk`. Python tag publish GitHub Release artifacts. Keep `packages/**/node_modules`, `.venv`, `dist`, caches out of Git.
