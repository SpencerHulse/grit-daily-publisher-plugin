#!/usr/bin/env bash
set -euo pipefail
: "${GRIT_TEST_WP:?Set GRIT_TEST_WP to a disposable WordPress installation}"
stage=$(mktemp -d)
for file in dist/grit-daily-{connector,publishing-dashboard}.zip; do
    php -r '$zip=new ZipArchive(); if ($zip->open($argv[1]) !== true) exit(1); if (!$zip->extractTo($argv[2])) exit(1);' "$file" "$stage"
done
cp tests/{public-load,submission-performance,library-performance,library,journal}.php "$stage/"
echo '### Packaged WordPress performance checks'
echo '```'
for mode in public widget sync ajax cron alternate library upload review; do
    echo "Testing $mode"
    script=public-load
    if [[ $mode == upload || $mode == review ]]; then script=submission-performance; fi
    if [[ $mode == library ]]; then script=library-performance; fi
    php -d opcache.enable_cli=0 "$stage/$script.php" "$mode" 2>&1 | tee "$stage/result"
    grep -q '^PASS ' "$stage/result"
done
echo '```'
