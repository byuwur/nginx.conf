<?php

declare(strict_types=1);

// ===== INSTALLER FILES =====
/** Stop the CLI installer with a diagnostic that omits private values. */
function fail(string $message): never
{
  fwrite(STDERR, "$message\n");
  exit(1);
}

/** Abort staging on a failed or partial write, including writes to private files. */
function writeFile(string $path, string $text): void
{
  if (file_put_contents($path, $text) !== strlen($text)) {
    fail("Could not generate $path");
  }
}

// ===== PRIVATE ENVIRONMENT =====
/**
 * Read literal KEY=value lines, ignoring blank lines and full-line comments.
 * Reject duplicates and malformed entries by line number to avoid printing the key.
 *
 * @return array<string, string> Values retain their spelling, including empty strings and zero.
 */
function readEnvironment(string $text): array
{
  $values = [];
  foreach (explode("\n", $text) as $i => $line) {
    $line = trim($line);
    if ($line === "" || str_starts_with($line, "#")) {
      continue;
    }
    // Only the first equals sign separates the uppercase name from its whitespace-free value.
    if (!preg_match('/^([A-Z_]+)=(\S*)$/D', $line, $match) || isset($values[$match[1]])) {
      fail("Invalid or duplicate setting on line " . ($i + 1));
    }
    $values[$match[1]] = $match[2];
  }
  return $values;
}

/**
 * Preserve local comments and ordering, appending settings introduced by an upgrade.
 * Pass only persistent settings so derived values such as HOST stay out of .env.
 *
 * @param array<string, string> $settings Validated values keyed by environment name.
 */
function renderEnvironment(string $text, array $settings): string
{
  // Match assignments at the start of a line so commented examples survive upgrades.
  $text = preg_replace_callback('/^[ \t]*([A-Z_]+)=.*$/m', function ($match) use (&$settings) {
    $key = $match[1];
    $line = "$key={$settings[$key]}";
    unset($settings[$key]);
    return $line;
  }, $text);
  if ($settings && $text !== "" && !str_ends_with($text, "\n")) {
    $text .= "\n";
  }
  foreach ($settings as $key => $value) {
    $text .= "$key=$value\n";
  }
  return $text;
}

// ===== INTERACTIVE SETTINGS =====
/** Use the displayed default on Enter or EOF. An empty default makes the answer required. */
function prompt(string $message, string $default = ""): string
{
  fwrite(STDERR, $default === "" ? "$message: " : "$message [$default]: ");
  $value = trim((string) fgets(STDIN));
  if ($value === "" && $default === "") {
    fail("Missing required value. Fill in /etc/stream-relay/.env for unattended installation.");
  }
  return $value === "" ? $default : $value;
}

/** Check saved settings and interactive answers before install.sh checks live sockets. */
function validatePorts(array $config): void
{
  // Reject signs and leading zeroes. Port 8080 belongs to the loopback HTTP server.
  foreach (["RTMP_PORT", "RTMPS_PORT"] as $field) {
    $port = $config[$field];
    if (!preg_match('/\A[1-9][0-9]{3,4}\z/', $port) || $port < 1024 || $port > 65535 || $port === "8080") {
      fail("$field must be a TCP port from 1024 to 65535, excluding 8080.");
    }
  }
  if ($config["ENABLE_RTMPS"] === "true" && $config["RTMP_PORT"] === $config["RTMPS_PORT"]) {
    fail("RTMP_PORT and RTMPS_PORT must be different when RTMPS is enabled.");
  }
}

// ===== VPS CONFIGURATION =====
/**
 * Merge saved settings with the example defaults and write the proposed .env in $stage.
 * The install action offers interactive overrides. Only explicit rotation replaces a saved key.
 *
 * @return array<string, string> Validated template inputs, including the derived HOST.
 */
function environment(string $stage, string $action): array
{
  // ===== DEFAULTS AND LEGACY SETTINGS =====
  // The example also defines the allowed keys, so new settings work on older installations.
  $path = "/etc/stream-relay/.env";
  $example = file_get_contents(__DIR__ . "/.env.example");
  $defaults = readEnvironment($example);
  $text = file_exists($path) ? file_get_contents($path) : $example;
  // Rename only the legacy key at the start of a setting, preserving values and comments.
  $text = preg_replace('/^[ \t]*SUBDOMAIN=/m', 'GROUP_NAME=', $text);
  $current = readEnvironment($text);
  // Once .env exists, a stale relay.ini must never replace the current publishing key.
  $legacy = "/etc/rtmp-relay/relay.ini";
  if (!file_exists($path) && is_file($legacy)) {
    $old = @parse_ini_file($legacy, false, INI_SCANNER_RAW);
    if (!$old) {
      fail("Cannot read $legacy");
    }
    $aliases = [
      "stream_key" => "RTMP_STREAM_KEY",
      "warning_kbps" => "WARNING_BITRATE",
      "maximum_kbps" => "MAX_BITRATE",
      "sustain_seconds" => "BITRATE_GRACE_SECONDS"
    ];
    foreach ($old as $key => $value) {
      $current[$aliases[$key] ?? $key] = $value;
    }
  }
  if (array_diff_key($current, $defaults)) {
    fail("Unknown configuration variable. Compare $path with .env.example.");
  }

  // ===== BITRATE AND FEATURE SETTINGS =====
  // Only an empty string is missing. Keep explicit false and zero values for validation.
  $config = array_filter($current, fn($value) => $value !== "") + $defaults;
  foreach (["RECOMMENDED_BITRATE", "WARNING_BITRATE", "MAX_BITRATE", "BITRATE_GRACE_SECONDS", "BITRATE_CHECK_INTERVAL"] as $key) {
    if (!filter_var($config[$key], FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]])) {
      fail("Invalid $key");
    }
  }
  // The grace period must span a whole number of scheduled checks.
  if (
    $config["WARNING_BITRATE"] >= $config["MAX_BITRATE"]
    || $config["RECOMMENDED_BITRATE"] > $config["MAX_BITRATE"]
    || $config["BITRATE_GRACE_SECONDS"] % $config["BITRATE_CHECK_INTERVAL"] !== 0
  ) {
    fail("Check bitrate limits and use a grace period divisible by BITRATE_CHECK_INTERVAL.");
  }
  foreach (["ENABLE_HLS", "ENABLE_RTMP_PLAYBACK", "ENABLE_HTTPS", "ENABLE_RTMPS"] as $key) {
    $config[$key] = match ($config[$key]) {
      "1", "true" => "true",
      "0", "false" => "false",
      default => fail("$key must be true or false.")
    };
  }
  validatePorts($config);

  // ===== CHANNEL AND PUBLISHING KEY =====
  // These names become NGINX paths and XPath values. The HTTP rules block both test directories.
  foreach (["RTMP_APP", "STREAM_NAME"] as $key) {
    if (
      !preg_match('/\A[a-z0-9_-]{1,64}\z/i', $config[$key])
      || in_array(strtolower($config[$key]), ["tests", "__tests__"], true)
    ) {
      fail("Invalid $key");
    }
  }
  // An installed digest cannot recover a lost key. Require a restore or explicit rotation.
  $installed = is_file("/usr/local/share/rtmp-relay/config.php");
  $rotate = $action === "rotate-key";
  $key = $config["RTMP_STREAM_KEY"];
  if (!$rotate && $installed && $key === "") {
    fail("Missing RTMP_STREAM_KEY. Restore the private configuration or use rotate-key.");
  }
  // Accept older URL-safe keys as well as generated hexadecimal keys.
  if (!$rotate && $key !== "" && !preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $key)) {
    fail("Invalid RTMP_STREAM_KEY");
  }

  // ===== HOSTNAME AND CERTBOT REGISTRATION =====
  $base = $config["BASE_DOMAIN"];
  if (
    !str_contains($base, ".") || str_ends_with($base, ".")
    || !filter_var($base, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
  ) {
    fail("Invalid BASE_DOMAIN");
  }
  $email = $config["CERTBOT_EMAIL"];
  if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fail("Invalid CERTBOT_EMAIL");
  }
  if ($config["GROUP_NAME"] === "") {
    $config["GROUP_NAME"] = prompt("Group name under $base (example: group1)");
  }
  $host = strtolower("{$config['GROUP_NAME']}.$base");
  if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
    fail("Invalid GROUP_NAME or hostname");
  }
  // An existing certificate or production ACME account avoids the registration prompt.
  if (
    ($config["ENABLE_HTTPS"] === "true" || $config["ENABLE_RTMPS"] === "true")
    && $email === ""
    && !is_file("/etc/letsencrypt/live/$host/fullchain.pem")
    && !glob("/etc/letsencrypt/accounts/acme-v02.api.letsencrypt.org/directory/*/regr.json")
  ) {
    $email = prompt("Let's Encrypt registration email (example: admin@$base)");
    // Match the single-field restriction that readEnvironment enforces on saved addresses.
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/\s/', $email)) {
      fail("Invalid CERTBOT_EMAIL");
    }
    $config["CERTBOT_EMAIL"] = $email;
  }

  // ===== INTERACTIVE PORTS AND KEY ROTATION =====
  // Only offer optional changes at a terminal. Saved ports become the next prompt defaults.
  $interactive = $action === "install" && stream_isatty(STDIN) && stream_isatty(STDOUT);
  if ($interactive) {
    $config["RTMP_PORT"] = prompt("RTMP port", $config["RTMP_PORT"]);
    if ($config["ENABLE_RTMPS"] === "true") {
      $config["RTMPS_PORT"] = prompt("RTMPS port", $config["RTMPS_PORT"]);
    }
    validatePorts($config);
  }

  // A normal update must keep the OBS key unless the administrator explicitly opts in.
  if ($interactive && $installed) {
    $answer = prompt("Rotate the publishing key? Type yes to rotate it, then update OBS before reconnecting.", "no");
    $rotate = in_array(strtolower($answer), ["y", "yes"], true);
  }
  if ($rotate || $key === "") {
    // Hex encodes 256 random bits using characters safe in an OBS stream key.
    $config["RTMP_STREAM_KEY"] = bin2hex(random_bytes(32));
  }

  // ===== PRIVATE CONFIGURATION OUTPUT =====
  writeFile("$stage/.env", renderEnvironment($text, $config));
  $config["HOST"] = $host;
  return $config;
}
