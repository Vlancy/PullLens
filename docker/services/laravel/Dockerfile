FROM php:8.4-fpm-bookworm AS base

# Defaulted so the image builds standalone, without compose supplying the host's own
# ids. The published image is built with these defaults; the remapping below only earns
# its keep for a source build on a host whose user is not 1000.
ARG UID=1000
ARG GID=1000

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer \
    TZ=UTC

WORKDIR /var/www/html

# `upgrade` before `install`: the base image's own Debian packages are frozen at
# whenever it was published, and several carry fixes that Debian has since shipped.
# Without this the final image inherits them even though a patch exists upstream.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        libicu-dev \
        libonig-dev \
        libpq-dev \
        libzip-dev \
    && docker-php-ext-install \
        bcmath \
        intl \
        pcntl \
        pdo_pgsql \
        pgsql \
        sockets \
        zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# gitleaks: the free, MIT-licensed secret scanner behind "PullLens / Secrets".
# Pinned and checksum-verified so a compromised release asset cannot slip in.
ARG GITLEAKS_VERSION=8.28.0
ARG GITLEAKS_SHA256_X64=a65b5253807a68ac0cafa4414031fd740aeb55f54fb7e55f386acb52e6a840eb
ARG GITLEAKS_SHA256_ARM64=eff65261156100e5d94a6b3dec313d532fddfe19ae1590bf7a2b4f2699128356
ARG TARGETARCH
RUN set -eux; \
    case "${TARGETARCH:-amd64}" in \
        amd64) arch=x64; sum="${GITLEAKS_SHA256_X64}" ;; \
        arm64) arch=arm64; sum="${GITLEAKS_SHA256_ARM64}" ;; \
        *) echo "unsupported arch ${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/gitleaks.tar.gz \
        "https://github.com/gitleaks/gitleaks/releases/download/v${GITLEAKS_VERSION}/gitleaks_${GITLEAKS_VERSION}_linux_${arch}.tar.gz"; \
    echo "${sum}  /tmp/gitleaks.tar.gz" | sha256sum -c -; \
    tar -xzf /tmp/gitleaks.tar.gz -C /usr/local/bin gitleaks; \
    rm /tmp/gitleaks.tar.gz; \
    gitleaks version

# Trivy: the free, Apache-2.0 scanner behind "PullLens / Vulnerabilities".
# v0.74.0 is the newest stable release and no GitHub security advisory affects it.
# Trivy's own 0.69.4 release was compromised in March 2026 (GHSA-69fq-xp46-6x23),
# which is exactly why this is pinned and checksum-verified.
ARG TRIVY_VERSION=0.74.0
ARG TRIVY_SHA256_X64=2ae6fe3ee734b7fdf11335663e18c75ea12dccc76062f09f164a3b0f8be4371a
ARG TRIVY_SHA256_ARM64=b94ce1976bbf3c15b514b605ee88be7c6d94a29be2302847ff01cb794d47aad5
RUN set -eux; \
    case "${TARGETARCH:-amd64}" in \
        amd64) arch=64bit; sum="${TRIVY_SHA256_X64}" ;; \
        arm64) arch=ARM64; sum="${TRIVY_SHA256_ARM64}" ;; \
        *) echo "unsupported arch ${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/trivy.tar.gz \
        "https://github.com/aquasecurity/trivy/releases/download/v${TRIVY_VERSION}/trivy_${TRIVY_VERSION}_Linux-${arch}.tar.gz"; \
    echo "${sum}  /tmp/trivy.tar.gz" | sha256sum -c -; \
    tar -xzf /tmp/trivy.tar.gz -C /usr/local/bin trivy; \
    rm /tmp/trivy.tar.gz; \
    trivy --version

RUN if getent group "${GID}" >/dev/null; then \
        usermod -g "${GID}" www-data; \
    else \
        groupmod -g "${GID}" www-data; \
    fi \
    && if ! getent passwd "${UID}" >/dev/null; then \
        usermod -u "${UID}" www-data; \
    fi

COPY docker/config/php/php.ini /usr/local/etc/php/conf.d/pulllens.ini
COPY docker/config/php-fpm/zz-pulllens.conf /usr/local/etc/php-fpm.d/zz-pulllens.conf

COPY docker/services/laravel/bin/ /usr/local/bin/
RUN chmod +x /usr/local/bin/pulllens-*

# The entrypoint reconciles the storage volume's ownership before anything runs. A
# compose `command:` arrives as its "$@", so the workers keep overriding CMD as before.
ENTRYPOINT ["/usr/local/bin/pulllens-entrypoint"]

EXPOSE 9000

CMD ["php-fpm"]

# ---------------------------------------------------------------------------------
# The toolchain that produces vendor/ and public/build, and which the runtime must not
# inherit. Node, npm, git and Composer are needed to build PullLens and are useless to
# a running one - and every one of them is attack surface in an image anyone can pull.
# Keeping them in a stage that is thrown away is what lets the published image carry no
# vulnerabilities its own base does not already have.
# ---------------------------------------------------------------------------------
FROM base AS build

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        gnupg \
        unzip \
        zip \
    && curl -fsSL https://deb.nodesource.com/setup_24.x | bash - \
    && apt-get install -y --no-install-recommends nodejs \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress --no-scripts

# Kept root-owned on purpose: npm runs as root here, and a lockfile owned by another
# user is what turns an install into an EACCES failure.
COPY package.json package-lock.json ./
RUN npm config set fetch-retries 5 \
    && npm config set fetch-retry-mintimeout 20000 \
    && npm config set fetch-retry-maxtimeout 120000 \
    && npm ci --include=dev --ignore-scripts=false

COPY . .

RUN php artisan package:discover --ansi \
    && npm run build

# ---------------------------------------------------------------------------------
# The published image: PHP, the application, and the assets the build stage compiled.
# ---------------------------------------------------------------------------------
FROM base AS production

# Stamped by the release workflow from the git tag. Deliberately NOT named
# PULLLENS_VERSION: that one is a Compose variable living in .env, which reaches the
# container through env_file - and a real environment variable beats an image ENV, so
# reusing the name would make every instance report whatever tag selector was in .env
# rather than what it actually is.
ARG PULLLENS_RELEASE=source
ENV PULLLENS_RELEASE=${PULLLENS_RELEASE}

COPY --chown=www-data:www-data . .
COPY --from=build --chown=www-data:www-data /var/www/html/vendor ./vendor
COPY --from=build --chown=www-data:www-data /var/www/html/public/build ./public/build

# Composer is borrowed for one command and not kept: the autoloader has to be rebuilt
# because the application files arrived after `composer install` ran in the other
# stage. package:discover is re-run here for the same reason - its manifest names
# paths inside this image.
RUN --mount=type=bind,from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    composer dump-autoload --no-dev --optimize --no-interaction \
    && php artisan package:discover --ansi \
    && mkdir -p storage bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

# ---------------------------------------------------------------------------------
# One container that is the whole application - Nginx, PHP-FPM, Horizon and the scheduler
# - for compose.coolify.yml. The release workflow and compose.yml both name `production`
# as their target, so nothing here reaches the published image.
# ---------------------------------------------------------------------------------
FROM production AS coolify

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx supervisor \
    && rm -rf /var/lib/apt/lists/* \
    && chown -R www-data:www-data /var/lib/nginx /var/log/nginx

ENV PHP_FPM_MAX_CHILDREN=10 \
    HOME=/tmp

COPY docker/services/coolify/nginx.conf /etc/nginx/nginx.conf
COPY docker/services/coolify/supervisord.conf /etc/supervisor/supervisord.conf
# Pool files load alphabetically and the last value wins.
COPY docker/services/coolify/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-coolify.conf
COPY --chmod=755 docker/services/coolify/pulllens-coolify docker/services/coolify/pulllens-exit-on-fatal /usr/local/bin/

USER www-data

EXPOSE 8080

# The base image asks for QUIT, which is PHP-FPM's graceful stop. Here it is supervisord
# that receives the signal, and TERM is what makes it stop its children in order.
STOPSIGNAL SIGTERM

CMD ["pulllens-coolify"]
