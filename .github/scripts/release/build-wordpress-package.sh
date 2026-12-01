#!/usr/bin/env bash
# Builds and verifies the versioned WordPress plugin ZIP and its checksum in an official PHP image.
set -euo pipefail

: "${VERSION:?VERSION is required}"

docker run --rm -e VERSION -v "$PWD:/app" -w /app php:8.6-cli sh -euc '
  apt-get update -qq
  apt-get install -y -qq --no-install-recommends libzip-dev > /dev/null
  docker-php-ext-install -j"$(nproc)" zip > /dev/null
  php integrations/wordpress/build-plugin.php "--version=$VERSION"
  php tests/wordpress_mail.php
  cd integrations/wordpress/dist
  sha256sum "rkmail-wordpress-$VERSION.zip" > "rkmail-wordpress-$VERSION.zip.sha256"
'
