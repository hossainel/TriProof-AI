"""Config persistence tests."""

from __future__ import annotations

from pathlib import Path

from triproof_nfc_studio.config import StudioConfig, default_config_path


def test_round_trip_config(tmp_path: Path) -> None:
    path = tmp_path / "config.json"
    config = StudioConfig(
        transport="wifi",
        wifi_host="192.168.1.50",
        base_url="https://triproofai.xyz",
        device_id="line-01",
        station_context="packing",
        mode="retail_kiosk",
    )

    saved = config.save(path)
    loaded = StudioConfig.load(saved)

    assert loaded.transport == "wifi"
    assert loaded.wifi_host == "192.168.1.50"
    assert loaded.device_id == "line-01"
    assert loaded.station_context == "packing"
    assert loaded.mode == "retail_kiosk"


def test_load_ignores_unknown_and_secret_keys(tmp_path: Path) -> None:
    path = tmp_path / "config.json"
    path.write_text(
        '{"token":"do-not-load","device_key":"do-not-load","transport":"usb","baudrate":"9600"}',
        encoding="utf-8",
    )

    loaded = StudioConfig.load(path)

    assert loaded.transport == "usb"
    assert loaded.baudrate == 115200  # invalid type is ignored
    assert not hasattr(loaded, "token")


def test_missing_or_corrupt_file_returns_defaults(tmp_path: Path) -> None:
    missing = StudioConfig.load(tmp_path / "missing.json")
    assert missing.base_url == "https://triproofai.xyz"

    corrupt = tmp_path / "corrupt.json"
    corrupt.write_text("not json", encoding="utf-8")
    assert StudioConfig.load(corrupt).transport == "usb"


def test_config_path_honors_environment(monkeypatch) -> None:
    monkeypatch.setenv("TRIPROOF_NFC_STUDIO_CONFIG", "/tmp/custom-studio.json")

    assert str(default_config_path()) == "/tmp/custom-studio.json"
