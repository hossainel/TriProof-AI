# TriProof NodeMCU + PN532 NFC station

ESP8266 NodeMCU firmware for line-side **verification** and standalone **card
writing**. Both sketches use the same `TP1:<outer>|<inner>` payload as the
web console, mobile apps and desktop NFC Studio.

## Sketch layout (Arduino IDE folder rule)

Every `.ino` sketch **must live inside its own directory named exactly like
the sketch**; Arduino IDE concatenates multiple `.ino` files in one folder and
would produce duplicate `setup()` / `loop()`. Structure:

```
hardware/nodemcu-pn532/
├── triproof_nfc_verifier/
│   └── triproof_nfc_verifier.ino
├── nfc_card_writer/
│   └── nfc_card_writer.ino
└── include/
    └── config.example.h            # copy to config.h with your settings
```

| Sketch | Purpose |
|---|---|
| `triproof_nfc_verifier/triproof_nfc_verifier.ino` | Auto-verify on tap, online POST + offline Ed25519 fallback, LEDs/buzzer, USB JSON-lines + Wi-Fi HTTP |
| `nfc_card_writer/nfc_card_writer.ino` | Write an NDEF `TP1:` record to NTAG213/215/216 and read it back |

Each sketch folder ships a committed `config.h` with safe defaults
(`https://triproofai.xyz`, public key, dummy Wi-Fi, `CHANGE_ME_16_CHARS_MIN`,
pins, `factory_station`) and the `.ino` uses `#include "config.h"`, so it
compiles on first click. For a real deployment, **edit** `config.h` inside each
sketch folder (see `include/config.example.h` for comments); never commit real
Wi-Fi or device-key secrets. `include/config.h`, `*.bin`, `*.elf` and `.pio/`
are git-ignored, but `config.h` in a sketch folder is not — check `git diff`
before committing.

## Parts and wiring

- NodeMCU 1.0 (ESP8266 ESP-12E); NodeMCU v2/v3 also work
- PN532 breakout (I²C mode selected by its DIP switches: **SEL0 = ON, SEL1 = OFF**)
- 3.3 V only — **do not power PN532 from 5 V**
- 3 × LED + 220 Ω resistors, 1 × active-high buzzer (or buzzer module)

| PN532 | NodeMCU | Notes |
|---|---|---|
| VCC | 3V3 | 3.3 V |
| GND | GND | common ground |
| SDA | D2 (GPIO4) | I²C data |
| SCL | D1 (GPIO5) | I²C clock |
| IRQ | D5 (GPIO14) | optional but configured |
| RST | D6 (GPIO12) | optional but configured |

| Indicator | NodeMCU pin |
|---|---|
| Green LED (verified) | D0 (GPIO16) |
| Yellow LED (expired) | D3 (GPIO0) |
| Red LED (forged/recalled/clone) | D4 (GPIO2) |
| Buzzer | D7 (GPIO13) |

**Boot-strapping safety.** Do not wire an active-high component that pulls
`D8/GPIO15` HIGH, or pulls `D3/GPIO0` or `D4/GPIO2` LOW at boot. The wiring
above uses active-high LEDs to GND (safe while pins are inputs at boot), an
active-high buzzer on `D7`, and leaves `D8` unused. Only `D8` must remain LOW
and `D3`/`D4` HIGH at reset; the sketch drives LEDs off in `setup()`. Power the
PN532's 3.3 V from 3V3, and flash with all other connections made.

## Arduino IDE

1. **Board manager URL:** File → Preferences → *Additional Boards Manager
   URLs* add
   `https://arduino.esp8266.com/stable/package_esp8266com_index.json`
   then Tools → Boards → Boards Manager → install **esp8266** (ESP8266 Arduino
   Core `3.1.2` or newer; tested with `3.1.x`).
2. **Library Manager** (Sketch → Include Library → Manage Libraries). Install
   exact names:
   - `Adafruit PN532` by Adafruit, version `1.3.4` or newer (recommended
     `1.3.4`); pulls in `Adafruit BusIO`. (PlatformIO:
     `adafruit/Adafruit PN532 @ ^1.3.4`)
   - `ArduinoJson` by Benoit Blanchon, version `7.4.x` (7.x; `7.4.2`
     recommended). (PlatformIO: `bblanchon/ArduinoJson @ ^7.0.0`)
   - `Crypto` by Rhys Weatherley, version `0.4.0`. (PlatformIO:
     `rweather/Crypto @ ^0.4.0`)
   Headers used: `<Adafruit_PN532.h>`, `<ArduinoJson.h>`, `<Ed25519.h>`;
   `Ed25519::verify(sig, pubKey, msg, msgLen)`. No ESP32-only headers.
3. Create `config.h` inside the sketch folder (see above) or rely on safe
   defaults.
4. **Board settings:** Board `NodeMCU 1.0 (ESP-12E Module)` · CPU Frequency
   `80 MHz` · Flash Size `4MB (FS:2MB OTA:~1019KB)` (or `4MB (1MB FS)`) ·
   Flash Mode `DOUT` · Upload Speed `115200` · Port `/dev/ttyUSB*` /
   `COMx`. `Tools → Erase Flash → All Flash Contents` on first upload.
   Serial Monitor baud `115200`, line ending `Newline`.
5. `File → Open` on
   `triproof_nfc_verifier/triproof_nfc_verifier.ino` (or
   `nfc_card_writer/nfc_card_writer.ino`) → **Verify/Compile** → **Upload**.

## Flash with PlatformIO (recommended)

```bash
# Edit config.h inside each sketch folder (or keep safe defaults).
pio run -e verifier -t upload -t monitor      # verifier sketch
pio run -e writer   -t upload -t monitor      # card-writer sketch
```

`platformio.ini` pins `espressif8266`, `board = nodemcuv2`, adds `include/`,
declares Adafruit PN532 + ArduinoJson + rweather/Crypto, and uses `src_dir`
folders `triproof_nfc_verifier` / `nfc_card_writer`. `monitor_speed = 115200`.

## Configuration keys

Set these in `config.h` (fallback defaults exist):

- `WIFI_SSID`, `WIFI_PASSWORD`
- `DEVICE_ID` — unique station id sent to `/api/v1/iot/nfc-verify`
- `API_BASE_URL` — `https://triproofai.xyz`
- `IOT_DEVICE_KEY` — must equal the server's `TRIPROOF_IOT_DEVICE_KEY`
  (minimum 16 characters); sent as `X-TriProof-Device-Key`
- `STATION_CONTEXT` — `qc_check`, `labeling`, `carton_packing` or `dispatch`
- `STATION_MODE` — `factory_station` (default, ownership-neutral) or
  `retail_kiosk` (customer-guest claim rules)
- `UNIVERSAL_PUBLIC_KEY_B64` — public key from
  `https://triproofai.xyz/.well-known/triproof-key.json` (not a secret)
- `WRITER_TAG_TYPE` — `213`, `215` or `216` (writer sketch only)

Repo `.gitignore` excludes `include/config.h`, `*.bin`, `*.elf`, `.pio/`; the
committed per-sketch `config.h` files ship safe placeholders only. Keep real
Wi-Fi credentials and `IOT_DEVICE_KEY` out of commits.

## Verifier behavior

On each new card tap the verifier:

1. Reads the NTAG UID, detects NTAG213/215/216 capacity, then parses the
   `TP1:` NDEF text record (or a raw ASCII fallback).
2. POSTs `{"payload":...,"device_id":...,"mode":"factory_station",...}` to
   `/api/v1/iot/nfc-verify` with `X-TriProof-Device-Key`. HTTPS uses
   BearSSL (`BearSSL::WiFiClientSecure`, `setBufferSizes(1024, 512)`) to keep
   NodeMCU RAM usage low. `setInsecure()` skips CA verification; pin a CA in
   production if required by policy.
3. Uses the compact response `ok/status/led/beeps/serial/affects_ownership`
   to drive the indicator. If the network is unavailable, it verifies the
   Ed25519 signature locally with the universal public key and reports
   `verified_clean_offline`; a bad signature reports `forged_signature`.

`factory_station` scans are operational and never claim customer ownership.
Only `retail_kiosk` mode follows claim/grace/clone rules.

| Verdict | LED | Beeps |
|---|---|---|
| verified / owner repeat / store grace | green | 1 |
| expired | yellow | 2 |
| forged / recalled / clone / invalid | red | 3 |

## USB JSON-lines

Serial at 115200 baud. Send one command per line:

```json
{"cmd":"ping"}
{"cmd":"status"}
{"cmd":"read"}
{"cmd":"verify","payload":"TP1:<outer>|<inner>"}
{"cmd":"write","payload":"TP1:<outer>|<inner>"}
```

Responses are one JSON object per line, e.g.:

```json
{"ok":true,"cmd":"read","uid":"04AABBCC","tag_type":"ntag215","capacity":504,"payload":"TP1:...","bytes":152}
```

The desktop NFC Studio uses this protocol automatically.

## Wi-Fi HTTP

From the same LAN:

| Method | Path | Purpose |
|---|---|---|
| GET | `/` | Status page |
| GET | `/api/ping` | Firmware/device info |
| GET | `/api/status` | Tag presence and last verdict |
| GET | `/api/read` | Read the card payload |
| POST | `/api/write` | `{"payload":"TP1:..."}` — write a card |
| POST | `/api/verify` | `{"payload":"TP1:..."}` — verify a payload |

The station prints its IP address on the serial console at boot after Wi-Fi
connects. Reserve a DHCP lease or set a static IP in `config.h` for kiosks.

## Card writer

The writer sketch refuses an oversized payload before writing, writes the
NDEF text record (`en` language), then reads it back and reports `verified`.
Use the desktop studio for the same flow with a GUI, or send JSON over USB:

```text
{"cmd":"write","payload":"TP1:DHK04-M01-B01-000001|20261120|20271120|<base64-signature>"}
{"ok":true,"cmd":"write","uid":"...","tag_type":"ntag215","capacity":504,"verified":true}
```

Split `TP1:<outer>|<inner>` at the **last** `|`. Confirm `verified: true`
before sealing a carton.

## Provisioning checklist

1. Set `TRIPROOF_IOT_DEVICE_KEY` in the Laravel `.env` (minimum 16 chars) and
   the same value as `IOT_DEVICE_KEY` in `config.h`.
2. Create a factory user and obtain a bearer token for payload export from
   `GET /api/v1/serials/{serial}/nfc-payload`.
3. Flash the verifier, place an NTAG card, and confirm a green LED plus the
   `{"event":"scan",...}` USB line.
4. Flash the writer on a second NodeMCU, write a card and confirm read-back.
5. Confirm factory-station results report `affects_ownership: false`.

### Compile verification

Verified in this repository with **arduino-cli 1.6.0** + **esp8266 Arduino Core
3.1.2** (`nodemcuv2`, FQBN `esp8266:esp8266:nodemcuv2`). Both
`triproof_nfc_verifier` and `nfc_card_writer` compile with exit code 0 after
installing `Adafruit PN532@1.3.4`, `Adafruit BusIO@1.17.4`,
`ArduinoJson@7.4.2`, `Crypto@0.4.0`. (The PlatformIO `platformio.ini`
pins match.) Only harmless toolchain `SyntaxWarning` messages from
`elf2bin.py` were emitted.
