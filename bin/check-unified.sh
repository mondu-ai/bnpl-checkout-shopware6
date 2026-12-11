#!/usr/bin/env bash
# Guards the rules of the unified branch (see UNIFIED.md). Exits 1 and prints the violations.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

ADMIN_SRC="src/Resources/app/administration/src"
BUNDLE="src/Resources/public/administration/assets/mond1-s-w6.js"
LEGACY="src/Resources/public/administration/js/mond1-s-w6.js"
failed=0

report() {
    echo "FAIL: $1"
    echo "$2" | sed 's/^/    /'
    failed=1
}

# 1. Shopware version switches in PHP live in src/Compat only.
php_hits="$(grep -rnF --include='*.php' \
    -e 'version_compare(' \
    -e 'kernel.shopware_version' \
    -e 'InstalledVersions' \
    -e 'Feature::isActive(' \
    -e 'getPrimaryOrderTransaction' \
    src | grep -v '^src/Compat/' || true)"
if [ -n "$php_hits" ]; then
    report "Shopware version switch in PHP outside src/Compat/" "$php_hits"
fi

# 2. Shopware version switches in the administration live in compat.js only.
js_hits="$(grep -rnF \
    -e 'config.version' \
    -e 'Shopware.Store' \
    -e 'State.get(' \
    -e 'Store.get(' \
    "$ADMIN_SRC" | grep -v "^$ADMIN_SRC/compat.js:" || true)"
if [ -n "$js_hits" ]; then
    report "Shopware version switch in the administration outside compat.js" "$js_hits"
fi

# 3. Tracked text files use LF.
crlf_hits="$(git ls-files --eol | awk '$1 == "i/crlf" || $1 == "i/mixed" { print $NF }' || true)"
if [ -n "$crlf_hits" ]; then
    report "CRLF line endings in tracked files" "$crlf_hits"
fi

# 4. The 6.6 bundle is the wrapped 6.7 bundle (built by bin/build-admin.sh).
if [ ! -f "$BUNDLE" ] || [ ! -f "$LEGACY" ]; then
    report "administration bundle is missing" "run bin/build-admin.sh"
elif ! { printf '(function () {\n'; cat "$BUNDLE"; printf '\n})();\n'; } | cmp -s - "$LEGACY"; then
    report "js/mond1-s-w6.js is not the wrapped assets/mond1-s-w6.js" "run bin/build-admin.sh"
fi

if [ "$failed" -ne 0 ]; then
    exit 1
fi
echo "OK: unified branch rules hold"
