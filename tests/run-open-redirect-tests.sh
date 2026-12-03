#!/bin/sh
# Fails while the unsanitized CAP identifier can become the banner link.
set -e
cd "$(dirname "$0")/.."
php tests/open-redirect-more-info.php
node tests/client-more-info-link.mjs
