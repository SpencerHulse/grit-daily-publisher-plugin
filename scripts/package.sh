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
  cp plugins/shared/{release-updates,plugin-upgrader,article-url-scope,article-search,library-reader,link-address}.php "$staging/$plugin/"
  chmod -R a+rX "$staging/$plugin"
  (cd "$staging" && zip -qr "$root/dist/$plugin.zip" "$plugin")
  unzip -tq "dist/$plugin.zip"
done
version="$(sed -n 's/^ \* Version: //p' plugins/grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php)"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
connector_version="$(sed -n 's/^ \* Version: //p' plugins/grit-daily-connector/grit-daily-connector.php)"
[[ "$connector_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
printf '{"version":"%s","connector_version":"%s"}\n' "$version" "$connector_version" > dist/dashboard-update.json
