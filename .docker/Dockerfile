# =============================================================================
# Stage 1: Build frontend assets
# =============================================================================
# Built assets are arch-independent, so this stage always runs natively on the
# build host — deno (V8) can SIGILL under qemu when emulating the arm64 leg.
FROM --platform=$BUILDPLATFORM denoland/deno:2.9.10 AS frontend-builder

WORKDIR /app

# Copy package files first for better caching
COPY deno.json deno.lock* ./
COPY vite.config.js tailwind.config.js postcss.config.js ./

# Install dependencies
RUN deno install

# Copy frontend source files
COPY resources/ resources/

# Build assets
RUN deno task build

# =============================================================================
# Stage 2: Install PHP dependencies
# =============================================================================
FROM composer:2.11 AS composer-builder

WORKDIR /app

# Copy composer files
COPY composer.json composer.lock ./

# Install dependencies (no dev for production)
# Ignore platform reqs since ext-intl/pcntl are in the production image, not composer image
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs

# Copy app source for autoloader optimization
COPY . .

# Generate optimized autoloader
RUN composer dump-autoload --optimize --classmap-authoritative

# =============================================================================
# Stage 3: Production image
# =============================================================================
# Exact FrankenPHP + PHP + Debian versions: a floating tag hides which PHP patch
# an image ships, and a cached copy of it can lag behind security releases.
# Keep image references in FROM lines literal (not ARGs) so Dependabot can bump them.
FROM dunglas/frankenphp:1.13.5-php8.4.27-bookworm AS production

ARG TZ=UTC

ENV DEBIAN_FRONTEND=noninteractive \
    TERM=xterm-color \
    LOG_CHANNEL=stderr \
    TZ=${TZ} \
    APP_ENV=production \
    PATH="/home/app/bin:${PATH}"

WORKDIR /app

SHELL ["/bin/bash", "-euo", "pipefail", "-c"]

# Install system dependencies in a single layer
# Note: -dev packages are only needed for PHP extension compilation and are cleaned up
# igbinary and redis are pinned: unpinned, the installer takes a release
# candidate of igbinary, and a newer phpredis can add configure prompts that the
# base image's installer doesn't know (6.4.0 fails to build with 2.13.2). Check
# `install-php-extensions --version` against its releases before raising these.
RUN apt-get update && apt-get install -yqq --no-install-recommends --show-progress \
    # Required runtime dependencies
    curl \
    procps \
    unzip \
    sqlite3 \
    ca-certificates \
    python3 \
    ffmpeg \
    atomicparsley \
    imagemagick \
    ghostscript \
    tzdata \
    supervisor \
    p7zip-full \
    unar \
    libsqlite3-dev \
    libmagickwand-dev \
    libmagickcore-dev \
    libmagick++-dev \
    libgs-dev \
    libjpeg-dev \
    libpng-dev \
    libwebp-dev \
    libtiff-dev \
    librsvg2-dev \
    libheif-dev \
    libavif-dev \
    && install-php-extensions \
    bz2 \
    exif \
    pcntl \
    mbstring \
    bcmath \
    opcache \
    zip \
    intl \
    gd \
    igbinary-3.2.16 \
    imagick \
    redis-6.3.0 \
    pcov \
    # Remove dev libraries after extensions are compiled (saves ~200MB)
    && apt-get purge -y --auto-remove \
    libsqlite3-dev \
    libmagickwand-dev \
    libmagickcore-dev \
    libmagick++-dev \
    libgs-dev \
    libjpeg-dev \
    libpng-dev \
    libwebp-dev \
    libtiff-dev \
    librsvg2-dev \
    libheif-dev \
    libavif-dev \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

# VAAPI hardware-encode drivers (Intel iHD + AMD Mesa), for `media:reencode
# --accel=vaapi` when /dev/dri is passed into the container. OFF by default so
# the published image stays vendor-neutral and DFSG-clean; CI builds a separate
# `-vaapi` tag with this enabled (--build-arg INSTALL_VAAPI=true). The Intel
# driver lives in Debian's non-free component, so enable that first (deb822
# sources on modern bookworm; classic list as fallback). NVIDIA needs no driver
# here — ffmpeg's *_nvenc encoders load the host libraries via the NVIDIA
# Container Toolkit at runtime; see the README.
ARG INSTALL_VAAPI=false
RUN if [ "$INSTALL_VAAPI" = "true" ]; then \
        sed -i 's/^Components: .*/Components: main contrib non-free non-free-firmware/' /etc/apt/sources.list.d/debian.sources 2>/dev/null || true; \
        sed -i 's/\(bookworm[^ ]* main\)$/\1 contrib non-free non-free-firmware/' /etc/apt/sources.list 2>/dev/null || true; \
        apt-get update && apt-get install -yqq --no-install-recommends \
            intel-media-va-driver-non-free mesa-va-drivers libva2 libva-drm2 vainfo \
        && apt-get clean \
        && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*; \
    fi

# Set system timezone from build arg
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

# Configure ImageMagick security policy
RUN sed -i 's/<policy domain="coder" rights="none" pattern="PDF" \/>/<policy domain="coder" rights="read|write" pattern="PDF" \/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="coder" rights="none" pattern="EPS" \/>/<policy domain="coder" rights="read|write" pattern="EPS" \/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="coder" rights="none" pattern="PS" \/>/<policy domain="coder" rights="read|write" pattern="PS" \/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="coder" rights="none" pattern="XPS" \/>/<policy domain="coder" rights="read|write" pattern="XPS" \/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="resource" name="memory" value="256MiB"\/>/<policy domain="resource" name="memory" value="1GiB"\/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="resource" name="map" value="512MiB"\/>/<policy domain="resource" name="map" value="2GiB"\/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="resource" name="disk" value="1GiB"\/>/<policy domain="resource" name="disk" value="8GiB"\/>/g' /etc/ImageMagick-6/policy.xml && \
    sed -i 's/<policy domain="resource" name="area" value="128MB"\/>/<policy domain="resource" name="area" value="1GB"\/>/g' /etc/ImageMagick-6/policy.xml

# Bundled tool versions are pinned so each image states exactly what it ships,
# and bumping one changes its layers' cache key (a floating "latest" URL keeps
# hitting a stale cached layer). The in-app updater still moves yt-dlp, deno and
# gallery-dl to their latest releases at runtime.

# curl_cffi lets yt-dlp impersonate browsers (some sites, e.g. Reddit, require
# it). The yt-dlp zipapp runs on Debian's system python3, so install it there.
# bookworm's Python is externally managed (PEP 668), hence
# --break-system-packages. Wheels only (manylinux, amd64 + arm64) so nothing is
# compiled; pip is purged again in the same layer. Keep the version inside the
# range yt-dlp supports (yt_dlp/networking/_curlcffi.py).
ARG CURL_CFFI_VERSION=0.17.0
RUN apt-get update && apt-get install -yqq --no-install-recommends python3-pip \
    && pip3 install --break-system-packages --no-cache-dir --only-binary=:all: \
        --root-user-action=ignore --disable-pip-version-check \
        "curl_cffi==${CURL_CFFI_VERSION}" \
    && apt-get purge -y --auto-remove python3-pip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/* \
    && python3 -I -c "import curl_cffi"

# yt-dlp nightly (owned by app user for in-app updates). The plain `yt-dlp`
# asset is the arch-independent zipapp, run by the system python3.
ARG YTDLP_VERSION=2026.12.22.232701
RUN curl -fsSL "https://github.com/yt-dlp/yt-dlp-nightly-builds/releases/download/${YTDLP_VERSION}/yt-dlp" -o /usr/local/bin/yt-dlp && \
    chmod a+rx /usr/local/bin/yt-dlp && \
    ln -sf /usr/local/bin/yt-dlp /usr/bin/youtube-dl

# gallery-dl downloads image galleries (Imgur albums, Reddit galleries, ...). It
# is GPL-2.0 and runs as a separate program; the installed wheel is its source.
# The wheel is pure Python and runs in place through the wrapper on the system
# python3, which supplies its one dependency (python3-requests) and PySocks
# (python3-socks), without which a socks5:// --proxy fails every listing. The
# app user owns the wheel so the in-app updater can replace it. Bumping
# GALLERYDL_VERSION needs the wheel's sha256 from
# https://pypi.org/pypi/gallery-dl/<version>/json as well.
ARG GALLERYDL_VERSION=1.32.23
ARG GALLERYDL_SHA256=f21e8e5f821e631f5c0e4a38fb33603ce5c00a7cb7ff16866327296133eeac8c
RUN apt-get update && apt-get install -yqq --no-install-recommends python3-requests python3-socks \
    && python3 -I -c "import urllib3.contrib.socks" \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /usr/local/lib/gallery-dl \
    && curl -fsSL "https://files.pythonhosted.org/packages/py3/g/gallery_dl/gallery_dl-${GALLERYDL_VERSION}-py3-none-any.whl" \
        -o /usr/local/lib/gallery-dl/gallery_dl.whl \
    && echo "${GALLERYDL_SHA256}  /usr/local/lib/gallery-dl/gallery_dl.whl" | sha256sum -c - \
    && chmod a+r /usr/local/lib/gallery-dl/gallery_dl.whl
COPY .docker/gallery-dl /usr/local/bin/gallery-dl
RUN chmod a+rx /usr/local/bin/gallery-dl && gallery-dl --version

# Add deno for runtime use (owned by app user for in-app updates). TARGETARCH
# is set by BuildKit for each platform being built; anything without a Linux
# deno build mapped here fails the build instead of shipping a foreign binary.
ARG TARGETARCH
ARG DENO_VERSION=2.9.10
RUN case "${TARGETARCH:-}" in \
        amd64) deno_arch=x86_64 ;; \
        arm64) deno_arch=aarch64 ;; \
        *) echo "Unsupported TARGETARCH '${TARGETARCH:-}': no deno build mapped for it" >&2; exit 1 ;; \
    esac && \
    curl -fsSL "https://github.com/denoland/deno/releases/download/v${DENO_VERSION}/deno-${deno_arch}-unknown-linux-gnu.zip" -o /tmp/deno.zip && \
    unzip -o /tmp/deno.zip -d /usr/local/bin && \
    chmod a+rx /usr/local/bin/deno && \
    rm /tmp/deno.zip && \
    mkdir -p /usr/share/doc/deno && \
    curl -fsSL "https://raw.githubusercontent.com/denoland/deno/v${DENO_VERSION}/LICENSE.md" -o /usr/share/doc/deno/LICENSE.md

# Copy and configure PHP
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY .docker/php.ini ${PHP_INI_DIR}/conf.d/custom.ini

# Create app user before copying files
RUN groupadd -g 1000 app && \
    useradd -u 1000 -g app -m app && \
    chown app:app /usr/local/bin/yt-dlp /usr/local/bin/deno /usr/local/lib/gallery-dl/gallery_dl.whl

# Copy supervisor configuration
COPY .docker/supervisord.conf /etc/supervisor/supervisord.conf

# Create required directories with proper permissions
RUN mkdir -p \
    storage/framework/{sessions,views,cache,testing} \
    storage/logs \
    storage/caddy \
    storage/app/db \
    bootstrap/cache \
    database \
    public/build \
    /home/app/.composer/cache \
    && chown -R 1000:1000 storage bootstrap/cache database public /home/app/.composer \
    && chmod -R 775 storage bootstrap/cache database public/build

# Copy vendor from composer builder
COPY --from=composer-builder --chown=app:app /app/vendor ./vendor

# Copy built frontend assets from frontend builder
COPY --from=frontend-builder --chown=app:app /app/public/build ./public/build

# Copy application files
COPY --chown=app:app . .

# Copy production env defaults. APP_KEY is intentionally NOT generated here:
# a build-time key would differ between image builds and silently invalidate all
# sessions (CSRF "419") on every update. The key must be supplied at runtime via
# the APP_KEY environment variable (see the deployment stack's .env).
COPY --chown=app:app .env.production .env

# Make start script executable
RUN chmod +x .docker/start.sh

USER app

# Add utilities to user bashrc
RUN cat .docker/utilities.sh >> ~/.bashrc

ENTRYPOINT [".docker/start.sh"]

# =============================================================================
# Stage 4: Development image (extends production)
# =============================================================================
FROM production AS development

USER root

# Install development tools
RUN apt-get update && apt-get install -yqq --no-install-recommends \
    vim \
    git \
    wget \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Add composer
COPY --from=composer-builder /usr/bin/composer /usr/bin/composer

# Copy development PHP config (zzz prefix ensures it loads last and overrides)
COPY .docker/php.dev.ini ${PHP_INI_DIR}/conf.d/zzz-dev.ini

ENV APP_ENV=local

USER app

ENTRYPOINT [".docker/start.sh"]
