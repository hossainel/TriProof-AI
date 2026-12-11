/*
 * TriProof NodeMCU + PN532 NFC verifier (v2.2)
 *
 * - Reads TP1:<outer>|<inner> NDEF text records from NTAG213/215/216 cards.
 * - Verifies online through POST /api/v1/iot/nfc-verify using the device key.
 * - Falls back to local Ed25519 verification when the network is unavailable.
 * - Drives green/yellow/red LEDs + buzzer and exposes USB JSON-lines and
 *   Wi-Fi HTTP control endpoints used by the desktop NFC Studio.
 */

#include <Arduino.h>
#include <Wire.h>
#include <ESP8266WiFi.h>
#include <ESP8266WebServer.h>
#include <ESP8266HTTPClient.h>
#include <WiFiClient.h>
#include <WiFiClientSecureBearSSL.h>
#include <Adafruit_PN532.h>
#include <ArduinoJson.h>
#include <Crypto.h>
#include <Ed25519.h>

#ifdef STATION_MODE
#undef STATION_MODE  // ESP8266 user_interface.h defines WiFi station mode 0x01.
#endif

#include "config.h"


#define FIRMWARE_VERSION "2.2.0"

Adafruit_PN532 nfc(PN532_IRQ_PIN, PN532_RESET_PIN);
ESP8266WebServer server(HTTP_PORT);

struct CardInfo {
  bool present = false;
  String uid = "";
  String tagType = "none";
  int capacity = 0;
  String payload = "";
};

struct Verdict {
  bool ok = false;
  String status = "idle";
  String led = "red";
  int beeps = 0;
  bool affectsOwnership = false;
};

static String serialBuffer = "";
static String lastUid = "";
static String lastPayload = "";
static Verdict lastVerdict;
static unsigned long signalUntil = 0;
static unsigned long lastPollMs = 0;
static unsigned long lastWifiAttemptMs = 0;
static bool wifiReported = false;

// ---------------------------------------------------------------- helpers

static String trimString(const String &value) {
  int first = 0;
  int last = value.length() - 1;
  while (first <= last && isspace((unsigned char)value.charAt(first))) first++;
  while (last >= first && isspace((unsigned char)value.charAt(last))) last--;
  if (first > last) return "";
  return value.substring(first, last + 1);
}

static String stringFromBytes(const uint8_t *data, size_t length) {
  String out;
  out.reserve(length);
  for (size_t i = 0; i < length; i++) out += (char)data[i];
  return out;
}

static String uidToHex(const uint8_t *uid, uint8_t length) {
  static const char *digits = "0123456789ABCDEF";
  String out;
  out.reserve(length * 2);
  for (uint8_t i = 0; i < length; i++) {
    out += digits[(uid[i] >> 4) & 0x0F];
    out += digits[uid[i] & 0x0F];
  }
  return out;
}

static bool parsePayload(const String &raw, String &outer, String &inner) {
  String payload = trimString(raw);
  payload.replace("\0", "");  // NUL bytes from misconfigured NDEF writers.

  if (!payload.startsWith("TP1:")) return false;

  String body = payload.substring(4);
  int separator = body.lastIndexOf('|');
  if (separator <= 0 || separator >= (int)body.length() - 1) return false;

  outer = trimString(body.substring(0, separator));
  inner = trimString(body.substring(separator + 1));
  return outer.length() > 0 && inner.length() > 0;
}

static int base64Value(char c) {
  if (c >= 'A' && c <= 'Z') return c - 'A';
  if (c >= 'a' && c <= 'z') return c - 'a' + 26;
  if (c >= '0' && c <= '9') return c - '0' + 52;
  if (c == '+' || c == '-') return 62;
  if (c == '/' || c == '_') return 63;
  return -1;
}

static size_t base64Decode(const String &text, uint8_t *out, size_t capacity) {
  size_t written = 0;
  uint32_t accumulator = 0;
  int bits = 0;

  for (unsigned int i = 0; i < text.length(); i++) {
    char c = text.charAt(i);
    if (c == '=' || c == '\r' || c == '\n' || c == ' ') continue;
    int value = base64Value(c);
    if (value < 0) return 0;

    accumulator = (accumulator << 6) | (uint32_t)value;
    bits += 6;
    if (bits >= 8) {
      bits -= 8;
      if (written >= capacity) return 0;
      out[written++] = (uint8_t)((accumulator >> bits) & 0xFF);
    }
  }

  return written;
}

static bool offlineVerify(const String &outer, const String &inner) {
#if !OFFLINE_FALLBACK
  (void)outer;
  (void)inner;
  return false;
#else
  uint8_t publicKey[32];
  uint8_t signature[64];

  size_t keyLength = base64Decode(String(UNIVERSAL_PUBLIC_KEY_B64), publicKey, sizeof(publicKey));
  size_t signatureLength = base64Decode(inner, signature, sizeof(signature));

  if (keyLength != 32 || signatureLength != 64) return false;

  return Ed25519::verify(signature, publicKey, (const uint8_t *)outer.c_str(), outer.length());
#endif
}

static void setLed(int pin, bool on) {
  digitalWrite(pin, on ? HIGH : LOW);
}

static void signalOutcome(const Verdict &verdict) {
  lastVerdict = verdict;
  setLed(LED_RED_PIN, verdict.led == "red");
  setLed(LED_YELLOW_PIN, verdict.led == "yellow");
  setLed(LED_GREEN_PIN, verdict.led == "green");

  int cycles = verdict.beeps;
  const int buzzerOn = BUZZER_ACTIVE_HIGH ? HIGH : LOW;
  const int buzzerOff = BUZZER_ACTIVE_HIGH ? LOW : HIGH;
  for (int i = 0; i < cycles; i++) {
    digitalWrite(BUZZER_PIN, buzzerOn);
    delay(110);
    digitalWrite(BUZZER_PIN, buzzerOff);
    delay(90);
  }

  signalUntil = millis() + LED_HOLD_MS;
}

static void updateSignals() {
  if (signalUntil != 0 && millis() > signalUntil) {
    setLed(LED_RED_PIN, false);
    setLed(LED_YELLOW_PIN, false);
    setLed(LED_GREEN_PIN, false);
    signalUntil = 0;
  }
}

// -------------------------------------------------------------- NFC card

static bool probeTag(String &tagType, int &capacity) {
  uint8_t buffer[4];

  if (!nfc.ntag2xx_ReadPage(40, buffer)) {
    tagType = "ntag213";
    capacity = 144;
    return true;
  }
  if (!nfc.ntag2xx_ReadPage(129, buffer)) {
    tagType = "ntag215";
    capacity = 504;
    return true;
  }
  if (!nfc.ntag2xx_ReadPage(225, buffer)) {
    tagType = "ntag215";
    capacity = 504;
    return true;
  }

  tagType = "ntag216";
  capacity = 888;
  return true;
}

static CardInfo readCard() {
  CardInfo info;
  uint8_t uid[8];
  uint8_t uidLength = 0;

  if (!nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uid, &uidLength, 800)) {
    return info;
  }

  info.present = true;
  info.uid = uidToHex(uid, uidLength);
  if (!probeTag(info.tagType, info.capacity)) return info;

  uint8_t data[888];
  size_t length = 0;
  size_t pages = (size_t)(info.capacity / 4);
  size_t maxPages = pages < 222 ? pages : 222;

  for (size_t page = 0; page < maxPages && length + 4 <= sizeof(data); page++) {
    uint8_t block[4] = {0, 0, 0, 0};
    if (!nfc.ntag2xx_ReadPage(4 + page, block)) break;
    memcpy(data + length, block, 4);
    length += 4;

    bool terminated = false;
    for (size_t i = 0; i + 1 < length; i++) {
      if (data[i] == 0xFE) {
        terminated = true;
        break;
      }
    }
    if (terminated) break;
  }

  bool foundNdef = false;
  size_t messageStart = 0;
  size_t messageLength = 0;

  for (size_t i = 0; i + 2 < length; i++) {
    if (data[i] != 0x03) continue;
    if (data[i + 1] == 0xFF && i + 4 <= length) {
      messageLength = ((size_t)data[i + 2] << 8) | data[i + 3];
      messageStart = i + 4;
    } else {
      messageLength = data[i + 1];
      messageStart = i + 2;
    }
    if (messageLength > 0 && messageStart + messageLength <= length) {
      foundNdef = true;
      break;
    }
  }

  if (foundNdef && messageLength >= 6 && data[messageStart] == 0xD1 &&
      data[messageStart + 1] == 0x01) {
    size_t recordLength = data[messageStart + 2];
    size_t recordStart = messageStart + 3;
    if (recordLength >= 3 && data[recordStart] == 'T' && recordStart + recordLength <= length) {
      size_t languageLength = data[recordStart + 1] & 0x3F;
      size_t textStart = recordStart + 2 + languageLength;
      size_t textLength = recordLength - 1 - languageLength;
      if (textStart + textLength <= length) {
        info.payload = stringFromBytes(data + textStart, textLength);
      }
    }
  }

  if (info.payload.length() == 0) {
    // Fallback for cards written with a raw TP1 ASCII string instead of NDEF.
    for (size_t i = 0; i + 4 <= length; i++) {
      if (data[i] == 'T' && data[i + 1] == 'P' && data[i + 2] == '1' && data[i + 3] == ':') {
        String raw;
        for (size_t j = i; j < length && data[j] != 0xFE && data[j] != 0x00; j++) {
          raw += (char)data[j];
        }
        info.payload = raw;
        break;
      }
    }
  }

  info.payload = trimString(info.payload);
  return info;
}

static bool writeCard(const String &payload, CardInfo &info, String &readBack, String &error) {
  info = readCard();
  if (!info.present) {
    error = "No NTAG card is on the reader.";
    return false;
  }

  String outer, inner;
  if (!parsePayload(payload, outer, inner)) {
    error = "The payload must be TP1:<outer>|<inner>.";
    return false;
  }

  size_t textLength = payload.length();
  size_t ndefRecordLength = textLength + 3;  // status byte + "en" + text
  if (ndefRecordLength >= 255) {
    error = "Payload is too long for a single NDEF text record.";
    return false;
  }

  size_t total = 2 + ndefRecordLength + 1;  // TLV header + record + terminator
  if (total > (size_t)info.capacity) {
    error = "Payload needs " + String(total) + " bytes but the " + info.tagType +
            " only has " + String(info.capacity) + " bytes. Use NTAG215 or NTAG216.";
    return false;
  }

  uint8_t tlv[512];
  tlv[0] = 0x03;
  tlv[1] = (uint8_t)ndefRecordLength;
  tlv[2] = 0xD1;
  tlv[3] = 0x01;
  tlv[4] = (uint8_t)ndefRecordLength;
  tlv[5] = 'T';
  tlv[6] = 0x02;  // UTF-8, 2-byte language code
  tlv[7] = 'e';
  tlv[8] = 'n';
  memcpy(tlv + 9, payload.c_str(), textLength);
  tlv[9 + textLength] = 0xFE;

  size_t offset = 0;
  while (offset < total) {
    uint8_t block[4] = {0, 0, 0, 0};
    size_t count = total - offset < 4 ? total - offset : 4;
    memcpy(block, tlv + offset, count);

    if (!nfc.ntag2xx_WritePage(4 + (offset / 4), block)) {
      error = "NFC write failed at page " + String(4 + (offset / 4)) + ".";
      return false;
    }
    offset += count;
  }

  CardInfo after = readCard();
  readBack = after.payload;
  info.uid = after.uid.isEmpty() ? info.uid : after.uid;
  return true;
}

// ------------------------------------------------------------ Verification

static Verdict verdictFromJson(const String &body) {
  Verdict verdict;
  JsonDocument doc;
  DeserializationError error = deserializeJson(doc, body);

  if (error) {
    verdict.status = "invalid_response";
    verdict.led = "red";
    verdict.beeps = 3;
    return verdict;
  }

  verdict.ok = doc["ok"] | false;
  verdict.status = (const char *)(doc["status"] | "unknown");
  verdict.led = (const char *)(doc["led"] | "red");
  verdict.beeps = doc["beeps"] | 3;
  verdict.affectsOwnership = doc["affects_ownership"] | false;
  return verdict;
}

static Verdict verifyPayload(const String &payload) {
  String outer, inner;

  if (!parsePayload(payload, outer, inner)) {
    Verdict invalid;
    invalid.status = "invalid_payload";
    invalid.led = "red";
    invalid.beeps = 3;
    return invalid;
  }

  if (WiFi.status() == WL_CONNECTED) {
    String url = String(API_BASE_URL) + "/api/v1/iot/nfc-verify";
    JsonDocument request;
    request["payload"] = payload;
    request["device_id"] = DEVICE_ID;
    request["mode"] = STATION_MODE;
    request["station_context"] = STATION_CONTEXT;

    String body;
    serializeJson(request, body);

    String response;
    int statusCode = 0;

    if (url.startsWith("https://")) {
      BearSSL::WiFiClientSecure client;
      // Keep TLS buffers small so the ESP8266 does not OOM during handshake.
      client.setBufferSizes(1024, 512);
      client.setInsecure();  // Pin a CA in production if required by policy.
      client.setTimeout(8000);
      HTTPClient http;
      if (http.begin(client, url)) {
        http.addHeader("Content-Type", "application/json");
        http.addHeader("Accept", "application/json");
        http.addHeader("X-TriProof-Device-Key", IOT_DEVICE_KEY);
        statusCode = http.POST(body);
        response = http.getString();
        http.end();
      }
    } else {
      WiFiClient client;
      client.setTimeout(8000);
      HTTPClient http;
      if (http.begin(client, url)) {
        http.addHeader("Content-Type", "application/json");
        http.addHeader("Accept", "application/json");
        http.addHeader("X-TriProof-Device-Key", IOT_DEVICE_KEY);
        statusCode = http.POST(body);
        response = http.getString();
        http.end();
      }
    }

    if (statusCode > 0 && response.length() > 0) {
      Verdict verdict = verdictFromJson(response);
      if (verdict.status != "invalid_response") return verdict;
    }
  }

  bool valid = offlineVerify(outer, inner);
  Verdict verdict;
  verdict.ok = valid;
  verdict.status = valid ? "verified_clean_offline" : "forged_signature";
  verdict.led = valid ? "green" : "red";
  verdict.beeps = valid ? 1 : 3;
  return verdict;
}

// ------------------------------------------------------------- JSON output

static void sendJson(const String &body, int code = 200) {
  server.send(code, "application/json", body);
}

static String verdictJson(const Verdict &verdict, const String &serial) {
  JsonDocument doc;
  doc["ok"] = verdict.ok;
  doc["status"] = verdict.status;
  doc["led"] = verdict.led;
  doc["beeps"] = verdict.beeps;
  doc["serial"] = serial;
  doc["affects_ownership"] = verdict.affectsOwnership;
  doc["device_id"] = DEVICE_ID;

  String output;
  serializeJson(doc, output);
  return output;
}

static String errorJson(const String &message) {
  JsonDocument doc;
  doc["ok"] = false;
  doc["error"] = message;
  doc["led"] = "red";
  doc["beeps"] = 3;

  String output;
  serializeJson(doc, output);
  return output;
}

static String handleCommand(const String &input) {
  JsonDocument request;
  DeserializationError parseError = deserializeJson(request, input);
  if (parseError) return errorJson("Invalid JSON command.");

  String cmd = (const char *)(request["cmd"] | "");
  cmd.trim();

  if (cmd == "ping") {
    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "ping";
    doc["firmware"] = FIRMWARE_VERSION;
    doc["device_id"] = DEVICE_ID;
    doc["mode"] = STATION_MODE;
    doc["station_context"] = STATION_CONTEXT;
    doc["wifi"] = WiFi.status() == WL_CONNECTED ? "connected" : "offline";
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "status") {
    CardInfo info = readCard();
    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "status";
    doc["ready"] = true;
    doc["uid"] = info.uid;
    doc["tag_type"] = info.tagType;
    doc["capacity"] = info.capacity;
    doc["present"] = info.present;
    doc["last_status"] = lastVerdict.status;
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "read") {
    CardInfo info = readCard();
    if (!info.present || info.payload.length() == 0) {
      return errorJson("No readable NFC card with a TP1 payload.");
    }

    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "read";
    doc["uid"] = info.uid;
    doc["tag_type"] = info.tagType;
    doc["capacity"] = info.capacity;
    doc["payload"] = info.payload;
    doc["bytes"] = info.payload.length();
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "write") {
    String payload = (const char *)(request["payload"] | "");
    CardInfo info;
    String readBack;
    String error;

    if (!writeCard(payload, info, readBack, error)) return errorJson(error);

    bool verified = readBack == trimString(payload);
    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "write";
    doc["uid"] = info.uid;
    doc["tag_type"] = info.tagType;
    doc["capacity"] = info.capacity;
    doc["payload"] = trimString(payload);
    doc["verified"] = verified;
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "verify") {
    String payload = (const char *)(request["payload"] | lastPayload.c_str());
    String outer, inner;
    if (!parsePayload(payload, outer, inner)) return errorJson("Invalid TP1 payload.");

    Verdict verdict = verifyPayload(payload);
    signalOutcome(verdict);
    return verdictJson(verdict, outer);
  }

  return errorJson("Unknown command: " + cmd);
}

// ------------------------------------------------------------------ HTTP

static void setupWebServer() {
  server.on("/", HTTP_GET, []() {
    String page = String("<!doctype html><title>TriProof NFC Station</title>"
                         "<h1>TriProof NFC Station</h1>"
                         "<p>Device: ") + DEVICE_ID + " · firmware " + FIRMWARE_VERSION + "</p>"
                  "<p>Mode: " + STATION_MODE + " · context: " + STATION_CONTEXT + "</p>"
                  "<p>Wi-Fi: " + (WiFi.status() == WL_CONNECTED ? "connected" : "offline") + "</p>"
                  "<p>Last status: " + lastVerdict.status + "</p>";
    server.send(200, "text/html", page);
  });

  server.on("/api/ping", HTTP_GET, []() {
    sendJson(handleCommand("{\"cmd\":\"ping\"}"));
  });
  server.on("/api/status", HTTP_GET, []() {
    sendJson(handleCommand("{\"cmd\":\"status\"}"));
  });
  server.on("/api/read", HTTP_GET, []() {
    sendJson(handleCommand("{\"cmd\":\"read\"}"));
  });
  server.on("/api/write", HTTP_POST, []() {
    sendJson(handleCommand(server.arg("plain")));
  });
  server.on("/api/verify", HTTP_POST, []() {
    sendJson(handleCommand(server.arg("plain")));
  });

  server.onNotFound([]() { sendJson(errorJson("Not found"), 404); });
  server.begin();
}

static void connectWifi() {
  if (WiFi.status() == WL_CONNECTED) {
    if (!wifiReported) {
      wifiReported = true;
      Serial.println(String("{\"event\":\"wifi\",\"ip\":\"") + WiFi.localIP().toString() + "\"}");
    }
    return;
  }

  wifiReported = false;
  if (millis() - lastWifiAttemptMs < 5000) return;

  lastWifiAttemptMs = millis();
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
}

// ------------------------------------------------------------- Setup/loop

void setup() {
  Serial.begin(SERIAL_BAUD);
  delay(100);

  pinMode(LED_GREEN_PIN, OUTPUT);
  pinMode(LED_YELLOW_PIN, OUTPUT);
  pinMode(LED_RED_PIN, OUTPUT);
  pinMode(BUZZER_PIN, OUTPUT);
  setLed(LED_GREEN_PIN, false);
  setLed(LED_YELLOW_PIN, false);
  setLed(LED_RED_PIN, false);
  digitalWrite(BUZZER_PIN, BUZZER_ACTIVE_HIGH ? LOW : HIGH);

  Wire.begin(PN532_SDA_PIN, PN532_SCL_PIN);  // D2 / D1
  nfc.begin();

  uint32_t version = nfc.getFirmwareVersion();
  if (!version) {
    Serial.println("{\"event\":\"error\",\"message\":\"PN532 not found\"}");
  } else {
    nfc.SAMConfig();
    Serial.println(String("{\"event\":\"ready\",\"pn532_firmware\":") + String(version) + "}");
  }

  connectWifi();
  setupWebServer();
}

void loop() {
  updateSignals();
  server.handleClient();
  connectWifi();

  while (Serial.available()) {
    char c = (char)Serial.read();
    if (c == '\n') {
      String command = trimString(serialBuffer);
      serialBuffer = "";
      if (command.length() > 0) {
        String response = handleCommand(command);
        Serial.println(response);
      }
    } else if (serialBuffer.length() < 1024) {
      serialBuffer += c;
    }
  }

#if VERIFY_ON_TAP
  if (millis() - lastPollMs > 350) {
    lastPollMs = millis();
    CardInfo info = readCard();
    if (info.present && info.payload.length() > 0 && info.uid != lastUid) {
      lastUid = info.uid;
      lastPayload = info.payload;

      Verdict verdict = verifyPayload(info.payload);
      String outer, inner;
      parsePayload(info.payload, outer, inner);
      signalOutcome(verdict);

      JsonDocument event;
      event["event"] = "scan";
      event["uid"] = info.uid;
      event["payload"] = info.payload;
      event["status"] = verdict.status;
      event["led"] = verdict.led;
      event["affects_ownership"] = verdict.affectsOwnership;
      String line;
      serializeJson(event, line);
      Serial.println(line);
    } else if (!info.present && lastUid.length() > 0) {
      lastUid = "";
    }
  }
#endif

  delay(20);
}
