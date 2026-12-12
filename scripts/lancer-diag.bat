@echo off
chcp 65001 >nul
cd /d "%~dp0"
chronik-agent.exe diag -minutes 30
pause
