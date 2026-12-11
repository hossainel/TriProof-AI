#!/usr/bin/env python3
"""Launcher for the TriProof Desktop NFC Studio."""

from __future__ import annotations

import sys
from pathlib import Path

# Allow ``python run.py`` from a source checkout without installing the package.
sys.path.insert(0, str(Path(__file__).resolve().parent))

try:
    from triproof_nfc_studio.app import main
except ModuleNotFoundError as exc:  # pragma: no cover - platform dependent
    if exc.name == "tkinter":
        raise SystemExit(
            "tkinter is required for the GUI. Install it with "
            "`sudo apt install python3-tk` (Debian/Ubuntu) or "
            "`python3-tkinter` (Fedora), then run this script again."
        ) from exc
    raise

if __name__ == "__main__":
    raise SystemExit(main())
