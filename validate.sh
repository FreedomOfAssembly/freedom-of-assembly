#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
find main demo -name '*.php' -print0 | xargs -0 -n 1 php -l
find main/freedomofassembly/assets/js -name '*.js' -print0 | xargs -0 -n 1 node --check
node tests/dashboard.cjs
for t in smoke date-tests series-tests demo-tests door venue nav t48 wl social-public compliance; do php "tests/$t.php"; done
