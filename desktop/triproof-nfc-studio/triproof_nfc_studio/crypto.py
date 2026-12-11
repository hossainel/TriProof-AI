"""Ed25519 verification and public-key discovery for TriProof payloads."""

from __future__ import annotations

import base64
import binascii
from dataclasses import dataclass, field

import requests
from nacl.exceptions import BadSignatureError
from nacl.signing import VerifyKey

DEFAULT_TIMEOUT = 10.0


class CryptoError(ValueError):
    """Raised when key material or signatures are malformed."""


def decode_base64(value: str, expected_bytes: int | None = None) -> bytes:
    """Decode standard or URL-safe Base64 with optional padding repair."""

    text = value.strip().replace("-", "+").replace("_", "/")
    if not text:
        raise CryptoError("The Base64 value is empty.")

    padding = "=" * (-len(text) % 4)
    try:
        raw = base64.b64decode(text + padding, validate=False)
    except (binascii.Error, ValueError) as exc:  # pragma: no cover - defensive
        raise CryptoError("The Base64 value is invalid.") from exc

    if expected_bytes is not None and len(raw) != expected_bytes:
        raise CryptoError(
            f"Expected {expected_bytes} bytes after Base64 decoding, got {len(raw)}."
        )

    return raw


def encode_base64(raw: bytes) -> str:
    """Encode bytes as standard Base64."""

    return base64.b64encode(raw).decode("ascii")


def verify_signature(outer_serial: str, inner_signature: str, public_key_b64: str) -> bool:
    """Verify a detached Base64 Ed25519 signature over the exact outer serial."""

    try:
        key = decode_base64(public_key_b64, 32)
        signature = decode_base64(inner_signature, 64)
    except CryptoError:
        return False

    try:
        VerifyKey(key).verify(outer_serial.encode("utf-8"), signature)
    except (BadSignatureError, ValueError):
        return False

    return True


def verify_with_key_ring(
    outer_serial: str,
    inner_signature: str,
    public_keys_b64: list[str],
) -> bool:
    """Return true when any key in the ring verifies the signature."""

    return any(
        verify_signature(outer_serial, inner_signature, key)
        for key in public_keys_b64
        if key.strip()
    )


@dataclass
class KeyRing:
    """Public keys fetched from ``/.well-known/triproof-key.json``."""

    keys: list[str] = field(default_factory=list)
    fingerprint: str = ""
    source: str = ""

    @classmethod
    def from_document(cls, document: dict, source: str = "") -> KeyRing:
        """Parse all known key aliases from a well-known document."""

        data = document.get("data", document)
        keys: list[str] = []

        def add(value: object) -> None:
            if isinstance(value, str) and value.strip() and value not in keys:
                keys.append(value.strip())

        for alias in ("public_key_base64", "public_key", "universal_public_key"):
            add(data.get(alias))

        for entry in data.get("key_ring", []) or []:
            if isinstance(entry, dict):
                add(entry.get("public_key_base64"))
                add(entry.get("public_key"))

        for group in ("active_keys", "verify_only_keys"):
            for entry in data.get(group, []) or []:
                if isinstance(entry, dict):
                    add(entry.get("public_key_base64"))
                    add(entry.get("public_key"))

        return cls(
            keys=keys,
            fingerprint=str(data.get("key_fingerprint", "")),
            source=source,
        )


def fetch_key_ring(base_url: str, timeout: float = DEFAULT_TIMEOUT) -> KeyRing:
    """Fetch the public key ring from a deployed TriProof site."""

    url = base_url.rstrip("/") + "/.well-known/triproof-key.json"
    response = requests.get(url, timeout=timeout)
    response.raise_for_status()
    return KeyRing.from_document(response.json(), source=url)
