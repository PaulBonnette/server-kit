#!/usr/bin/env bash
# PHPStan, Pint and the unit tests at the same time: on the folder it is in. clean.sh runs it on a clean copy (composer check, and the pre-push hook)
cd "$(dirname "$0")/.." || exit 1
said=$(mktemp -d) || exit 1
trap 'rm -rf "$said"' EXIT

vendor/bin/phpstan analyse --no-progress --no-ansi --memory-limit=2G > "$said/phpstan" 2>&1 & phpstan=$!
vendor/bin/pint --test --format=txt > "$said/pint" 2>&1 & pint=$!
tests/parallel.sh > "$said/tests" 2>&1 & tests=$!

failed=0
wait $phpstan && echo "✓ PHPStan: no likely bugs" || { failed=1; echo "✗ PHPStan"; cat "$said/phpstan"; }
wait $pint && echo "✓ Pint: formatted" || { failed=1; echo "✗ Pint: the code isn't formatted. Fix it: composer format  (then commit)"; cat "$said/pint"; }
wait $tests && echo "✓ Tests: $(cat "$said/tests")" || { failed=1; echo "✗ Tests"; cat "$said/tests"; }
exit $failed
