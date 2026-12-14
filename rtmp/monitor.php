<?php
declare(strict_types=1);

$config = require __DIR__ . "/config.php";

const TIMEOUT_SECONDS = 2;

function request(string $path): string
{
    $context = stream_context_create(["http" => ["timeout" => TIMEOUT_SECONDS, "follow_location" => 0]]);
    $body = @file_get_contents("http://127.0.0.1:8080$path", false, $context);
    if ($body === false) {
        throw new RuntimeException("RTMP request failed for $path");
    }
    return $body;
}

/** Read the current publisher and cumulative incoming audio and video bytes. */
function publisher(string $app, string $name): ?array
{
    $xml = simplexml_load_string(request("/stat"), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    if (!$xml || !isset($xml->pid, $xml->server->application->live)) {
        throw new RuntimeException("Invalid RTMP statistics");
    }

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

$app = $config["app"];
$name = $config["stream"];
$interval = $config["interval"];
$sample = null;
$over = 0;
$warned = false;

for (;; sleep($interval)) {
    $previous = $sample;
    try {
        $sample = publisher($app, $name);
    } catch (RuntimeException $error) {
        error_log($error->getMessage());
        $sample = null;
    }

    // A reconnect can happen entirely between polls. Count only consecutive samples from one publisher.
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

    $seconds = $sample["time"] - $previous["time"];
    $kbps = ($sample["bytes"] - $previous["bytes"]) * 8 / $seconds / 1000;
    $id = $sample["id"];
    $rate = round($kbps);
    if (!$warned && $kbps >= $config["warning_kbps"]) {
        error_log("Publisher $id warning: $rate kbps incoming");
    }
    $warned = $kbps >= $config["warning_kbps"];
    $over = $kbps > $config["maximum_kbps"] ? $over + $seconds : 0;
    if ($over < $config["sustain_seconds"]) {
        continue;
    }

    // The ID filter protects a replacement publisher if the first just left.
    try {
        $count = request("/control/drop/publisher?app=$app&name=$name&clientid=$id");
        if (trim($count) !== "1") {
            throw new RuntimeException("No matching publisher dropped for client $id");
        }
        error_log("Dropped publisher $id: $rate kbps, above {$config['maximum_kbps']} kbps for {$config['sustain_seconds']}s");
        $sample = null;
    } catch (RuntimeException $error) {
        error_log($error->getMessage());
    }
}
