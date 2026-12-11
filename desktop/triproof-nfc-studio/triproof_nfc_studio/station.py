"""High-level station and backend operations for the desktop studio."""

from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any
from urllib.parse import quote

import requests

from .crypto import KeyRing, fetch_key_ring, verify_with_key_ring
from .payload import (
    NDEF_OVERHEAD_BYTES,
    TAG_CAPACITY,
    ParsedPayload,
    PayloadError,
    decode_payload,
    encode_payload,
    metadata,
)
from .transports import Transport, TransportError


class StationError(RuntimeError):
    """Raised for station-side failures and capacity violations."""


@dataclass(frozen=True)
class CardRead:
    """Result of reading one NFC card."""

    uid: str
    tag_type: str
    capacity: int
    payload: str
    parsed: ParsedPayload
    bytes_used: int
    raw: dict[str, Any] = field(default_factory=dict)

    @property
    def fits(self) -> bool:
        return self.bytes_used + NDEF_OVERHEAD_BYTES <= self.capacity


@dataclass(frozen=True)
class WriteResult:
    """Result of a write plus read-back verification."""

    uid: str
    tag_type: str
    capacity: int
    payload: str
    read_back: str
    verified: bool
    raw: dict[str, Any] = field(default_factory=dict)


@dataclass(frozen=True)
class BackendVerdict:
    """Compact verdict returned by ``/api/v1/iot/nfc-verify``."""

    ok: bool
    status: str
    led: str
    beeps: int
    serial: str
    affects_ownership: bool


class NfcStation:
    """A NodeMCU + PN532 reader/writer over USB or Wi-Fi."""

    def __init__(self, transport: Transport) -> None:
        self.transport = transport

    @property
    def label(self) -> str:
        return self.transport.label

    def close(self) -> None:
        self.transport.close()

    def ping(self) -> dict[str, Any]:
        response = self.transport.request({"cmd": "ping"}, timeout=3.0)
        if response.get("ok") is False:
            raise StationError(str(response.get("error", "The station did not answer.")))
        return response

    def status(self) -> dict[str, Any]:
        response = self.transport.request({"cmd": "status"})
        if response.get("ok") is False:
            raise StationError(str(response.get("error", "The station is not ready.")))
        return response

    def read(self) -> CardRead:
        response = self.transport.request({"cmd": "read"})
        if response.get("ok") is False:
            raise StationError(str(response.get("error", "No readable NFC card.")))

        payload = str(response.get("payload", "")).strip()
        if not payload:
            raise StationError("The card does not contain a TP1 payload.")

        try:
            parsed = decode_payload(payload)
        except PayloadError as exc:
            raise StationError(str(exc)) from exc

        tag_type = str(response.get("tag_type", "unknown")).lower()
        capacity = int(response.get("capacity", TAG_CAPACITY.get(tag_type, 0)) or 0)
        bytes_used = int(response.get("bytes", len(payload.encode("utf-8"))) or 0)
        uid = str(response.get("uid", "")).upper()

        return CardRead(
            uid=uid,
            tag_type=tag_type,
            capacity=capacity,
            payload=parsed.payload,
            parsed=parsed,
            bytes_used=bytes_used,
            raw=response,
        )

    def write(self, outer_serial: str, inner_signature: str) -> WriteResult:
        parsed = encode_payload(outer_serial, inner_signature)

        # Ask the station what tag is present before writing anything.
        status = self.status()
        tag_type = str(status.get("tag_type", "unknown")).lower()
        capacity = int(status.get("capacity", TAG_CAPACITY.get(tag_type, 0)) or 0)
        uid = str(status.get("uid", "")).upper()

        if capacity <= 0:
            raise StationError("Place an NTAG213/215/216 card on the reader first.")

        required = len(parsed.payload.encode("utf-8")) + NDEF_OVERHEAD_BYTES
        if required > capacity:
            raise StationError(
                f"Payload needs {required} bytes but the {tag_type or 'tag'} only has "
                f"{capacity} usable bytes. Use NTAG215 or NTAG216."
            )

        response = self.transport.request(
            {"cmd": "write", "payload": parsed.payload, "verify": True},
            timeout=15.0,
        )
        if response.get("ok") is False:
            raise StationError(str(response.get("error", "The card write failed.")))

        read_back = str(response.get("payload", "")).strip()
        verified = response.get("verified")
        if verified is None:
            verified = read_back == parsed.payload

        return WriteResult(
            uid=str(response.get("uid", uid)).upper(),
            tag_type=str(response.get("tag_type", tag_type)).lower(),
            capacity=int(response.get("capacity", capacity) or capacity),
            payload=parsed.payload,
            read_back=read_back,
            verified=bool(verified) and read_back == parsed.payload,
            raw=response,
        )


class BackendClient:
    """TriProof backend calls used by the studio."""

    def __init__(self, base_url: str, timeout: float = 15.0) -> None:
        self.base_url = self.normalize_base_url(base_url)
        self.timeout = timeout

    @staticmethod
    def normalize_base_url(value: str) -> str:
        text = value.strip().rstrip("/")
        if not text:
            raise StationError("Enter the TriProof website URL.")
        if "://" not in text:
            text = f"https://{text}"
        for suffix in ("/api/v1", "/api"):
            text = text.removesuffix(suffix)
        return text.rstrip("/")

    def fetch_nfc_payload(self, outer_serial: str, token: str) -> str:
        """Fetch the exact payload from ``GET /api/v1/serials/{serial}/nfc-payload``."""

        if not token.strip():
            raise StationError("A bearer token is required to fetch payloads.")

        serial = outer_serial.strip()
        url = f"{self.base_url}/api/v1/serials/{quote(serial, safe='')}/nfc-payload"
        response = requests.get(
            url,
            headers={
                "Accept": "application/json",
                "Authorization": f"Bearer {token.strip()}",
            },
            timeout=self.timeout,
        )
        if response.status_code == 401 or response.status_code == 403:
            raise StationError("The backend rejected this token for that serial.")
        if response.status_code == 404:
            raise StationError("The serial was not found in the registry.")
        if response.status_code >= 400:
            raise StationError(f"Backend error HTTP {response.status_code}.")

        try:
            body = response.json()
        except ValueError as exc:
            raise StationError("The backend returned an unreadable response.") from exc

        payload = (((body.get("data") or {}).get("nfc") or {}).get("payload"))
        if not isinstance(payload, str) or not payload.startswith("TP1:"):
            raise StationError("The backend response did not contain a TP1 payload.")

        return payload

    def key_ring(self) -> KeyRing:
        try:
            return fetch_key_ring(self.base_url, timeout=self.timeout)
        except requests.RequestException as exc:
            raise StationError(f"Cannot fetch the trust key ring: {exc}") from exc

    def iot_verify(
        self,
        payload: str,
        device_key: str,
        *,
        device_id: str = "desktop-nfc-studio",
        mode: str = "factory_station",
        station_context: str = "qc_check",
    ) -> BackendVerdict:
        """Run ``POST /api/v1/iot/nfc-verify`` with the device key."""

        if not device_key.strip():
            raise StationError("Set the IoT device key in Settings to use online verification.")

        response = requests.post(
            f"{self.base_url}/api/v1/iot/nfc-verify",
            headers={
                "Accept": "application/json",
                "X-TriProof-Device-Key": device_key.strip(),
            },
            json={
                "payload": payload,
                "device_id": device_id,
                "mode": mode,
                "station_context": station_context,
            },
            timeout=self.timeout,
        )

        try:
            body = response.json()
        except ValueError as exc:
            raise StationError("The verification endpoint returned invalid JSON.") from exc

        if response.status_code >= 400 and "status" not in body:
            raise StationError(f"Verification failed with HTTP {response.status_code}.")

        return BackendVerdict(
            ok=bool(body.get("ok")),
            status=str(body.get("status", "unknown")),
            led=str(body.get("led", "red")),
            beeps=int(body.get("beeps", 0)),
            serial=str(body.get("serial", "")),
            affects_ownership=bool(body.get("affects_ownership")),
        )


def verify_local(payload: str, key_ring: KeyRing) -> bool:
    """Verify the inner signature locally against the cached key ring."""

    parsed = decode_payload(payload)
    return verify_with_key_ring(parsed.outer_serial, parsed.inner_serial, key_ring.keys)


def describe_metadata(payload: str) -> str:
    """Human-readable capacity summary for the UI."""

    info = metadata(payload)
    compatible = ", ".join(
        f"{tag.upper()}={'yes' if fits else 'no'}"
        for tag, fits in info.tag_compatibility.items()
    )
    return (
        f"{info.byte_length} payload bytes + {NDEF_OVERHEAD_BYTES} NDEF overhead = "
        f"{info.required_bytes} required | {compatible} | recommended "
        f"{info.recommended_tag.upper()}"
    )


__all__ = [
    "BackendClient",
    "BackendVerdict",
    "CardRead",
    "NfcStation",
    "StationError",
    "TransportError",
    "WriteResult",
    "describe_metadata",
    "verify_local",
]
