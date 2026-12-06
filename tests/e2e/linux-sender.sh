#!/usr/bin/env bash
#
# Runs DatagramSender alone on Linux (php:cli container, package src mounted read-only):
# socket missing, refused, buffer full, reading, receiver recreated. Covers FAILURE-MODES D6.
#
#   tests/e2e/linux-sender.sh            # php:8.3-cli
#   PHP_IMAGE=php:8.4-cli tests/e2e/linux-sender.sh

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PKG_DIR="$(cd "$HERE/../.." && pwd)"
PHP_IMAGE="${PHP_IMAGE:-php:8.3-cli}"
RESULTS="$HERE/results"
LOG="$RESULTS/$(date +%Y%m%d-%H%M%S)-$$-linux-sender-${PHP_IMAGE//[:\/]/-}.log"
mkdir -p "$RESULTS"

docker run --rm --name "depfloy-queue-e2e-linux-$$" \
  -v "$PKG_DIR/src:/pkg/src:ro" -v "$HERE/fixtures:/fixtures:ro" \
  "$PHP_IMAGE" php /fixtures/linux-sender.php 2>&1 | tee "$LOG"
rc=${PIPESTATUS[0]}
echo "RESULT: exit $rc ($PHP_IMAGE)" | tee -a "$LOG"
exit "$rc"
