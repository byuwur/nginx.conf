#!/bin/bash
set -eu

# Only restart for a certificate currently used by this relay.
if grep -Fq "$RENEWED_LINEAGE/fullchain.pem" /etc/nginx/relay/{https,rtmps}.conf; then
    nginx -t -q
    systemctl restart nginx
fi
