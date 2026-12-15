<?php

declare(strict_types=1);

$config = require __DIR__ . "/config.php";
// === PHP ===

// ===== LOCAL RTMP ENDPOINTS =====
const TIMEOUT_SECONDS = 2;

/**
 * Read statistics or request a publisher drop on the loopback server.
 * Disable redirects so a control request stays on this host.
 *
 * @throws RuntimeException When the HTTP request fails.
 */
function request(string $path): string
{
  $context = stream_context_create(["http" => ["timeout" => TIMEOUT_SECONDS, "follow_location" => 0]]);
  $body = @file_get_contents("http://127.0.0.1:8080$path", false, $context);
  if ($body === false) {
    throw new RuntimeException("RTMP request failed for $path");
  }
  return $body;
}

/**
 * Sample the configured stream, or return null while it has no publisher.
 * Worker PID and client ID together identify the publishing session.
 *
 * @return array{worker: string, id: string, bytes: int, time: float}|null Incoming bytes and monotonic seconds.
 * @throws RuntimeException When the statistics cannot establish a reliable sample.
 */
function publisher(string $app, string $name): ?array
{
  $xml = simplexml_load_string(request("/stat"), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
  if (!$xml || !isset($xml->pid, $xml->server->application->live)) {
    throw new RuntimeException("Invalid RTMP statistics");
  }

  // A stream can still have viewers after the encoder disconnects.
  $stream = $xml->xpath("/rtmp/server/application[name='$app']/live/stream[name='$name'][publishing]")[0] ?? null;
  if ($stream === null) {
    return null;
  }

  $id = (string) ($stream->xpath("client[publishing]/id")[0] ?? "");
  if (!ctype_digit($id) || !ctype_digit((string) $stream->bytes_in)) {
    throw new RuntimeException("Missing RTMP publisher ID or byte count");
  }
  return [
    "worker" => (string) $xml->pid,
    "id" => $id,
    "bytes" => (int) $stream->bytes_in,
    "time" => hrtime(true) / 1e9
  ];
}

// ===== MONITOR STATE =====
// systemd restarts this process when the installer changes the thresholds.
$app = $config["app"];
$name = $config["stream"];
$interval = $config["interval"];
$sample = null;
$over = 0;
$warned = false;

// ===== SAMPLING LOOP =====
// Sleep after every iteration, including failures and early continues.
for (;; sleep($interval)) {
  $previous = $sample;
  try {
    $sample = publisher($app, $name);
  } catch (RuntimeException $error) {
    error_log($error->getMessage());
    $sample = null;
  }

  // A reconnect can happen entirely between polls. Start a new baseline after a session
  // change, a counter reset or a gap longer than one poll plus the HTTP timeout.
  if (
    !$sample || !$previous
    || $sample["worker"] !== $previous["worker"]
    || $sample["id"] !== $previous["id"]
    || $sample["bytes"] < $previous["bytes"]
    || $sample["time"] - $previous["time"] > $interval + TIMEOUT_SECONDS
  ) {
    $over = 0;
    $warned = false;
    continue;
  }

  // ===== TOTAL INCOMING BITRATE =====
  // Use elapsed time and incoming bytes so polling delays and viewer traffic cannot inflate kbps.
  $seconds = $sample["time"] - $previous["time"];
  $kbps = ($sample["bytes"] - $previous["bytes"]) * 8 / $seconds / 1000;
  $id = $sample["id"];
  $rate = round($kbps);
  // Warn once per crossing. Round only the logged rate, never the comparisons.
  if (!$warned && $kbps >= $config["warning_kbps"]) {
    error_log("Publisher $id warning: $rate kbps incoming");
  }
  $warned = $kbps >= $config["warning_kbps"];
  // An interval at or below the maximum breaks the consecutive over-limit period.
  $over = $kbps > $config["maximum_kbps"] ? $over + $seconds : 0;
  if ($over < $config["sustain_seconds"]) {
    continue;
  }

  // ===== PUBLISHER DISCONNECT =====
  // Match the sampled client ID in case another encoder connected before this request.
  try {
    $count = request("/control/drop/publisher?app=$app&name=$name&clientid=$id");
    // The control endpoint reports the number of matching sessions it dropped.
    if (trim($count) !== "1") {
      throw new RuntimeException("No matching publisher dropped for client $id");
    }
    error_log("Dropped publisher $id: $rate kbps, above {$config['maximum_kbps']} kbps for {$config['sustain_seconds']}s");
    $sample = null;
  } catch (RuntimeException $error) {
    // The next poll checks the session again before any retry.
    error_log($error->getMessage());
  }
}
