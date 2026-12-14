<?php

declare(strict_types=1);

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

if (
  ($fields["call"] ?? "") !== "publish"
  || ($fields["app"] ?? "") !== $config["app"]
  || ($fields["name"] ?? "") !== $config["stream"]
) {
  reject(403, "invalid application or stream name");
}

if (!hash_equals($config["key_hash"], hash("sha256", $fields["token"] ?? ""))) {
  reject(403, "invalid stream key");
}

http_response_code(204);
