#!/bin/sh
set -eu
[ "$#" -eq 2 ] || { echo 'Usage: check-php.sh <plugin-root> woocommerce|amember' >&2; exit 1; }
canonical=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
plugin=$(CDPATH= cd -- "$1" && pwd)
kind=$2
case "$kind" in
    woocommerce) main="$plugin/woocommerce-payment-gateway-app.php" ;;
    amember) main="$plugin/payment-gateway-app.php" ;;
    *) echo 'Unknown plugin kind' >&2; exit 1 ;;
esac
# The source roots exclude downloaded tooling and separate publisher checkouts.
files=$(mktemp)
trap 'rm -f "$files" "$files.class.php" "$files.neon"' EXIT HUP INT TERM
php -l "$main"
for directory in includes scripts tests; do
    if [ -d "$plugin/$directory" ]; then
        find "$plugin/$directory" -name '*.php' -type f -print0 > "$files"
        xargs -0 -n1 php -l < "$files"
    fi
done
for test_file in "$plugin"/tests/*.test.php; do
    [ "$(basename "$test_file")" = shared-contract.test.php ] && continue
    php "$test_file"
done
php "$canonical/tests/shared-contract.test.php" "$main" "$kind"
set -- "$main"
if [ -d "$plugin/includes" ]; then set -- "$@" "$plugin/includes"; fi
ruleset=generic-phpcs.xml
[ "$kind" != woocommerce ] || ruleset=phpcs.xml
php "$canonical/dev/vendor/bin/phpcs" --standard="$canonical/dev/$ruleset" --runtime-set installed_paths "$canonical/dev/vendor/wp-coding-standards/wpcs,$canonical/dev/vendor/phpcsstandards/phpcsextra,$canonical/dev/vendor/phpcsstandards/phpcsutils" "$@"
configuration="$plugin/dev/phpstan.neon"
if [ "$kind" = woocommerce ]; then
    php "$canonical/scripts/phpstan-class.php" "$main" "$files.class.php"
    configuration="$files.neon"
    printf 'includes:\n    - %s/dev/phpstan-woocommerce.neon\nparameters:\n    scanFiles:\n        - %s.class.php\n' "$canonical" "$files" > "$configuration"
fi
php -d memory_limit=512M "$canonical/dev/vendor/bin/phpstan" analyse --configuration="$configuration" --no-progress --error-format=table "$@"
