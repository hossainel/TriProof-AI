#pragma once

// Safe defaults for triproof_nfc_verifier. Local real credentials are allowed
// but must not be committed; prefer a separate config.local.h workflow in
// production. Copy ../include/config.example.h as a starting point.
#define WIFI_SSID "YOUR_WIFI_SSID"
#define WIFI_PASSWORD "YOUR_WIFI_PASSWORD"
#define WIFI_CONNECT_TIMEOUT_MS 20000
#define DEVICE_ID "nodemcu-line-01"
#define STATION_CONTEXT "qc_check"      // qc_check | labeling | carton_packing | dispatch
#define STATION_MODE "factory_station"  // factory_station | retail_kiosk
#define API_BASE_URL "https://triproofai.xyz"
#define IOT_DEVICE_KEY "CHANGE_ME_16_CHARS_MIN"
#define UNIVERSAL_PUBLIC_KEY_B64 "cn2TTtHxJwkQbKseRG0BI8ZiA8nS11pRqvg9edzZh2U="
#define PN532_SDA_PIN 4   // D2
#define PN532_SCL_PIN 5   // D1
#define PN532_IRQ_PIN 14  // D5
#define PN532_RESET_PIN 12 // D6
#define LED_GREEN_PIN 16   // D0
#define LED_YELLOW_PIN 0   // D3
#define LED_RED_PIN 2      // D4
#define BUZZER_PIN 13      // D7
#define BUZZER_ACTIVE_HIGH true
#define SERIAL_BAUD 115200
#define HTTP_PORT 80
#define VERIFY_ON_TAP true
#define OFFLINE_FALLBACK true
#define LED_HOLD_MS 2500
