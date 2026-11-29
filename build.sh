#!/usr/bin/env bash
#
# Build the distributable CaptchaLa WHMCS module ZIP.
#
# The archive contains the `modules/addons/captchala/` tree rooted so the
# admin extracts it directly into their WHMCS root directory.
#
# Usage:
#   ./build.sh            # version from the addon module _config()
#   VERSION=1.0.1 ./build.sh
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${SCRIPT_DIR}"
rm -rf release
mkdir -p release

VERSION="${VERSION:-$(grep -oE "'version'[[:space:]]*=>[[:space:]]*'[0-9.]+'" modules/addons/captchala/captchala.php | grep -oE "[0-9.]+" | head -1)}"
VERSION="${VERSION:-1.0.0}"

# Require captchala/captchala-php 1.2.8 or newer in lib/captchala-php-src.
SDK_VERSION="$(tr -d '[:space:]' < modules/addons/captchala/lib/captchala-php-src/VERSION 2>/dev/null || true)"
if ! php -r 'exit(version_compare($argv[1], "1.2.8", ">=") ? 0 : 1);' "$SDK_VERSION"; then
    echo "[captchala-whmcs] bundled captchala-php (${SDK_VERSION:-unknown}) is older than 1.2.8; aborting" >&2
    exit 1
fi

STAGE="$(mktemp -d)"
mkdir -p "${STAGE}/modules/addons"

# Copy the module, excluding dev/VCS cruft and any hidden files (some
# distribution channels reject hidden files).
cp -R modules/addons/captchala "${STAGE}/modules/addons/captchala"
find "${STAGE}" -name '.*' -not -name '.' -not -name '..' -prune -exec rm -rf {} +
find "${STAGE}" -name '*.zip' -delete 2>/dev/null || true

( cd "${STAGE}" && zip -rq "${SCRIPT_DIR}/release/whmcs-${VERSION}.zip" modules )
rm -rf "${STAGE}"

echo "[captchala-whmcs] Built release/whmcs-${VERSION}.zip"
unzip -l "release/whmcs-${VERSION}.zip" | tail -3
