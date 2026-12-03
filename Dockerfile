FROM php:8.2-cli-alpine

RUN apk add --no-cache ca-certificates \
    && (php -m | grep -qi curl || (apk add --no-cache curl-dev && docker-php-ext-install curl))

WORKDIR /app

COPY aviso_youtube.php /app/

CMD ["php", "-d", "output_buffering=Off", "-d", "implicit_flush=1", "aviso_youtube.php", "--auto"]
