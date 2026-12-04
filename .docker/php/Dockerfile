FROM php:8.3-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libonig-dev cron \
    && docker-php-ext-install pdo_pgsql mbstring \
    && rm -rf /var/lib/apt/lists/*

RUN echo "date.timezone = Europe/Moscow" > /usr/local/etc/php/conf.d/timezone.ini

COPY crontab /etc/cron.d/app-cron
RUN chmod 0644 /etc/cron.d/app-cron && touch /var/log/notify.log

WORKDIR /var/www/html

EXPOSE 9000

CMD ["sh", "-c", "cron && exec php-fpm"]
