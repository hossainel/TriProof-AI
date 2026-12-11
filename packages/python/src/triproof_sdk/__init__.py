"""TriProof AI third-party SDK."""

from .client import (
    DEFAULT_BASE_URL,
    TP1_PREFIX,
    ParsedPayload,
    ScanActorType,
    TriProofClient,
    TriProofError,
    VerifyOnlineLog,
    VerifyOnlineParams,
    parse_payload,
    verify_webhook_signature,
)

__all__ = [
    "DEFAULT_BASE_URL",
    "TP1_PREFIX",
    "ParsedPayload",
    "ScanActorType",
    "TriProofClient",
    "TriProofError",
    "VerifyOnlineLog",
    "VerifyOnlineParams",
    "parse_payload",
    "verify_webhook_signature",
]

__version__ = "1.0.0"
