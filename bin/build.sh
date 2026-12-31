#!/bin/sh
# Builds the plugin zip merchants install. Usage: bin/build.sh [target.zip] [host]
# With a host (staging, a tunnel) the zip is for testing: it connects to that Tijaraq only. Never give it to merchants.
# The folder inside the zip is always tijaraq/, so updates replace the old version.
set -e
here=$(cd "$(dirname "$0")/.." && pwd)
target=${1:-"$here/tijaraq.zip"}
host=${2:-}
case "$host" in *[!a-z0-9.-]*) echo "Give the host only, such as staging.tijaraq.com" >&2; exit 1;; esac
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/tijaraq"
cd "$here"
cp -R tijaraq.php uninstall.php readme.txt includes assets languages "$work/tijaraq/"
find "$work" -name .DS_Store -delete
if [ -n "$host" ]; then
    main="$work/tijaraq/tijaraq.php"
    sed -e "s/^define('ECOMM_CONNECTOR_FILE'.*/&\\
defined('TIJARAQ_PLATFORM_HOST') || define('TIJARAQ_PLATFORM_HOST', '$host');/" \
        -e "s/^ \* Plugin Name:          Tijaraq$/ * Plugin Name:          Tijaraq (test: $host)/" "$main" > "$main.new"
    mv "$main.new" "$main"
    grep -q "'$host');" "$main" || { echo "The host could not be written into the plugin." >&2; exit 1; }
fi
cd "$work"
zip -rqX plugin.zip tijaraq
mkdir -p "$(dirname "$target")"
mv plugin.zip "$target"
echo "$target"
