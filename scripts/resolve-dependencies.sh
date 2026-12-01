#!/usr/bin/env bash
# Resolves the dependency graph of the disposable CI workspace (CI Workflow Standard §6).
#   latest  resolves against the effective actual PHP platform: the declared technical minimum
#           `config.platform.php` is unset in this workspace first, so it cannot mask a newer
#           compatible dependency. The committed composer.json is never part of the verdict.
#   lowest  resolves the lowest supported bounds against the declared technical minimum platform.
# This repository tracks no composer.lock, so the resolution only writes ignored files.
# Usage: resolve-dependencies.sh <latest|lowest>
set -euo pipefail

if (( $# != 1 )); then
  echo 'Usage: resolve-dependencies.sh <latest|lowest>' >&2
  exit 2
fi
case "$1" in
  latest)
    composer config --unset platform.php
    composer update --prefer-stable --no-interaction --no-progress
    ;;
  lowest)
    composer update --prefer-lowest --prefer-stable --no-interaction --no-progress
    ;;
  *)
    echo "Unknown dependency resolution mode: $1" >&2
    exit 2
    ;;
esac
