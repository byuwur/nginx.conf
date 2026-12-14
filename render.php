<?php
declare(strict_types=1);

if (PHP_SAPI !== "cli" || $argc !== 5) {
    exit(1);
}

require __DIR__ . "/environment.php";

function writeFile(string $path, string $text): void
{
    if (file_put_contents($path, $text) !== strlen($text)) {
        fail("Could not generate $path");
    }
}

[, $stage, $action, $fpm, $credentials] = $argv;
$config = environment($stage, $action === "rotate-key");
$host = $config["HOST"];
$app = $config["RTMP_APP"];
$name = $config["STREAM_NAME"];
$port = $config["RTMP_PORT"];
$hls = $config["ENABLE_HLS"] === "true";
$play = $config["ENABLE_RTMP_PLAYBACK"] === "true";
$https = $config["ENABLE_HTTPS"] === "true";
$rtmps = $config["ENABLE_RTMPS"] === "true";
writeFile("$stage/settings", "$host $port {$config['CERTBOT_EMAIL']}\n");

// Only the digest goes into PHP. NGINX and systemd receive no credentials.
$values = [
    "@HOST@" => $host,
    "@FPM@" => $fpm,
    "@RTMP_APP@" => $app,
    "@STREAM_NAME@" => $name,
    "@RTMP_PORT@" => $port,
    "@PLAY@" => $play ? "allow" : "deny",
    "@HLS@" => $hls ? "on" : "off",
    "@KEY_HASH@" => hash("sha256", $config["RTMP_STREAM_KEY"])
];
foreach (["WARNING_BITRATE", "MAX_BITRATE", "BITRATE_GRACE_SECONDS", "BITRATE_CHECK_INTERVAL"] as $field) {
    $values["@$field@"] = $config[$field];
}
$templates = [
    "nginx.conf" => "nginx.conf",
    "relay/site.conf" => "site.conf",
    "relay/local.conf" => "rtmp/site.conf",
    "relay/rtmp.conf" => "rtmp.conf",
    "relay/hls.conf" => $hls ? "rtmp/hls.conf" : null,
    "relay/https.conf" => $https ? "tls/https.conf" : null,
    "relay/rtmps.conf" => $rtmps ? "tls/rtmps.conf" : null,
    "rtmp-relay.service" => "rtmp-relay.service",
    "config.php" => "rtmp/config.php.in",
    "index.html" => "rtmp/index.html"
];
foreach ($templates as $target => $source) {
    $text = $source ? strtr(file_get_contents(__DIR__ . "/$source"), $values) : "";
    writeFile("$stage/$target", $text);
}

$rtmp = "rtmp://$host" . ($port === "1935" ? "" : ":$port") . "/$app";
$web = ($https ? "https" : "http") . "://$host";
$server = $rtmps ? "rtmps://$host:1936/$app" : $rtmp;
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
writeFile("$stage/credentials", $summary);
