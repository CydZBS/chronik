@echo off
chcp 65001 >nul
cd /d "%~dp0"
setlocal EnableDelayedExpansion
set "CHRONIK_URL="
if not exist "%LOCALAPPDATA%\Chronik\config.json" set /p "CHRONIK_URL=Adresse du serveur Chronik (https://...) : "
chronik-agent.exe install -url "!CHRONIK_URL!"
pause
