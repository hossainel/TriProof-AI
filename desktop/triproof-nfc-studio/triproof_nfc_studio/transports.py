"""USB serial and Wi-Fi/IP transports for NodeMCU + PN532 stations.

Both transports speak the same small JSON protocol:

    request:  {"cmd": "read"}
    response: {"ok": true, "cmd": "read", "payload": "TP1:...", ...}

Over USB the messages are newline-delimited JSON at 115200 baud. Over Wi-Fi
the command name is the HTTP path (``POST /api/<cmd>``).
"""

from __future__ import annotations

import json
import time
from typing import Any, Protocol

import requests


class TransportError(RuntimeError):
    """Raised when the station cannot be reached or returns bad data."""


class Transport(Protocol):
    """Common station transport interface."""

    def request(self, command: dict[str, Any], timeout: float = 5.0) -> dict[str, Any]:
        ...

    def close(self) -> None:
        ...

    @property
    def label(self) -> str:
        ...


class SerialTransport:
    """Newline-delimited JSON over a USB serial port."""

    def __init__(self, port: str, baudrate: int = 115200, timeout: float = 3.0) -> None:
        self.port = port
        self.baudrate = baudrate
        self.timeout = timeout
        self._serial: Any = None

    @property
    def label(self) -> str:
        return f"USB {self.port} @ {self.baudrate}"

    def _ensure_open(self) -> Any:
        if self._serial is not None:
            return self._serial

        try:
            import serial  # pyright: ignore[reportMissingImports]
        except ImportError as exc:  # pragma: no cover - environment dependent
            raise TransportError("pyserial is not installed. Run pip install -r requirements.txt.") from exc

        try:
            self._serial = serial.Serial(
                self.port,
                self.baudrate,
                timeout=0.2,
                write_timeout=self.timeout,
            )
            time.sleep(1.8)  # NodeMCU resets when the serial port opens.
        except Exception as exc:  # pragma: no cover - hardware dependent
            raise TransportError(f"Cannot open {self.port}: {exc}") from exc

        return self._serial

    def request(self, command: dict[str, Any], timeout: float = 5.0) -> dict[str, Any]:
        serial_port = self._ensure_open()
        line = json.dumps(command, separators=(",", ":")) + "\n"

        try:
            serial_port.reset_input_buffer()
            serial_port.write(line.encode("utf-8"))
            serial_port.flush()
        except Exception as exc:  # pragma: no cover - hardware dependent
            raise TransportError(f"USB write failed: {exc}") from exc

        deadline = time.monotonic() + max(timeout, self.timeout)
        expected = command.get("cmd")

        while time.monotonic() < deadline:
            try:
                raw = serial_port.readline()
            except Exception as exc:  # pragma: no cover - hardware dependent
                raise TransportError(f"USB read failed: {exc}") from exc

            if not raw:
                continue

            text = raw.decode("utf-8", errors="replace").strip()
            if not text:
                continue

            try:
                payload = json.loads(text)
            except json.JSONDecodeError:
                continue

            if not isinstance(payload, dict):
                continue

            if "event" in payload and expected not in payload:
                continue

            if expected is None or payload.get("cmd") == expected or "ok" in payload:
                return payload

        raise TransportError("Timed out waiting for the station response.")

    def close(self) -> None:
        if self._serial is not None:
            try:
                self._serial.close()
            finally:
                self._serial = None


class WifiTransport:
    """HTTP JSON transport against the station's built-in web server."""

    def __init__(self, host: str, timeout: float = 5.0) -> None:
        host = host.strip().rstrip("/")
        if not host:
            raise TransportError("Enter the station IP address or host name.")
        if "://" not in host:
            host = f"http://{host}"
        self.base_url = host
        self.timeout = timeout

    @property
    def label(self) -> str:
        return f"Wi-Fi {self.base_url}"

    def request(self, command: dict[str, Any], timeout: float = 5.0) -> dict[str, Any]:
        cmd = str(command.get("cmd", "")).strip()
        if not cmd:
            raise TransportError("The station command is missing.")

        url = f"{self.base_url}/api/{cmd}"
        body = {key: value for key, value in command.items() if key != "cmd"}

        try:
            if cmd in {"ping", "status", "read"}:
                response = requests.get(url, params=body, timeout=max(timeout, self.timeout))
            else:
                response = requests.post(url, json=body, timeout=max(timeout, self.timeout))
        except requests.RequestException as exc:
            raise TransportError(f"Wi-Fi request failed: {exc}") from exc

        try:
            payload = response.json()
        except ValueError as exc:
            raise TransportError(
                f"Station returned HTTP {response.status_code} without JSON."
            ) from exc

        if not isinstance(payload, dict):
            raise TransportError("Station returned an unexpected JSON value.")

        return payload

    def close(self) -> None:
        return


def create_transport(
    mode: str,
    *,
    serial_port: str = "",
    wifi_host: str = "",
    baudrate: int = 115200,
    timeout: float = 5.0,
) -> Transport:
    """Create a transport from UI values."""

    normalized = mode.strip().lower()
    if normalized in {"usb", "serial"}:
        if not serial_port.strip():
            raise TransportError("Choose a USB serial port first.")
        return SerialTransport(serial_port.strip(), baudrate=baudrate, timeout=timeout)
    if normalized in {"wifi", "wi-fi", "http", "ip", "network"}:
        return WifiTransport(wifi_host, timeout=timeout)
    raise TransportError(f"Unknown transport mode: {mode}")
