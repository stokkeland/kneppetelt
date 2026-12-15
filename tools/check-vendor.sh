#!/usr/bin/env bash
# Checks that the committed vendor/ is exactly what composer.lock installs, so
# nobody can change library code unnoticed. Used by CI. Needs composer.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

mkdir "$work/fresh" "$work/committed"
cp "$root/composer.json" "$root/composer.lock" "$work/fresh/"
COMPOSER_ROOT_VERSION=dev-main composer install -d "$work/fresh" \
    --no-dev --no-interaction --no-progress --no-scripts --no-plugins
cp -R "$root/vendor" "$work/committed/vendor"
rm "$work/committed/vendor/.htaccess" # ours, not Composer's

# Composer writes a random class suffix, and the commit it ran at, into its
# autoloader files. Nothing else may differ.
for tree in fresh committed; do
    sed -i -E 's/(ComposerAutoloaderInit|ComposerStaticInit)[0-9a-f]{32}/\1/g' \
        "$work/$tree/vendor/autoload.php" "$work/$tree/vendor/composer/autoload_real.php" \
        "$work/$tree/vendor/composer/autoload_static.php"
    sed -i -E "/'version' => 'dev-main'/{n;s/'reference' => .*/'reference' => -,/}" \
        "$work/$tree/vendor/composer/installed.php"
done

if ! diff -r --strip-trailing-cr "$work/committed/vendor" "$work/fresh/vendor"; then
    echo 'vendor/ differs from composer.lock. Run `composer install --no-dev` and commit the result.' >&2
    exit 1
fi
echo 'vendor/ matches composer.lock.'
