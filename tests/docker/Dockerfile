# PHP for the plugin's tests: WordPress's test suite with WooCommerce, PHPCS.
# Official images, from the public mirror (pulls need no Docker Hub sign-in).
ARG PHP=8.3
FROM public.ecr.aws/docker/library/php:${PHP}-cli
# PHP 7.4's image is Debian 11, whose security mirror is gone: its packages come from the main archive.
RUN if grep -q bullseye /etc/os-release; then sed -i '/bullseye-security/d;/bullseye-updates/d' /etc/apt/sources.list; fi \
	&& apt-get update \
	&& apt-get install -y --no-install-recommends git unzip curl ca-certificates libzip-dev default-mysql-client \
	&& docker-php-ext-install mysqli zip \
	&& rm -rf /var/lib/apt/lists/*
COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/bin/composer
RUN echo "memory_limit=1G" > /usr/local/etc/php/conf.d/memory.ini
WORKDIR /plugin
