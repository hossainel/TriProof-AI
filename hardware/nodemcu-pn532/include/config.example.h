#pragma once

// Copy this file over triproof_nfc_verifier/config.h or nfc_card_writer/config.h
// (or start from those safe per-sketch defaults) and edit the values before flashing.
// Keep real Wi-Fi and device-key secrets out of commits.

// ---------------------------------------------------------------- Wi-Fi
#define WIFI_SSID "YOUR_WIFI_SSID"
#define WIFI_PASSWORD "YOUR_WIFI_PASSWORD"
#define WIFI_CONNECT_TIMEOUT_MS 20000

// ------------------------------------------------------------- Identity
#define DEVICE_ID "nodemcu-line-01"
#define STATION_CONTEXT "qc_check"      // qc_check | labeling | carton_packing | dispatch
#define STATION_MODE "factory_station"  // factory_station | retail_kiosk

// ------------------------------------------------------------ Backend
#define API_BASE_URL "https://triproofai.xyz"
#define IOT_DEVICE_KEY "CHANGE_ME_16_CHARS_MIN"

// Public verification key from /.well-known/triproof-key.json.
// This is NOT a secret. Refresh it when the backend rotates keys.
#define UNIVERSAL_PUBLIC_KEY_B64 "cn2TTtHxJwkQbKseRG0BI8ZiA8nS11pRqvg9edzZh2U="

// ---------------------------------------------------------------- Pins
// PN532 I2C: SDA = D2 (GPIO4), SCL = D1 (GPIO5), 3.3 V only.
#define PN532_SDA_PIN 4    // D2
#define PN532_SCL_PIN 5    // D1
#define PN532_IRQ_PIN 14   // D5
#define PN532_RESET_PIN 12 // D6

#define LED_GREEN_PIN 16   // D0
#define LED_YELLOW_PIN 0   // D3
#define LED_RED_PIN 2      // D4
#define BUZZER_PIN 13      // D7
#define BUZZER_ACTIVE_HIGH true

// ------------------------------------------------------------- Behavior
#define SERIAL_BAUD 115200
#define HTTP_PORT 80
#define VERIFY_ON_TAP true
#define OFFLINE_FALLBACK true
#define LED_HOLD_MS 2500

// Payload preconfigured for the card writer sketch (TP1:<outer>|<inner>).
// You can also send {"cmd":"write","payload":"TP1:..."} over USB serial.
#define WRITER_TAG_TYPE 215  // 213, 215 or 216
#define WRITER_PAYLOAD ""
