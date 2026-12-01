#!/usr/bin/env bash
# Historical archive check guard (CI Workflow Standard §2.5, Historical Artifact Checks
# After Publication). Fails before the verifier runs unless the separate checkout is the
# exact published tag at its independently recorded qualified SHA, unmodified. Then runs
# the verifier from that checkout. CI and the documented local command use this guard.
# Usage: historical-release-guard.sh --checkout=<dir> --ref=refs/tags/v<version> --sha=<40-hex> -- <verifier command...>
set -euo pipefail

checkout=''
ref=''
sha=''
while (( $# > 0 )); do
  case "$1" in
    --checkout=*) checkout="${1#--checkout=}" ;;
    --ref=*) ref="${1#--ref=}" ;;
    --sha=*) sha="${1#--sha=}" ;;
    --) shift; break ;;
    *) echo "Unknown argument: $1" >&2; exit 2 ;;
  esac
  shift
done
if [[ -z "$checkout" || ! "$ref" =~ ^refs/tags/v[0-9A-Za-z.+-]+$ || ! "$sha" =~ ^[0-9a-f]{40}$ ]] || (( $# == 0 )); then
  echo 'Usage: historical-release-guard.sh --checkout=<dir> --ref=refs/tags/v<version> --sha=<40-hex> -- <verifier command...>' >&2
  exit 2
fi

fail() {
  echo "Historical reference guard failed: $1" >&2
  exit 1
}

unset GIT_DIR GIT_WORK_TREE GIT_COMMON_DIR GIT_INDEX_FILE
unset GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES GIT_NAMESPACE GIT_REPLACE_REF_BASE
export GIT_NO_REPLACE_OBJECTS=1

[[ -d "$checkout" ]] || fail "checkout $checkout does not exist"
cd -- "$checkout"
# Every Git result is captured with its exit status before it is tested: a Git command that
# fails, even with empty output, never counts as evidence.
toplevel="$(git rev-parse --show-toplevel)" || fail 'cannot determine the Git work tree root'
[[ "$toplevel" == "$(pwd -P)" ]] || fail 'the checkout is not the root of a Git work tree'
tagged="$(git rev-parse --verify --quiet "$ref^{commit}")" || fail "$ref does not exist in the checkout"
[[ "$tagged" == "$sha" ]] || fail "$ref resolves to $tagged, not the qualified $sha"
head="$(git rev-parse --verify 'HEAD^{commit}')" || fail 'cannot resolve the checked-out commit'
[[ "$head" == "$sha" ]] || fail "the checkout is not at the qualified $sha"
changes="$(git status --porcelain --untracked-files=all --ignored=matching)" || fail 'cannot read the checkout status'
[[ -z "$changes" ]] || fail 'the checkout has local changes or extra files'

inventory="$(mktemp "${TMPDIR:-/tmp}/historical-release-inventory.XXXXXXXX")" || fail 'cannot create the inventory file'
trap 'rm -f -- "$inventory"' EXIT
git ls-tree -r -z "$sha" > "$inventory" || fail 'cannot list the qualified tree'
[[ -s "$inventory" ]] || fail 'the qualified tree lists no files'

while IFS= read -r -d '' entry; do
  metadata="${entry%%$'\t'*}"
  mode="${metadata%% *}"
  blob="${metadata##* }"
  path="${entry#*$'\t'}"
  [[ -f "$path" && ! -L "$path" ]] || fail "$path is not a regular file"
  actual="$(git hash-object --no-filters -- "$path")" || fail "cannot hash $path"
  [[ "$actual" == "$blob" ]] || fail "$path differs from the qualified blob"
  case "$mode" in
    100644) [[ ! -x "$path" ]] || fail "$path is executable" ;;
    100755) [[ -x "$path" ]] || fail "$path is not executable" ;;
    *) fail "$path has unsupported mode $mode" ;;
  esac
done < "$inventory"

rm -f -- "$inventory"
trap - EXIT
exec "$@"
