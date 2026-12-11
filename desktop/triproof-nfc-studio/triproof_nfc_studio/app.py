"""Tkinter UI for the TriProof Desktop NFC Studio."""

from __future__ import annotations

import threading
import tkinter as tk
from collections.abc import Callable
from tkinter import messagebox, ttk
from typing import Any

from .config import StudioConfig
from .crypto import KeyRing, verify_with_key_ring
from .payload import PayloadError, decode_payload, encode_payload, metadata
from .station import (
    BackendClient,
    CardRead,
    NfcStation,
    StationError,
    describe_metadata,
    verify_local,
)
from .transports import TransportError, create_transport

TITLE = "TriProof Desktop NFC Studio"
STATIONS = ("qc_check", "labeling", "carton_packing", "dispatch")
MODES = ("factory_station", "retail_kiosk")

TRANSPORT_USB_LABEL = "Wired (USB Serial)"
TRANSPORT_WIFI_LABEL = "Wi-Fi (IP)"
TRANSPORT_MODES: dict[str, str] = {
    TRANSPORT_USB_LABEL: "usb",
    TRANSPORT_WIFI_LABEL: "wifi",
}


def transport_mode(value: str) -> str:
    """Map the human label (or an internal value) to a transport mode."""

    normalized = value.strip()
    if normalized in TRANSPORT_MODES:
        return TRANSPORT_MODES[normalized]
    return normalized or "usb"  # pragma: no cover - defensive


class StudioApp(ttk.Frame):
    """Main application frame."""

    def __init__(self, master: tk.Tk, config: StudioConfig) -> None:
        super().__init__(master, padding=12)
        self.master_window = master
        self.config = config
        self.station: NfcStation | None = None
        self.key_ring: KeyRing | None = None
        self.card: CardRead | None = None

        self.transport_var = tk.StringVar(
            value=TRANSPORT_USB_LABEL if config.transport == "usb" else TRANSPORT_WIFI_LABEL
        )
        self.port_var = tk.StringVar(value=config.serial_port)
        self.host_var = tk.StringVar(value=config.wifi_host)
        self.connection_var = tk.StringVar(value="Disconnected")
        self.base_url_var = tk.StringVar(value=config.base_url)
        self.token_var = tk.StringVar()
        self.device_key_var = tk.StringVar()
        self.device_id_var = tk.StringVar(value=config.device_id)
        self.station_var = tk.StringVar(value=config.station_context)
        self.mode_var = tk.StringVar(value=config.mode)
        self.key_status_var = tk.StringVar(value="Key ring not loaded")
        self.read_summary_var = tk.StringVar(value="No card read yet")
        self.read_uid_var = tk.StringVar()
        self.read_tag_var = tk.StringVar()
        self.read_capacity_var = tk.StringVar()
        self.read_bytes_used_var = tk.StringVar()
        self.write_capacity_var = tk.StringVar(value="Enter an outer serial and inner signature")

        self.outer_var = tk.StringVar()
        self.inner_var = tk.StringVar()

        self._build()
        self._toggle_transport_fields()
        self.connection_var.set("Disconnected")
        self._refresh_ports_if_empty()

    # ------------------------------------------------------------------ UI
    def _build(self) -> None:
        self.pack(fill="both", expand=True)
        header = ttk.Frame(self)
        header.pack(fill="x", pady=(0, 10))
        ttk.Label(
            header,
            text=TITLE,
            font=("TkDefaultFont", 16, "bold"),
        ).pack(side="left")
        ttk.Label(
            header,
            text="TP1 card reader / writer · Ed25519 verified",
        ).pack(side="right")

        connection = ttk.LabelFrame(self, text="Station connection", padding=8)
        connection.pack(fill="x", pady=(0, 10))

        ttk.Label(connection, text="Transport").grid(row=0, column=0, sticky="w")
        transport_box = ttk.Combobox(
            connection,
            textvariable=self.transport_var,
            values=(TRANSPORT_USB_LABEL, TRANSPORT_WIFI_LABEL),
            state="readonly",
            width=18,
        )
        transport_box.grid(row=1, column=0, padx=(0, 8), sticky="w")
        transport_box.bind("<<ComboboxSelected>>", lambda _event: self._toggle_transport_fields())

        ttk.Label(connection, text="USB serial port").grid(row=0, column=1, sticky="w")
        self.port_box = ttk.Combobox(connection, textvariable=self.port_var, width=24)
        self.port_box.grid(row=1, column=1, padx=(0, 4), sticky="w")
        self.refresh_button = ttk.Button(connection, text="Refresh", command=self._refresh_ports)
        self.refresh_button.grid(row=1, column=2, padx=(0, 12))

        ttk.Label(connection, text="Wi-Fi host / IP").grid(row=0, column=3, sticky="w")
        self.host_entry = ttk.Entry(connection, textvariable=self.host_var, width=22)
        self.host_entry.grid(row=1, column=3, padx=(0, 12), sticky="w")

        self.connect_button = ttk.Button(connection, text="Connect", command=self._connect)
        self.connect_button.grid(row=1, column=4, padx=(0, 8))
        ttk.Label(connection, textvariable=self.connection_var).grid(row=1, column=5, sticky="w")

        notebook = ttk.Notebook(self)
        notebook.pack(fill="both", expand=True)

        self.read_tab = ttk.Frame(notebook, padding=10)
        self.write_tab = ttk.Frame(notebook, padding=10)
        self.settings_tab = ttk.Frame(notebook, padding=10)
        notebook.add(self.read_tab, text="Read & Verify")
        notebook.add(self.write_tab, text="Write Card")
        notebook.add(self.settings_tab, text="Settings")

        self._build_read_tab()
        self._build_write_tab()
        self._build_settings_tab()

    def _build_read_tab(self) -> None:
        toolbar = ttk.Frame(self.read_tab)
        toolbar.pack(fill="x", pady=(0, 8))
        ttk.Button(toolbar, text="Read card", command=self._read_card).pack(side="left")
        ttk.Button(toolbar, text="Verify locally", command=self._verify_local).pack(
            side="left", padx=6
        )
        ttk.Button(toolbar, text="Verify online (IoT)", command=self._verify_online).pack(
            side="left"
        )
        ttk.Label(toolbar, textvariable=self.read_summary_var).pack(side="left", padx=12)

        fields = ttk.Frame(self.read_tab)
        fields.pack(fill="x", pady=(0, 8))
        for index, (label, variable) in enumerate(
            (
                ("UID", self.read_uid_var),
                ("Tag", self.read_tag_var),
                ("Capacity", self.read_capacity_var),
                ("Bytes used", self.read_bytes_used_var),
            )
        ):
            ttk.Label(fields, text=f"{label}:").grid(row=0, column=index * 2, sticky="e", padx=(0, 4))
            ttk.Label(fields, textvariable=variable).grid(
                row=0, column=index * 2 + 1, sticky="w", padx=(0, 16)
            )

        ttk.Label(self.read_tab, text="Payload").pack(anchor="w")
        self.read_payload_text = tk.Text(self.read_tab, height=5, wrap="word", font=("TkFixedFont", 9))
        self.read_payload_text.pack(fill="x", pady=(2, 8))

        ttk.Label(self.read_tab, text="Outer serial / inner signature").pack(anchor="w")
        self.read_split_text = tk.Text(self.read_tab, height=4, wrap="word", font=("TkFixedFont", 9))
        self.read_split_text.pack(fill="x", pady=(2, 8))

        ttk.Label(self.read_tab, text="Hex dump").pack(anchor="w")
        self.read_hex_text = tk.Text(self.read_tab, height=8, wrap="none", font=("TkFixedFont", 9))
        self.read_hex_text.pack(fill="both", expand=True)

    def _build_write_tab(self) -> None:
        form = ttk.Frame(self.write_tab)
        form.pack(fill="x")
        ttk.Label(form, text="Outer serial").grid(row=0, column=0, sticky="w")
        self.outer_entry = ttk.Entry(form, textvariable=self.outer_var)
        self.outer_entry.grid(row=1, column=0, columnspan=2, sticky="ew", pady=(2, 8))
        self.outer_var.trace_add("write", lambda *_args: self._update_capacity_preview())

        ttk.Label(form, text="Inner signature (Base64 Ed25519)").grid(row=2, column=0, sticky="w")
        self.inner_entry = tk.Text(form, height=4, wrap="word", font=("TkFixedFont", 9))
        self.inner_entry.grid(row=3, column=0, columnspan=2, sticky="ew", pady=(2, 8))
        self.inner_entry.bind("<KeyRelease>", lambda _event: self._update_capacity_preview())

        ttk.Label(form, textvariable=self.write_capacity_var, foreground="#0b6e99").grid(
            row=4, column=0, columnspan=2, sticky="w", pady=(0, 8)
        )

        buttons = ttk.Frame(form)
        buttons.grid(row=5, column=0, columnspan=2, sticky="w")
        ttk.Button(buttons, text="Fetch payload from backend", command=self._fetch_payload).pack(
            side="left"
        )
        ttk.Button(buttons, text="Write + read-back", command=self._write_card).pack(
            side="left", padx=8
        )
        ttk.Button(buttons, text="Clear", command=self._clear_write_form).pack(side="left")

        ttk.Label(self.write_tab, text="Result").pack(anchor="w", pady=(10, 2))
        self.write_result_text = tk.Text(self.write_tab, height=12, wrap="word", font=("TkFixedFont", 9))
        self.write_result_text.pack(fill="both", expand=True)

        note = (
            "Every write is read back and compared. The studio refuses payloads that exceed "
            "the detected tag capacity. Factory-station writes never claim customer ownership."
        )
        ttk.Label(self.write_tab, text=note, wraplength=760, foreground="#555").pack(
            anchor="w", pady=(6, 0)
        )

    def _build_settings_tab(self) -> None:
        grid = ttk.Frame(self.settings_tab)
        grid.pack(fill="x", pady=(0, 12))

        ttk.Label(grid, text="TriProof website URL").grid(row=0, column=0, sticky="w")
        ttk.Entry(grid, textvariable=self.base_url_var, width=44).grid(
            row=1, column=0, columnspan=2, sticky="w", pady=(2, 8)
        )

        ttk.Label(grid, text="Bearer token (not saved)").grid(row=2, column=0, sticky="w")
        ttk.Entry(grid, textvariable=self.token_var, width=44, show="*").grid(
            row=3, column=0, columnspan=2, sticky="w", pady=(2, 8)
        )

        ttk.Label(grid, text="IoT device key (not saved)").grid(row=4, column=0, sticky="w")
        ttk.Entry(grid, textvariable=self.device_key_var, width=44, show="*").grid(
            row=5, column=0, columnspan=2, sticky="w", pady=(2, 8)
        )

        ttk.Label(grid, text="Device id").grid(row=6, column=0, sticky="w")
        ttk.Entry(grid, textvariable=self.device_id_var, width=30).grid(
            row=7, column=0, sticky="w", pady=(2, 8)
        )

        ttk.Label(grid, text="Station context").grid(row=6, column=1, sticky="w", padx=(12, 0))
        ttk.Combobox(
            grid,
            textvariable=self.station_var,
            values=STATIONS,
            state="readonly",
            width=18,
        ).grid(row=7, column=1, sticky="w", padx=(12, 0), pady=(2, 8))

        ttk.Label(grid, text="Station mode").grid(row=8, column=0, sticky="w")
        ttk.Combobox(
            grid,
            textvariable=self.mode_var,
            values=MODES,
            state="readonly",
            width=18,
        ).grid(row=9, column=0, sticky="w", pady=(2, 8))

        actions = ttk.Frame(self.settings_tab)
        actions.pack(fill="x", pady=(0, 8))
        ttk.Button(actions, text="Save settings", command=self._save_settings).pack(side="left")
        ttk.Button(actions, text="Fetch trust key ring", command=self._fetch_key_ring).pack(
            side="left", padx=8
        )
        ttk.Label(actions, textvariable=self.key_status_var).pack(side="left", padx=12)

        ttk.Label(
            self.settings_tab,
            text=(
                "Bearer tokens and IoT device keys are kept in memory only. Set the same "
                "TRIPROOF_IOT_DEVICE_KEY on the server and in the NodeMCU config. The public "
                "key ring is safe to cache; the inner signature is verified locally as well."
            ),
            wraplength=760,
            foreground="#555",
        ).pack(anchor="w", pady=(8, 0))

        ttk.Label(
            self.settings_tab,
            text="TriProof NFC Studio · reads TP1: <outer>|<inner> · splits at the last '|'",
            foreground="#777",
        ).pack(anchor="w", pady=(18, 0))

    # --------------------------------------------------------------- helpers
    def _toggle_transport_fields(self) -> None:
        is_usb = transport_mode(self.transport_var.get()) == "usb"
        self.port_box.configure(state="normal" if is_usb else "disabled")
        self.refresh_button.configure(state="normal" if is_usb else "disabled")
        self.host_entry.configure(state="disabled" if is_usb else "normal")

    def _refresh_ports(self) -> None:
        try:
            from serial.tools import list_ports  # pyright: ignore[reportMissingImports]

            ports = [port.device for port in list_ports.comports()]
        except (ImportError, OSError):
            ports = []

        self.port_box.configure(values=ports)
        if ports and not self.port_var.get():
            self.port_var.set(ports[0])
        if not ports:
            self.connection_var.set("No USB serial ports found")

    def _connect(self) -> None:
        if self.station is not None:
            self.station.close()
            self.station = None
            self.connect_button.configure(text="Connect")
            self.connection_var.set("Disconnected")
            return

        def work() -> dict[str, Any]:
            transport = create_transport(
                transport_mode(self.transport_var.get()),
                serial_port=self.port_var.get(),
                wifi_host=self.host_var.get(),
                baudrate=int(self.config.baudrate),
            )
            station = NfcStation(transport)
            try:
                info = station.ping()
            except Exception:
                station.close()
                raise
            return {"station": station, "info": info}

        self._run_async(work, self._connected)

    def _connected(self, result: dict[str, Any]) -> None:
        station: NfcStation = result["station"]
        self.station = station
        info = result["info"]
        self.connect_button.configure(text="Disconnect")
        self.connection_var.set(
            f"Connected · {station.label} · firmware {info.get('firmware', '?')}"
        )
        self._refresh_ports_if_empty()

    def _refresh_ports_if_empty(self) -> None:
        if transport_mode(self.transport_var.get()) == "usb" and not self.port_var.get():
            self._refresh_ports()

    def _read_card(self) -> None:
        station = self._require_station()
        if station is None:
            return

        self._run_async(station.read, self._card_read)

    def _card_read(self, card: CardRead) -> None:
        self.card = card
        self.read_summary_var.set(f"Read OK · {card.payload.count(chr(124))} separators")
        self.read_uid_var.set(card.uid or "—")
        self.read_tag_var.set(card.tag_type.upper() or "—")
        self.read_capacity_var.set(str(card.capacity))
        self.read_bytes_used_var.set(str(card.bytes_used))

        self._replace_text(self.read_payload_text, card.payload)
        self._replace_text(
            self.read_split_text,
            f"Outer: {card.parsed.outer_serial}\nInner: {card.parsed.inner_serial}",
        )
        self._replace_text(self.read_hex_text, metadata(card.payload).hex_dump)

        if self.key_ring is not None:
            verified = verify_local(card.payload, self.key_ring)
            self.read_summary_var.set(
                "Read OK · Ed25519 " + ("VERIFIED" if verified else "FAILED")
            )

    def _verify_local(self) -> None:
        if self.card is None:
            messagebox.showinfo(TITLE, "Read a card first.")
            return
        if self.key_ring is None:
            self._fetch_key_ring()
            if self.key_ring is None:
                return

        verified = verify_local(self.card.payload, self.key_ring)
        messagebox.showinfo(
            TITLE,
            "Ed25519 signature VERIFIED against the cached key ring."
            if verified
            else "Ed25519 signature FAILED against every cached key.",
        )

    def _verify_online(self) -> None:
        if self.card is None:
            messagebox.showinfo(TITLE, "Read a card first.")
            return

        client = BackendClient(self.base_url_var.get())
        device_key = self.device_key_var.get()

        def work() -> Any:
            return client.iot_verify(
                self.card.payload if self.card else "",
                device_key,
                device_id=self.device_id_var.get() or "desktop-nfc-studio",
                mode=self.mode_var.get(),
                station_context=self.station_var.get(),
            )

        def done(verdict: Any) -> None:
            messagebox.showinfo(
                TITLE,
                f"Status: {verdict.status}\nLED: {verdict.led}\nBeeps: {verdict.beeps}\n"
                f"Ownership affected: {'yes' if verdict.affects_ownership else 'no'}",
            )

        self._run_async(work, done)

    def _fetch_payload(self) -> None:
        serial = self.outer_var.get().strip() or (self.card.parsed.outer_serial if self.card else "")
        if not serial:
            messagebox.showinfo(TITLE, "Enter or read an outer serial first.")
            return

        client = BackendClient(self.base_url_var.get())
        token = self.token_var.get()

        def work() -> str:
            return client.fetch_nfc_payload(serial, token)

        def done(payload: str) -> None:
            parsed = decode_payload(payload)
            self.outer_var.set(parsed.outer_serial)
            self.inner_entry.delete("1.0", "end")
            self.inner_entry.insert("1.0", parsed.inner_serial)
            self._update_capacity_preview()
            self._replace_text(self.write_result_text, f"Fetched payload:\n{payload}")

        self._run_async(work, done)

    def _write_card(self) -> None:
        station = self._require_station()
        if station is None:
            return

        outer = self.outer_var.get().strip()
        inner = self.inner_entry.get("1.0", "end").strip()
        try:
            parsed = encode_payload(outer, inner)
        except PayloadError as exc:
            messagebox.showerror(TITLE, str(exc))
            return

        if not messagebox.askyesno(
            TITLE,
            "Write this payload to the card and verify it by reading back?\n\n"
            f"{parsed.payload[:120]}...",
        ):
            return

        def work() -> Any:
            return station.write(parsed.outer_serial, parsed.inner_serial)

        def done(result: Any) -> None:
            parsed = decode_payload(result.payload)
            local_ok = (
                verify_with_key_ring(parsed.outer_serial, parsed.inner_serial, self.key_ring.keys)
                if self.key_ring is not None
                else False
            )

            lines = [
                f"Write: {'VERIFIED' if result.verified else 'FAILED'}",
                f"Local Ed25519: {'VERIFIED' if local_ok else 'not verified (key ring missing or signature invalid)'}",
                f"UID: {result.uid or '—'}",
                f"Tag: {result.tag_type.upper()} ({result.capacity} bytes)",
                "",
                "Payload:",
                result.payload,
                "",
                "Read-back:",
                result.read_back,
            ]
            self._replace_text(self.write_result_text, "\n".join(lines))
            self.write_capacity_var.set(
                "Read-back matches the written payload." if result.verified
                else "READ-BACK MISMATCH — do not use this card."
            )
            if not result.verified:
                messagebox.showerror(TITLE, "Read-back did not match the written payload.")

        self._run_async(work, done)

    def _clear_write_form(self) -> None:
        self.outer_var.set("")
        self.inner_entry.delete("1.0", "end")
        self._replace_text(self.write_result_text, "")
        self.write_capacity_var.set("Enter an outer serial and inner signature")

    def _update_capacity_preview(self) -> None:
        outer = self.outer_var.get().strip()
        inner = self.inner_entry.get("1.0", "end").strip()
        if not outer or not inner:
            self.write_capacity_var.set("Enter an outer serial and inner signature")
            return

        try:
            parsed = encode_payload(outer, inner)
            self.write_capacity_var.set(describe_metadata(parsed.payload))
        except PayloadError as exc:
            self.write_capacity_var.set(str(exc))

    def _fetch_key_ring(self) -> None:
        client = BackendClient(self.base_url_var.get())

        def work() -> KeyRing:
            return client.key_ring()

        def done(key_ring: KeyRing) -> None:
            self.key_ring = key_ring if key_ring.keys else None
            self.key_status_var.set(
                f"{len(key_ring.keys)} key(s) · fingerprint {key_ring.fingerprint[:16] or 'unknown'}"
            )
            if not key_ring.keys:
                messagebox.showwarning(TITLE, "The website did not publish any Ed25519 keys.")

        self._run_async(work, done)

    def _save_settings(self) -> None:
        try:
            base_url = BackendClient.normalize_base_url(self.base_url_var.get())
        except StationError as exc:
            messagebox.showerror(TITLE, str(exc))
            return

        self.base_url_var.set(base_url)
        self.config.transport = transport_mode(self.transport_var.get())
        self.config.serial_port = self.port_var.get().strip()
        self.config.wifi_host = self.host_var.get().strip()
        self.config.base_url = base_url
        self.config.device_id = self.device_id_var.get().strip() or "desktop-nfc-studio"
        self.config.station_context = self.station_var.get()
        self.config.mode = self.mode_var.get()
        path = self.config.save()
        self.connection_var.set(f"Settings saved to {path}")

    def _require_station(self) -> NfcStation | None:
        if self.station is None:
            messagebox.showinfo(TITLE, "Connect to a station first (USB or Wi-Fi).")
            return None
        return self.station

    def _replace_text(self, widget: tk.Text, value: str) -> None:
        widget.delete("1.0", "end")
        widget.insert("1.0", value)

    def _run_async(
        self,
        work: Callable[[], Any],
        on_success: Callable[[Any], None],
    ) -> None:
        def runner() -> None:
            try:
                result = work()
            except (StationError, TransportError, PayloadError) as exc:
                message = str(exc)
                self.after(0, lambda: messagebox.showerror(TITLE, message))
                return
            except Exception as exc:  # noqa: BLE001  # pragma: no cover - unexpected hardware error
                message = f"Unexpected error: {exc}"
                self.after(0, lambda: messagebox.showerror(TITLE, message))
                return

            self.after(0, lambda: on_success(result))

        threading.Thread(target=runner, daemon=True).start()


def main() -> int:
    """Run the desktop studio."""

    config = StudioConfig.load()
    root = tk.Tk()
    root.title(TITLE)
    root.geometry("980x780")
    root.minsize(820, 640)
    StudioApp(root, config)
    root.mainloop()
    return 0
