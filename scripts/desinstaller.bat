@echo off
chcp 65001 >nul
cd /d "%~dp0"
chronik-agent.exe uninstall
pause
