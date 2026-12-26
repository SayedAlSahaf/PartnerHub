@echo off
cd /d "%~dp0"
powershell.exe -NoProfile -Command "& { & ./scripts/run-demo.ps1 }"
pause
