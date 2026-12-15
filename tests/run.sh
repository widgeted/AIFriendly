#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."

php tests/unit.php
bash tests/lint.sh

if [ "${SMOKE:-0}" = "1" ]; then
  bash tests/smoke.sh
else
  echo "Skipped deployed-site smoke checks. Run: SMOKE=1 bash tests/run.sh"
fi
