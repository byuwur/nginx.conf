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
writeFile("$stage/settings", "$host $port\n");

// Only the digest goes into PHP. NGINX and systemd receive no credentials.
$values = [
    "@RTMP_APP@" => $app,
    "@STREAM_NAME@" => $name,
    "@KEY_HASH@" => hash("sha256", $config["RTMP_STREAM_KEY"])
];
$templates = [
    "config.php" => "rtmp/config.php.in",
];
foreach ($templates as $target => $source) {
    $text = $source ? strtr(file_get_contents(__DIR__ . "/$source"), $values) : "";
    writeFile("$stage/$target", $text);
}
