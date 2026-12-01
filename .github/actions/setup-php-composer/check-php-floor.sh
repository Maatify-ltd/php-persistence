#!/usr/bin/env bash
# Interpreter security gate of the shared PHP setup action. It verifies that a PHP CLI is a stable
# release of the requested minor and that the actual patch is qualified under the pinned PHP Runtime
# Security Standard §2, as required by CI Workflow Standard §7.1, before any package check runs:
#   - a minor with a canonical numeric floor must be at or above that floor;
#   - a minor without one passes only on a recorded official branch evidence record
#     (php-security-evidence.tsv) that covers the actual patch;
#   - any other minor, including an end-of-life branch, fails closed.
# The gate records the policy snapshot it qualified against. It checks the interpreter only; the
# Composer `require.php` constraint is a separate technical-compatibility contract.
# Usage: check-php-floor.sh <minor> <PHP_VERSION> <PHP_VERSION_ID>
set -euo pipefail

# The exact pinned policy snapshot (docs/php-engineering-standards/STANDARDS_MANIFEST.md).
# PhpSecurityGateTest proves these values equal the pinned Standard and Adoption Commit.
policy_id=std-php-runtime-security
policy_version=1.0.0
policy_snapshot=028ae948ee1750d7ecb212991dd70049cd42d079
policy="policy=$policy_id $policy_version snapshot=$policy_snapshot"

if (( $# != 3 )); then
  echo 'Usage: check-php-floor.sh <minor> <PHP_VERSION> <PHP_VERSION_ID>' >&2
  exit 2
fi
minor="$1"
actual="$2"
version_id="$3"

fail() {
  echo "$1; outcome=FAIL; $policy" >&2
  exit 1
}

case "$actual" in
  "$minor".[0-9]|"$minor".[0-9][0-9]) ;;
  *) fail "PHP $actual is not a stable release of the requested minor $minor" ;;
esac
if [[ ! "$version_id" =~ ^[0-9]{5}$ ]]; then
  fail "Cannot verify the patch level for PHP $actual: invalid PHP_VERSION_ID"
fi
# The floors follow PHP Runtime Security Standard §2. A minor without a canonical floor is
# qualified only by recorded official branch evidence below.
case "$minor" in
  8.4) floor=80428 ;;
  8.5) floor=80513 ;;
  *) floor= ;;
esac
if [[ -n "$floor" ]]; then
  if (( 10#$version_id < floor )); then
    fail "PHP $actual is below the security patch floor for $minor (PHP_VERSION_ID >= $floor)"
  fi
  echo "PHP $actual meets the security patch floor for $minor (PHP_VERSION_ID >= $floor); outcome=PASS; $policy"
  exit 0
fi

evidence_file="${PHP_SECURITY_EVIDENCE_FILE:-$(dirname "${BASH_SOURCE[0]}")/php-security-evidence.tsv}"
found=0
recorded_id=
recorded_version=
recorded_source=
if [[ -r "$evidence_file" ]]; then
  while IFS=$'\t' read -r record_minor record_id record_version record_policy record_source || [[ -n "$record_minor" ]]; do
    [[ -z "$record_minor" || "$record_minor" == \#* ]] && continue
    [[ "$record_minor" == "$minor" ]] || continue
    if [[ ! "$record_id" =~ ^[0-9]{5}$ || "$record_version" != "$minor".* || -z "${record_source:-}" ]]; then
      fail "PHP $actual: the official security evidence record for minor $minor is malformed"
    fi
    if [[ "$record_policy" != "$policy_id $policy_version" ]]; then
      fail "PHP $actual: the official security evidence for minor $minor was recorded under '$record_policy', not the pinned policy '$policy_id $policy_version'"
    fi
    found=1
    recorded_id="$record_id"
    recorded_version="$record_version"
    recorded_source="$record_source"
    break
  done < "$evidence_file"
fi
if (( ! found )); then
  fail "PHP $actual: minor $minor has no canonical security patch floor and no recorded official security evidence; an unqualified or end-of-life branch is never accepted"
fi
if (( 10#$version_id < 10#$recorded_id )); then
  fail "PHP $actual is below the recorded evidence for minor $minor (verified from $recorded_version)"
fi
echo "PHP $actual: minor $minor has no canonical security patch floor; official branch evidence recorded for $recorded_version and later: $recorded_source; outcome=PASS; $policy"
