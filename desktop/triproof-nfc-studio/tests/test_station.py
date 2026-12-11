"""Station, transport and backend client tests (no hardware required)."""

from __future__ import annotations

from typing import Any

import pytest

from triproof_nfc_studio.crypto import KeyRing
from triproof_nfc_studio.payload import decode_payload
from triproof_nfc_studio.station import (
    BackendClient,
    NfcStation,
    StationError,
    describe_metadata,
    verify_local,
)
from triproof_nfc_studio.transports import TransportError, create_transport

OUTER = "DHK04-M01-B01-000001|2026-11-20|2027-11-20"
INNER = "A" * 88
PAYLOAD = f"TP1:{OUTER}|{INNER}"


class FakeTransport:
    def __init__(self, *, tag_type: str = "ntag215", capacity: int = 504) -> None:
        self.tag_type = tag_type
        self.capacity = capacity
        self.requests: list[dict[str, Any]] = []
        self.write_response: dict[str, Any] | None = None

    @property
    def label(self) -> str:
        return "fake"

    def close(self) -> None:
        return

    def request(self, command: dict[str, Any], timeout: float = 5.0) -> dict[str, Any]:
        self.requests.append(command)
        cmd = command.get("cmd")

        if cmd == "ping":
            return {"ok": True, "cmd": "ping", "firmware": "test"}
        if cmd == "status":
            return {
                "ok": True,
                "cmd": "status",
                "ready": True,
                "uid": "04AABBCC",
                "tag_type": self.tag_type,
                "capacity": self.capacity,
            }
        if cmd == "read":
            return {
                "ok": True,
                "cmd": "read",
                "uid": "04AABBCC",
                "tag_type": self.tag_type,
                "capacity": self.capacity,
                "payload": PAYLOAD,
                "bytes": len(PAYLOAD),
            }
        if cmd == "write":
            if self.write_response is not None:
                return self.write_response
            return {
                "ok": True,
                "cmd": "write",
                "uid": "04AABBCC",
                "tag_type": self.tag_type,
                "capacity": self.capacity,
                "payload": command.get("payload", ""),
                "verified": True,
            }

        return {"ok": False, "error": f"unknown command {cmd}"}


def test_read_parses_payload_and_tag() -> None:
    station = NfcStation(FakeTransport())
    card = station.read()

    assert card.uid == "04AABBCC"
    assert card.tag_type == "ntag215"
    assert card.capacity == 504
    assert card.parsed.outer_serial == OUTER
    assert card.parsed.inner_serial == INNER
    assert card.fits is True


def test_read_rejects_empty_payload() -> None:
    transport = FakeTransport()
    transport.request = lambda command, timeout=5.0: {"ok": True, "cmd": "read", "payload": ""}  # type: ignore[method-assign]
    station = NfcStation(transport)

    with pytest.raises(StationError):
        station.read()


def test_write_checks_capacity_before_writing() -> None:
    transport = FakeTransport(tag_type="ntag213", capacity=144)
    station = NfcStation(transport)

    with pytest.raises(StationError, match="NTAG215"):
        station.write(OUTER, INNER)

    assert all(request.get("cmd") != "write" for request in transport.requests)


def test_write_requires_a_tag() -> None:
    transport = FakeTransport(tag_type="unknown", capacity=0)
    station = NfcStation(transport)

    with pytest.raises(StationError, match="Place an NTAG"):
        station.write(OUTER, INNER)


def test_write_read_back_matches() -> None:
    transport = FakeTransport()
    station = NfcStation(transport)
    result = station.write(OUTER, INNER)

    assert result.payload == PAYLOAD
    assert result.read_back == PAYLOAD
    assert result.verified is True
    write_request = next(request for request in transport.requests if request.get("cmd") == "write")
    assert write_request["payload"] == PAYLOAD
    assert write_request["verify"] is True


def test_write_read_back_mismatch_is_flagged() -> None:
    transport = FakeTransport()
    transport.write_response = {
        "ok": True,
        "cmd": "write",
        "uid": "04AABBCC",
        "tag_type": "ntag215",
        "capacity": 504,
        "payload": "TP1:WRONG|SIGNATURE",
        "verified": True,
    }
    station = NfcStation(transport)

    result = station.write(OUTER, INNER)

    assert result.verified is False
    assert result.read_back == "TP1:WRONG|SIGNATURE"


def test_describe_metadata_mentions_ntag_capacity() -> None:
    summary = describe_metadata(PAYLOAD)

    assert "NTAG215=yes" in summary
    assert "recommended" in summary


def test_verify_local_uses_key_ring() -> None:
    # Sign the exact outer serial so the payload is genuinely verifiable.
    from nacl.signing import SigningKey

    from triproof_nfc_studio.crypto import encode_base64

    signing_key = SigningKey.generate()
    signature = encode_base64(signing_key.sign(OUTER.encode("utf-8")).signature)
    public_key = encode_base64(bytes(signing_key.verify_key))
    payload = f"TP1:{OUTER}|{signature}"

    assert verify_local(payload, KeyRing(keys=[public_key])) is True
    assert verify_local(payload, KeyRing(keys=[])) is False
    assert decode_payload(payload).inner_serial == signature


def test_backend_normalizes_base_url() -> None:
    assert BackendClient.normalize_base_url("triproofai.xyz") == "https://triproofai.xyz"
    assert BackendClient.normalize_base_url("https://example.com/api/v1/") == "https://example.com"
    with pytest.raises(StationError):
        BackendClient.normalize_base_url("   ")


def test_create_transport_validates_arguments() -> None:
    with pytest.raises(TransportError):
        create_transport("usb", serial_port="")
    with pytest.raises(TransportError):
        create_transport("carrier-pigeon")


def test_backend_fetch_payload(monkeypatch: pytest.MonkeyPatch) -> None:
    captured: dict[str, Any] = {}

    class Response:
        status_code = 200

        @staticmethod
        def json() -> dict[str, Any]:
            return {"success": True, "data": {"nfc": {"payload": PAYLOAD}}}

    def fake_get(url: str, headers: dict[str, str], timeout: float) -> Response:
        captured["url"] = url
        captured["headers"] = headers
        return Response()

    monkeypatch.setattr("triproof_nfc_studio.station.requests.get", fake_get)
    client = BackendClient("https://triproofai.xyz/api/v1")

    assert client.fetch_nfc_payload(OUTER, "token") == PAYLOAD
    assert captured["url"].startswith("https://triproofai.xyz/api/v1/serials/")
    assert captured["headers"]["Authorization"] == "Bearer token"


def test_backend_iot_verify(monkeypatch: pytest.MonkeyPatch) -> None:
    class Response:
        status_code = 200

        @staticmethod
        def json() -> dict[str, Any]:
            return {
                "ok": True,
                "status": "verified_clean",
                "led": "green",
                "beeps": 1,
                "serial": OUTER,
                "affects_ownership": False,
            }

    def fake_post(url: str, headers: dict[str, str], json: dict[str, Any], timeout: float) -> Response:
        assert url.endswith("/api/v1/iot/nfc-verify")
        assert headers["X-TriProof-Device-Key"] == "secret-key"
        assert json["mode"] == "factory_station"
        return Response()

    monkeypatch.setattr("triproof_nfc_studio.station.requests.post", fake_post)
    client = BackendClient("https://triproofai.xyz")

    verdict = client.iot_verify(PAYLOAD, "secret-key")

    assert verdict.ok is True
    assert verdict.status == "verified_clean"
    assert verdict.led == "green"
    assert verdict.affects_ownership is False
