"""Ed25519 and key-ring tests."""

from __future__ import annotations

from nacl.signing import SigningKey

from triproof_nfc_studio.crypto import (
    KeyRing,
    decode_base64,
    encode_base64,
    verify_signature,
    verify_with_key_ring,
)

OUTER = "DHK04-M01-B01-000001|2026-11-20|2027-11-20"


def make_signed() -> tuple[str, str]:
    signing_key = SigningKey.generate()
    signature = signing_key.sign(OUTER.encode("utf-8")).signature
    return encode_base64(bytes(signing_key.verify_key)), encode_base64(signature)


def test_verify_signature_accepts_exact_outer() -> None:
    public_key, signature = make_signed()

    assert verify_signature(OUTER, signature, public_key) is True
    assert verify_signature(OUTER + "-tampered", signature, public_key) is False


def test_verify_signature_rejects_wrong_key_and_garbage() -> None:
    public_key, signature = make_signed()
    other_key, _ = make_signed()

    assert verify_signature(OUTER, signature, other_key) is False
    assert verify_signature(OUTER, "not-base64", public_key) is False
    assert verify_signature(OUTER, signature, "short") is False


def test_base64_accepts_urlsafe_without_padding() -> None:
    raw = b"\xfb\xff\x00" * 10
    standard = encode_base64(raw)
    urlsafe = standard.replace("+", "-").replace("/", "_").rstrip("=")

    assert decode_base64(urlsafe) == raw


def test_key_ring_reads_all_aliases_and_entries() -> None:
    document = {
        "data": {
            "public_key_base64": "primary",
            "universal_public_key": "universal",
            "key_fingerprint": "abcdef",
            "key_ring": [{"public_key_base64": "ring-1"}, {"public_key": "ring-2"}],
            "active_keys": [{"public_key_base64": "active-1"}],
            "verify_only_keys": [{"public_key": "retired-1"}],
        }
    }

    ring = KeyRing.from_document(document, source="test")

    assert ring.fingerprint == "abcdef"
    assert ring.source == "test"
    assert ring.keys == [
        "primary",
        "universal",
        "ring-1",
        "ring-2",
        "active-1",
        "retired-1",
    ]


def test_verify_with_key_ring_tries_every_key() -> None:
    public_key, signature = make_signed()

    assert verify_with_key_ring(OUTER, signature, ["invalid", public_key]) is True
    assert verify_with_key_ring(OUTER, signature, ["invalid", ""]) is False
