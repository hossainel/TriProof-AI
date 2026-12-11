#pragma once

// Safe defaults for nfc_card_writer. Local real credentials are allowed but
// must not be committed. Copy ../include/config.example.h as a starting point.
#define WIFI_SSID "YOUR_WIFI_SSID"
#define WIFI_PASSWORD "YOUR_WIFI_PASSWORD"
#define WIFI_CONNECT_TIMEOUT_MS 20000
#define DEVICE_ID "nodemcu-line-01"
#define STATION_CONTEXT "qc_check"
#define STATION_MODE "factory_station"
#define API_BASE_URL "https://triproofai.xyz"
#define IOT_DEVICE_KEY "CHANGE_ME_16_CHARS_MIN"
#define UNIVERSAL_PUBLIC_KEY_B64 "cn2TTtHxJwkQbKseRG0BI8ZiA8nS11pRqvg9edzZh2U="
#define PN532_SDA_PIN 4
#define PN532_SCL_PIN 5
#define PN532_IRQ_PIN 14
#define PN532_RESET_PIN 12
#define LED_GREEN_PIN 16
#define LED_YELLOW_PIN 0
#define LED_RED_PIN 2
#define BUZZER_PIN 13
#define BUZZER_ACTIVE_HIGH true
#define SERIAL_BAUD 115200
#define HTTP_PORT 80
#define VERIFY_ON_TAP true
#define OFFLINE_FALLBACK true
#define LED_HOLD_MS 2500
#define WRITER_TAG_TYPE 215  // 213, 215 or 216
#define WRITER_PAYLOAD ""    // optional; USB command can supply payload
