#!/usr/bin/env bash
# Builds the administration bundle once (Vite) and writes it to both paths:
#   public/administration/assets/mond1-s-w6.js  - loaded by Shopware 6.7 as a module
#   public/administration/js/mond1-s-w6.js      - loaded by Shopware 6.6 as a classic script
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ADMIN_DIR="$ROOT/src/Resources/app/administration"
PUBLIC_DIR="$ROOT/src/Resources/public/administration"
BUNDLE="$PUBLIC_DIR/assets/mond1-s-w6.js"
LEGACY="$PUBLIC_DIR/js/mond1-s-w6.js"

cd "$ADMIN_DIR"
npm ci
npm run build

# Vite empties public/administration, so the 6.6 copy is always created after the build.
# 6.6 loads the file as a classic script: wrap it to keep top-level variables out of the global scope.
mkdir -p "$PUBLIC_DIR/js"
{
    printf '(function () {\n'
    cat "$BUNDLE"
    printf '\n})();\n'
} > "$LEGACY"

node --check "$LEGACY"
echo "Built $BUNDLE and $LEGACY"
