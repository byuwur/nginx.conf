# Single-channel RTMP and HLS relay

Run one independent relay per client on a dedicated Ubuntu 24.04 or 26.04 LTS VPS. One encoder sends H.264 video and AAC audio. NGINX passes the encoded media through at the original resolution, frame rate and bitrate. It also packages the stream as HLS. There is no recording, transcoding, database, dashboard or FFmpeg runtime dependency.

## Deploy a VPS

The target OVHcloud VPS has 2 vCPUs, 4 GB RAM, 40 GB storage, a 500 Mbps connection and a public IPv4 address. Use systemd and Ubuntu's standard package repositories, including Universe.

**The installer takes over the system NGINX configuration.** It saves the original main file once at `/etc/nginx/nginx.conf.pre-relay`. Existing sites in `sites-enabled` and `conf.d` will no longer load. Keep the checkout outside any web root.

1. Choose a group name such as `group1`. Create a DNS A record for `group1.live.byuwur.co` pointing directly to this VPS. The listener is IPv4 only. Remove conflicting AAAA records.
2. Allow TCP 80 for Let's Encrypt and 443 for HTTPS. If you use an OVHcloud firewall, allow the streaming ports there too. See [Firewall](#firewall).
3. From this checkout, run `sudo bash install.sh`. Supply the group name and a certificate registration email if prompted. Enabling TLS accepts the Let's Encrypt subscriber agreement. At each port prompt, enter a custom port or press **Enter** to accept the number in brackets. A new installation defaults to **1935 for RTMP** and **1936 for RTMPS**. The installer skips the RTMPS prompt when that listener is disabled.
4. Save the OBS settings from the terminal or run `cat ~/rtmp_credentials` as the same administrator.

Each server has its own `/etc/stream-relay/.env` and independently generated key. Never copy a filled configuration between clients or put it in Git. To install unattended, provision this root-owned file **only on a new VPS** before running the installer.

```sh
sudo install -d -m 0700 /etc/stream-relay
sudo test -e /etc/stream-relay/.env || sudo install -m 0600 .env.example /etc/stream-relay/.env
sudoedit /etc/stream-relay/.env
sudo bash install.sh </dev/null
```

Set `GROUP_NAME` and, for a new TLS account, `CERTBOT_EMAIL`. Leave the key blank. Configuration management can provision the same file without an editor. Missing required answers with closed stdin cause an explicit failure.

The installer reuses installed packages and a versioned PHP-FPM socket. It installs missing dependencies through APT. With HLS enabled it downloads the Video.js 8.23.9 files once and verifies their pinned SHA-256 hashes. The installer checks IPv4 resolution, PHP, PHP-FPM, the systemd unit and the complete NGINX configuration against the installed modules. It checks service state, local endpoints and enabled TLS listeners before reporting success. Local checks cannot verify Internet reachability through a provider firewall.

## Firewall

When [UFW](https://ubuntu.com/server/docs/how-to/security/firewalls/) is installed, the installer adds an IPv4 allow rule for the `RTMP-Relay` application profile. It includes `RTMP_PORT` and, when `ENABLE_RTMPS=true`, `RTMPS_PORT`. Rerunning the installer updates that profile when the ports change. It leaves unrelated rules, SSH and the firewall's enabled state alone. Rules for inactive UFW take effect when you enable it.

If you use a different firewall or the **OVHcloud network firewall**, allow the same ports there yourself. Keep 8080 private. Check for earlier deny rules and review any old manual allowances separately.

For a new UFW setup, allow your actual SSH port before enabling the firewall. Keep your session open and test a second connection. This example assumes SSH on 22 and HTTPS enabled.

```sh
sudo apt-get install -y ufw
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow 22/tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo bash install.sh
sudo ufw app info RTMP-Relay
sudo ufw enable
sudo ufw status verbose
```

Port 80 serves HTTP and ACME challenges. Omit the rule for 443 if HTTPS is disabled. Turning off public RTMP playback still permits authenticated publishing on `RTMP_PORT`. To require encrypted publishing externally, restrict plain RTMP at the network firewall and leave loopback available for the TLS proxy.

## Configuration

[.env.example](.env.example) documents the defaults. Use one unquoted `KEY=value` per line and put comments on their own lines starting with `#`. The installer never sources the file or reads or changes `.bashrc`. It rejects duplicate, unknown and invalid settings. Empty optional fields use the defaults. An explicit `false` stays disabled. Legacy `0` and `1` flags and the earlier `SUBDOMAIN` spelling for `GROUP_NAME` are accepted.

| Variable                 | Default          | Meaning                                                                                                                 |
| ------------------------ | ---------------- | ----------------------------------------------------------------------------------------------------------------------- |
| `GROUP_NAME`             | Required         | DNS prefix, e.g. `group1`. Dotted prefixes work too.                                                                    |
| `BASE_DOMAIN`            | `live.byuwur.co` | The hostname is `GROUP_NAME.BASE_DOMAIN`.                                                                               |
| `RTMP_APP`               | `tv`             | Single RTMP application and first HLS path component.                                                                   |
| `STREAM_NAME`            | `stream`         | Only permitted stream name.                                                                                             |
| `RTMP_STREAM_KEY`        | Generated        | 32 random bytes encoded as 64 hexadecimal characters. Preserve it on updates.                                           |
| `RTMP_PORT`              | `1935`           | TCP port for RTMP publishing, playback and the RTMPS proxy's local connection.                                          |
| `RTMPS_PORT`             | `1936`           | Public TLS port when RTMPS is enabled.                                                                                  |
| `RECOMMENDED_BITRATE`    | `6000`           | Suggested OBS video rate in kbps.                                                                                       |
| `WARNING_BITRATE`        | `7000`           | Log when the combined incoming rate reaches this many kbps.                                                             |
| `MAX_BITRATE`            | `8000`           | Sustained total rate limit in kbps.                                                                                     |
| `BITRATE_GRACE_SECONDS`  | `15`             | Consecutive seconds above the maximum before disconnection.                                                             |
| `BITRATE_CHECK_INTERVAL` | `5`              | Seconds between incoming byte counter samples.                                                                          |
| `ENABLE_HLS`             | `true`           | Generate HLS and serve the player, playlist and segments.                                                               |
| `ENABLE_RTMP_PLAYBACK`   | `true`           | Allow public RTMP playback. Publishing still requires a key.                                                            |
| `ENABLE_HTTPS`           | `true`           | Enable HTTPS and prefer it for the player and HLS. HTTP stays available.                                                |
| `ENABLE_RTMPS`           | `true`           | Enable the [NGINX stream TLS proxy](https://nginx.org/en/docs/stream/ngx_stream_ssl_module.html) and prefer it for OBS. |
| `CERTBOT_EMAIL`          | Empty            | Registration email for a new Let's Encrypt account when either TLS listener is enabled.                                 |

Choose distinct TCP ports from 1024 to 65535 for active listeners. Port 8080 is reserved for internal requests. The installer checks for conflicts with other services before changing UFW or restarting NGINX.

Use 1–64 ASCII letters, digits, underscores or hyphens for the app and stream. The names `tests` and `__tests__` are reserved. Use positive integer rates and durations. Set the warning below the maximum, the recommendation at or below the maximum and the grace period to a multiple of the check interval.

On an upgrade without a private `.env`, the installer imports an existing `/etc/rtmp-relay/relay.ini` and preserves its key. Keep that legacy copy protected until you retire it. Subsequent runs use only `/etc/stream-relay/.env`.

## OBS and playback

In **Settings → Stream**, select **Custom**, leave account authentication off and copy the **OBS Server** and **OBS Stream Key** lines from the credentials file. Use H.264, CBR at 6000 kbps, two-second keyframes and AAC at 128 or 160 kbps. The stream key has the form `stream?token=<private key>`. Keep it out of playback URLs, screenshots and logs. Plain RTMP sends credentials in cleartext. Prefer RTMPS.

| Default connection | Example                                              |
| ------------------ | ---------------------------------------------------- |
| OBS server         | `rtmps://group1.live.byuwur.co:1936/tv`              |
| Plain RTMP server  | `rtmp://group1.live.byuwur.co/tv`                    |
| Web player         | `https://group1.live.byuwur.co/`                     |
| RTMP playback      | `rtmp://group1.live.byuwur.co/tv/stream`             |
| HLS playback       | `https://group1.live.byuwur.co/tv/stream/index.m3u8` |

With custom ports, use the updated URLs in `~/rtmp_credentials`. For example, with RTMP on 2980 and RTMPS on 4443, OBS uses `rtmps://group1.live.byuwur.co:4443/tv` and plain playback uses `rtmp://group1.live.byuwur.co:2980/tv/stream`. HLS URLs stay the same.

With default ports, plain playback also works by IPv4 at `rtmp://SERVER_IP/tv/stream` and `http://SERVER_IP/tv/stream/index.m3u8`. Viewers need no credentials. There is no viewer quota. Each viewer consumes roughly the full incoming bitrate plus overhead, subject to network, connection and file descriptor capacity.

HLS targets two-second fragments and a ten-second playlist. Keyframe spacing affects latency. Wait a few seconds after publishing. The byUwUr preview starts muted. If the stream is unavailable, select **Try again** after the encoder connects. Missing media returns 404. NGINX cleans up old segments under `/var/lib/nginx/hls` automatically, so a short playback window can remain after disconnect.

The [preview](rtmp/index.html) loads shared styles, icons and video controls from `byuwur/spa.js@v23` on jsDelivr. The VPS serves Video.js and the HLS stream. If the CDN is blocked, the local player still supports playback and retry with simpler styling. Publish the SPA.js tag and verify its CDN files before releasing the relay.

## How the relay works

### From checkout to running services

[`install.sh`](install.sh) runs [`render.php`](render.php) with PHP CLI. [`environment.php`](environment.php) reads `/etc/stream-relay/.env`, fills missing values from [`.env.example`](.env.example) and validates the settings. The renderer replaces placeholders such as `@RTMP_PORT@` in a temporary directory. Disabled features get empty NGINX includes so the same main configuration works on every VPS.

| What to change                              | Source in this checkout                                                                                        | Installed location                                                         |
| ------------------------------------------- | -------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------- |
| Worker, HTTP security and public routes     | [nginx.conf](nginx.conf), [site.conf](site.conf), [rtmp/hls.conf](rtmp/hls.conf)                               | `/etc/nginx/nginx.conf` and `/etc/nginx/relay/`                            |
| RTMP application and private HTTP endpoints | [rtmp.conf](rtmp.conf), [rtmp/site.conf](rtmp/site.conf)                                                       | `/etc/nginx/relay/rtmp.conf` and `local.conf`                              |
| TLS listeners and certificate renewal       | [tls/https.conf](tls/https.conf), [tls/rtmps.conf](tls/rtmps.conf), [tls/renew.sh](tls/renew.sh)               | `/etc/nginx/relay/` and `/etc/letsencrypt/renewal-hooks/deploy/rtmp-relay` |
| Publishing checks and bitrate limits        | [rtmp/config.php.in](rtmp/config.php.in), [rtmp/auth.php](rtmp/auth.php), [rtmp/monitor.php](rtmp/monitor.php) | `/usr/local/share/rtmp-relay/`                                             |
| Monitor startup and permissions             | [rtmp-relay.service](rtmp-relay.service)                                                                       | `/etc/systemd/system/rtmp-relay.service`                                   |
| Player and branding                         | [rtmp/index.html](rtmp/index.html), [logo](rtmp/byuwur.png), [backdrop](rtmp/studio.jpg)                       | `/var/www/rtmp-relay/index.html` and `/var/www/rtmp-relay/.public/`        |

### From OBS to viewers

1. OBS connects over RTMP or RTMPS. The TLS proxy forwards decrypted traffic to the same RTMP listener on loopback.
2. NGINX sends each publish request to PHP-FPM through the local HTTP server. PHP checks the application, stream name and supplied key against the settings in `config.php`. The generated file contains a SHA-256 digest, so the callback can authenticate publishers without reading `.env`.
3. The RTMP worker accepts the first authorized publisher and rejects competing ones. It forwards the original media to RTMP viewers and writes a rolling HLS playlist and segments for HTTP viewers.
4. The monitor polls `/stat` for the current publisher's incoming bytes. If the rate stays above the limit for the entire grace period, it requests a drop for that client ID. A new connection starts with a fresh measurement.

## Maintenance

Use the same administrator and checkout for maintenance. Back up the private configuration securely. For a routine update with dependencies already installed, run both steps from the checkout.

```sh
git pull --ff-only && sudo bash install.sh apply
```

Git updates the checkout. The installer deploys the files listed above. Keep server-specific changes in `/etc/stream-relay/.env` because the next run replaces edits to generated files. A player-only update leaves NGINX running. Refresh the browser to see it.

**Schedule changes to NGINX templates between broadcasts.** The installer compares generated files byte for byte. Even a comment change in an active NGINX configuration triggers a restart and disconnects current clients.

On an interactive reinstall, press **Enter** at each port prompt to keep the saved value. Changing a port restarts NGINX, so schedule it between broadcasts and update OBS. Unattended runs, `apply` and `rotate-key` read the ports from the private configuration without prompting.

At the key prompt, press **Enter** to keep the existing OBS key or type **yes** to rotate it. Unattended updates and `apply` keep the key without asking. Rotation updates `~/rtmp_credentials` and changes authorization on the next publish. Replace the OBS key before reconnecting.

| Task                                                 | Command                                                             |
| ---------------------------------------------------- | ------------------------------------------------------------------- |
| Display connection details privately                 | `cat ~/rtmp_credentials`                                            |
| Edit settings                                        | `sudoedit /etc/stream-relay/.env`                                   |
| Deploy the current checkout and settings without APT | `sudo bash install.sh apply`                                        |
| Generate a new publishing key                        | `sudo bash install.sh rotate-key`                                   |
| Check the streaming ports and UFW rules              | `sudo ufw app info RTMP-Relay` and `sudo ufw status verbose`        |
| Validate the installed configuration                 | `sudo nginx -t`                                                     |
| Check NGINX, the monitor and its PHP-FPM dependency  | `systemctl status nginx rtmp-relay 'php*-fpm.service'`              |
| Inspect bitrate warnings and drops                   | `sudo journalctl -u rtmp-relay -n 30 --no-pager`                    |
| Inspect rejected publishes                           | `sudo tail -n 30 /var/log/nginx/error.log`                          |
| Check TLS renewal                                    | `systemctl status certbot.timer` and `sudo certbot renew --dry-run` |

Key rotation alone leaves an active stream connected. Run `sudo bash install.sh` for interactive prompts or when an update requires missing packages.

For either TLS feature, Certbot requests one certificate per hostname using [HTTP-01 webroot validation](https://eff-certbot.readthedocs.io/en/stable/using.html#webroot). The systemd timer runs [automatic renewal](https://eff-certbot.readthedocs.io/en/stable/using.html#renewing-certificates). The deploy hook validates NGINX and restarts it only for the certificate used by this relay. It leaves unrelated services running. A changed NGINX configuration or a certificate restart disconnects active clients. Schedule configuration changes between broadcasts and enable automatic reconnection in OBS.

## Security and limits

- The environment directory is root-only (`0700`) and the environment file is `root:root` (`0600`). Each successful run refreshes the invoking administrator's `~/rtmp_credentials` (`0600`), including under sudo. The terminal shows the same summary. Redirected output hides the key. PHP receives only a SHA-256 digest and checks it with `hash_equals`. Keep access logging off and error logging at `warn` or higher.
- The public root is `/var/www/rtmp-relay`. Only the rendered player, Video.js, its stylesheet and the two images in `.public/` are installed there. The public server never executes PHP. The only FastCGI entry point is `/rtmp/auth.php` on `127.0.0.1:8080`. That listener also owns `/stat` and `/control/drop/publisher`. Local processes can access it, so use a dedicated, trusted host.
- [nginx.conf](nginx.conf) applies the public security rules before media routing, including during HTTP-01 setup and when HLS is disabled. It disables listing and symlinks, rejects TRACE and TRACK, and blocks hidden paths, nested test directories, PHP, configuration, credentials, backups, databases, build files and project documentation. Forbidden files normally return 403. Unmatched paths return 404. NGINX rejects TRACE with 405. The [response headers](https://nginx.org/en/docs/http/ngx_http_headers_module.html#add_header) apply to successes, redirects and errors. Keep child locations free of overriding `add_header` directives and [location shortcuts](https://nginx.org/en/docs/http/ngx_http_core_module.html#location) that skip the checks.
- Public exceptions are root `robots.txt`, `ads.txt`, `app-ads.txt`, `humans.txt`, `security.txt`, `manifest.json`, `assetlinks.json`, `sitemap.xml`, `sitemap_index.xml` and `browserconfig.xml`. Under `/.well-known/` only `security.txt`, `assetlinks.json` and individual ACME tokens are served. Only selected stylesheets, scripts, images and fonts are served under `/.public/`. Archives are allowed only under `/downloads/` and `/releases/`. Publish only trusted files there.
- One NGINX worker owns one live application and stream. The RTMP module rejects a second publisher without displacing the first and frees the slot on disconnect. Keep `worker_processes 1`. A graceful reload can overlap old and new workers. The per-connection `max_streams` setting cannot enforce global exclusivity.
- The PHP CLI monitor calculates incoming kbps from the difference in native per-stream byte counters and actual elapsed time. Viewer traffic is excluded. Three consecutive over-limit intervals trigger a drop by publisher client ID at the defaults. The first sample establishes a baseline, so detection can take one extra interval. A reconnect, worker change, counter reset, missed sample or in-limit interval clears the accumulated duration. Enforcement pauses if the monitor or statistics endpoint is unavailable. systemd restarts a failed monitor.

## Integration tests

Use an idle, disposable installation with default limits, both playback modes enabled and a throwaway key. The HTTP suite creates temporary public fixtures. The media suite passes the test key to an encoder process. FFmpeg is needed only for this test.

```sh
sudo bash tests/http.sh
sudo apt-get install -y --no-install-recommends ffmpeg
sudo bash tests/relay.sh
```

These tests cover the installed player and images, the UFW profile when present, permitted and forbidden files, encoded paths, ACME, response headers, internal endpoints, invalid credentials, alternative stream names, duplicate fields, competing publishers, simultaneous RTMP and HLS viewers, media types, warning and drop logs, and reconnection.

## License

[MIT](LICENSE.md) (c) Andrés Trujillo [Mateus] byUwUr
