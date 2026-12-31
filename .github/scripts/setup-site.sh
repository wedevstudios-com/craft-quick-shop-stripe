#!/usr/bin/env bash
# Creates a Craft site with Quick Shop, this add-on and Pest, for tests/run.
# Usage: setup-site.sh 4|5|6 <folder with quick-shop and quick-shop-stripe> <site-path>
set -euo pipefail
MAJOR="$1"
PLUGINS="$2"
SITE="$3"
case "$MAJOR" in
  4) STARTER="craftcms/craft:^4.0"; STABILITY=stable; PEST="pestphp/pest:^3.8" ;;
  5) STARTER="craftcms/craft:^5.0"; STABILITY=stable; PEST="pestphp/pest:^3.8 || ^4.0 || ^5.0" ;;
  6) STARTER="craftcms/craft:^6.0.0-beta.1"; STABILITY=beta; PEST="pestphp/pest:^4.0 || ^5.0" ;;
  *) echo "Usage: setup-site.sh 4|5|6 <plugins-path> <site-path>" >&2; exit 1 ;;
esac

composer create-project "$STARTER" "$SITE" --stability="$STABILITY" --no-scripts --no-install --no-interaction --no-progress
cd "$SITE"
if [ -f composer.json.default ]; then rm -f composer.json && mv composer.json.default composer.json; fi
for package in yiisoft/yii2-composer pestphp/pest-plugin craftcms/plugin-installer php-http/discovery; do
  composer config --no-plugins "allow-plugins.$package" true
done
composer config minimum-stability dev
composer config prefer-stable true
composer config repositories.plugins "{\"type\":\"path\",\"url\":\"$PLUGINS/quick-shop*\",\"options\":{\"symlink\":true,\"versions\":{\"wedevstudios/craft-quick-shop\":\"1.0.0\",\"wedevstudios/craft-quick-shop-stripe\":\"1.0.0\"}}}"
if [ "$MAJOR" != 6 ]; then
  # The starter's developer tools need an older PHP parser than Pest does.
  composer remove --dev craftcms/generator yiisoft/yii2-shell --no-update --no-interaction
else
  composer require "craftcms/yii2-adapter:^6.0.0-beta.7" --no-update --no-interaction
fi
composer require "wedevstudios/craft-quick-shop:^1.0" "wedevstudios/craft-quick-shop-stripe:^1.0" --no-update --no-interaction
composer require --dev "$PEST" "vlucas/phpdotenv:^5.4" "phpstan/phpstan:^2.1" --no-update --no-interaction
composer update --no-interaction --no-progress --no-scripts
if [ "$MAJOR" = 6 ]; then
  cp .env.example .env
  php artisan key:generate --ansi
  # Publishes the control panel's scripts and styles.
  composer run-script post-autoload-dump
  composer run-script post-update-cmd
fi
