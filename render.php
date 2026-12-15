<?php

declare(strict_types=1);

if (PHP_SAPI !== "cli" || $argc !== 5) {
  exit(1);
}

require __DIR__ . "/environment.php";
// === PHP ===

// ===== INSTALLER INPUTS =====
// install.sh owns the temporary directory. The credentials path is for display in the summary.
[, $stage, $action, $fpm, $credentials] = $argv;
$config = environment($stage, $action);
$host = $config["HOST"];
$app = $config["RTMP_APP"];
$name = $config["STREAM_NAME"];
$port = $config["RTMP_PORT"];
$rtmpsPort = $config["RTMPS_PORT"];
$hls = $config["ENABLE_HLS"] === "true";
$play = $config["ENABLE_RTMP_PLAYBACK"] === "true";
$https = $config["ENABLE_HTTPS"] === "true";
$rtmps = $config["ENABLE_RTMPS"] === "true";
// Match the field order read by install.sh. Keep the optional email last and the key out of Bash.
writeFile("$stage/settings", "$host $port $rtmpsPort {$config['CERTBOT_EMAIL']}\n");

// ===== TEMPLATE VALUES =====
// These values also apply to the public player. Keep the publishing key and its digest private.
$values = [
  "@HOST@" => $host,
  "@FPM@" => $fpm,
  "@RTMP_APP@" => $app,
  "@STREAM_NAME@" => $name,
  "@RTMP_PORT@" => $port,
  "@RTMPS_PORT@" => $rtmpsPort,
  "@PLAY@" => $play ? "allow" : "deny",
  "@HLS@" => $hls ? "on" : "off"
];
foreach (["WARNING_BITRATE", "MAX_BITRATE", "BITRATE_GRACE_SECONDS", "BITRATE_CHECK_INTERVAL"] as $field) {
  $values["@$field@"] = $config[$field];
}

// ===== STAGED FILES =====
// Map each output to its source. A disabled feature gets a zero-byte include so NGINX
// can always load the same paths and install.sh can test which features are enabled.
$templates = [
  "nginx.conf" => "nginx.conf",
  "relay/site.conf" => "site.conf",
  "relay/local.conf" => "rtmp/site.conf",
  "relay/rtmp.conf" => "rtmp.conf",
  "relay/hls.conf" => $hls ? "rtmp/hls.conf" : null,
  "relay/https.conf" => $https ? "tls/https.conf" : null,
  "relay/rtmps.conf" => $rtmps ? "tls/rtmps.conf" : null,
  "rtmp-relay.service" => "rtmp-relay.service",
  "index.html" => "rtmp/index.html"
];
foreach ($templates as $target => $source) {
  $text = $source ? strtr(file_get_contents(__DIR__ . "/$source"), $values) : "";
  writeFile("$stage/$target", $text);
}

// Only the private PHP configuration receives the digest used by the FPM callback.
$values["@KEY_HASH@"] = hash("sha256", $config["RTMP_STREAM_KEY"]);
writeFile("$stage/config.php", strtr(file_get_contents(__DIR__ . "/rtmp/config.php.in"), $values));

// ===== PRIVATE OBS AND PLAYBACK DETAILS =====
// OBS assumes 1935 for plain RTMP. Always spell out the relay's RTMPS port.
$rtmp = $port === "1935" ? "rtmp://$host/$app" : "rtmp://$host:$port/$app";
$web = $https ? "https://$host" : "http://$host";
$server = $rtmps ? "rtmps://$host:$rtmpsPort/$app" : $rtmp;
$summary = <<<TEXT
==================================================
              RTMP RELAY SERVER
==================================================

Status: Online
Hostname: $host

PUBLISH YOUR LIVE STREAM

OBS Server:
$server

OBS Stream Key:
$name?token={$config["RTMP_STREAM_KEY"]}

TEXT;
// Publishing accepts the key separately. Only advertise enabled, credential-free viewing URLs.
if ($rtmps) {
  $summary .= "\nUnencrypted RTMP server:\n$rtmp\n";
}
if ($hls) {
  $summary .= "\nWATCH ONLINE\n\n$web/\n";
}
if ($play) {
  $summary .= "\nDIRECT PLAYBACK — OBS / VLC\n\n$rtmp/$name\n";
}
if ($hls) {
  $summary .= "\nHLS PLAYBACK\n\n$web/$app/$name/index.m3u8\n";
}
$viewers = $hls || $play ? "Unrestricted" : "Playback disabled";
$summary .= <<<TEXT

SERVER LIMITS

Simultaneous publishers: 1
Simultaneous viewers: $viewers
Recommended video bitrate: {$config["RECOMMENDED_BITRATE"]} kbps
Warning bitrate: {$config["WARNING_BITRATE"]} kbps total
Maximum bitrate: {$config["MAX_BITRATE"]} kbps total
Grace period: {$config["BITRATE_GRACE_SECONDS"]}s
Check interval: {$config["BITRATE_CHECK_INTERVAL"]}s

Credentials saved to:
$credentials

==================================================

TEXT;
// The installer publishes this summary to the administrator only after its health checks pass.
writeFile("$stage/credentials", $summary);
