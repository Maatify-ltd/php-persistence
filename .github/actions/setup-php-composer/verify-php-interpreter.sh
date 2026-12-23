#!/usr/bin/env bash
# Interpreter gate of the shared PHP setup action (CI Workflow Standard §7.1). Before any package
# check runs, it proves that the actual PHP CLI is a stable release of the requested minor, fails
# closed when the interpreter cannot be determined, and records the tested patch and the outcome.
# The patch identifies the interpreter that was tested. It is compatibility evidence, not a security
# condition: the project that runs PHP owns its interpreter security policy.
# Usage: verify-php-interpreter.sh <minor> <PHP_VERSION> <PHP_VERSION_ID>
set -euo pipefail

if (( $# != 3 )); then
  echo 'Usage: verify-php-interpreter.sh <minor> <PHP_VERSION> <PHP_VERSION_ID>' >&2
  exit 2
fi
minor="$1"
actual="$2"
version_id="$3"

fail() {
  echo "$1; outcome=FAIL" >&2
  exit 1
}

if [[ ! "$minor" =~ ^[0-9]\.[0-9]$ ]]; then
  fail "Cannot verify PHP $actual: invalid requested minor '$minor'"
fi
case "$actual" in
  "$minor".[0-9]|"$minor".[0-9][0-9]) ;;
  *) fail "PHP $actual is not a stable release of the requested minor $minor" ;;
esac
expected_id="$(printf '%d%02d%02d' "${minor%.*}" "${minor#*.}" "$(( 10#${actual##*.} ))")"
if [[ "$version_id" != "$expected_id" ]]; then
  fail "Cannot verify the patch level for PHP $actual: PHP_VERSION_ID is '$version_id', expected $expected_id"
fi
echo "PHP $actual (PHP_VERSION_ID $version_id) is a stable release of the requested minor $minor; outcome=PASS"
