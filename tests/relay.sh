#!/bin/bash
# Run only on an idle test installation with a disposable key and default limits.
set -euo pipefail
cd "$(dirname "$0")/.."

# ===== DISPOSABLE STREAM SETTINGS =====
# Parse the installed settings with the same literal parser as the installer.
# The test encoder receives the publish URL on its command line. Use a throwaway key.
# shellcheck disable=SC2016
read -r app name port rtmps_port token < <(php -r '
    require "environment.php";
    $c = readEnvironment(file_get_contents("/etc/stream-relay/.env"));
    echo $c["RTMP_APP"], " ", $c["STREAM_NAME"], " ", $c["RTMP_PORT"], " ",
        $c["RTMPS_PORT"], " ", $c["RTMP_STREAM_KEY"], PHP_EOL;
')
rtmp=rtmp://127.0.0.1:$port
hls=http://127.0.0.1/$app/$name/index.m3u8
key="$app/$name?token=$token"

fail() {
    echo "FAIL: $1" >&2
    exit 1
}

# Stop background encoders and viewers even if an assertion interrupts the test.
trap 'jobs -pr | xargs -r kill 2>/dev/null || true; wait' EXIT

# ===== TEST CLIENTS AND OBSERVATIONS =====
# Print the publisher ID (or a dash) and RTMP client count for the single channel.
stats() {
    # shellcheck disable=SC2016
    curl -fsS --max-time 2 http://127.0.0.1:8080/stat |
        php -r '$xml = simplexml_load_string(stream_get_contents(STDIN));
            $stream = $xml->server->application->live->stream;
            echo $stream->xpath("client[publishing]/id")[0] ?? "-", " ", (int) $stream->nclients;'
}

# Publish a synthetic H.264/AAC stream using a path, video kbps and duration in seconds.
# Use two-second keyframes and filler to sustain the requested rate. Keep URLs out of errors.
# Run in a subshell so the job PID controls the encoder.
publish() {
    exec timeout 40 ffmpeg -nostdin -loglevel quiet -re \
        -f lavfi -i testsrc2=size=640x360:rate=25 -f lavfi -i sine=sample_rate=48000 \
        -c:v libx264 -preset ultrafast -tune zerolatency -g 50 -x264-params filler=1 \
        -b:v "${2}k" -minrate "${2}k" -maxrate "${2}k" -bufsize "${2}k" \
        -c:a aac -b:a 128k -t "$3" -f flv "$rtmp/$1"
}

# An accepted publish and a timeout both fail a rejection test.
reject() {
    if (publish "$1" 1000 2); then
        fail "accepted $2"
    elif [[ $? == 124 ]]; then
        fail "timed out testing $2"
    fi
}

# Require both audio and video packets while discarding the output.
view() {
    exec timeout 18 ffmpeg -nostdin -loglevel error -i "$1" -t 4 \
        -map 0:v -map 0:a -c copy -abort_on empty_output_stream -f null -
}

# ===== DEPLOYED SERVICES, PORTS AND PLAYER =====
nginx -t
systemctl is-active --quiet rtmp-relay
if command -v ufw >/dev/null; then
    ports=$port
    if [[ -s /etc/nginx/relay/rtmps.conf ]]; then ports+=",$rtmps_port"; fi
    ufw app info RTMP-Relay | grep -Eq "^[[:space:]]*$ports/tcp$" || fail "unexpected UFW streaming ports"
    [[ $(ufw show added | grep -c '^ufw allow RTMP-Relay$') == 1 ]] || fail "missing or duplicate UFW rule"
fi
preview=$(curl -fsS --max-time 4 http://127.0.0.1/)
[[ $preview == *"src=\"/$app/$name/index.m3u8\""* && $preview != *"$token"* ]] || fail "player source or token leak"
echo "PASS streaming ports and public player source"

# ===== IDLE CHANNEL AND PUBLISH AUTHORIZATION =====
# Fail early on a busy relay so an existing broadcast cannot mask an authentication failure.
[[ $(stats) == "- 0" ]] || fail "relay already in use"
[[ $(curl -sS -o /dev/null -w '%{http_code}' "${hls%/*}/0.ts") == 404 ]] || fail "missing HLS media"
reject "$app/$name" "missing credentials"
reject "$app/$name?token=invalid" "invalid credentials"
reject "x$app/$name?token=$token" "alternative application"
reject "$app/x$name?token=$token" "alternative stream name"
reject "$app/x$name?name=$name&token=$token" "overridden stream name"
echo "PASS credentials and fixed application and stream name"

# ===== PUBLISHER EXCLUSIVITY =====
# The second attempt uses a valid key. The first publisher must keep its original ID.
publish "$key" 6000 35 &
first=$!
sleep 3
read -r id count <<< "$(stats)"
[[ $id != - && $count == 1 ]] || fail "first publisher did not start"
reject "$key" "second publisher"
[[ $(stats) == "$id 1" ]] || fail "original publisher displaced"

# ===== CONCURRENT VIEWERS AND MEDIA RESPONSES =====
# Only the publisher and two RTMP viewers appear in the client count. HLS uses HTTP.
view "$rtmp/$app/$name" & a=$!
view "$rtmp/$app/$name" & b=$!
view "$hls" & c=$!
sleep 2
[[ $(stats) == "$id 3" ]] || fail "two simultaneous RTMP viewers"
for viewer in "$a" "$b" "$c"; do
    wait "$viewer" || fail "audio/video playback"
done
[[ $(stats) == "$id 1" ]] || fail "viewer disconnect affected publisher"
playlist=$(curl -fsS "$hls")
[[ $playlist == *'#EXTINF:2.'* && $playlist != *"$token"* ]] || fail "HLS fragments or token leak"
[[ $(curl -fsS http://127.0.0.1:8080/stat) != *"$token"* ]] || fail "token in statistics"
part=$(grep -m1 -E '^[0-9]+\.ts$' <<< "$playlist")
for url in "$hls" "${hls%/*}/$part"; do
    headers=$(curl -fsSI "$url")
    type=video/mp2t
    if [[ $url == "$hls" ]]; then type=application/vnd.apple.mpegurl; fi
    for header in "Content-Type: $type" "X-Content-Type-Options: nosniff" \
                  "X-Frame-Options: SAMEORIGIN" "Referrer-Policy: strict-origin-when-cross-origin"; do
        grep -Fqi "$header" <<< "$headers" || fail "missing $header on $url"
    done
done
echo "PASS simultaneous publishers and concurrent RTMP/HLS playback"

# ===== DISCONNECT AND BITRATE ENFORCEMENT =====
# Release the slot normally, then sustain an excessive bitrate on a new connection.
kill "$first"
wait "$first" || true
[[ $(stats) == "- 0" ]] || fail "publisher did not disconnect"
start=$SECONDS
publish "$key" 9500 35 &
high=$!
sleep 3
read -r next count <<< "$(stats)"
[[ $next != - && $next != "$id" && $count == 1 ]] || fail "publisher did not reconnect"
wait "$high" || true
elapsed=$((SECONDS - start))
# The default grace period is 15 seconds. Allow for the baseline poll and client shutdown.
(( elapsed >= 15 && elapsed < 30 )) || fail "unexpected drop time ($elapsed seconds)"
log=$(journalctl -u rtmp-relay --no-pager -o cat -n 10)
[[ $log == *"Publisher $next warning"* && $log == *"Dropped publisher $next:"* ]] || fail "missing bitrate logs"
[[ $(stats) == "- 0" ]] || fail "over-limit publisher still connected"

# ===== RECONNECTION AFTER A DROP =====
# When TLS is enabled this also exercises the RTMPS proxy and the shared publish callback.
if [[ -s /etc/nginx/relay/rtmps.conf ]]; then
    rtmp=rtmps://127.0.0.1:$rtmps_port
fi
(publish "$key" 1000 3) || fail "reconnect after bitrate rejection"
echo "PASS disconnect, sustained bitrate enforcement and reconnection"
