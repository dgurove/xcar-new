# Образ xcar-new. Один на всё: сервер, очередь, планировщик, наблюдатели почты —
# различаются только командой.
#
# app — FrankenPHP в режиме воркера (Laravel Octane): TLS, HTTP/3, статика,
# PHP и хаб Mercure одним процессом. Node живёт только на стадии сборки.

ARG FRANKENPHP_VERSION=1.13.5
ARG PHP_VERSION=8.5.12
ARG NODE_VERSION=24
ARG COMPOSER_VERSION=2.9.5

# --------------------------------------------------------------- база
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION}-bookworm AS base

WORKDIR /app

RUN install-php-extensions bcmath exif gd intl pcntl pdo_pgsql zip
# p7zip — архивы фотографий от страховых приходят и в .7z; p7zip-rar (non-free) — кодек RAR: без него 7z видит
# список файлов rar, но каждый — «Unsupported Method» (17.10.2026, «Фото торги.rar» ТИТ не распаковался). heic2jpg — HEIC с айфонов
# из облака Carcade: libheif из Debian 12 их не читает, декодер — pillow-heif со своим libheif.
# poppler-utils — pdftotext: текст оценки с торгов и акта во вложении письма (`AttachmentText`).
RUN sed -i 's/^Components: main$/Components: main non-free/' /etc/apt/sources.list.d/debian.sources \
    && apt-get update && apt-get install -y --no-install-recommends p7zip-full p7zip-rar poppler-utils python3 python3-pip && rm -rf /var/lib/apt/lists/*
RUN --mount=type=cache,id=xcar-pip,target=/root/.cache/pip pip3 install --break-system-packages pillow==12.3.0 pillow-heif==1.7.0
COPY deploy/bin/heic2jpg /usr/local/bin/heic2jpg
# LibreOffice без интерфейса (19.11.2026, владелец: договор «не только PDF, но и docx, чтобы корректировать») — договор в Word и
# исправленный Word в PDF (`Support\Soffice`): writer-nogui без Java и X11 (~125 МБ), liberation2 — шрифт с метриками Times.
# Своим слоем: слои выше кэш не теряют. Профиль — свой на вызов во временной папке, домашняя папка не нужна.
RUN apt-get update && apt-get install -y --no-install-recommends libreoffice-writer-nogui fonts-liberation2 && rm -rf /var/lib/apt/lists/*
# ocr — «✨ Распознать» в «Из писем» (`DocumentText`): PaddleOCR PP-OCRv5 через RapidOCR на onnxruntime и модель
# поворота страницы. rapidocr тянет полный opencv с libGL — ставим без зависимостей, opencv без экрана; 4.10, а не 5.0:
# в 5.0 ускоритель KleidiCV на ARM ронял resize (SIGSEGV на маке, 01.10.2026) — версия та же, что у разработчика. Модели
# качаются при первом вызове: прогоняем его на сборке, в работе сеть не нужна. Отдельным слоем от pillow.
# Колёса pip — в кэше сборки (`--mount=type=cache`, 17.10.2026): сборщик выкидывал этот слой (gc в daemon.json прода был
# 3 ГБ, поднят до 15), и сервер качал ~150 МБ с PyPI на 20 КБ/с — выкладка шла 40 минут. Слой пересобирается — колёса с диска.
RUN --mount=type=cache,id=xcar-pip,target=/root/.cache/pip \
    pip3 install --break-system-packages onnxruntime==1.30.0 opencv-python-headless==4.10.0.84 numpy==2.4.6 \
        pyclipper==1.4.0 shapely==2.1.2 omegaconf==2.3.1 colorlog==6.12.0 PyYAML==6.0.3 requests==2.34.2 six==1.17.0 tqdm==4.70.1 \
    && pip3 install --break-system-packages --no-deps rapidocr==3.9.2 rapid-orientation==0.0.11
COPY deploy/bin/ocr /usr/local/bin/ocr
# Телеметрия onnxruntime (Microsoft OneCollector) выключена для всего образа, не только в скрипте.
ENV ORT_DISABLE_TELEMETRY=1
RUN python3 -c "from PIL import Image; Image.new('RGB', (320, 80), 'white').save('/tmp/page-warm.png')" \
    && ocr /tmp/page-warm.png && rm /tmp/page-warm.png

# unmark — чужой водяной знак с фото предложения (`Media\Unmark`): обратное смешивание на том же opencv и numpy.
COPY deploy/bin/unmark /usr/local/bin/unmark
RUN python3 -c "import ast; ast.parse(open('/usr/local/bin/unmark').read())"

COPY deploy/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY deploy/php/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

# Конфиг сервера проверяем на сборке: опечатка не должна всплывать при старте.
COPY deploy/Caddyfile /etc/frankenphp/Caddyfile
# FrankenPHP 1.13 проверяет и файл воркера — его кладёт Octane при запуске, на проверке — пустышка (11.11.2026).
RUN mkdir -p /app/public && touch /app/public/frankenphp-worker.php \
    && APP_PUBLIC_PATH=/app/public CADDY_SERVER_ADMIN_HOST=127.0.0.1 CADDY_SERVER_ADMIN_PORT=2019 \
    MERCURE_PUBLISHER_KEY=proverka MERCURE_SUBSCRIBER_KEY=proverka \
    frankenphp validate --config /etc/frankenphp/Caddyfile \
    && rm /app/public/frankenphp-worker.php

# ------------------------------------------------------------- vendor
FROM composer:${COMPOSER_VERSION} AS composer-bin

FROM base AS vendor
COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist

# ------------------------------------------------------------- ассеты
FROM node:${NODE_VERSION}-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci
COPY resources ./resources
COPY vite.config.js ./
COPY scripts/build.mjs scripts/precompress.mjs ./scripts/
# Классы собираются и в PHP (`@source "../../../app"` в resources/css/entries): без app терялись те, что названы только там.
COPY app ./app
RUN npm run build && test -s public/build/manifest.json && node scripts/precompress.mjs

# Файлы прошлых сборок (`deploy.sh carry`, `--build-context prev=…`). Без него — пусто: сборка на проде и локальная
# идут как раньше.
FROM scratch AS prev

# ------------------------------------------------------------ runtime
FROM base AS app

# Порядок — от редко меняющегося к частому (17.12.2026): слой, под которым всё как прежде, выходит тем же и на прод не
# едет. vendor стоял после кода — и каждая выкладка везла его заново (85 МБ, composer.lock не менялся с 29.10).
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --from=prev --chown=www-data:www-data / ./public/build/assets/
COPY --chown=www-data:www-data . ./
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build

# Скомпилированные блейды живут в образе, а не в томе storage: том переживает
# выкладки, а Blade сравнивает mtime исходника (время коммита из git archive)
# с mtime компилята — коммит, сделанный во время предыдущей выкладки, оставлял
# в силе старый шаблон (так всплывал прежний таб-бар с иконками). Каждый релиз
# компилирует все виды при сборке в свой каталог.
ENV VIEW_COMPILED_PATH=/app/bootstrap/cache/views

# Каталоги storage — до dump-autoload: package:discover поднимает приложение,
# и без storage/framework/views оно падает на компиляторе блейда.
# composer — только на время шага, своим слоем в образ не ложится.
RUN --mount=type=bind,from=composer-bin,source=/usr/bin/composer,target=/usr/bin/composer \
    set -eux; \
    mkdir -p storage/app/media storage/app/private storage/app/public storage/app/cache \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
        storage/logs bootstrap/cache/views; \
    COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --optimize --no-dev; \
    CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan optimize:clear; \
    CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan view:cache; \
    chown -R www-data:www-data storage bootstrap/cache; \
    mkdir -p /data/caddy /config/caddy && chown -R www-data:www-data /data /config

USER www-data

# Проверка ходит на внутренний порт и получает ответ от php (`health: '/up'`).
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --start-interval=2s --retries=3 \
    CMD curl -fsS http://127.0.0.1:2020/up >/dev/null || exit 1

ENTRYPOINT ["entrypoint"]
CMD ["php", "artisan", "octane:frankenphp", "--caddyfile=/etc/frankenphp/Caddyfile", "--host=0.0.0.0", "--port=80", "--admin-port=2019", "--max-requests=500"]
