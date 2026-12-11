/*
 * TriProof NodeMCU + PN532 NFC card writer (v2.2)
 *
 * Writes an exact TP1:<outer>|<inner> NDEF text record to NTAG213/215/216
 * cards and verifies the result by reading the card back.
 *
 * Serial commands (115200 baud, one JSON object per line):
 *   {"cmd":"status"}
 *   {"cmd":"write","payload":"TP1:<outer>|<inner>"}
 *   {"cmd":"write"}                       // uses WRITER_PAYLOAD from config.h
 *   {"cmd":"read"}
 */

#include <Arduino.h>
#include <Wire.h>
#include <Adafruit_PN532.h>
#include <ArduinoJson.h>

#include "config.h"


#define WRITER_FIRMWARE_VERSION "2.2.0"

Adafruit_PN532 nfc(PN532_IRQ_PIN, PN532_RESET_PIN);

static String serialBuffer = "";
static String pendingPayload = String(WRITER_PAYLOAD);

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

static bool payloadParts(const String &raw, String &outer, String &inner) {
  String payload = trimString(raw);
  payload.replace("\0", "");
  if (!payload.startsWith("TP1:")) return false;

  String body = payload.substring(4);
  int separator = body.lastIndexOf('|');
  if (separator <= 0 || separator >= (int)body.length() - 1) return false;

  outer = trimString(body.substring(0, separator));
  inner = trimString(body.substring(separator + 1));
  return outer.length() > 0 && inner.length() > 0;
}

static bool tagCapacity(String &tagType, int &capacity) {
  uint8_t buffer[4];

  if (!nfc.ntag2xx_ReadPage(4, buffer)) return false;

  if (!nfc.ntag2xx_ReadPage(40, buffer)) {
    tagType = "ntag213";
    capacity = 144;
    return true;
  }
  if (!nfc.ntag2xx_ReadPage(129, buffer)) {
    tagType = "ntag215";
    capacity = 504;
#if WRITER_TAG_TYPE == 216
    return false;  // configured for NTAG216 only
#endif
    return true;
  }
  if (!nfc.ntag2xx_ReadPage(225, buffer)) {
    tagType = "ntag215";
    capacity = 504;
#if WRITER_TAG_TYPE == 216
    return false;
#endif
    return true;
  }

  tagType = "ntag216";
  capacity = 888;
#if WRITER_TAG_TYPE == 215 || WRITER_TAG_TYPE == 213
  return false;  // configured for a smaller tag only
#endif
  return true;
}

static String readCardPayload(String &uid, String &tagType, int &capacity) {
  uint8_t uidBytes[8];
  uint8_t uidLength = 0;

  if (!nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uidBytes, &uidLength, 800)) return "";
  uid = uidToHex(uidBytes, uidLength);

  if (!tagCapacity(tagType, capacity)) return "";

  uint8_t data[888];
  size_t length = 0;
  size_t maxPages = (size_t)(capacity / 4) < 222 ? (size_t)(capacity / 4) : 222;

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

  String payload;
  for (size_t i = 0; i + 2 < length; i++) {
    if (data[i] != 0x03) continue;
    size_t messageLength = data[i + 1];
    size_t messageStart = i + 2;
    if (messageLength == 0xFF && i + 4 <= length) {
      messageLength = ((size_t)data[i + 2] << 8) | data[i + 3];
      messageStart = i + 4;
    }
    if (messageStart + 2 >= length || messageLength < 6) continue;
    if (data[messageStart] != 0xD1 || data[messageStart + 1] != 0x01) continue;

    size_t recordLength = data[messageStart + 2];
    size_t recordStart = messageStart + 3;
    if (recordLength < 3 || data[recordStart] != 'T') continue;

    size_t languageLength = data[recordStart + 1] & 0x3F;
    size_t textStart = recordStart + 2 + languageLength;
    size_t textLength = recordLength - 1 - languageLength;
    if (textStart + textLength <= length) {
      payload = stringFromBytes(data + textStart, textLength);
    }
    break;
  }

  return trimString(payload);
}

static String jsonError(const String &message) {
  JsonDocument doc;
  doc["ok"] = false;
  doc["error"] = message;
  String output;
  serializeJson(doc, output);
  return output;
}

static String handleWrite(const String &payload, String &uid) {
  String outer, inner;
  if (!payloadParts(payload, outer, inner)) {
    return jsonError("Payload must be TP1:<outer>|<inner> (split at the last '|').");
  }

  String tagType;
  int capacity = 0;

  uint8_t uidBytes[8];
  uint8_t uidLength = 0;
  if (!nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uidBytes, &uidLength, 800)) {
    return jsonError("No NTAG card is on the reader.");
  }

  String currentUid;
  String readBefore = readCardPayload(currentUid, tagType, capacity);
  if (capacity <= 0) {
    return jsonError("Unsupported tag. Use an NTAG213, NTAG215 or NTAG216 card.");
  }
  uid = currentUid;

  size_t recordLength = payload.length() + 3;
  if (recordLength >= 255) return jsonError("Payload is too long for one NDEF record.");

  size_t total = 2 + recordLength + 1;
  if (total > (size_t)capacity) {
    return jsonError("Payload needs " + String(total) + " bytes but " + tagType +
                     " has only " + String(capacity) + " bytes. Use a larger tag.");
  }

  uint8_t tlv[512];
  tlv[0] = 0x03;
  tlv[1] = (uint8_t)recordLength;
  tlv[2] = 0xD1;
  tlv[3] = 0x01;
  tlv[4] = (uint8_t)recordLength;
  tlv[5] = 'T';
  tlv[6] = 0x02;
  tlv[7] = 'e';
  tlv[8] = 'n';
  memcpy(tlv + 9, payload.c_str(), payload.length());
  tlv[9 + payload.length()] = 0xFE;

  for (size_t offset = 0; offset < total;) {
    uint8_t block[4] = {0, 0, 0, 0};
    size_t count = total - offset < 4 ? total - offset : 4;
    memcpy(block, tlv + offset, count);
    uint8_t page = 4 + (offset / 4);
    if (!nfc.ntag2xx_WritePage(page, block)) {
      return jsonError("NFC write failed at page " + String(page));
    }
    offset += count;
  }

  String verifyUid, verifyTag;
  int verifyCapacity = 0;
  String readBack = readCardPayload(verifyUid, verifyTag, verifyCapacity);
  bool verified = readBack == trimString(payload);
  if (!verifyUid.isEmpty()) uid = verifyUid;

  JsonDocument doc;
  doc["ok"] = true;
  doc["cmd"] = "write";
  doc["uid"] = uid;
  doc["tag_type"] = tagType;
  doc["capacity"] = capacity;
  doc["payload"] = trimString(payload);
  doc["read_back"] = readBack;
  doc["verified"] = verified;
  String output;
  serializeJson(doc, output);
  return output;
}

static String handleCommand(const String &input) {
  JsonDocument request;
  if (deserializeJson(request, input)) return jsonError("Invalid JSON command.");

  String cmd = (const char *)(request["cmd"] | "");
  cmd.trim();

  if (cmd == "ping") {
    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "ping";
    doc["firmware"] = WRITER_FIRMWARE_VERSION;
    doc["device_id"] = DEVICE_ID;
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "status") {
    String uid, tagType;
    int capacity = 0;
    String payload = readCardPayload(uid, tagType, capacity);
    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "status";
    doc["uid"] = uid;
    doc["tag_type"] = tagType;
    doc["capacity"] = capacity;
    doc["payload"] = payload;
    doc["pending_payload"] = pendingPayload;
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "read") {
    String uid, tagType;
    int capacity = 0;
    String payload = readCardPayload(uid, tagType, capacity);
    if (payload.length() == 0) return jsonError("No readable TP1 card found.");

    JsonDocument doc;
    doc["ok"] = true;
    doc["cmd"] = "read";
    doc["uid"] = uid;
    doc["tag_type"] = tagType;
    doc["capacity"] = capacity;
    doc["payload"] = payload;
    doc["bytes"] = payload.length();
    String output;
    serializeJson(doc, output);
    return output;
  }

  if (cmd == "write") {
    String payload = trimString((const char *)(request["payload"] | pendingPayload.c_str()));
    String uid;
    return handleWrite(payload, uid);
  }

  return jsonError("Unknown command: " + cmd);
}

void setup() {
  Serial.begin(SERIAL_BAUD);
  pinMode(LED_GREEN_PIN, OUTPUT);
  pinMode(LED_YELLOW_PIN, OUTPUT);
  pinMode(LED_RED_PIN, OUTPUT);
  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(LED_GREEN_PIN, LOW);
  digitalWrite(LED_YELLOW_PIN, LOW);
  digitalWrite(LED_RED_PIN, LOW);
  digitalWrite(BUZZER_PIN, LOW);

  Wire.begin(PN532_SDA_PIN, PN532_SCL_PIN);  // D2 / D1
  nfc.begin();

  if (!nfc.getFirmwareVersion()) {
    Serial.println("{\"event\":\"error\",\"message\":\"PN532 not found\"}");
  } else {
    nfc.SAMConfig();
    Serial.println(String("{\"event\":\"ready\",\"firmware\":\"") + WRITER_FIRMWARE_VERSION +
                   "\",\"configured_tag\":" + String(WRITER_TAG_TYPE) + "}");
  }
}

void loop() {
  while (Serial.available()) {
    char c = (char)Serial.read();
    if (c == '\n') {
      String command = trimString(serialBuffer);
      serialBuffer = "";
      if (command.length() > 0) Serial.println(handleCommand(command));
    } else if (serialBuffer.length() < 1024) {
      serialBuffer += c;
    }
  }

  delay(20);
}
