#!/usr/bin/env bash
# Smoke check: both screens must serve HTTP 200 from a running compose stack.
# Usage: bin/smoke.sh [base-url]   (default http://localhost:8080)
set -euo pipefail

BASE_URL="${1:-http://localhost:8080}"
FAILED=0

for route in / /monitor; do
    STATUS=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL$route")
    if [[ "$STATUS" == "200" ]]; then
        echo "OK   $route -> 200"
    else
        echo "FAIL $route -> $STATUS"
        FAILED=1
    fi
done

exit "$FAILED"
