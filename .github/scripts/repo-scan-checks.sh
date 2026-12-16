#!/usr/bin/env bash
# The parts of REDCap's External Module security scan (ExternalModules/bin/scan.php, which the
# REDCap Repo runs on every submission) that can run outside REDCap, on exactly what a release zip
# ships: the files `git archive` exports, so nothing marked export-ignore in .gitattributes.
#
#   1. PHPCompatibility at config.json's php-version-min, as the scan runs it. A newer constant or
#      function is an error even behind a defined()/function_exists() guard, and the scan removes
#      phpcs:ignore comments before it runs, so neither helps (hence --ignore-annotations).
#   2. No @psalm-taint-escape: the scan reports every one as an error (ExternalModules.Misc.PsalmAttribute).
#   3. No constructor in the module class (ExternalModules.Misc.Constructor), the class REDCap
#      loads: <last part of config.json's namespace>.php at the module root.
#
# REDCap's own sniffs and its Psalm configuration ship only with REDCap, so this is not the whole
# scan: before a Repo submission, run the real one too (see the workspace CLAUDE.md).
#
# Uses the working tree's tracked files, uncommitted changes included. PHP (default `php`) can be
# overridden, e.g. with a `docker run ... php:8.4-cli php` command that mounts this repo and /tmp.
set -euo pipefail

root=$(git rev-parse --show-toplevel)
cd "$root"
php=${PHP:-php}

tree=$(git stash create)
tree=${tree:-HEAD}
shipped=$(mktemp -d)
trap 'rm -rf "$shipped"' EXIT
git archive "$tree" | tar -x -C "$shipped"

status=0
error() { # file line message
    echo "::error file=$1,line=$2::$3"
    status=1
}

min=$(jq -r '.compatibility."php-version-min" // empty' config.json)
if [ -z "$min" ]; then
    error config.json 1 'compatibility.php-version-min is not set'
    exit 1
fi
test_version="$(echo "$min" | cut -d. -f1,2)-"

echo "== PHPCompatibility, testVersion $test_version"
emacs=$(mktemp)
# shellcheck disable=SC2086 # $php may be a command with arguments
if ! $php "$root/vendor/bin/phpcs" -s --ignore-annotations --standard=PHPCompatibility --runtime-set testVersion "$test_version" \
        --extensions=php --basepath="$shipped" --report-full --report-emacs="$emacs" "$shipped"; then
    status=1
fi
# path:line:column: error - message
while IFS= read -r line; do
    [ -n "$line" ] || continue
    file=${line%%:*}; rest=${line#*:}; ln=${rest%%:*}
    message=${rest#*: }; message=${message#error - }; message=${message#warning - }
    echo "::error file=${file#"$shipped"/},line=$ln::$message"
done < "$emacs"
rm -f "$emacs"

echo "== @psalm-taint-escape"
while IFS=: read -r file ln _; do
    error "${file#"$shipped"/}" "$ln" 'REDCap'"'"'s scan rejects every @psalm-taint-escape (ExternalModules.Misc.PsalmAttribute)'
done < <(grep -rn --include='*.php' '@psalm-taint-escape' "$shipped" || true)

echo "== Module class constructor"
class=$(jq -r '.namespace' config.json)
class=${class##*\\}
if [ ! -f "$shipped/$class.php" ]; then
    error config.json 1 "the module class file $class.php (from config.json's namespace) is not in the release zip"
else
    while IFS=: read -r ln _; do
        error "$class.php" "$ln" 'REDCap asks that module classes have no constructor (ExternalModules.Misc.Constructor); register or initialise lazily instead'
    done < <(grep -niE 'function[[:space:]]+__construct[[:space:]]*\(' "$shipped/$class.php" || true)
fi

if [ "$status" -eq 0 ]; then
    echo "All checks passed"
fi
exit "$status"
