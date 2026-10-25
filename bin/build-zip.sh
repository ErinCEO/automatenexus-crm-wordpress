#!/usr/bin/env bash
# Builds the blocks and the release zip: dist/automatenexus-crm-<version>.zip, holding
# automatenexus-crm/ without tests or development files (.distignore).
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' automatenexus-crm.php | tr -d '[:space:]')"
STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' readme.txt | tr -d '[:space:]')"
if [ "$VERSION" != "$STABLE" ]; then
	echo "The plugin's Version ($VERSION) and readme.txt's Stable tag ($STABLE) differ." >&2
	exit 1
fi
if ! grep -q "define( 'ANCRM_VERSION', '$VERSION' );" automatenexus-crm.php; then
	echo "ANCRM_VERSION is not $VERSION." >&2
	exit 1
fi

npx wp-scripts build >/dev/null

# The folder is synced, not made again, so a test site that mounts it keeps seeing it.
rm -f "dist/automatenexus-crm-$VERSION.zip"
mkdir -p dist/automatenexus-crm
rsync -a --delete --delete-excluded --exclude-from=.distignore ./ dist/automatenexus-crm/
(cd dist && zip -qr "automatenexus-crm-$VERSION.zip" automatenexus-crm)
echo "dist/automatenexus-crm-$VERSION.zip"
unzip -l "dist/automatenexus-crm-$VERSION.zip" | tail -1
