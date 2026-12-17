#!/usr/bin/env bash
set -e

# Node.js is required to run the project's node_modules/.bin/playwright binary —
# Pest's browser plugin shells out to it directly, not via any PHP-native driver.
curl -fsSL https://deb.nodesource.com/setup_20.x | bash -
apt-get install -y --no-install-recommends nodejs
rm -rf /var/lib/apt/lists/*

# Bake the Chromium binary + its OS-level deps (fonts, libnss3, ...) into the image at
# build time via a throwaway npx-fetched Playwright CLI. The version is read from
# package.json (copied to /tmp by the test stage) so the browser always matches the
# project's playwright package; a hardcoded pin here drifts on every Playwright bump.
# pestphp/pest-plugin-browser only sets a minimum (PlaywrightNpmServer::PLAYWRIGHT_VERSION).
# The browser cache goes to $PLAYWRIGHT_BROWSERS_PATH (set in the Dockerfile), outside
# the bind-mounted /var/www/html, so it survives the volume mount at container start.
PLAYWRIGHT_VERSION=$(node -p "require('/tmp/package.json').devDependencies.playwright" | tr -dc '0-9.')
npx -y "playwright@${PLAYWRIGHT_VERSION}" install --with-deps chromium
chown -R www-data:www-data "$PLAYWRIGHT_BROWSERS_PATH"
