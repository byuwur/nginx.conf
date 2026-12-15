#!/bin/bash
# File: install.sh
# Desc: Deploys the current checkout and private VPS settings to the system services.
# Deps: Ubuntu, APT, systemd and the templates beside this script.
# Copyright (c) 2026 Andrés Trujillo [Mateus] byUwUr

# ===== INSTALLATION MODE =====
set -Eeuo pipefail
cd "$(dirname "$0")"
# Report the failing line without echoing a command that might contain a credential.
trap 'echo "Relay setup failed at line $LINENO." >&2' ERR

# Stop before printing the connection summary.
fail() {
    echo "$1" >&2
    exit 1
}

(( EUID == 0 )) || fail "Run with sudo bash install.sh [apply|rotate-key]"
action=${1:-install}
app=/usr/local/share/rtmp-relay
config=/etc/stream-relay/.env
web=/var/www/rtmp-relay
# Only a full install can provision a new VPS or install missing packages.
case "$action" in
    install) ;;
    apply|rotate-key) [[ -f $config ]] || fail "Run install.sh first." ;;
    *) fail "Usage: sudo bash install.sh [apply|rotate-key]" ;;
esac

# ===== ADMINISTRATOR AND PRIVATE FILES =====
# Under sudo, HOME may belong to root. Resolve the invoking user's actual home.
IFS=: read -r admin _ _ _ _ home _ < <(getent passwd "${SUDO_UID:-${SUDO_USER:-0}}")
[[ $home == /* && -d $home ]] || fail "Cannot resolve the administrator's home directory."
credentials=$home/rtmp_credentials
# The staging directory holds the raw key until installation succeeds or aborts.
stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT
mkdir "$stage/relay"
install -d -m 0700 -o root -g root /etc/stream-relay
if [[ -e $config ]]; then
    chown root:root "$config"
    chmod 0600 "$config"
elif [[ -f /etc/rtmp-relay/relay.ini ]]; then
    chown root:root /etc/rtmp-relay/relay.ini
    chmod 0600 /etc/rtmp-relay/relay.ini
fi

# ===== UBUNTU PACKAGES AND PHP-FPM =====
updated=false

# Install only missing packages. TLS may request a second batch using the same APT index.
ensure_packages() {
    local package missing=()
    for package in "$@"; do
        if [[ $(dpkg-query -W -f='${db:Status-Status}' "$package" 2>/dev/null) != installed ]]; then
            missing+=("$package")
        fi
    done
    if (( ${#missing[@]} )); then
        [[ $action == install ]] || fail "Missing ${missing[*]}. Run sudo bash install.sh."
        if ! $updated; then
            apt-get update
            updated=true
        fi
        DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "${missing[@]}"
    fi
}

# Print the newest compatible FPM version. The CLI can use a different version.
fpm_version() {
    local binary
    for binary in /usr/sbin/php-fpm[0-9]*; do
        if [[ -x $binary && $binary =~ php-fpm([0-9]+\.[0-9]+)$ ]] &&
            dpkg --compare-versions "${BASH_REMATCH[1]}" ge 8.1; then
            echo "${BASH_REMATCH[1]}"
        fi
    done | sort -V | tail -1
}

packages=(nginx libnginx-mod-rtmp curl ca-certificates)
# Minimal Ubuntu images may omit ss, used below to check occupied ports.
if ! command -v ss >/dev/null; then
    packages+=(iproute2)
fi
# The CLI monitor needs SimpleXML. Match its extension to the CLI binary already on PATH.
if ! command -v php >/dev/null || ! php -r 'exit(PHP_VERSION_ID < 80100 ? 1 : 0);'; then
    packages+=(php-cli php-xml)
elif ! php -r 'exit(extension_loaded("simplexml") ? 0 : 1);'; then
    packages+=("php$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')-xml")
fi
if [[ -z $(fpm_version) ]]; then
    packages+=(php-fpm)
fi
ensure_packages "${packages[@]}"
php -r 'exit(PHP_VERSION_ID >= 80100 && extension_loaded("simplexml") ? 0 : 1);' ||
    fail "PHP CLI 8.1 or later with SimpleXML is required."
version=$(fpm_version)
[[ -n $version ]] || fail "PHP-FPM 8.1 or later is required."
fpm=php$version-fpm
"/usr/sbin/php-fpm$version" -t

# ===== CONFIGURATION AND PORT CHECKS =====
# nginx -t does not bind sockets. Allow NGINX to keep its current ports on a rerun.
check_port() {
    local listeners
    listeners=$(ss -H -ltnp "sport = :$1")
    if [[ -n $listeners ]] && grep -qv '"nginx"' <<< "$listeners"; then
        fail "TCP port $1 is already in use by another service. Choose a different port."
    fi
}

# Let PHP parse .env once. Only the hostname, ports and Certbot email cross into Bash.
php render.php "$stage" "$action" "$fpm" "$credentials"
read -r host port rtmps_port email < "$stage/settings"
check_port "$port"
ports=$port
# Check and advertise the TLS port only when the rendered listener is enabled.
if [[ -s $stage/relay/rtmps.conf ]]; then
    check_port "$rtmps_port"
    ports+=",$rtmps_port"
fi
# Preserve the first generated key if DNS or certificate setup needs a second attempt.
if [[ ! -f $config ]]; then
    install -m 0600 "$stage/.env" "$config"
fi
getent ahostsv4 "$host" >/dev/null || fail "Cannot resolve $host to IPv4. Check its DNS A record."
for file in rtmp/auth.php rtmp/monitor.php "$stage/config.php"; do
    php -l "$file"
done
systemd-analyze verify "$stage/rtmp-relay.service"

# ===== PLAYER AND NGINX DEPLOYMENT HELPERS =====
# Reuse a local Video.js file only if it matches the pinned SHA-256 digest.
player_asset() {
    if [[ -f $web/$1 ]] && echo "$2  $web/$1" | sha256sum --check --status; then
        return
    fi
    curl -fsSL --max-time 30 --retry 2 "https://vjs.zencdn.net/8.23.9/$1" -o "$stage/$1"
    echo "$2  $stage/$1" | sha256sum --check
    install -m 0644 "$stage/$1" "$web/"
}

# Validate the staged tree and the installed copy. Restart only when a file changed,
# since a graceful reload can leave two workers accepting publishers at once.
install_nginx() {
    local dir=$1 file target operation=start
    nginx -t -c "$dir/nginx.conf"
    for file in "$dir"/relay/*.conf "$dir/nginx.conf"; do
        target="/etc/nginx/${file#"$dir"/}"
        if ! cmp -s "$file" "$target"; then
            install -m 0644 "$file" "$target"
            operation=restart
        fi
    done
    nginx -t
    systemctl "$operation" nginx
}

# ===== RUNTIME DIRECTORIES AND ORIGINAL CONFIGURATION =====
# PHP and writable HLS segments live outside the public document root.
install -d -m 0755 "$app" "$web" /etc/nginx/relay
install -d -o www-data -g www-data -m 0750 /var/lib/nginx/hls
if [[ ! -e /etc/nginx/nginx.conf.pre-relay ]]; then
    cp -p /etc/nginx/nginx.conf /etc/nginx/nginx.conf.pre-relay
fi

# ===== TLS CERTIFICATE AND RENEWAL =====
# HTTPS and RTMPS share one certificate. Only RTMPS needs the stream module.
services=("$fpm" nginx rtmp-relay.service)
if [[ -s $stage/relay/https.conf || -s $stage/relay/rtmps.conf ]]; then
    packages=(certbot openssl)
    if [[ -s $stage/relay/rtmps.conf ]]; then
        packages+=(libnginx-mod-stream)
    fi
    ensure_packages "${packages[@]}"
    live=/etc/letsencrypt/live/$host
    if [[ ! -s $live/fullchain.pem || ! -s $live/privkey.pem ]]; then
        # The first HTTP-01 challenge needs port 80 before the certificate exists.
        # Keep the public security rules and leave the TLS and streaming includes empty.
        if [[ ! -f /etc/nginx/relay/site.conf ]]; then
            mkdir -p "$stage/bootstrap/relay"
            cp nginx.conf "$stage/bootstrap/"
            cp "$stage/relay/site.conf" "$stage/bootstrap/relay/"
            touch "$stage"/bootstrap/relay/{local,rtmp,rtmps,https,hls}.conf
            install_nginx "$stage/bootstrap"
        else
            nginx -t
            systemctl start nginx
        fi
        options=()
        if [[ -n $email ]]; then options+=(--email "$email"); fi
        certbot certonly --non-interactive --agree-tos --webroot -w "$web" --preferred-challenges http \
            --cert-name "$host" -d "$host" "${options[@]}"
    fi
    openssl verify -verify_hostname "$host" -untrusted "$live/chain.pem" "$live/cert.pem"
    install -Dm 0755 tls/renew.sh /etc/letsencrypt/renewal-hooks/deploy/rtmp-relay
    systemctl enable --now certbot.timer
    services+=(certbot.timer)
fi

# Validate the complete configuration with the requested modules and certificates in place.
nginx -t -c "$stage/nginx.conf"

# ===== STREAMING FIREWALL RULES =====
# A named UFW profile lets port changes replace only the relay's allowances.
# Leave firewall activation, SSH and the provider's network rules to the administrator.
if command -v ufw >/dev/null; then
    profile=/etc/ufw/applications.d/rtmp-relay
    cat > "$stage/rtmp-relay" <<EOF
[RTMP-Relay]
title=RTMP relay
description=Public streaming ports
ports=$ports/tcp
EOF
    if ! cmp -s "$stage/rtmp-relay" "$profile"; then
        install -m 0644 "$stage/rtmp-relay" "$profile"
        ufw app update RTMP-Relay
    fi
    ufw allow from 0.0.0.0/0 to any app RTMP-Relay
    echo "Configured UFW profile RTMP-Relay for TCP $ports. Check the OVHcloud firewall separately."
else
    echo "UFW is not installed. Allow TCP $ports in any host or OVHcloud firewall." >&2
fi

# ===== PUBLIC PLAYER =====
# NGINX serves the installed copy. Deploy only the public assets from this checkout.
# With HLS disabled the empty routing include makes the root URL return 404.
expected=404
if [[ -s $stage/relay/hls.conf ]]; then
    player_asset video-js.css fa362aecd5c3248ab96dfb98a97644f1d0fcf851a97cc6f52f3fe0295778a1c6
    player_asset video.min.js e0827ebd05b58e45b8667a36a6764d6e07dec475b142bc371b56aca7476f026c
    install -d -m 0755 "$web/.public"
    install -C -m 0644 rtmp/byuwur.png rtmp/studio.jpg "$web/.public/"
    install -C -m 0644 "$stage/index.html" "$web/"
    expected=200
fi

# ===== PHP AND SERVICE ACTIVATION =====
# Compare files before copying. The long-running monitor reads config.php at startup,
# and FPM may cache the callback or its configuration between requests.
monitor=start
pool=start
if ! cmp -s "$stage/config.php" "$app/config.php" || ! cmp -s rtmp/auth.php "$app/auth.php"; then
    pool=reload-or-restart
    monitor=restart
fi
if ! cmp -s rtmp/monitor.php "$app/monitor.php" || ! cmp -s "$stage/rtmp-relay.service" /etc/systemd/system/rtmp-relay.service; then
    monitor=restart
fi
# Keep .env root-only. The service account checks the key through the digest in config.php.
install -C -m 0600 "$stage/.env" "$config"
install -C -m 0644 rtmp/auth.php rtmp/monitor.php "$app/"
install -C -m 0640 -g www-data "$stage/config.php" "$app/"
install -C -m 0644 "$stage/rtmp-relay.service" /etc/systemd/system/
systemctl daemon-reload
systemctl enable "$fpm" nginx rtmp-relay.service
# The publish callback needs the FPM socket before NGINX can accept an encoder.
systemctl "$pool" "$fpm"
[[ -S /run/php/$fpm.sock ]] || fail "Missing PHP-FPM socket /run/php/$fpm.sock"
install_nginx "$stage"
systemctl "$monitor" rtmp-relay.service

# ===== SERVICE AND LISTENER CHECKS =====
for service in "${services[@]}"; do
    systemctl is-active --quiet "$service" || fail "$service is inactive"
done

# Expect an HTTP status from the local listener. Pass remaining arguments to curl.
probe() {
    local code
    code=$(curl --noproxy '*' --max-time 5 -sS -o /dev/null -w '%{http_code}' "${@:2}")
    [[ $code == "$1" ]] || fail "Expected HTTP $1 from $2, got $code."
}

probe 200 http://127.0.0.1:8080/stat
# An incomplete publish must reach PHP and be rejected, even when the relay is idle.
probe 403 http://127.0.0.1:8080/rtmp/auth.php -d 'call=publish'
probe "$expected" http://127.0.0.1/
if [[ -s $stage/relay/hls.conf ]]; then
    probe 200 http://127.0.0.1/.public/byuwur.png
    probe 200 http://127.0.0.1/.public/studio.jpg
fi
# shellcheck disable=SC2016
php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1]) ? 0 : 1);' "$port" || fail "RTMP port $port is unavailable."
# Connect locally while verifying the public hostname presented to TLS clients.
if [[ -s $stage/relay/https.conf ]]; then
    probe "$expected" "https://$host/" --resolve "$host:443:127.0.0.1"
fi
if [[ -s $stage/relay/rtmps.conf ]]; then
    timeout 5 openssl s_client -connect "127.0.0.1:$rtmps_port" -servername "$host" \
        -verify_hostname "$host" -verify_return_error </dev/null >/dev/null || fail "RTMPS TLS check failed on port $rtmps_port."
fi

# ===== PRIVATE CONNECTION DETAILS =====
# Replace the credentials file as its owner so a home-directory symlink cannot redirect a root write.
# A temporary file in the same directory keeps the old copy intact until the rename.
# shellcheck disable=SC2016
runuser -u "$admin" -- bash -ec '
    tmp=$(mktemp "$1/.rtmp_credentials.XXXXXXXX")
    trap "rm -f -- \"\$tmp\"" EXIT
    cat > "$tmp"
    mv -fT "$tmp" "$1/rtmp_credentials"
' _ "$home" < "$stage/credentials"
# Keep the raw key out of redirected output, including unattended install logs.
if [[ -t 1 ]]; then
    cat "$stage/credentials"
else
    sed 's/?token=.*/?token=<see credentials file>/' "$stage/credentials"
fi
