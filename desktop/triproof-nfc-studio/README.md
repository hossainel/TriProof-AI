# TriProof Desktop NFC Studio

A small Python/tkinter reader, writer and verifier for TriProof `TP1:` NFC
cards on NodeMCU + PN532 stations. It speaks USB serial and Wi-Fi/IP, verifies
ed25519 signatures locally, enforces NTAG213/215/216 capacity limits, and
reads every card back after writing.

## Requirements

- Python 3.11+ with **tkinter** (`sudo apt install python3-tk` on Debian/Ubuntu,
  `python3-tkinter` on Fedora; the macOS/python.org installers include it)
- NodeMCU + PN532 station flashed from [`hardware/nodemcu-pn532/`](../../hardware/nodemcu-pn532/README.md)
- Optional: a TriProof bearer token (to fetch payloads from the backend) and
  the IoT device key (for online `/api/v1/iot/nfc-verify` checks)

## Install and run

```bash
cd desktop/triproof-nfc-studio
python3 -m venv .venv
.venv/bin/pip install -r requirements.txt
.venv/bin/python run.py
```

`run.py` works from a source checkout without installing the package.

## What the studio does

- **Read & Verify** — reads a card, splits `TP1:<outer>|<inner>` at the
  **last** `|`, shows UID/tag/capacity/hex dump, and verifies the inner
  Ed25519 signature against the website key ring (keys from
  `/.well-known/triproof-key.json`).
- **Write Card** — accepts an outer serial and inner signature (or a full
  `TP1:` payload), previews the NTAG capacity requirement, writes an NDEF
  text record, then reads the card back and compares it byte-for-byte.
- **Settings** — USB/Wi-Fi transport, website URL, IoT device id, station
  context (`qc_check`, `labeling`, `carton_packing`, `dispatch`) and mode
  (`factory_station` or `retail_kiosk`).

Bearer tokens and IoT device keys are held in memory only and are never
written to the config file. Non-secret settings are stored at
`~/.config/triproof-nfc-studio/config.json` (override with
`TRIPROOF_NFC_STUDIO_CONFIG`).

## USB protocol

Open the station at **115200 baud** and exchange newline-delimited JSON:

```json
{"cmd":"ping"}
{"ok":true,"cmd":"ping","firmware":"2.2.0","device_id":"nodemcu-line-01"}

{"cmd":"read"}
{"ok":true,"cmd":"read","uid":"04AABBCCDD","tag_type":"ntag215","capacity":504,"payload":"TP1:...","bytes":152}

{"cmd":"write","payload":"TP1:<outer>|<inner>","verify":true}
{"ok":true,"cmd":"write","uid":"04AABBCCDD","tag_type":"ntag215","capacity":504,"payload":"TP1:...","verified":true}

{"cmd":"status"}
{"ok":true,"cmd":"status","ready":true,"uid":"","tag_type":"none","capacity":0}
```

## Wi-Fi protocol

The station exposes the same commands over HTTP on port 80:

| Method | Path | Body |
|---|---|---|
| GET | `/api/ping` | — |
| GET | `/api/status` | — |
| GET | `/api/read` | — |
| POST | `/api/write` | `{"payload":"TP1:...","verify":true}` |
| POST | `/api/verify` | `{"payload":"TP1:..."}` |

Enter the station IP (for example `192.168.1.50`) in **Wi-Fi host / IP** and
connect. The station must be on the same LAN as the desktop.

## Backend calls

- `GET {base}/api/v1/serials/{serial}/nfc-payload` — fetch the exact payload
  for an outer serial. Requires `Authorization: Bearer <token>` and an account
  allowed to view that serial's factory/buyer scope.
- `POST {base}/api/v1/iot/nfc-verify` — online station verification with
  `X-TriProof-Device-Key`. The compact response carries `ok`, `status`, `led`,
  `beeps`, `serial` and `affects_ownership`.
- `GET {base}/.well-known/triproof-key.json` — public key ring used for local
  verification.

`factory_station` writes and scans are operational: `affects_ownership` is
always `false`. Only `retail_kiosk` verification follows customer claim rules.

## NTAG capacity

The studio mirrors the backend rules: payload bytes + 12 bytes NDEF overhead.

| Tag | Usable bytes | Typical payload |
|---|---|---|
| NTAG213 | 144 | short legacy serials |
| NTAG215 | 504 | recommended for `TP1` + DPP |
| NTAG216 | 888 | long DPP / future formats |

A write is refused before touching the card when the payload does not fit the
detected tag. After writing, the studio reads the NDEF text record back and
marks the card as verified only when the payload matches exactly.

## Tests

```bash
.venv/bin/python -m pytest
```

The suite covers last-pipe parsing, DPP digests, smart URLs, key-ring
discovery, Ed25519 verification, capacity rejection, write read-back, config
persistence, and the backend HTTP clients without requiring hardware.

## Troubleshooting

- **No serial ports** — install the CH340/CP210x USB driver, reconnect the
  NodeMCU, then press **Refresh**.
- **Timed out** — close the Arduino IDE Serial Monitor; only one program can
  hold the port.
- **Card not detected** — check PN532 I2C wiring and 3.3 V power; see the
  hardware README.
- **Ed25519 FAILED** — the inner signature does not match the outer serial.
  Re-read the label pair; never force a mismatched pair.
