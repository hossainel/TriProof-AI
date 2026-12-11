"""Persisted (non-secret) studio settings."""

from __future__ import annotations

import json
import os
from dataclasses import asdict, dataclass, fields
from pathlib import Path
from typing import Any

APP_DIR_NAME = "triproof-nfc-studio"


def default_config_path() -> Path:
    """Return the per-user configuration path."""

    override = os.environ.get("TRIPROOF_NFC_STUDIO_CONFIG", "").strip()
    if override:
        return Path(override).expanduser()

    base = Path(os.environ.get("XDG_CONFIG_HOME", Path.home() / ".config"))
    return base / APP_DIR_NAME / "settings.json"


@dataclass
class StudioConfig:
    """Settings that are safe to persist on disk.

    Bearer tokens and IoT device keys are intentionally **not** persisted.
    """

    transport: str = "usb"
    serial_port: str = ""
    baudrate: int = 115200
    wifi_host: str = ""
    base_url: str = "https://triproofai.xyz"
    device_id: str = "desktop-nfc-studio"
    station_context: str = "qc_check"
    mode: str = "factory_station"

    @classmethod
    def load(cls, path: Path | None = None) -> StudioConfig:
        target = path or default_config_path()
        source = target if target.exists() else _bundled_settings_path()

        if not source.exists():
            return cls()

        try:
            raw = json.loads(source.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return cls()

        if not isinstance(raw, dict):
            return cls()

        allowed = {field.name for field in fields(cls)}
        values: dict[str, Any] = {}
        for key, value in raw.items():
            if key not in allowed:
                continue
            if key == "baudrate":
                if isinstance(value, int) and not isinstance(value, bool):
                    values[key] = value
            elif isinstance(value, str):
                values[key] = value

        return cls(**values)

    def save(self, path: Path | None = None) -> Path:
        target = path or default_config_path()
        target.parent.mkdir(parents=True, exist_ok=True)
        payload = json.dumps(asdict(self), indent=2, sort_keys=True)
        target.write_text(payload + "\n", encoding="utf-8")
        return target


def _bundled_settings_path() -> Path:
    """Return an optional repo-local ``settings.json`` template."""

    return Path(__file__).resolve().parent.parent / "settings.json"
