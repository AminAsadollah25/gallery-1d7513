#!/usr/bin/env bash
# Maakt de map dist-mijndomein/ (en een zip) met alles wat op de webhosting moet:
# index.html + api.php + .htaccess + data/ (met .htaccess). config.php zet je zelf op de server.
set -euo pipefail
cd "$(dirname "$0")"
rm -rf dist-mijndomein dist-mijndomein.zip
mkdir -p dist-mijndomein/data
cp -R public/. dist-mijndomein/
cp php/api.php php/.htaccess php/config.sample.php dist-mijndomein/
cp php/data/.htaccess dist-mijndomein/data/
php -l dist-mijndomein/api.php >/dev/null
(cd dist-mijndomein && zip -qr ../dist-mijndomein.zip . -x '.*.swp')
echo "Klaar: dist-mijndomein/ en dist-mijndomein.zip"
