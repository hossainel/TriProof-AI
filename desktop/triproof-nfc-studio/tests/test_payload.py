"""Payload parsing and capacity tests."""

from __future__ import annotations

import pytest

from triproof_nfc_studio.payload import (
    NDEF_OVERHEAD_BYTES,
    PayloadError,
    decode_payload,
    encode_payload,
    fits_tag,
    hex_dump,
    metadata,
    normalize_outer_serial,
)

OUTER = "DHK04-M01-B01-000001|2026-11-20|2027-11-20"
INNER = "A" * 88
PAYLOAD = f"TP1:{OUTER}|{INNER}"


def test_decode_splits_at_last_pipe() -> None:
    parsed = decode_payload(PAYLOAD)

    assert parsed.outer_serial == OUTER
    assert parsed.inner_serial == INNER
    assert parsed.payload == PAYLOAD
    assert parsed.byte_length == len(PAYLOAD.encode("utf-8"))


def test_decode_keeps_dpp_digest_in_outer_serial() -> None:
    outer = OUTER + "|DPP:0123456789ABCDEF"
    parsed = decode_payload(f"TP1:{outer}|{INNER}")

    assert parsed.outer_serial == outer
    assert parsed.inner_serial == INNER


def test_decode_rejects_missing_prefix_or_signature() -> None:
    with pytest.raises(PayloadError):
        decode_payload(f"{OUTER}|{INNER}")
    with pytest.raises(PayloadError):
        decode_payload(f"TP1:{OUTER}|")
    with pytest.raises(PayloadError):
        decode_payload("TP1:|" + INNER)


def test_encode_accepts_outer_pasted_payload_and_tp1_inner() -> None:
    parsed = encode_payload(PAYLOAD, f"TP1:{INNER}")

    assert parsed.outer_serial == OUTER
    assert parsed.inner_serial == INNER


def test_normalize_outer_accepts_smart_url_and_payload() -> None:
    assert normalize_outer_serial(f"https://triproofai.xyz/v/{OUTER}") == OUTER
    assert normalize_outer_serial(PAYLOAD) == OUTER
    assert normalize_outer_serial(OUTER) == OUTER


def test_metadata_reports_tag_capacity_compatibility() -> None:
    info = metadata(PAYLOAD)

    assert info.byte_length == len(PAYLOAD)
    assert info.required_bytes == len(PAYLOAD) + NDEF_OVERHEAD_BYTES
    assert info.tag_compatibility["ntag215"] is True
    assert info.tag_compatibility["ntag216"] is True
    assert info.recommended_tag in {"ntag213", "ntag215", "ntag216", "none"}
    assert "DHK04" in info.hex_dump


def test_oversized_payload_fits_no_small_tag() -> None:
    oversized = "TP1:" + OUTER + "|" + ("B" * 900)
    info = metadata(oversized)

    assert info.tag_compatibility["ntag213"] is False
    assert info.tag_compatibility["ntag215"] is False
    assert info.tag_compatibility["ntag216"] is False
    assert info.recommended_tag == "none"
    assert fits_tag(oversized, "ntag216") is False


def test_fits_tag_is_case_insensitive() -> None:
    assert fits_tag(PAYLOAD, "NTAG215") is True
    assert fits_tag(PAYLOAD, "unknown") is False


def test_hex_dump_is_16_bytes_wide() -> None:
    dump = hex_dump("TP1:abcdefghijklmnopqrstuvwxyz")
    first = dump.splitlines()[0]

    assert first.startswith("0000  ")
    assert "54 50 31 3A" in first
