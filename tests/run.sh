#!/usr/bin/env bash
# WooWindow integration tests on OpenLiteSpeed + WooCommerce + LSCache.
#
#   tests/run.sh                    # all tests, all object-cache modes
#   OBJECT_CACHES="redis" tests/run.sh
#   tests/run.sh test_name_filter   # only tests whose name contains the filter
#   KEEP=1 tests/run.sh             # leave the stack running afterwards
set -uo pipefail
cd "$(dirname "$0")"
COMPOSE="docker compose -f docker/docker-compose.yml"
OBJECT_CACHES="${OBJECT_CACHES:-none redis memcached}"
FILTER="${1:-}"

$COMPOSE up -d --wait >/dev/null 2>&1 || $COMPOSE up -d || { echo "ERROR: could not start the docker stack"; exit 1; }
web() { $COMPOSE exec -T web "$@"; }
wpx() { web bash -c "cd /var/www/vhosts/localhost/html && wp --allow-root $* 2>/dev/null"; }

total=0; failed=0
declare -a SUMMARY
for oc in $OBJECT_CACHES; do
  echo "=== object cache: $oc ==="
  setup_out=$(web bash /docker/setup.sh "$oc" 2>&1); setup_rc=$?
  grep -E 'object-cache=|rror' <<<"$setup_out"
  if (( setup_rc != 0 )); then
    echo "  ERROR setup failed for $oc (exit $setup_rc):"; tail -20 <<<"$setup_out" | sed 's/^/    /'
    failed=$((failed+1)); total=$((total+1)); SUMMARY+=("[$oc] ERROR setup failed (exit $setup_rc)"); continue
  fi
  tests=$(wpx eval-file /tests/runner.php list); list_rc=$?
  if (( list_rc != 0 )) || [[ -z "${tests//[[:space:]]/}" ]]; then
    echo "  ERROR test discovery failed for $oc (exit $list_rc, ${#tests} bytes of output)"
    failed=$((failed+1)); total=$((total+1)); SUMMARY+=("[$oc] ERROR test discovery failed"); continue
  fi
  ran=0
  for t in $tests; do
    [[ -n "$FILTER" && "$t" != *"$FILTER"* ]] && continue
    line=$(wpx eval-file /tests/runner.php "$t" | grep -E '^(PASS|FAIL|ERROR) ' | tail -1)
    [[ -z "$line" ]] && line="ERROR $t (no output — fatal error? check wp-content/debug.log)"
    echo "  $line"
    total=$((total+1)); ran=$((ran+1))
    [[ "$line" != PASS* ]] && { failed=$((failed+1)); SUMMARY+=("[$oc] $line"); }
  done
  if (( ran == 0 )); then
    echo "  ERROR no tests ran for $oc (filter: '${FILTER}')"
    failed=$((failed+1)); total=$((total+1)); SUMMARY+=("[$oc] ERROR no tests matched '${FILTER}'")
  fi
done

echo
echo "$((total-failed))/$total passed"
for s in "${SUMMARY[@]+"${SUMMARY[@]}"}"; do echo "  $s"; done
[[ "${KEEP:-0}" == "1" ]] || [[ -n "${NO_DOWN:-}" ]] || true
exit $(( failed > 0 ))
