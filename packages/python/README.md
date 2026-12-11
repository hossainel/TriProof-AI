# triproof-sdk

Python 3.10+ SDK. `PyNaCl`, `requests`. Default `base_url="https://triproofai.xyz"`. License MIT.

```bash
# Direct GitHub:
pip install "git+https://github.com/hossainel/TriProof-AI.git#subdirectory=packages/python"
```

Release tag `sdk-py-v1.0.0` attaches wheel + sdist to GitHub Releases.

```python
from triproof_sdk import TriProofClient, verify_webhook_signature

client = TriProofClient(
    token=None,                         # Bearer JWT
    api_key=None,                       # X-TriProof-Api-Key for MCP
    iot_device_key=None,                # X-TriProof-Device-Key
)

payload = "TP1:<outer_serial>|<inner_signature>"
parsed = client.parse_payload(payload)   # last-| split

ok = client.verify_offline(payload)      # cached key ring, matching KNN key version
ok = client.verify_offline(payload, "<public_key_base64>")  # explicit 32-byte key

client.health()

client.verify_online({
    "payload": payload,
    "scan_actor_type": "factory_worker",  # operational, affects_ownership=false
    "station_context": "qc_check",        # qc_check/labeling/carton_packing/dispatch
    "scan_mode": "online_live",
    "sync_uuid": "reuse-this-on-retry",   # idempotent retries
})
# customer scans: customer_guest / customer_registered
# batch: {"logs": [...]}

client.verify_nfc_station(
    payload,
    device_id="nodemcu-line-01",
    mode="factory_station",               # retail_kiosk for customer-guest kiosk
    station_context="labeling",
)

client.pair_labels(payload=payload, station_id="labeling")
passport = client.get_passport(parsed.outer_serial)
```

`factory_worker` + `iot_station` scans never claim/transfer ownership or set clone flags. Only `customer_guest` / `customer_registered` follow customer claim, grace and clone rules. Scope 1 pairing checks an exact matching inner Ed25519 signature without ownership changes.

HMAC webhooks (`X-TriProof-Signature: sha256=<hex>`, raw body bytes, `ALERT_WEBHOOK_SECRET`, `hmac.compare_digest`):

```python
# FastAPI
raw = await request.body()
if not verify_webhook_signature(raw, request.headers.get("x-triproof-signature", ""), secret):
    raise HTTPException(status_code=401)

# Flask
raw = request.get_data()  # before JSON parsing
ok = verify_webhook_signature(raw, request.headers.get("X-TriProof-Signature", ""), secret)
```

See `packages/DEVELOPER_GUIDE.md`.
