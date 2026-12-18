FROM ubuntu:22.04

# Abaikan input interaktif selama instalasi paket APT
ENV DEBIAN_FRONTEND=noninteractive

# Update dan instal webserver, PHP, Node.js 20 LTS, dan ekstensi database yang esensial
RUN apt-get update && apt-get install -y \
    apache2 \
    php \
    php-cli \
    php-mysql \
    php-pdo \
    php-curl \
    php-mbstring \
    php-dom \
    php-zip \
    curl \
    unzip \
    git \
    ca-certificates \
    gnupg \
    && curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get install -y nodejs \
    && rm -rf /var/lib/apt/lists/*

# Aktifkan modul mod_rewrite Apache untuk .htaccess
RUN a2enmod rewrite

# Hapus index.html default Ubuntu
RUN rm -f /var/www/html/index.html

# Instal dependensi WhatsApp Lokal (Baileys)
WORKDIR /var/www/html/wa-service
COPY wa-service/package*.json ./
RUN npm install --omit=dev && npm cache clean --force

WORKDIR /var/www/html

# Copy semua file aplikasi Gembok ke direktori webserver container
COPY . /var/www/html/

# Buat folder sesi & log, beri akses eksekusi ke start.sh, pasang kepemilikan ke www-data
RUN mkdir -p /var/www/html/wa-service/session /var/www/html/logs \
    && chmod +x /var/www/html/start.sh \
    && chown -R www-data:www-data /var/www/html/

# Expose port HTTP
EXPOSE 80

# Jalankan skrip startup yang akan menghidupkan Apache, Service WA Lokal, & PHP Daemon Cron
CMD ["/var/www/html/start.sh"]
