#!/bin/bash
set -eu

# ===== CERTBOT DEPLOY HOOK =====
# Certbot runs this hook for each renewed certificate. Match its live directory against
# both installed TLS configurations so unrelated renewals leave the broadcast alone.
if grep -Fq "$RENEWED_LINEAGE/fullchain.pem" /etc/nginx/relay/{https,rtmps}.conf; then
    # A failed check stops the hook. A restart avoids overlapping RTMP workers on reload.
    nginx -t -q
    systemctl restart nginx
fi
