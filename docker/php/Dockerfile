FROM php:8.2-apache

# MySQL接続ドライバ(pdo_mysql)とzip等の必要パッケージをインストール
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libzip-dev \
    && docker-php-ext-install pdo_mysql zip

# Apacheのmod_rewriteを有効化（ルーティングやアクセス制限用）
RUN a2enmod rewrite

# Composer（PHPのパッケージ管理ツール）をインストール
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html