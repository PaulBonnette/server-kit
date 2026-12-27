#!/usr/bin/env bash
# PHPStan, Pint and the unit tests on a clean copy of exactly one state of the code, and it is remembered when they pass.
# By hand (composer check): everything in the folder that git doesn't ignore, as `git add -A` would commit it.
# The pre-push hook gives the commit it is about to push: the same code isn't tested twice, any other code always is.
unset $(git rev-parse --local-env-vars)
cd "$(dirname "$0")/.." || exit 1
stop() { printf '✗ %s\n' "$1" >&2; exit 1; }
[ -f vendor/autoload.php ] || stop "The packages aren't here. Run: composer install"
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

if [ -n "$1" ]; then
  tree=$(git rev-parse --verify -q "$1^{tree}") || stop "$1 isn't a commit."
else
  # An index of our own: what you have staged stays as it is.
  index=$(git rev-parse --git-path index)
  [ ! -f "$index" ] || cp "$index" "$work/index" || exit 1
  tree=$(GIT_INDEX_FILE="$work/index" git add -A && GIT_INDEX_FILE="$work/index" git write-tree) || stop "git couldn't read the files in this folder."
fi

# The fingerprint: git's of every file, the versions of the packages, and PHP's. One character differs: tested again.
state="$tree $(cat vendor/composer/installed.json vendor/composer/installed.php | git hash-object --stdin) $(php -r 'echo PHP_VERSION;')" || exit 1
passed="$(git rev-parse --git-common-dir)/tests-passed"
if [ -n "$1" ] && grep -qsxF "$state" "$passed"; then echo "✓ this exact code passed before"; exit 0; fi
[ -z "$1" ] || echo "… not tested yet: checking it first (about 15 seconds)"

# vendor is copied, since a link would load src from here.
copy="$work/kit"
git clone -q --no-checkout . "$copy" && git -C "$copy" read-tree --reset -u "$tree" && cp -r vendor "$copy/vendor" || stop "Couldn't make a clean copy to test."
[ -f "$copy/tests/check.sh" ] || stop "It has no tests/check.sh: it is from before this check. Skip the check once: git push --no-verify"
bash "$copy/tests/check.sh" || exit 1
echo "$state" >> "$passed"
