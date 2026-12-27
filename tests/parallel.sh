#!/usr/bin/env bash
# The unit tests, many at the same time: some 12 seconds instead of minutes. One line when all pass, else what failed.
cd "$(dirname "$0")/.." || exit 1
out=$(mktemp -d) || exit 1
trap 'rm -rf "$out"' EXIT
export out
vendor/bin/phpunit --list-tests > "$out/list" 2>&1 || { cat "$out/list"; exit 1; }
listed=$(grep -c '^ - ' "$out/list")

# These two take longest, so each is shared out over several processes.
pids=()
share() {
  grep -oP "\\\\$1::\K\w+" "$out/list" | sort -u > "$out/$1"
  split -n "r/$2" -d -a1 "$out/$1" "$out/$1-part"
  for part in "$out/$1-part"?; do
    vendor/bin/phpunit --do-not-cache-result --filter "::($(paste -sd'|' "$part"))( |\$)" "tests/Unit/$1.php" > "$out/$1${part: -1}.log" 2>&1 &
    pids+=($!)
  done
}
share DeployTest 6
share CommandsTest 4
failed=0
find tests/Unit -name '*Test.php' ! -name DeployTest.php ! -name CommandsTest.php -print0 |
  xargs -0 -P 12 -I{} sh -c 'vendor/bin/phpunit --do-not-cache-result "$1" > "$out/$(basename "$1").log" 2>&1' _ {} || failed=1
for pid in "${pids[@]}"; do wait "$pid" || failed=1; done

ran=$(sed 's/\x1b\[[0-9;]*m//g' "$out"/*.log | grep -oP '(OK \(\K\d+(?= test)|^Tests: \K\d+)' | awk '{n += $1} END {print n + 0}')
if [ "$failed" = 0 ] && [ "$ran" = "$listed" ]; then
  echo "all $ran tests passed"
  exit 0
fi
sed 's/\x1b\[[0-9;]*m//g' "$out"/*.log | grep -E -A15 '^[0-9]+\) |Fatal error|Parse error' | head -80
[ "$ran" = "$listed" ] || echo "$ran of $listed tests ran."
exit 1
