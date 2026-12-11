from __future__ import annotations

import base64
import hashlib
import hmac
import json
from typing import Any

import pytest
from nacl.encoding import Base64Encoder
from nacl.signing import SigningKey

from triproof_sdk import (
    TriProofClient,
    TriProofError,
    parse_payload,
    verify_webhook_signature,
)

OUTER = "K00-DHK04-M01-B01-000001|2026-12-11|2027-12-11"
INNER = "A" * 88
PAYLOAD = f"TP1:{OUTER}|{INNER}"


def test_parse_payload_last_pipe_dpp_and_smart_url() -> None:
    dpp_outer = OUTER + "|DPP:0123ABCD"
    parsed = parse_payload(f"TP1:{dpp_outer}|{INNER}")

    assert parsed.outer_serial == dpp_outer
    assert parsed.inner_serial == INNER
    assert parsed.payload == f"TP1:{dpp_outer}|{INNER}"
    assert parsed.byte_length == len(parsed.payload.encode())

    wrapped = parse_payload("https://triproofai.xyz/v/" + PAYLOAD.replace("|", "%7C").replace(":", "%3A").replace(" ", "%20"))
    assert wrapped.payload == PAYLOAD


def test_parse_payload_rejects_malformed_values() -> None:
    for value in ("", INNER, "TP1:SERIAL", "TP1:|" + INNER, "TP1:SERIAL|", f"TP1:{OUTER}|"):
        with pytest.raises(TriProofError):
            parse_payload(value)

    # Outer legacy serials themselves contain pipes; a complete TP1 needs the last inner separator.
    assert parse_payload(f"TP1:DHK04-M01-B01-000001|{INNER}").inner_serial == INNER


def test_verify_offline_real_ed25519() -> None:
    signing_key = SigningKey.generate()
    public_key = Base64Encoder.encode(signing_key.verify_key.encode()).decode("ascii")
    inner = Base64Encoder.encode(signing_key.sign(OUTER.encode("utf-8")).signature).decode("ascii")
    payload = f"TP1:{OUTER}|{inner}"
    client = TriProofClient()

    assert client.verify_offline(payload, public_key) is True
    assert client.verify_offline(payload.replace("DHK04", "DHK05"), public_key) is False


def test_verify_offline_key_ring_matching_version_and_cache() -> None:
    signing_key = SigningKey.generate()
    public_key = Base64Encoder.encode(signing_key.verify_key.encode()).decode("ascii")
    inner = Base64Encoder.encode(signing_key.sign(OUTER.encode("utf-8")).signature).decode("ascii")
    payload = f"TP1:{OUTER}|{inner}"

    session = FakeSession([json_response({"success": True, "data": {"key_ring": [{"key_version": "K00", "public_key_base64": public_key, "status": "active"}]}})])
    client = TriProofClient(session=session)

    assert client.verify_offline(payload) is True
    assert client.fetch_public_key_ring()["key_ring"][0]["key_version"] == "K00"
    assert session.requests == [("GET", "https://triproofai.xyz/.well-known/triproof-key.json", None)]


def test_online_nfc_pairing_and_passport_routes() -> None:
    responses = [
        json_response({"success": True, "data": {"status": "ok"}}),  # health when called separately
    ]
    session = FakeSession([
        json_response({"success": True, "data": {"results": []}}),
        json_response({"ok": True, "status": "verified_clean", "led": "green", "beeps": 1, "serial": OUTER, "affects_ownership": False}),
        json_response({"success": True, "data": {"matched": True, "affects_ownership": False}}),
        json_response({"jsonrpc": "2.0", "id": 1, "result": {"isError": False, "content": [{"type": "text", "text": json.dumps({"found": True, "outer_serial": OUTER})}]}}),
    ])
    client = TriProofClient(base_url="https://triproofai.xyz/api/v1", token="jwt", api_key="mcp-key", iot_device_key="iot-key", session=session)

    client.verify_online({"payload": PAYLOAD, "scan_actor_type": "factory_worker", "station_context": "qc_check"})
    client.verify_nfc_station(PAYLOAD, device_id="nodemcu-01", mode="factory_station")
    client.pair_labels(payload=PAYLOAD, station_id="labeling")
    passport = client.get_passport(OUTER)
    assert passport["found"] is True

    crosscheck = session.requests[0]
    assert crosscheck[0] == "POST"
    assert crosscheck[1].endswith("/api/v1/verify/online-crosscheck")
    # Inspect captured body retained by FakeSession.
    captured = session.json_requests[0]
    log = captured["logs"][0]
    assert log["outer_serial"] == OUTER
    assert log["inner_serial"] == INNER
    assert log["scan_actor_type"] == "factory_worker"
    assert log["station_context"] == "qc_check"

    iot = session.json_requests[1]
    assert iot["mode"] == "factory_station"
    assert iot["device_id"] == "nodemcu-01"
    assert iot.get("affects_ownership") is not True
    assert session.header_requests[1]["X-TriProof-Device-Key"] == "iot-key"
    assert session.header_requests[1]["X-TriProof-Api-Key"] == "iot-key"
    assert session.header_requests[1]["Authorization"] == "Bearer jwt"

    pair = session.json_requests[2]
    assert pair == {"outer_serial": OUTER, "inner_serial": INNER, "station_id": "labeling"}

    mcp = session.json_requests[3]
    assert mcp["method"] == "tools/call"
    assert mcp["params"]["name"] == "product_passport"
    assert mcp["params"]["arguments"] == {"payload_or_serial": OUTER}
    _ = responses


def test_health() -> None:
    session = FakeSession([json_response({"success": True, "data": {"status": "ok"}})])
    assert TriProofClient(session=session).health()["success"] is True
    assert session.requests[0] == ("GET", "https://triproofai.xyz/api/v1/health", None)


def test_versioned_key_selection_uses_requested_and_k00_only() -> None:
    test_outer = OUTER.replace("K00-", "K05-", 1)

    def key_material() -> tuple[SigningKey, str]:
        signing_key = SigningKey.generate()
        return signing_key, Base64Encoder.encode(signing_key.verify_key.encode()).decode("ascii")

    def client_for(key_version: str, public_key: str) -> TriProofClient:
        session = FakeSession([json_response({"data": {"key_ring": [{"key_version": key_version, "public_key_base64": public_key}]}})])
        return TriProofClient(session=session)

    def signed_by(key: SigningKey) -> str:
        inner = Base64Encoder.encode(key.sign(test_outer.encode("utf-8")).signature).decode("ascii")
        return f"TP1:{test_outer}|{inner}"

    requested_key, requested_public = key_material()
    k00_key, k00_public = key_material()
    unrelated_key, unrelated_public = key_material()

    assert client_for("K05", requested_public).verify_offline(signed_by(requested_key)) is True
    assert client_for("K00", k00_public).verify_offline(signed_by(k00_key)) is True  # K00 fallback
    assert client_for("K01", unrelated_public).verify_offline(signed_by(unrelated_key)) is False


def test_webhook_hmac_sha256_constant_time() -> None:
    raw_body = '{"event":"clone_detected","context":{"batch_id":"B01","summary_bn":"ক্লোন"}}'
    secret = "webhook-test-secret"
    digest = hmac.new(secret.encode(), raw_body.encode(), hashlib.sha256).hexdigest()

    assert verify_webhook_signature(raw_body, f"sha256={digest}", secret) is True
    assert verify_webhook_signature(raw_body + " ", f"sha256={digest}", secret) is False
    assert verify_webhook_signature(raw_body, digest, secret) is True
    assert verify_webhook_signature(raw_body, f"sha256={'0' * 64}", secret) is False
    # Bytes path uses exact raw bytes. Re-encoding a mutated string changes HMAC.
    byte_digest = hmac.new(secret.encode(), raw_body.encode(), hashlib.sha256).hexdigest()
    assert verify_webhook_signature(raw_body.encode(), f"sha256={byte_digest}", secret) is True
    assert verify_webhook_signature(raw_body.encode() + b" ", f"sha256={byte_digest}", secret) is False


class FakeResponse:
    def __init__(self, payload: dict[str, Any], status_code: int = 200) -> None:
        self._payload = payload
        self.status_code = status_code
        self.text = json.dumps(payload)

    def json(self) -> dict[str, Any]:
        return self._payload


def json_response(payload: dict[str, Any]) -> FakeResponse:
    return FakeResponse(payload)


class FakeSession:
    def __init__(self, responses: list[FakeResponse]) -> None:
        self.responses = responses
        self.requests: list[tuple[str, str, Any]] = []
        self.json_requests: list[Any] = []
        self.header_requests: list[dict[str, str]] = []

    def request(self, method: str, url: str, **kwargs: Any) -> FakeResponse:
        body = kwargs.get("json")
        self.requests.append((method, url, body if body is None else list(body.keys())))
        self.json_requests.append(body)
        headers = kwargs.get("headers", {})
        self.header_requests.append(headers)
        if not self.responses:
            raise AssertionError("No fake response queued.")
        return self.responses.pop(0)


def test_base64_helpers_available() -> None:
    # Ensure no hidden Base64 normalization bug in test helper construction.
    key = SigningKey.generate()
    assert base64.b64decode(Base64Encoder.encode(key.verify_key.encode())).__len__() == 32
