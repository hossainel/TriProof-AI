"""Exact ``TP1:`` payload parsing and NTAG capacity rules.

The wire format is ``TP1:<outer_serial>|<inner_signature>``. The outer serial
itself contains ``|`` date separators and may carry a ``|DPP:...`` suffix, so
the payload is always split at the **last** ``|``.
"""

from __future__ import annotations

from dataclasses import dataclass

PREFIX = "TP1:"
NDEF_OVERHEAD_BYTES = 12

# Usable user-memory bytes (datasheet values).
TAG_CAPACITY: dict[str, int] = {
    "ntag213": 144,
    "ntag215": 504,
    "ntag216": 888,
}


class PayloadError(ValueError):
    """Raised when a payload or serial cannot be normalized."""


@dataclass(frozen=True)
class ParsedPayload:
    """A decoded TriProof NFC payload."""

    payload: str
    outer_serial: str
    inner_serial: str

    @property
    def byte_length(self) -> int:
        return len(self.payload.encode("utf-8"))


@dataclass(frozen=True)
class PayloadMetadata:
    """Capacity and encoding information for a payload."""

    payload: str
    byte_length: int
    required_bytes: int
    tag_compatibility: dict[str, bool]
    recommended_tag: str
    hex_dump: str


def normalize_outer_serial(value: str) -> str:
    """Return the canonical outer serial from a QR/URL/``TP1:`` value."""

    text = value.strip()
    if not text:
        raise PayloadError("The outer serial is empty.")

    if "://" in text:
        text = text.split("?", 1)[0].rstrip("/")
        text = text.rsplit("/", 1)[-1]

    text = text.lstrip("\ufeff")

    if text.startswith(PREFIX):
        # A complete payload was pasted into the outer field.
        try:
            return decode_payload(text).outer_serial
        except PayloadError:
            text = text[len(PREFIX) :]

    # A pasted payload without the prefix: drop a trailing Base64 signature.
    # DPP digests contain ':', so they are never mistaken for a signature.
    head, _, tail = text.rpartition("|")
    if head and len(tail) >= 32 and ":" not in tail:
        text = head

    return text.strip()


def decode_payload(payload: str) -> ParsedPayload:
    """Validate and split a ``TP1:`` payload at the last ``|``."""

    text = payload.strip().replace("\x00", "")
    if not text.startswith(PREFIX):
        raise PayloadError("The payload must start with TP1:.")

    body = text[len(PREFIX) :]
    separator = body.rfind("|")
    if separator <= 0 or separator == len(body) - 1:
        raise PayloadError("The payload must contain an outer serial and an inner signature.")

    outer = body[:separator].strip()
    inner = body[separator + 1 :].strip()
    if not outer or not inner:
        raise PayloadError("The payload must contain an outer serial and an inner signature.")

    return ParsedPayload(
        payload=f"{PREFIX}{outer}|{inner}",
        outer_serial=outer,
        inner_serial=inner,
    )


def encode_payload(outer_serial: str, inner_serial: str) -> ParsedPayload:
    """Build and validate a payload from separately scanned values."""

    outer = normalize_outer_serial(outer_serial)
    inner = inner_serial.strip()
    inner = inner.removeprefix(PREFIX)
    if not outer or not inner:
        raise PayloadError("Both the outer serial and inner signature are required.")

    return decode_payload(f"{PREFIX}{outer}|{inner}")


def metadata(payload: str) -> PayloadMetadata:
    """Return byte/capacity metadata using the same rules as the backend."""

    parsed = decode_payload(payload)
    required = parsed.byte_length + NDEF_OVERHEAD_BYTES
    compatibility = {
        tag: required <= capacity for tag, capacity in TAG_CAPACITY.items()
    }
    recommended = next(
        (tag for tag, fits in compatibility.items() if fits),
        "none",
    )

    return PayloadMetadata(
        payload=parsed.payload,
        byte_length=parsed.byte_length,
        required_bytes=required,
        tag_compatibility=compatibility,
        recommended_tag=recommended,
        hex_dump=hex_dump(parsed.payload),
    )


def fits_tag(payload: str, tag_type: str) -> bool:
    """Whether ``payload`` fits the given tag type (case-insensitive)."""

    capacity = TAG_CAPACITY.get(tag_type.strip().lower())
    if capacity is None:
        return False

    return len(payload.encode("utf-8")) + NDEF_OVERHEAD_BYTES <= capacity


def hex_dump(value: str, width: int = 16) -> str:
    """Render a 16-byte-wide hex/ASCII dump."""

    data = value.encode("utf-8")
    lines: list[str] = []
    for offset in range(0, len(data), width):
        chunk = data[offset : offset + width]
        hex_part = " ".join(f"{byte:02X}" for byte in chunk)
        ascii_part = "".join(chr(byte) if 32 <= byte <= 126 else "." for byte in chunk)
        lines.append(f"{offset:04X}  {hex_part:<47}  {ascii_part}")
    return "\n".join(lines)
