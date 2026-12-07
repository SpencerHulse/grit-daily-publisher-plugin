#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist
staging="$(mktemp -d)"
trap 'rm -rf -- "$staging"' EXIT
root="$PWD"
for plugin in grit-daily-publishing-dashboard grit-daily-connector; do
  rm -f "dist/$plugin.zip"
  cp -R "plugins/$plugin" "$staging/"
  chmod -R a+rX "$staging/$plugin"
  (cd "$staging" && zip -qr "$root/dist/$plugin.zip" "$plugin")
  unzip -tq "dist/$plugin.zip"
done
version="$(sed -n 's/^ \* Version: //p' plugins/grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php)"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
printf '{"version":"%s"}\n' "$version" > dist/dashboard-update.json
