#!/usr/bin/env bash
# Verifies that a PHP CLI is a stable release of the requested minor and meets the
# Composer Package Standard §15.1.1 security patch floor for that minor.
# Usage: check-php-floor.sh <minor> <PHP_VERSION> <PHP_VERSION_ID>
set -euo pipefail

if (( $# != 3 )); then
  echo 'Usage: check-php-floor.sh <minor> <PHP_VERSION> <PHP_VERSION_ID>' >&2
  exit 2
fi
minor="$1"
actual="$2"
version_id="$3"

case "$actual" in
  "$minor".[0-9]|"$minor".[0-9][0-9]) ;;
  *) echo "PHP $actual is not a stable release of the requested minor $minor" >&2; exit 1 ;;
esac
if [[ ! "$version_id" =~ ^[0-9]{5}$ ]]; then
  echo "Cannot verify the patch level for PHP $actual: invalid PHP_VERSION_ID" >&2
  exit 1
fi
# The floors follow the pinned Composer Package Standard §15.1.1. A minor without a
# canonical floor is verified separately at release qualification.
case "$minor" in
  8.4) floor=80428 ;;
  8.5) floor=80513 ;;
  *) floor= ;;
esac
if [[ -z "$floor" ]]; then
  echo "PHP $actual: minor $minor has no canonical security patch floor; its security evidence is verified separately at release qualification"
  exit 0
fi
if (( 10#$version_id < floor )); then
  echo "PHP $actual is below the security patch floor for $minor (PHP_VERSION_ID >= $floor)" >&2
  exit 1
fi
echo "PHP $actual meets the security patch floor for $minor (PHP_VERSION_ID >= $floor)"
