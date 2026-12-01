#!/usr/bin/env bash
# Real-clock timer test: no time travel. Schedules a 1-minute window starting at
# the next-but-one minute and watches the live (LiteSpeed-cached) product page
# and the backend through the start and end boundaries.
#
#   tests/realtime.sh <object-cache> <traffic>
#     object-cache: none | redis | memcached
#     traffic:
#       cached   - only anonymous page views (served from LSCache, never hit PHP)
#       mixed    - page views + one uncached request (wc-ajax) every 20s
#       syscron  - page views + `wp cron event run --due-now` every 60s
#                  (DISABLE_WP_CRON-style real system cron)
set -uo pipefail
cd "$(dirname "$0")"
OC="${1:-redis}"; TRAFFIC="${2:-mixed}"
COMPOSE="docker compose -f docker/docker-compose.yml"
web() { $COMPOSE exec -T web "$@"; }
wpx() { web bash -c "cd /var/www/vhosts/localhost/html && wp --allow-root $* 2>/dev/null"; }

web bash /docker/setup.sh "$OC" | grep object-cache=

read -r PID URL START END < <(wpx eval-file /tests/realtime_setup.php | tail -1)

echo "traffic=$TRAFFIC product=$PID start=$(date -d @"$START" +%T) end=$(date -d @"$END" +%T)"
echo "time      phase   page(cache)       backend  events-pending"

STOP=$((END + 150))
last_uncached=0; last_cron=0
saw_open=""; saw_closed=""; be_open=""; be_closed=""
while (( $(date +%s) < STOP )); do
  now=$(date +%s)
  if [[ "$TRAFFIC" == "mixed" ]] && (( now - last_uncached >= 20 )); then
    web curl -s -o /dev/null "http://localhost/?wc-ajax=get_refreshed_fragments" ; last_uncached=$now
  fi
  if [[ "$TRAFFIC" == "syscron" ]] && (( now - last_cron >= 60 )); then
    wpx cron event run --due-now >/dev/null; last_cron=$now
  fi
  page=$(web bash -c "curl -s -D /tmp/h '$URL' | grep -c single_add_to_cart_button; grep -i '^x-litespeed-cache:' /tmp/h | tr -d '\r' | awk '{print \$2}'" | tr '\n' ' ')
  # Read backend state directly from the DB so this probe never runs plugin code
  # (and never spawns WP-Cron or the plugin's catch-up).
  be=$(web mysql -h db -uwp -pwp wp -N -e "SELECT meta_value FROM wp_postmeta WHERE post_id=$PID AND meta_key='_spp_purchasable_status'" 2>/dev/null)
  pend=$(web mysql -h db -uwp -pwp wp -N -e "SELECT option_value FROM wp_options WHERE option_name='cron'" 2>/dev/null | grep -o 'spp_make_products_[a-z]*' | sed 's/spp_make_products_//' | tr '\n' ',')
  if   (( now < START )); then ph=before; elif (( now < END )); then ph=inside; else ph=after; fi
  set -- $page; btn=${1:-0}; hit=${2:-?}
  [[ "$btn" -gt 0 ]] && state=OPEN || state=closed
  printf "%s  %-6s  %-6s(%-4s)      %-7s  %s\n" "$(date +%T)" "$ph" "$state" "$hit" "${be:-unset}" "${pend:-none}"
  [[ -z "$saw_open"  && "$state" == OPEN   && $now -ge $START ]] && saw_open=$((now-START))
  [[ -z "$saw_closed" && "$state" == closed && $now -ge $END && -n "$saw_open" ]] && saw_closed=$((now-END))
  [[ -z "$be_open"   && "$be" == yes && $now -ge $START ]] && be_open=$((now-START))
  [[ -z "$be_closed" && "$be" == no  && $now -ge $END ]] && be_closed=$((now-END))
  sleep 10
done

echo "RESULT oc=$OC traffic=$TRAFFIC backend_open_lag=${be_open:-never}s page_open_lag=${saw_open:-never}s backend_close_lag=${be_closed:-never}s page_close_lag=${saw_closed:-never}s"
wpx eval-file /tests/runner.php list >/dev/null  # (reset happens in next run)
