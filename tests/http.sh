#!/bin/bash
# Only use on a disposable installation. Never replace existing public files.
set -euo pipefail
umask 022
cd /var/www/rtmp-relay
fixtures=()
headers=$(mktemp)
trap 'rm -f -- "$headers" "${fixtures[@]}"' EXIT

fixture() {
    mkdir -p "$(dirname "$1")"
    (set -C; echo 'relay test fixture' > "$1")
    fixtures+=("$1")
}

# Check the final response, including headers on redirects and errors.
check() {
    local code line
    code=$(curl --path-as-is -sS --max-time 4 -o /dev/null -D "$headers" \
        -H 'X-Forwarded-For: 127.0.0.1' -X "${3:-GET}" -w '%{http_code}' "http://127.0.0.1/$2")
    if [[ $code != "$1" ]]; then
        echo "$2 returned $code, expected $1" >&2
        exit 1
    fi
    for line in 'X-Content-Type-Options: nosniff' 'X-Frame-Options: SAMEORIGIN' \
                'Referrer-Policy: strict-origin-when-cross-origin'; do
        grep -Fqi "$line" "$headers" || { echo "Missing $line on /$2" >&2; exit 1; }
    done
}

check 200 ""
check 302 rtmp/
check 200 video-js.css
check 200 video.min.js
check 405 "" TRACE
check 403 "" TRACK
for file in robots.txt ads.txt app-ads.txt humans.txt security.txt .well-known/security.txt \
            manifest.json assetlinks.json .well-known/assetlinks.json sitemap.xml sitemap_index.xml \
            browserconfig.xml .well-known/acme-challenge/relay_test-1 .public/icons/logo.svg \
            downloads/relay.zip releases/v1/relay.tar.gz; do
    fixture "$file"
    check 200 "$file"
done
check 200 '%72obots.txt'
check 200 '.well-known/acme-challenge/relay_test-1?check=1'
echo "PASS standard files, ACME, public assets, approved archives and headers"

for file in .env .git/config .public/.env .public/tests/logo.svg uploads/nested/shell.php \
            assets/preview.PHP8 .public/shell.php.js downloads/.git/file.zip releases/__tests__/file.zip; do
    fixture "$file"
    check 403 "$file"
done
for path in .env.local config.env rtmp_credentials nested/.git/HEAD a/tests/b.js __tests__/a a/B/__TESTS__/file \
            %2eenv '%2Egit%2Fconfig' '%252eenv' 'a/%5F%5Ftests%5F%5F/b' '%74ests/a' \
            'nested%2F.env' 'assets/preview%2ePHP8' 'hidden%2eInI?x=1' .well-known/private \
            .well-known/acme-challenge/.env .well-known/acme-challenge/nested/test.php \
            .public/.private/test.js a/.public/image.png .publicity/logo.svg downloads/.env \
            private/robots.txt uploads/manifest.json assets/sitemap.xml uploads/file.zip \
            downloads-backup/test.zip assets/entry.php/path rtmp/auth.php private.Phtml \
            'draft~' Dockerfile Makefile Vagrantfile Procfile Gemfile Rakefile; do
    check 403 "$path"
done
for ext in bak backup old orig save tmp temp swp swo rej dist sample log dump sql sqlite sqlite3 \
           db ini conf cfg cnf pem key p12 pfx jks keystore inc phps sh rb lock txt json xml yaml \
           yml md markdown zip rar 7z tar tgz gz bz2 xz zst; do
    check 403 "nested/file.${ext^^}"
done
for path in missing stat control/drop/publisher 'control/drop/publisher?app=foo' .public/ downloads/; do
    check 404 "$path"
done
echo "PASS blocked paths, methods, sensitive files, private routes and error headers"
