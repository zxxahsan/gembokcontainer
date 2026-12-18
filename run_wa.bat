@echo off
title GEMBOK WHATSAPP LOKAL (BAILEYS)
echo ========================================================
echo SERVICE WHATSAPP LOKAL GEMBOK - JANGAN TUTUP JENDELA INI
echo ========================================================
echo Memulai service WhatsApp lokal pada http://127.0.0.1:3005
echo Tekan CTRL+C untuk menghentikan.
echo.

cd /d "%~dp0wa-service"
if not exist "node_modules" (
    echo Menginstall dependensi Node.js pertama kali...
    call npm install --omit=dev
)

:loop
echo [%time%] Menjalankan WhatsApp Lokal service...
node server.js
echo.
echo Service berhenti. Restarting dalam 3 detik...
timeout /t 3 /nobreak >nul
goto loop
