FROM php:8.2-fpm-alpine

# Cài đặt các gói hệ thống cần thiết (Nginx, Supervisor, gettext cho envsubst, thư viện đồ họa và zip)
RUN apk update && apk add --no-cache \
    nginx \
    supervisor \
    curl \
    gettext \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libzip-dev \
    zip \
    unzip \
    oniguruma-dev

# Cài đặt các PHP Extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        zip

# Cài đặt phpredis extension phục vụ Cache/Session/2FA Challenge store phân tán
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

RUN php -r "if (!defined('PASSWORD_ARGON2ID')) { fwrite(STDERR, 'Missing PASSWORD_ARGON2ID support' . PHP_EOL); exit(1); }"
RUN php -r "if (!extension_loaded('redis')) { fwrite(STDERR, 'Missing phpredis extension' . PHP_EOL); exit(1); }"

# Cài đặt Composer từ image chính thức
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Thiết lập thư mục làm việc
WORKDIR /var/www/html

# Copy toàn bộ mã nguồn vào container
COPY . /var/www/html

# Cài đặt các package composer ở chế độ production (tối ưu hóa autoload, không chạy scripts lúc build)
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts

# Copy các file cấu hình Docker
COPY docker/nginx.conf /etc/nginx/conf.d/nginx.conf.template
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh

# Cấp quyền cho user www-data
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Cổng mặc định của Render
EXPOSE 10000

# Khởi chạy container qua entrypoint script
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
