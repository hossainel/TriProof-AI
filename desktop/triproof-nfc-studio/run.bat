@echo off
rem One-click launcher (Windows): create venv, install requirements, run GUI.
setlocal
cd /d %~dp0

if not exist .venv\Scripts\python.exe (
    python -m venv .venv || goto :error
    .venv\Scripts\pip.exe install -r requirements.txt || goto :error
)

.venv\Scripts\python.exe run.py || goto :error
goto :eof

:error
echo TriProof Desktop NFC Studio failed to start.
exit /b %ERRORLEVEL%
