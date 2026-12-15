<?php

declare(strict_types=1);

// ===== PUBLISH CALLBACK =====
/** Return a failure status to NGINX. Log only a fixed reason because the request carries the key. */
function reject(int $status, string $reason): never
{
  error_log("Publish rejected: $reason");
  http_response_code($status);
  exit;
}

if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
  header("Allow: POST");
  reject(405, "expected POST");
}

$config = require __DIR__ . "/config.php";
// === PHP ===

// ===== CALLBACK FIELDS =====
// nginx-rtmp appends the encoder's arguments after its own fields.
// PHP's $_POST would let a second name override the actual stream name.
$fields = [];
foreach (explode("&", file_get_contents("php://input")) as $pair) {
  [$key, $value] = array_pad(explode("=", $pair, 2), 2, "");
  if (isset($fields[$key])) {
    reject(400, "duplicate field");
  }
  $fields[$key] = $value;
}

// ===== CHANNEL AND KEY CHECKS =====
// A valid key authorizes only the configured application and stream.
if (
  ($fields["call"] ?? "") !== "publish"
  || ($fields["app"] ?? "") !== $config["app"]
  || ($fields["name"] ?? "") !== $config["stream"]
) {
  reject(403, "invalid application or stream name");
}

// Compare fixed-length digests so PHP-FPM never needs to read the private .env file.
if (!hash_equals($config["key_hash"], hash("sha256", $fields["token"] ?? ""))) {
  reject(403, "invalid stream key");
}

// A 2xx response authorizes this attempt. The RTMP worker still owns the publisher slot.
http_response_code(204);
