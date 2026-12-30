#!/bin/sh
# Builds the plugin zip merchants install. Usage: bin/build.sh [target.zip]
# The folder inside the zip is always tijaraq/, so updates replace the old version.
set -e
here=$(cd "$(dirname "$0")/.." && pwd)
target=${1:-"$here/tijaraq.zip"}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/tijaraq"
cd "$here"
cp -R tijaraq.php uninstall.php includes assets languages "$work/tijaraq/"
find "$work" -name .DS_Store -delete
cd "$work"
zip -rqX plugin.zip tijaraq
mkdir -p "$(dirname "$target")"
mv plugin.zip "$target"
echo "$target"
