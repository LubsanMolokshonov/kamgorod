# Базовый образ берём из docker inspect pedagogy_web; исходники и секреты не копируются.
ARG BASE_IMAGE
FROM ${BASE_IMAGE}
RUN apt-get update -qq \
    && apt-get install -y --no-install-recommends libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j2 gd \
    && rm -rf /var/lib/apt/lists/*
# Запускается только выбранный PHP CLI-скрипт, без Apache и cron.
ENTRYPOINT ["php"]
CMD ["--version"]
