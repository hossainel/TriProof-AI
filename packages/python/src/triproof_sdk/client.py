"""TriProof AI Python SDK for verification, NFC, pairing, provenance and webhooks."""

from __future__ import annotations

import base64
import hashlib
import hmac
import json
import re
import time
import urllib.parse
import uuid
from dataclasses import dataclass
from datetime import UTC
from typing import Any, Literal, TypedDict, cast

import requests
from nacl.exceptions import BadSignatureError
from nacl.signing import VerifyKey

TP1_PREFIX = "TP1:"
DEFAULT_BASE_URL = "https://triproofai.xyz"

ScanActorType = Literal[
    "factory_worker",
    "iot_station",
    "customer_guest",
    "customer_registered",
]
NfcStationMode = Literal["factory_station", "retail_kiosk"]

@dataclass(frozen=True)
class ParsedPayload:
    """A decoded ``TP1:<outer_serial>|<inner_signature>`` value."""

    payload: str
    outer_serial: str
    inner_serial: str
    byte_length: int


class VerifyOnlineLog(TypedDict, total=False):
    sync_uuid: str
    outer_serial: str
    inner_serial: str
    device_token: str
    scan_mode: str
    scan_actor_type: ScanActorType
    station_context: str
    scanned_at: str
    gps_lat: float
    gps_lng: float
    unit_hash: str
    factory_id: str
    machine_id: str
    batch_id: str
    prod_date: str
    exp_date: str
    offline_status: str
    offline_verdict: str
    scan_seq: int
    transfer_ticket: str


class VerifyOnlineParams(TypedDict, total=False):
    payload: str
    outer_serial: str
    inner_serial: str
    sync_uuid: str
    device_token: str
    scan_mode: str
    scan_actor_type: ScanActorType
    station_context: str
    scanned_at: str
    gps_lat: float
    gps_lng: float
    unit_hash: str
    transfer_ticket: str
    logs: list[VerifyOnlineLog]


class TriProofError(RuntimeError):
    """Raised for invalid payloads, API errors, authentication and transport failures."""

    def __init__(self, message: str, status: int = 0, body: Any = None) -> None:
        super().__init__(message)
        self.message = message
        self.status = status
        self.body = body


def parse_payload(raw: str) -> ParsedPayload:
    """Validate and split at the **last** ``|`` in a ``TP1:`` payload."""

    if not isinstance(raw, str):
        raise TriProofError("Payload must be a string.")

    value = raw.strip().replace("\x00", "")

    smart = re.search(r"/v/(.+)$", value)
    if smart:
        extracted = urllib.parse.unquote(smart.group(1))
        if extracted.startswith(TP1_PREFIX):
            value = extracted

    if not value.startswith(TP1_PREFIX):
        raise TriProofError("Payload must start with TP1:.")

    body = value[len(TP1_PREFIX) :]
    separator = body.rfind("|")
    if separator <= 0 or separator == len(body) - 1:
        raise TriProofError("Payload must contain outer serial and inner signature.")

    outer_serial = body[:separator].strip()
    inner_serial = body[separator + 1 :].strip()
    if not outer_serial or not inner_serial:
        raise TriProofError("Payload components cannot be empty.")

    payload = f"{TP1_PREFIX}{outer_serial}|{inner_serial}"
    return ParsedPayload(
        payload=payload,
        outer_serial=outer_serial,
        inner_serial=inner_serial,
        byte_length=len(payload.encode("utf-8")),
    )


def verify_webhook_signature(raw_body: str | bytes, signature_header: str, secret: str) -> bool:
    """Constant-time HMAC-SHA256 check for ``X-TriProof-Signature: sha256=<hex>``."""

    if isinstance(raw_body, str):
        body = raw_body.encode("utf-8")
    elif isinstance(raw_body, bytes):
        body = raw_body
    else:
        return False

    if not isinstance(signature_header, str) or secret == "":
        return False

    received = signature_header.strip().removeprefix("sha256=").strip().lower()
    if re.fullmatch(r"[a-f0-9]{64}", received) is None:
        return False

    expected = hmac.new(secret.encode("utf-8"), body, hashlib.sha256).hexdigest()
    return hmac.compare_digest(received, expected)


def _decode_base64(value: str, expected_length: int | None = None) -> bytes:
    text = value.strip().replace("\x00", "").replace("-", "+").replace("_", "/")
    if not text:
        raise ValueError("Empty Base64 value.")
    padded = text + "=" * (-len(text) % 4)
    raw = base64.b64decode(padded.encode("ascii"), validate=True)
    if not raw or (expected_length is not None and len(raw) != expected_length):
        raise ValueError("Invalid Base64 length.")
    return raw


def _key_version_of(outer_serial: str) -> str:
    match = re.match(r"^(K\d{2})-", outer_serial.strip(), flags=re.IGNORECASE)
    return match.group(1).upper() if match else "K00"


def _verify_ed25519(message: str, inner_signature: str, public_key_base64: str) -> bool:
    try:
        key = VerifyKey(_decode_base64(public_key_base64, 32))
        key.verify(message.encode("utf-8"), _decode_base64(inner_signature, 64))
    except (BadSignatureError, ValueError, TypeError, UnicodeEncodeError):
        return False
    return True


def _normalize_base_url(value: str) -> str:
    url = value.strip().rstrip("/") or DEFAULT_BASE_URL
    if not re.match(r"^https?://", url, flags=re.IGNORECASE):
        url = f"https://{url}"
    if url.endswith("/api/v1"):
        url = url[: -len("/api/v1")]
    elif url.endswith("/api"):
        url = url[: -len("/api")]
    return url.rstrip("/")


class TriProofClient:
    """Synchronous client matching TriProof AI's live `/api/v1` + webhook contracts."""

    def __init__(
        self,
        base_url: str = DEFAULT_BASE_URL,
        *,
        token: str | None = None,
        api_key: str | None = None,
        iot_device_key: str | None = None,
        timeout: float = 15.0,
        key_ring_ttl_seconds: int = 300,
        session: Any = None,
    ) -> None:
        self.base_url = _normalize_base_url(base_url)
        self.token = token
        self.api_key = api_key
        self.iot_device_key = iot_device_key or api_key
        self.timeout = timeout
        self.key_ring_ttl_seconds = key_ring_ttl_seconds
        self._session: Any = session or requests.Session()
        self._key_ring_cache: tuple[float, dict[str, Any]] | None = None

    @staticmethod
    def parse_payload(raw: str) -> ParsedPayload:
        return parse_payload(raw)

    def health(self) -> dict[str, Any]:
        return self._request("GET", "/api/v1/health")

    def fetch_public_key_ring(self) -> dict[str, Any]:
        if self._key_ring_cache and self._key_ring_cache[0] > time.monotonic():
            return self._key_ring_cache[1]

        envelope = self._request("GET", "/.well-known/triproof-key.json")
        ring: dict[str, Any] = envelope.get("data", envelope) if isinstance(envelope.get("data"), dict) else envelope
        self._key_ring_cache = (time.monotonic() + self.key_ring_ttl_seconds, ring)
        return ring

    def verify_offline(self, raw: str, public_key_base64: str | None = None) -> bool:
        parsed = parse_payload(raw)

        if public_key_base64:
            candidates = [("K00", public_key_base64.strip())]
            wanted = _key_version_of(parsed.outer_serial)
            candidates[0] = (wanted, public_key_base64.strip())
        else:
            candidates = _collect_keys(self.fetch_public_key_ring())
            wanted = _key_version_of(parsed.outer_serial)
            # Select matching KNN keys, retaining K00 as fallback; never try unrelated versions.
            allowed_versions = {wanted, "K00"}
            candidates = [candidate for candidate in candidates if candidate[0].upper() in allowed_versions]

        return any(
            _verify_ed25519(parsed.outer_serial, parsed.inner_serial, public_key)
            for _key_version, public_key in candidates
        )

    def verify_online(self, params: VerifyOnlineParams | None = None, **overrides: Any) -> dict[str, Any]:
        """Submit verification. Factory scans are ownership-neutral; customer scans follow backend claim rules."""

        values: dict[str, Any] = dict(params or {})
        values.update(overrides)

        logs: list[VerifyOnlineLog]

        if values.get("logs") is not None:
            logs = list(values["logs"])
        else:
            outer_serial = str(values.get("outer_serial") or "").strip()
            inner_serial = str(values.get("inner_serial") or "").strip()
            if values.get("payload"):
                parsed = parse_payload(str(values["payload"]))
                outer_serial = outer_serial or parsed.outer_serial
                inner_serial = inner_serial or parsed.inner_serial
            if not outer_serial:
                raise TriProofError("outer_serial or payload is required.")
            if not inner_serial:
                raise TriProofError("inner_serial or payload is required.")

            raw_log: dict[str, Any] = {
                "sync_uuid": values.get("sync_uuid") or str(uuid.uuid4()),
                "outer_serial": outer_serial,
                "inner_serial": inner_serial,
                "device_token": values.get("device_token") or f"triproof-sdk-{uuid.uuid4()}",
                "scan_mode": values.get("scan_mode") or "online_live",
                "scan_actor_type": values.get("scan_actor_type") or "customer_guest",
                "station_context": values.get("station_context"),
                "scanned_at": values.get("scanned_at") or _iso_now(),
                "gps_lat": values.get("gps_lat"),
                "gps_lng": values.get("gps_lng"),
                "unit_hash": values.get("unit_hash"),
                "transfer_ticket": values.get("transfer_ticket"),
            }
            logs = [cast(VerifyOnlineLog, {key: value for key, value in raw_log.items() if value is not None})]

        return self._request("POST", "/api/v1/verify/online-crosscheck", {"logs": logs})

    def verify_nfc_station(
        self,
        payload: str,
        *,
        device_id: str = "triproof-python-sdk",
        mode: NfcStationMode = "factory_station",
        station_context: str = "qc_check",
        device_key: str | None = None,
    ) -> dict[str, Any]:
        headers: dict[str, str] = {}
        key = device_key or self.iot_device_key
        if key:
            headers["X-TriProof-Device-Key"] = key
            headers["X-TriProof-Api-Key"] = key

        return self._request(
            "POST",
            "/api/v1/iot/nfc-verify",
            {
                "payload": payload,
                "device_id": device_id,
                "mode": mode,
                "station_context": station_context,
            },
            headers,
        )

    def pair_labels(
        self,
        outer_serial: str | None = None,
        inner_serial: str | None = None,
        *,
        payload: str | None = None,
        station_id: str = "labeling",
    ) -> dict[str, Any]:
        outer = (outer_serial or "").strip()
        inner = (inner_serial or "").strip()
        if payload:
            parsed = parse_payload(payload)
            outer = outer or parsed.outer_serial
            inner = inner or parsed.inner_serial
        if not outer or not inner:
            raise TriProofError("outer_serial + inner_serial or payload is required.")

        return self._request(
            "POST",
            "/api/v1/factory/pair-labels",
            {"outer_serial": outer, "inner_serial": inner, "station_id": station_id},
        )

    def get_passport(self, serial: str) -> dict[str, Any]:
        if not serial.strip():
            raise TriProofError("serial is required.")

        response = self._request(
            "POST",
            "/api/v1/mcp",
            {
                "jsonrpc": "2.0",
                "id": str(uuid.uuid4()),
                "method": "tools/call",
                "params": {"name": "product_passport", "arguments": {"payload_or_serial": serial.strip()}},
            },
        )
        if response.get("error"):
            error = response["error"]
            message = error.get("message", "MCP error.") if isinstance(error, dict) else str(error)
            raise TriProofError(message, body=error)

        result = response.get("result") or {}
        if not isinstance(result, dict):
            raise TriProofError("Product passport response was invalid.", body=response)
        if result.get("isError"):
            content = result.get("content") or []
            message = content[0].get("text", "Product passport tool failed.") if content and isinstance(content[0], dict) else "Product passport tool failed."
            raise TriProofError(message, body=result)

        content = result.get("content") or []
        text = next((item.get("text", "") for item in content if isinstance(item, dict) and item.get("type") == "text"), "{}")
        try:
            return json.loads(text or "{}")
        except ValueError as exc:
            raise TriProofError("Product passport response was not JSON.", body=text) from exc

    def _request(
        self,
        method: str,
        path: str,
        body: dict[str, Any] | None = None,
        extra_headers: dict[str, str] | None = None,
    ) -> dict[str, Any]:
        headers = {"Accept": "application/json", **(extra_headers or {})}
        if body is not None:
            headers["Content-Type"] = "application/json; charset=UTF-8"
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        if self.api_key:
            headers.setdefault("X-TriProof-Api-Key", self.api_key)

        try:
            response = self._session.request(method, self.base_url + path, json=body, headers=headers, timeout=self.timeout)
        except requests.RequestException as exc:
            raise TriProofError(str(exc)) from exc

        try:
            data: Any = response.json()
        except ValueError:
            data = response.text

        if response.status_code >= 400:
            message = f"TriProof API error HTTP {response.status_code}"
            if isinstance(data, dict):
                error = data.get("error")
                if isinstance(error, dict) and isinstance(error.get("message"), str):
                    message = error["message"]
                elif isinstance(data.get("message"), str):
                    message = data["message"]
            raise TriProofError(message, response.status_code, data)

        return data if isinstance(data, dict) else {"value": data}


def _iso_now() -> str:
    from datetime import datetime

    return datetime.now(UTC).isoformat()


def _collect_keys(ring: dict[str, Any]) -> list[tuple[str, str]]:
    candidates: list[tuple[str, str]] = []
    seen: set[tuple[str, str]] = set()

    def add(public_key: object, key_version: str = "K00") -> None:
        if not isinstance(public_key, str) or public_key.strip() == "":
            return
        pair = (key_version.upper(), public_key.strip())
        if pair in seen:
            return
        seen.add(pair)
        candidates.append(pair)

    add(ring.get("public_key_base64"), "K00")
    add(ring.get("public_key"), "K00")
    add(ring.get("universal_public_key"), "K00")

    for group in ("key_ring", "active_keys", "verify_only_keys"):
        entries = ring.get(group) or []
        if not isinstance(entries, list):
            continue
        for entry in entries:
            if not isinstance(entry, dict):
                continue
            version = entry.get("key_version", "K00")
            version_str = version.upper() if isinstance(version, str) else "K00"
            add(entry.get("public_key_base64") or entry.get("public_key"), version_str)

    return candidates
