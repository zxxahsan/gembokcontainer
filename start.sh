#!/bin/bash
set -e

# Pastikan folder log, session WA, dan var/www dimiliki oleh www-data
mkdir -p /var/www/html/logs /var/www/html/wa-service/session
chown -R www-data:www-data /var/www/html/

# Jalankan daemon Gembok PHP di background untuk memicu cronjobs
echo "[START] Menjalankan Gembok Daemon Loop untuk Cronjobs..."
php /var/www/html/cron/daemon.php &

# Jalankan service WhatsApp Lokal (Baileys) di background dengan auto-restart
if command -v node >/dev/null 2>&1 && [ -d /var/www/html/wa-service/node_modules ]; then
    echo "[START] Menjalankan Service WhatsApp Lokal (Baileys) di port 3777..."
    (
        while true; do
            su -s /bin/bash www-data -c "node /var/www/html/wa-service/server.js" >> /var/www/html/logs/wa_service.log 2>&1 || true
            sleep 3
        done
    ) &
else
    echo "[WARN] Node.js atau wa-service/node_modules belum terpasang. Service WA Lokal dilewati."
fi

# Jalankan Apache2 di foreground agar container tetap hidup
echo "[START] Menjalankan Apache2 Webserver..."
source /etc/apache2/envvars
exec apache2 -D FOREGROUND
