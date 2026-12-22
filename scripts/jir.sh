#!/usr/bin/env bash
#
# jir — the server console for a Jirjirak (جیرجیرک) installation.
#
#   jir                      open the menu
#   jir status          one-shot status (scriptable)
#   jir backup          one-shot mysqldump  (what the cron entry runs)
#   jir update          one-shot update to the latest version (backup first, auto-rollback)
#   jir doctor          one-shot diagnostic report
#   jir --install       (re)install /usr/local/bin/jir for this checkout
#
# Everything here drives the SAME stack docker compose would: it runs from the install directory,
# so COMPOSE_FILE in .env pins production to docker-compose.yml + prod (+ tls) exactly as the
# installer set it up. Nothing in this file second-guesses
# that choice.
#
# Deliberately absent, and not by oversight:
#   · `docker volume prune` — mysql_data and redis_data ARE the shop. One stopped container at
#     the wrong moment turns that command into total data loss, and no amount of prompting makes it
#     a reasonable thing to put on a menu next to "clear cache".
#   · running the test suite — the suite is pinned to sqlite :memory: for a reason (a run once wiped
#     the live MySQL); a production console is not where that risk belongs.
#   · anything that merges, deploys or edits application code.

set -uo pipefail

# `${var,,}`, `mapfile` and `[[ =~ ]]` below are bash 4+. macOS ships bash 3.2, and the failure
# without this guard is a menu that silently mis-reads every answer.
if [[ -z ${BASH_VERSINFO:-} || ${BASH_VERSINFO[0]} -lt 4 ]]; then
  echo "jir needs bash 4 or newer (this is ${BASH_VERSION:-unknown})." >&2
  exit 1
fi

# ── output ────────────────────────────────────────────────────────────
if [[ -t 1 ]]; then
  B=$'\033[1m'; D=$'\033[2m'; R=$'\033[0m'
  GRN=$'\033[32m'; YEL=$'\033[33m'; RED=$'\033[31m'; CYA=$'\033[36m'; MAG=$'\033[35m'
else
  B=''; D=''; R=''; GRN=''; YEL=''; RED=''; CYA=''; MAG=''
fi
clear() { command clear 2>/dev/null || printf '\033[H\033[2J'; }
say()   { printf '%s\n' "${CYA}▸${R} $*"; }
ok()    { printf '%s\n' "${GRN}✔${R} $*"; }
warn()  { printf '%s\n' "${YEL}!${R} $*"; }
err()   { printf '%s\n' "${RED}✗${R} $*" >&2; }
die()   { err "$*"; exit 1; }
head2() { printf '\n%s\n' "${B}── $* ${R}"; }
rule()  { printf '%s\n' "${D}────────────────────────────────────────────────────────────────${R}"; }

INTERACTIVE=1   # cleared for one-shot subcommands, so nothing ever blocks on a cron run

pause() {
  (( INTERACTIVE )) || return 0
  printf '\n  %s' "${D}press Enter to continue${R}"
  read -r _ || true
}

# Every prompt is cancelable, and "c" is the cancel everywhere — including when a default exists,
# because a menu you cannot back out of is a menu people avoid using on a production box.
ask() { # ask <varname> <prompt> [default]   → returns 1 if cancelled
  local __var=$1 __prompt=$2 __default=${3-} __in=''
  if [[ -n $__default ]]; then
    printf '  %s [%s] %s: ' "$__prompt" "$__default" "${D}(c=cancel)${R}"
  else
    printf '  %s %s: ' "$__prompt" "${D}(c=cancel)${R}"
  fi
  IFS= read -r __in || return 1
  [[ $__in == c || $__in == C ]] && return 1
  __in=${__in:-$__default}
  [[ -z $__in ]] && return 1
  printf -v "$__var" '%s' "$__in"
  return 0
}

ask_secret() { # ask_secret <varname> <prompt>
  local __var=$1 __in=''
  printf '  %s %s: ' "$2" "${D}(c=cancel)${R}"
  IFS= read -rs __in || return 1
  printf '\n'
  [[ $__in == c || $__in == C || -z $__in ]] && return 1
  printf -v "$__var" '%s' "$__in"
  return 0
}

confirm() { # confirm <prompt>  → 0 for yes
  local a=''
  printf '  %s %s: ' "$1" "${YEL}[y/N]${R}"
  IFS= read -r a || return 1
  [[ ${a,,} == y || ${a,,} == yes ]]
}

# For the handful of operations that are not undoable. A y/N on "replace the whole database" is not
# a decision, it is a reflex; typing the word is.
confirm_typed() { # confirm_typed <WORD>
  local a=''
  printf '  type %s to confirm: ' "${RED}${B}$1${R}"
  IFS= read -r a || return 1
  [[ $a == "$1" ]]
}

# ── locate the installation ───────────────────────────────────────────
resolve_dir() {
  local cand self
  if [[ -n ${JIR_DIR:-} ]] && is_install_dir "$JIR_DIR"; then
    printf '%s' "$JIR_DIR"; return 0
  fi
  self=$(readlink -f "${BASH_SOURCE[0]}" 2>/dev/null || printf '%s' "${BASH_SOURCE[0]}")
  cand=$(dirname "$(dirname "$self")")
  is_install_dir "$cand" && { printf '%s' "$cand"; return 0; }
  for cand in /opt/jirjirak /srv/jirjirak "$HOME/jirjirak"; do
    is_install_dir "$cand" && { printf '%s' "$cand"; return 0; }
  done
  return 1
}
is_install_dir() { [[ -n ${1:-} && -f "$1/docker-compose.yml" && -f "$1/artisan" ]]; }

APP_DIR=$(resolve_dir) || die "cannot find the installation — set JIR_DIR=/opt/jirjirak and retry"
cd "$APP_DIR" || die "cannot enter $APP_DIR"

command -v docker >/dev/null 2>&1 || die "docker is not installed"
docker compose version >/dev/null 2>&1 || die "the docker compose plugin is missing"
docker info >/dev/null 2>&1 || die "cannot talk to the Docker daemon — run as root, or add yourself to the docker group"

# ── small wrappers ────────────────────────────────────────────────────
dc()  { docker compose "$@"; }                 # interactive-capable
dcx() { docker compose exec -T "$@"; }         # scripted: no TTY

# Reads a single key out of .env. Values are never echoed by the menu unless the key is on the
# non-secret list in settings_show() — a console that prints the DB root password onto someone's
# terminal scrollback is a credential leak with extra steps.
env_get() { # env_get <KEY> [default]
  local v=''
  [[ -f .env ]] && v=$(grep -E "^${1}=" .env | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//")
  printf '%s' "${v:-${2-}}"
}

svc_running() { dc ps --services --filter status=running 2>/dev/null | grep -x "$1" >/dev/null; }

require_running() { # require_running <service>
  svc_running "$1" && return 0
  err "the '$1' container is not running — start the stack first (menu 2)"
  return 1
}

git_sha()    { git -C "$APP_DIR" rev-parse --short HEAD 2>/dev/null || echo 'no-git'; }
git_branch() { git -C "$APP_DIR" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '-'; }
human_bytes(){ numfmt --to=iec --suffix=B -- "${1:-0}" 2>/dev/null || printf '%sB' "${1:-0}"; }

# `stat -c` and `date -r <file>` are GNU. The server is Ubuntu, so that is the right first choice —
# but falling back to the BSD spelling costs two lines and makes the console usable on a Mac when
# someone is testing it against a local stack.
file_size()  { stat -c%s "$1" 2>/dev/null || stat -f%z "$1" 2>/dev/null || wc -c <"$1" 2>/dev/null || echo 0; }
file_mtime() { date -r "$1" '+%Y-%m-%d %H:%M' 2>/dev/null || stat -f '%Sm' -t '%Y-%m-%d %H:%M' "$1" 2>/dev/null || echo '-'; }

# The one measurement that told the truth during the Octane worker starvation outage: the bot was
# dead while every container reported healthy, because the probe asked whether a port was open.
# This asks whether the app SERVES, and how long it takes to do it.
probe_up() {
  local port url code
  port=$(env_get APP_HTTP_PORT 8080)
  url="http://127.0.0.1:${port}/up"
  code=$(curl -s -o /dev/null -w '%{http_code} %{time_total}s' -m 15 "$url" 2>/dev/null)
  # With the built-in-TLS overlay, plain HTTP is a 308 to https — the port is right, the scheme is
  # not, so ask again over the public name rather than reporting a redirect as a failure.
  if [[ $code == 3*  && -n $(env_get SERVER_NAME) ]]; then
    code=$(curl -sk -o /dev/null -w '%{http_code} %{time_total}s' -m 15 "https://$(env_get SERVER_NAME)/up" 2>/dev/null)
    url="https://$(env_get SERVER_NAME)/up"
  fi
  printf '%s  %s' "${code:-no answer}" "${D}${url}${R}"
}

# ══════════════════════════════════════════════════════════════════════
# 1 · STATUS
# ══════════════════════════════════════════════════════════════════════
status_report() {
  head2 "Containers"
  dc ps --format "table {{.Service}}\t{{.Status}}\t{{.Ports}}" 2>/dev/null || dc ps

  head2 "Application"
  printf '  %-14s %s\n' "directory" "$APP_DIR"
  printf '  %-14s %s @ %s\n' "version" "$(git_branch)" "$(git_sha)"
  printf '  %-14s %s\n' "commit date" "$(git -C "$APP_DIR" log -1 --format=%cd --date=format:'%Y-%m-%d %H:%M' 2>/dev/null || echo '-')"
  printf '  %-14s %s\n' "app url" "$(env_get APP_URL '-')"
  printf '  %-14s %s\n' "env" "$(env_get APP_ENV '-')"
  printf '  %-14s %s\n' "/up" "$(probe_up)"

  # A container that is "Up 3 minutes" on a box that has been running for a week is a container that
  # keeps dying. The status line alone never says that.
  head2 "Restarts since start"
  local c name n
  while read -r c; do
    [[ -z $c ]] && continue
    name=$(docker inspect --format '{{.Name}}' "$c" 2>/dev/null | sed 's|^/||')
    n=$(docker inspect --format '{{.RestartCount}}' "$c" 2>/dev/null || echo '?')
    [[ ${n:-0} == 0 ]] && printf '  %-34s %s\n' "$name" "${D}0${R}" || printf '  %-34s %s\n' "$name" "${YEL}${n}${R}"
  done < <(dc ps -q 2>/dev/null)

  head2 "Host"
  printf '  %-14s %s\n' "uptime" "$(uptime -p 2>/dev/null || uptime)"
  printf '  %-14s %s\n' "load" "$(cut -d' ' -f1-3 /proc/loadavg 2>/dev/null || echo '-')"
  if command -v free >/dev/null 2>&1; then
    printf '  %-14s %s\n' "memory" "$(free -h | awk '/^Mem:/{printf "%s used of %s (%s free)", $3, $2, $7}')"
    printf '  %-14s %s\n' "swap" "$(free -h | awk '/^Swap:/{printf "%s used of %s", $3, $2}')"
  fi
  printf '  %-14s %s\n' "disk /" "$(df -h / | awk 'NR==2{printf "%s used of %s (%s full)", $3, $2, $5}')"
  printf '  %-14s %s\n' "inodes /" "$(df -i / | awk 'NR==2{printf "%s full", $5}')"

  # The 4 Sep outage in one line: the disk filled, Redis refused every write, and every bot went
  # silent while `docker ps` said healthy throughout.
  local pct
  pct=$(df --output=pcent / 2>/dev/null | tail -1 | tr -dc '0-9')
  if [[ -n $pct ]] && (( pct >= 85 )); then
    echo
    warn "the root filesystem is ${pct}% full — at ~100% Redis stops accepting writes and every bot goes silent. Menu 6 (cleanup) reclaims space."
  fi
}

menu_status() {
  while :; do
    clear; banner
    status_report
    echo
    printf '  %s\n' "${D}[r] refresh   [b] back${R}"
    local c=''; read -r -p "  > " c
    case ${c,,} in
      r|'') continue ;;
      b|q) return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 2 · SERVICES
# ══════════════════════════════════════════════════════════════════════
# Horizon is stopped with an explicit timeout on purpose: stop_grace_period is 300s so it can finish
# the broadcast chunk in hand, and Compose will otherwise sit there for the full five minutes.
restart_service() { # restart_service <service>
  local svc=$1
  case $svc in
    horizon)
      say "draining horizon first (it finishes the job in hand, then exits)…"
      dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true
      dc restart --timeout 120 horizon ;;
    *)
      dc restart --timeout 30 "$svc" ;;
  esac
  local rc=$?
  (( rc == 0 )) && ok "$svc restarted" || err "$svc failed to restart — check its logs (menu 3)"
  return $rc
}

menu_services() {
  while :; do
    clear; banner
    head2 "Services"
    dc ps --format "table {{.Service}}\t{{.Status}}" 2>/dev/null
    cat <<'MENU'

   1) Start the stack                 (docker compose up -d)
   2) Stop the stack                  (containers down, data volumes kept)
   3) Restart everything
   4) Restart app          — web + Telegram webhook
   5) Restart horizon      — queue workers  (do this after any Job/Service/Panel-adapter change)
   6) Restart scheduler    — cron runner
   7) Restart mysql
   8) Restart redis
   9) Recreate containers  — REQUIRED after editing .env (a plain restart keeps the old env)
  10) Live resource usage  (docker stats)
   b) Back
MENU
    local c=''; read -r -p "  > " c
    case ${c,,} in
      1) say "starting…"; dc up -d --wait --wait-timeout 300 && ok "stack is up" || err "startup failed — see menu 3 for logs"; pause ;;
      2) confirm "Stop every container? (the bots go offline; data volumes are untouched)" \
           && { dc down; ok "stopped"; }; pause ;;
      3) confirm "Restart the whole stack?" && { dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true; dc restart --timeout 120; ok "restarted"; }; pause ;;
      4) restart_service app; pause ;;
      5) restart_service horizon; pause ;;
      6) restart_service scheduler; pause ;;
      7) confirm "Restart MySQL? (short write outage for every bot)" && restart_service mysql; pause ;;
      8) confirm "Restart Redis? (queues, sessions and the send-rate gate live here)" && restart_service redis; pause ;;
      9) # `restart` re-uses the existing container, env and all — which is why an .env edit appears
         # to do nothing until something recreates it.
         confirm "Recreate app, horizon and scheduler so .env changes take effect?" && {
           dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true
           dc up -d --force-recreate --wait --wait-timeout 600 app horizon scheduler \
             && ok "recreated with the current .env" || err "recreate failed — check menu 3"
         }; pause ;;
      10) local ids=(); mapfile -t ids < <(dc ps -q 2>/dev/null)
          say "ctrl-c to stop"; docker stats "${ids[@]}" ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 3 · LOGS
# ══════════════════════════════════════════════════════════════════════
pick_service() { # pick_service <varname>
  local __var=$1 svc='' list
  list=$(dc ps --services 2>/dev/null | tr '\n' ' ')
  printf '  %s\n' "${D}services: ${list}${R}"
  ask svc "Service" "app" || return 1
  printf -v "$__var" '%s' "$svc"
}

menu_logs() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Logs ────────────────────────────────────────────────────────────
   1) Follow app            (ctrl-c to stop)
   2) Follow horizon
   3) Follow scheduler
   4) Follow everything
   5) Last 200 lines of one service
   6) Laravel log           (storage/logs/laravel.log)
   7) Search the logs for a word
   8) Errors in the last hour
   9) Truncate container logs   — reclaims disk, keeps the containers running
  10) Truncate the Laravel log
   b) Back
MENU
    local c=''; read -r -p "  > " c
    case ${c,,} in
      1) dc logs -f --tail=100 app ;;
      2) dc logs -f --tail=100 horizon ;;
      3) dc logs -f --tail=100 scheduler ;;
      4) dc logs -f --tail=50 ;;
      5) local s=''; pick_service s && dc logs --tail=200 "$s" | ${PAGER:-less -R}; pause ;;
      6) require_running app && dcx app sh -c 'tail -n 200 storage/logs/laravel.log 2>/dev/null || echo "no laravel.log yet"' | ${PAGER:-less -R}; pause ;;
      7) local s='' w=''
         pick_service s && ask w "Word or phrase to search for" && {
           dc logs --tail=5000 "$s" 2>&1 | grep -i --color=always -- "$w" | tail -n 200 | ${PAGER:-less -R}
         }; pause ;;
      8) dc logs --since 1h 2>&1 | grep -iE --color=always 'error|exception|fatal|critical|MISCONF' | tail -n 120 | ${PAGER:-less -R}; pause ;;
      9) truncate_container_logs; pause ;;
      10) require_running app && confirm "Empty storage/logs/laravel.log?" && {
            dcx app sh -c ': > storage/logs/laravel.log' && ok "emptied"; }; pause ;;
      b|q|'') return ;;
    esac
  done
}

# Docker's json-file driver is unbounded unless the daemon or the compose file caps it. On a
# long-running bot host these files are the usual reason the disk fills, and a full disk here is a
# total outage rather than a degraded one.
truncate_container_logs() {
  local before after f total=0
  before=$(df --output=avail / | tail -1)
  while read -r c; do
    [[ -z $c ]] && continue
    f=$(docker inspect --format '{{.LogPath}}' "$c" 2>/dev/null)
    [[ -n $f && -f $f ]] || continue
    total=$(( total + $(file_size "$f") ))
    : > "$f" 2>/dev/null || warn "could not truncate $f (run as root)"
  done < <(dc ps -aq 2>/dev/null)
  after=$(df --output=avail / | tail -1)
  ok "container logs truncated (~$(human_bytes "$total") of log, $(human_bytes $(( (after - before) * 1024 ))) freed on /)"
}

# ══════════════════════════════════════════════════════════════════════
# 4 · UPDATE
# ══════════════════════════════════════════════════════════════════════

# The newest version tag this checkout knows, picked the way update.sh picks it. Empty when none.
latest_release() {
  git -C "$APP_DIR" tag --list | sed -n 's#^\(v\{0,1\}\([0-9]\{1,\}\.[0-9]\{1,\}\.[0-9]\{1,\}\)\)$#\2 \1#p' \
      | sort -V -k1,1 | tail -n 1 | cut -d' ' -f2
}

# What `jir update` would do. Measured against the newest RELEASE, never the branch: commits on the
# branch that are not released yet are not an update, and update.sh does not install them.
check_for_updates() {
  local rel n
  git -C "$APP_DIR" fetch --quiet --tags --force origin "$(git_branch)" 2>/dev/null \
    || { err "fetch failed — can this server reach github.com?"; return 1; }
  rel=$(latest_release)
  [[ -n $rel ]] || { warn "no release has been published yet"; return 0; }
  n=$(git -C "$APP_DIR" rev-list --count "HEAD..refs/tags/${rel}" 2>/dev/null || echo 0)
  if (( n == 0 )); then
    ok "already on the latest release (${rel})"
    printf '  %s\n' "${D}the checkout being current does not prove the RUNNING image is — option 4 redeploys it${R}"
  else
    say "release ${rel} is available — ${n} new commit(s):"
    git -C "$APP_DIR" --no-pager log --oneline --no-decorate "HEAD..refs/tags/${rel}" | head -30
  fi
}

menu_update() {
  while :; do
    clear; banner
    head2 "Version"
    printf '  %-12s %s @ %s — %s\n' "installed" "$(git_branch)" "$(git_sha)" \
      "$(git -C "$APP_DIR" log -1 --format='%s' 2>/dev/null | cut -c1-60)"
    cat <<'MENU'

  ── Update ──────────────────────────────────────────────────────────
   1) Check for updates                (is there a newer release?)
   2) Update to the latest release     (backup → build → swap → health check → auto-rollback)
   3) Update, stashing local edits     (--force)
   4) Rebuild and redeploy             (no questions; a newer release is installed if there is one)
   5) Switch to another branch
   6) Roll back one commit             (migrations are NOT undone)
   7) Reinstall the `jir` command
   b) Back
MENU
    local c=''; read -r -p "  > " c
    case ${c,,} in
      1) head2 "Fetching"
         check_for_updates
         pause ;;
      2) bash scripts/update.sh; pause ;;
      3) confirm "Stash any local modifications and update?" && bash scripts/update.sh --force; pause ;;
      4) bash scripts/update.sh --yes; pause ;;
      5) local br=''
         ask br "Branch to switch to" "main" && confirm "Switch to ${br} and redeploy?" \
           && bash scripts/update.sh --branch "$br"; pause ;;
      6) rollback_one_commit; pause ;;
      7) install_command; pause ;;
      b|q|'') return ;;
    esac
  done
}

# A rollback of CODE only. Said plainly, because the dangerous half is the half that is easy to
# forget: a migration that has already run is still applied afterwards, and old code against new
# schema is its own kind of broken. The database backup taken before the update is the way back from
# that, not this.
rollback_one_commit() {
  local prev sha
  sha=$(git_sha)
  prev=$(git -C "$APP_DIR" rev-parse --short HEAD~1 2>/dev/null) || { err "no previous commit"; return 1; }
  head2 "Roll back ${sha} → ${prev}"
  git -C "$APP_DIR" --no-pager log --oneline -1 HEAD
  echo
  warn "this reverts CODE only. Any migration from ${sha} stays applied — if the release changed the"
  echo "     schema, restore the pre-update database backup (menu 5) instead of rolling back here."
  confirm_typed "ROLLBACK" || { say "cancelled"; return 1; }

  git -C "$APP_DIR" reset --hard --quiet HEAD~1 || { err "git reset failed"; return 1; }
  say "building ${prev}…"
  if ! dc build --quiet; then
    err "build failed — putting the checkout back at ${sha}"
    git -C "$APP_DIR" reset --hard --quiet "$sha"
    return 1
  fi
  dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true
  dc stop --timeout 90 app horizon scheduler >/dev/null 2>&1
  dc rm -f app horizon scheduler >/dev/null 2>&1
  if dc up -d --wait --wait-timeout 600; then
    ok "rolled back to ${prev}"
  else
    err "the rolled-back version did not become healthy — logs:"
    dc logs --tail=40 app
  fi
}

# ══════════════════════════════════════════════════════════════════════
# 5 · BACKUP & RESTORE   (mysqldump / mysql — no PHP in the path)
# ══════════════════════════════════════════════════════════════════════
# The dump is taken by the mysqldump binary inside the mysql container and streamed straight to a
# gzip file on the host: no PHP process, no Laravel boot, no application memory involved, and it
# still works when the app container is broken — which is exactly when a backup matters most.
#
# --single-transaction gives a consistent snapshot of InnoDB tables without locking the bots out.

backup_dir() {
  local d=/var/backups/jir
  if mkdir -p "$d" 2>/dev/null && [[ -w $d ]]; then
    chmod 0700 "$d" 2>/dev/null
    printf '%s' "$d"
  else
    # Outside the repo would be better, but a backup that fails to be written is worse than one in
    # an untracked directory. update.sh already uses this path for its pre-update dumps.
    d="$APP_DIR/storage/app/backups/manual"; mkdir -p "$d"; chmod 0700 "$d"; printf '%s' "$d"
  fi
}

# Names default to the current ones; an older install keeps whatever its .env says. There is NO default
# password: a missing one is reported, never guessed.
db_name() { env_get DB_DATABASE jirjirak; }
db_user() { env_get DB_USERNAME jirjirak; }
db_root() {
  local p; p=$(env_get DB_ROOT_PASSWORD)
  [[ -n $p ]] || err "DB_ROOT_PASSWORD is missing from .env"
  printf '%s' "$p"
}

backup_create() { # backup_create [label]
  local label=${1:-manual} dir file err_f rc size
  umask 077
  require_running mysql || return 1
  dir=$(backup_dir)
  file="${dir}/${label}-$(date -u +%Y%m%d-%H%M%S)-$(git_sha).sql.gz"
  err_f=$(mktemp)

  say "dumping $(db_name) with mysqldump → ${file}"
  # --set-gtid-purged=OFF because this server runs with gtid_mode=ON: without it every dump carries
  # `SET @@GLOBAL.GTID_PURGED=...`, which MySQL REFUSES on any server that has already executed
  # transactions — i.e. on the exact box you are restoring onto. The dump would take fine and fail
  # only on the day it was needed.
  dcx -e MYSQL_PWD="$(db_root)" mysql \
      mysqldump --user=root --single-transaction --quick --routines --triggers \
                --set-gtid-purged=OFF --default-character-set=utf8mb4 \
                "$(db_name)" 2>"$err_f" | gzip -9 >"$file"
  rc=$?

  if (( rc != 0 )); then
    err "mysqldump failed:"; sed 's/^/     /' "$err_f" | head -5; rm -f "$err_f" "$file"; return 1
  fi
  # A dump that "succeeded" and contains no schema is the failure mode that only shows up on the day
  # you need it. Verify the file before reporting success, not after.
  local sample=''
  sample=$( { gzip -dc "$file" 2>/dev/null || true; } | head -c 200000 )
  if ! grep -q 'CREATE TABLE' <<<"$sample"; then
    err "the dump contains no CREATE TABLE — refusing to keep it"
    sed 's/^/     /' "$err_f" | head -5; rm -f "$err_f" "$file"; return 1
  fi
  rm -f "$err_f"
  chmod 0600 "$file"
  size=$(file_size "$file")
  ok "$(human_bytes "$size") → ${file}"
  return 0
}

# Every dump this menu, the updater and the app have ever written, newest first.
backup_list_files() {
  { ls -1t /var/backups/jir/*.sql.gz 2>/dev/null
    ls -1t "$APP_DIR"/storage/app/backups/manual/*.sql.gz 2>/dev/null
    ls -1t "$APP_DIR"/storage/app/backups/pre-update/*.sql.gz 2>/dev/null
    ls -1t "$APP_DIR"/storage/app/backups/*.sql.gz 2>/dev/null
  } | awk '!seen[$0]++'
}

backup_list() {
  head2 "Backups on this host"
  local n=0 f
  while read -r f; do
    [[ -z $f ]] && continue
    n=$((n+1))
    printf '  %2d) %-9s %-19s %s\n' "$n" \
      "$(human_bytes "$(file_size "$f")")" \
      "$(file_mtime "$f")" "$f"
  done < <(backup_list_files)
  (( n == 0 )) && printf '  %s\n' "${D}none yet${R}"

  # The app's own nightly dump lands inside the container volume; list it separately so the operator
  # can see whether the scheduled backup is actually running.
  if svc_running app; then
    head2 "Inside the app container (scheduled bot:backup)"
    dcx app sh -c 'ls -lht storage/app/backups/*.sql.gz 2>/dev/null | head -10 || echo "  none"' | sed 's/^/  /'
  fi
  return 0
}

backup_pick() { # backup_pick <varname>
  local __var=$1 files=() n choice
  mapfile -t files < <(backup_list_files)
  (( ${#files[@]} == 0 )) && { err "no backups on this host"; return 1; }
  head2 "Choose a backup"
  for n in "${!files[@]}"; do
    printf '  %2d) %-9s %-19s %s\n' "$((n+1))" \
      "$(human_bytes "$(file_size "${files[$n]}")")" \
      "$(file_mtime "${files[$n]}")" "${files[$n]}"
  done
  ask choice "Number" || return 1
  [[ $choice =~ ^[0-9]+$ ]] && (( choice >= 1 && choice <= ${#files[@]} )) || { err "not a listed number"; return 1; }
  printf -v "$__var" '%s' "${files[$((choice-1))]}"
}

# The one genuinely irreversible thing on this menu.
#
# Order is the whole design: a safety dump of what is there NOW happens first and unconditionally,
# the PHP containers stop so nothing writes into a half-restored schema, the database is dropped and
# recreated so tables the dump does not know about cannot survive into the new state, and migrations
# run afterwards because the dump is usually older than the code.
backup_restore() {
  local file db rc
  backup_pick file || return 1
  db=$(db_name)
  require_running mysql || return 1

  head2 "Restore"
  printf '  file      %s\n' "$file"
  printf '  size      %s\n' "$(human_bytes "$(file_size "$file")")"
  printf '  taken     %s\n' "$(file_mtime "$file")"
  printf '  target    %s (database %s)\n' "$(env_get APP_URL "$APP_DIR")" "$db"
  echo
  warn "EVERY row currently in ${db} is replaced by this file. Orders, payments, wallets and"
  echo "     accounts created since it was taken are gone, and nothing undoes that but another backup."
  echo "     A safety dump of the current database is taken first, whatever you answer next."
  confirm_typed "RESTORE" || { say "cancelled — nothing was changed"; return 1; }

  head2 "1/5 · safety dump of the current database"
  backup_create "pre-restore" || {
    err "the safety dump failed — refusing to restore over a database that cannot be backed up"
    return 1
  }

  head2 "2/5 · stopping the writers"
  dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true
  dc stop --timeout 90 app horizon scheduler >/dev/null 2>&1
  ok "app, horizon and scheduler stopped (mysql and redis stay up)"

  head2 "3/5 · loading the dump"
  # Drop + recreate, so a table that exists today but not in the dump does not linger with stale
  # rows that the restored schema knows nothing about.
  dcx -e MYSQL_PWD="$(db_root)" mysql mysql --user=root -e \
    "DROP DATABASE IF EXISTS \`${db}\`; CREATE DATABASE \`${db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
    || { err "could not recreate the database"; dc up -d >/dev/null 2>&1; return 1; }
  # DROP DATABASE leaves the schema-level grants in place in MySQL, but re-granting costs nothing and
  # turns a silent "access denied" at boot into a non-event.
  dcx -e MYSQL_PWD="$(db_root)" mysql mysql --user=root -e \
    "GRANT ALL PRIVILEGES ON \`${db}\`.* TO '$(db_user)'@'%'; FLUSH PRIVILEGES;" >/dev/null 2>&1 || true

  gzip -dc "$file" | dcx -e MYSQL_PWD="$(db_root)" mysql \
    mysql --user=root --default-character-set=utf8mb4 "$db"
  rc=$?
  if (( rc != 0 )); then
    err "the restore FAILED partway through — the database is in an unknown state."
    echo "     The safety dump taken in step 1 is in $(backup_dir)."
    dc up -d >/dev/null 2>&1
    return 1
  fi
  ok "dump loaded"

  head2 "4/5 · starting the stack"
  dc up -d --wait --wait-timeout 600 || warn "the stack did not report healthy — see menu 3 for logs"

  head2 "5/5 · migrations"
  # The dump can predate the current release; running migrations brings the restored schema up to
  # the code that is actually installed.
  if svc_running app; then
    dcx app php artisan migrate --force || warn "migrations failed — the restored schema may be older than this release"
  fi
  echo
  ok "restore complete. Verify a bot answers before you walk away."
}

backup_prune() {
  local keep='' dir f n=0
  ask keep "Keep how many of the most recent backups" "10" || return 1
  [[ $keep =~ ^[0-9]+$ ]] || { err "not a number"; return 1; }
  for dir in /var/backups/jir "$APP_DIR/storage/app/backups/manual" "$APP_DIR/storage/app/backups/pre-update"; do
    [[ -d $dir ]] || continue
    while read -r f; do
      [[ -z $f ]] && continue
      rm -f -- "$f" && n=$((n+1))
    done < <(ls -1t "$dir"/*.sql.gz 2>/dev/null | tail -n "+$((keep+1))")
  done
  ok "removed ${n} old backup file(s), kept the newest ${keep} in each location"
}

backup_export() {
  local file dest
  backup_pick file || return 1
  ask dest "Copy it to (directory or full path)" "/root" || return 1
  if [[ -d $dest ]]; then dest="${dest%/}/$(basename "$file")"; fi
  cp -- "$file" "$dest" && ok "copied to $dest" || err "copy failed"
  printf '  %s\n' "${D}from your own machine: scp -P <port> root@<server>:${dest} .${R}"
}

CRON_FILE=/etc/cron.d/jir-backup
backup_schedule() {
  if [[ -f $CRON_FILE ]]; then
    head2 "Scheduled backup"
    sed 's/^/  /' "$CRON_FILE"
    confirm "Remove this schedule?" && { rm -f "$CRON_FILE"; ok "schedule removed"; }
    return 0
  fi
  local hour
  warn "the database is dumped nightly; keep the copies somewhere other than this server too."
  ask hour "Hour to run the dump (0-23, server time $(date +%Z))" "3" || return 1
  [[ $hour =~ ^([0-9]|1[0-9]|2[0-3])$ ]] || { err "0-23 please"; return 1; }
  [[ -w /etc/cron.d ]] || { err "need root to write ${CRON_FILE}"; return 1; }
  cat >"$CRON_FILE" <<CRON
# Nightly database dump for Jirjirak — written by jir.
# Remove this file (or use the menu) to stop it.
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
0 ${hour} * * * root /usr/local/bin/jir backup >>/var/log/jir-backup.log 2>&1
CRON
  # cron.d entries are ignored if they are group/world writable or have the wrong owner.
  chmod 0644 "$CRON_FILE"; chown root:root "$CRON_FILE" 2>/dev/null
  ok "a dump will run every day at ${hour}:00 → $(backup_dir)"
  printf '  %s\n' "${D}log: /var/log/jir-backup.log${R}"
}

menu_backup() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Backup & restore ────────────────────────────────────────────────
     Dumps are taken by mysqldump inside the mysql container and gzipped on the host.
     No PHP is involved, so a backup still works when the app container is broken.

   1) Back up now
   2) List backups
   3) Restore from a backup        — replaces the whole database
   4) Delete old backups
   5) Copy a backup somewhere else
   6) Daily automatic backup       (cron on/off)
   b) Back
MENU
    local c=''; read -r -p "  > " c
    case ${c,,} in
      1) backup_create manual; pause ;;
      2) backup_list; pause ;;
      3) backup_restore; pause ;;
      4) backup_prune; pause ;;
      5) backup_export; pause ;;
      6) backup_schedule; pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 6 · CLEANUP & OPTIMIZATION
# ══════════════════════════════════════════════════════════════════════
disk_report() {
  head2 "Disk"
  df -h / | sed 's/^/  /'
  head2 "Docker"
  docker system df | sed 's/^/  /'
  head2 "Largest container logs"
  local c f s
  while read -r c; do
    [[ -z $c ]] && continue
    f=$(docker inspect --format '{{.LogPath}}' "$c" 2>/dev/null)
    [[ -n $f && -f $f ]] || continue
    s=$(file_size "$f")
    printf '%s\t%s\n' "$s" "$(docker inspect --format '{{.Name}}' "$c" 2>/dev/null | sed 's|^/||')"
  done < <(dc ps -aq 2>/dev/null) | sort -rn | head -5 | \
    while IFS=$'\t' read -r s n; do printf '  %-10s %s\n' "$(human_bytes "$s")" "$n"; done
  head2 "Backups"
  printf '  %-10s %s\n' "$(du -sh /var/backups/jir 2>/dev/null | cut -f1 || echo '-')" "/var/backups/jir"
  printf '  %-10s %s\n' "$(du -sh "$APP_DIR/storage" 2>/dev/null | cut -f1 || echo '-')" "$APP_DIR/storage"
}

# Removes only what can be regenerated. Nothing here touches a volume, an image in use, or a file
# the shop cannot rebuild on its own.
cleanup_safe() {
  local before after
  before=$(df --output=avail / | tail -1)
  head2 "Build cache"
  docker builder prune -af 2>&1 | tail -2 | sed 's/^/  /'
  head2 "Dangling images"
  docker image prune -f 2>&1 | tail -2 | sed 's/^/  /'
  head2 "Stopped containers"
  docker container prune -f 2>&1 | tail -2 | sed 's/^/  /'
  head2 "Unused networks"
  docker network prune -f 2>&1 | tail -2 | sed 's/^/  /'
  head2 "Container logs"
  truncate_container_logs
  after=$(df --output=avail / | tail -1)
  echo
  ok "reclaimed $(human_bytes $(( (after - before) * 1024 ))) on /"
  printf '  %s\n' "${D}data volumes (mysql_data, redis_data, app_storage) were not touched${R}"
}

laravel_cache_rebuild() {
  require_running app || return 1
  say "clearing…"
  dcx app php artisan optimize:clear
  dcx app php artisan filament:optimize-clear >/dev/null 2>&1 || true
  say "rebuilding the caches production boots with…"
  dcx app php artisan optimize
  dcx app php artisan icons:cache >/dev/null 2>&1 || true
  dcx app php artisan filament:cache-components >/dev/null 2>&1 || true
  # Octane serves from the caches it loaded at boot, so the reload is what actually puts them live.
  dcx app php artisan octane:reload >/dev/null 2>&1 \
    && ok "caches rebuilt and Octane reloaded" \
    || ok "caches rebuilt (no Octane on this stack)"
  # Deliberately NOT cache:clear: that store is shared Redis, and it holds the fleet-wide Telegram
  # send-rate gate and the webhook→tenant lookups. Flushing it invites a 429 storm.
  printf '  %s\n' "${D}the shared Redis cache was left alone on purpose — it holds the Telegram rate gate${R}"
}

purge_old_rows() {
  require_running app || return 1
  local adays odays
  head2 "Purge long-expired data"
  echo "  Deletes accounts that expired long ago (removing them from the panel too) and unpaid"
  echo "  orders that were never completed. Only shops with the cron_purge switch on are touched."
  ask adays "Delete accounts expired for more than N days" "14" || return 1
  ask odays "Delete unpaid orders older than N days" "3" || return 1
  [[ $adays =~ ^[0-9]+$ && $odays =~ ^[0-9]+$ ]] || { err "numbers please"; return 1; }
  warn "this deletes rows permanently."
  confirm "Run the purge now?" || return 1
  backup_create "pre-purge" || { err "no backup, no purge"; return 1; }
  dcx app php artisan bot:purge --account-days="$adays" --order-days="$odays"
}

menu_cleanup() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Cleanup & optimization ──────────────────────────────────────────
   1) Disk usage report
   2) Safe cleanup            — build cache, dangling images, stopped containers, logs
   3) Prune build cache only
   4) Remove dangling images only
   5) Remove ALL unused images   (also drops the rollback image; next update rebuilds from scratch)
   6) Truncate container logs
   7) Clear and rebuild Laravel caches
   8) Delete old backups
   9) Purge long-expired accounts and stale unpaid orders
   b) Back

     Volumes are never pruned here: mysql_data and redis_data ARE the shop.
MENU
    local c=''; read -r -p "  > " c
    case ${c,,} in
      1) disk_report; pause ;;
      2) confirm "Run the safe cleanup?" && cleanup_safe; pause ;;
      3) docker builder prune -af | tail -2; pause ;;
      4) docker image prune -f | tail -2; pause ;;
      5) warn "The previous app image is what an update rolls back to; removing it means a full rebuild."
         confirm "Remove every image not used by a running container?" && docker image prune -af | tail -3; pause ;;
      6) truncate_container_logs; pause ;;
      7) laravel_cache_rebuild; pause ;;
      8) backup_prune; pause ;;
      9) purge_old_rows; pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 7 · DOCTOR
# ══════════════════════════════════════════════════════════════════════
# Written to answer one question — "the bot does not respond, what is wrong?" — in the order the
# failures actually happen on this stack.
doctor_report() {
  head2 "Containers"
  dc ps --format "table {{.Service}}\t{{.Status}}" 2>/dev/null

  head2 "Serving"
  printf '  %-14s %s\n' "/up" "$(probe_up)"

  head2 "Public URL"
  if svc_running app; then
    dcx app php artisan tinker --execute='
      printf("  app.url       %s%s", config("app.url"), PHP_EOL);
      printf("  webhook base  %s%s", config("services.telegram.webhook_base_url") ?: "NOT SET", PHP_EOL);
    ' 2>/dev/null || warn "could not read the app config"
  else
    warn "the app container is not running"
  fi

  head2 "Bots"
  if svc_running app; then
    dcx app php artisan tinker --execute='
      $base = rtrim((string) config("services.telegram.webhook_base_url"), "/");
      $n = 0;
      foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $t) {
          $n++;
          try {
              $i = App\Bot\BotFactory::make($t->bot_token)->getWebhookInfo();
              printf("  %s %-24s %-10s pending=%-5d %s%s",
                  ($base !== "" && str_starts_with((string) $i->url, $base)) ? "OK  " : "WARN",
                  $t->slug, $t->status ?? "-", (int) $i->pending_update_count,
                  $i->last_error_message ?: "", PHP_EOL);
          } catch (Throwable $e) {
              printf("  FAIL %-24s %s%s", $t->slug, $e->getMessage(), PHP_EOL);
          }
      }
      if ($n === 0) { echo "  no bot token has been saved yet — create the shop: php artisan bot:create-shop" . PHP_EOL; }
    ' 2>/dev/null || warn "could not query Telegram (blocked here, or TELEGRAM_PROXY is not set)"
  fi

  head2 "Queues"
  if svc_running horizon; then
    dcx horizon php artisan horizon:status 2>/dev/null | sed 's/^/  /'
  else
    warn "horizon is not running — nothing is provisioning paid orders"
  fi
  if svc_running app; then
    dcx app php artisan tinker --execute='
      foreach (["high","default","bulk"] as $q) {
          printf("  %-8s %d waiting%s", $q, Illuminate\Support\Facades\Redis::llen("queues:$q"), PHP_EOL);
      }' 2>/dev/null
  fi

  # The scheduler failure with no symptom: `schedule:work` never reaps the shells it spawns, the
  # process table fills with zombies, and every cron silently stops while the container stays "Up"
  # and keeps logging "Running … DONE". `init: true` in the compose file prevents it; this verifies
  # that the running container actually has that.
  head2 "Scheduler"
  if svc_running scheduler; then
    local z
    z=$(dcx scheduler sh -c 'grep -l "^State:.*Z" /proc/[0-9]*/status 2>/dev/null | wc -l' 2>/dev/null | tr -dc '0-9')
    z=${z:-0}
    if (( z > 50 )); then
      err "${z} zombie processes in the scheduler container — cron tasks will stop running. Restart it (menu 2, option 6) and check that the container has init: true."
    else
      ok "${z} zombie process(es) — healthy (tini is reaping)"
    fi
    dcx scheduler sh -c 'ls -la storage/logs 2>/dev/null | head -3' >/dev/null 2>&1
  else
    warn "the scheduler is not running — no expiry reminders, no auto-renew, no account sync"
  fi

  # Redis refusing writes is what a full disk looks like from the application's side, and it is
  # invisible in every health check the stack has.
  head2 "Redis"
  if svc_running redis; then
    dcx redis redis-cli info memory 2>/dev/null | grep -E 'used_memory_human|maxmemory_human' | sed 's/^/  /'
    if dcx redis redis-cli set __jir_probe 1 >/dev/null 2>&1; then
      dcx redis redis-cli del __jir_probe >/dev/null 2>&1
      ok "accepting writes"
    else
      err "Redis is REFUSING WRITES (usually MISCONF after a failed background save — check disk space). Every bot is effectively down."
    fi
  fi

  head2 "Database"
  if svc_running mysql; then
    dcx -e MYSQL_PWD="$(db_root)" mysql mysql --user=root -N -B -e "
      SELECT CONCAT('  size ', ROUND(SUM(data_length+index_length)/1024/1024, 1), ' MB across ', COUNT(*), ' tables')
      FROM information_schema.tables WHERE table_schema='$(db_name)';" 2>/dev/null
    # SHOW, not performance_schema.global_status: the schema is switched off (docker-compose.yml).
    dcx -e MYSQL_PWD="$(db_root)" mysql mysql --user=root -N -B -e \
      "SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_connected','Uptime','Slow_queries');" 2>/dev/null \
      | awk -F'\t' '{print "  " $1 " " $2}'
  fi

  head2 "Disk"
  df -h / | sed 's/^/  /'

  head2 "Recent errors"
  local e
  e=$(dc logs --since 30m 2>&1 | grep -icE 'error|exception|fatal|critical' | tr -dc '0-9')
  printf '  %s error-ish log lines in the last 30 minutes\n' "${e:-0}"
  (( ${e:-0} > 0 )) && dc logs --since 30m 2>&1 | grep -iE 'error|exception|fatal|critical' | tail -5 | sed 's/^/    /'
}

menu_doctor() {
  while :; do
    clear; banner
    doctor_report
    echo
    printf '  %s\n' "${D}[r] run again   [s] save to a file   [b] back${R}"
    local c='' f
    read -r -p "  > " c
    case ${c,,} in
      s) f=$(umask 077; mktemp /tmp/jir-doctor-XXXXXX.txt)
         { INTERACTIVE=0; doctor_report; } >"$f" 2>&1; INTERACTIVE=1
         ok "saved to $f"; pause ;;
      b|q) return ;;
      *) continue ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 8 · BOTS & WEBHOOKS
# ══════════════════════════════════════════════════════════════════════
menu_bots() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Bots & webhooks ─────────────────────────────────────────────────
   1) List the shop and its reseller bots
   2) Webhook status of every bot
   3) Re-arm EVERY webhook        (after the domain or public URL changed)
   4) Re-arm one bot's webhook
   5) Horizon status and queue depth
   6) Cycle the workers onto current code   (horizon:terminate)
   b) Back
MENU
    local c='' t=''
    read -r -p "  > " c
    case ${c,,} in
      1) require_running app && dcx app php artisan tinker --execute='
           printf("  %-4s %-24s %-22s %-10s %s%s", "id", "slug", "bot", "status", "name", PHP_EOL);
           foreach (App\Models\Tenant::orderBy("id")->get() as $t) {
               printf("  %-4d %-24s %-22s %-10s %s%s", $t->id, $t->slug,
                   $t->bot_username ?: "-", $t->status ?? "-", $t->name, PHP_EOL);
           }' 2>/dev/null; pause ;;
      2) require_running app && dcx app php artisan tinker --execute='
           $base = rtrim((string) config("services.telegram.webhook_base_url"), "/");
           foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $t) {
               try {
                   $i = App\Bot\BotFactory::make($t->bot_token)->getWebhookInfo();
                   printf("  %s %-24s pending=%-5d %s%s",
                       ($base !== "" && str_starts_with((string) $i->url, $base)) ? "OK  " : "WARN",
                       $t->slug, (int) $i->pending_update_count, $i->last_error_message ?: "", PHP_EOL);
               } catch (Throwable $e) { printf("  FAIL %-24s %s%s", $t->slug, $e->getMessage(), PHP_EOL); }
           }' 2>/dev/null; pause ;;
      3) require_running app && confirm "Re-point every bot at $(env_get APP_URL)?" && dcx app php artisan tinker --execute='
           foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $t) {
               $r = app(App\Services\Provisioning\TenantProvisioner::class)->armTenantBot($t);
               printf("  %s %s%s", $r["ok"] ? "OK  " : "FAIL", $t->slug, PHP_EOL);
           }' 2>/dev/null; pause ;;
      4) require_running app && ask t "Bot slug or id (see option 1)" && dcx app php artisan bot:set-webhook "$t"; pause ;;
      5) require_running horizon && dcx horizon php artisan horizon:status
         require_running app && dcx app php artisan tinker --execute='
           foreach (["high","default","bulk"] as $q) {
               printf("  %-8s %d waiting%s", $q, Illuminate\Support\Facades\Redis::llen("queues:$q"), PHP_EOL);
           }' 2>/dev/null; pause ;;
      6) require_running horizon && { dcx horizon php artisan horizon:terminate && ok "workers will finish their current job and respawn on current code"; }; pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 9 · DATABASE & CONSOLE
# ══════════════════════════════════════════════════════════════════════
menu_database() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Database & console ──────────────────────────────────────────────
   1) Migration status
   2) Run pending migrations
   3) Largest tables
   4) MySQL shell
   5) Tinker (Laravel REPL)
   6) Shell inside the app container
   7) Shell inside another container
   b) Back
MENU
    local c='' s=''
    read -r -p "  > " c
    case ${c,,} in
      1) require_running app && dcx app php artisan migrate:status | ${PAGER:-less -R}; pause ;;
      2) require_running app && confirm "Run pending migrations now?" && {
           backup_create "pre-migrate" && dcx app php artisan migrate --force; }; pause ;;
      3) require_running mysql && dcx -e MYSQL_PWD="$(db_root)" mysql mysql --user=root -t -e "
           SELECT table_name AS 'table',
                  ROUND((data_length+index_length)/1024/1024,1) AS 'MB',
                  table_rows AS 'rows~'
           FROM information_schema.tables WHERE table_schema='$(db_name)'
           ORDER BY (data_length+index_length) DESC LIMIT 20;" 2>/dev/null; pause ;;
      4) require_running mysql && dc exec -e MYSQL_PWD="$(db_root)" mysql mysql --user=root "$(db_name)" ;;
      5) require_running app && dc exec app php artisan tinker ;;
      6) require_running app && dc exec app bash ;;
      7) pick_service s && dc exec "$s" sh ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 10 · ADMIN & ACCESS
# ══════════════════════════════════════════════════════════════════════
menu_admin() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Admin & access ──────────────────────────────────────────────────
   1) Create or reset the web-console login
   2) List console users
   3) Show the console URL
   4) Maintenance mode on / off
   b) Back
MENU
    local c='' email pass
    read -r -p "  > " c
    case ${c,,} in
      1) require_running app || { pause; continue; }
         # One prompt per field, each cancelable — the same shape as every wizard in the bot.
         ask email "Admin email" || { say "cancelled"; pause; continue; }
         ask_secret pass "Password (at least 12 characters)" || { say "cancelled"; pause; continue; }
         if (( ${#pass} < 12 )); then err "too short — this login opens the whole console"; pause; continue; fi
         # Passed as a process env var, never on the command line, where it would sit in `ps` output
         # and in the shell history of whoever ran it.
         dc exec -T -e ADMIN_EMAIL="$email" -e ADMIN_PASSWORD="$pass" app \
           php artisan bot:create-admin --email="$email" && ok "done — sign in at $(env_get APP_URL)/admin"
         pause ;;
      2) require_running app && dcx app php artisan tinker --execute='
           foreach (App\Models\User::orderBy("id")->get(["id","name","email","created_at"]) as $u) {
               printf("  %-4d %-28s %-30s %s%s", $u->id, $u->name, $u->email, $u->created_at, PHP_EOL);
           }' 2>/dev/null; pause ;;
      3) printf '\n  %s/admin\n' "$(env_get APP_URL)"; pause ;;
      4) require_running app || { pause; continue; }
         if dcx app php artisan tinker --execute='echo app()->isDownForMaintenance() ? "down" : "up";' 2>/dev/null | grep down >/dev/null; then
           confirm "The site is in maintenance mode. Bring it back up?" && dcx app php artisan up
         else
           warn "maintenance mode returns 503 to Telegram too, so updates queue up at their end."
           confirm "Put the site into maintenance mode?" && dcx app php artisan down --retry=60
         fi; pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 11 · SERVER & SYSTEM
# ══════════════════════════════════════════════════════════════════════
menu_server() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Server & system ─────────────────────────────────────────────────
   1) System overview
   2) Top processes
   3) Listening ports
   4) Firewall status (ufw)
   5) Restart the Docker daemon
   6) Reboot the server
   b) Back
MENU
    local c=''
    read -r -p "  > " c
    case ${c,,} in
      1) head2 "System"
         printf '  %-12s %s\n' "host" "$(hostname)"
         printf '  %-12s %s\n' "os" "$(. /etc/os-release 2>/dev/null; echo "${PRETTY_NAME:-linux}")"
         printf '  %-12s %s\n' "kernel" "$(uname -r)"
         printf '  %-12s %s\n' "uptime" "$(uptime -p 2>/dev/null || uptime)"
         printf '  %-12s %s\n' "time" "$(date '+%Y-%m-%d %H:%M:%S %Z')"
         printf '  %-12s %s\n' "load" "$(cut -d' ' -f1-3 /proc/loadavg 2>/dev/null)"
         command -v free >/dev/null && { head2 "Memory"; free -h | sed 's/^/  /'; }
         head2 "Disk"; df -h / /var 2>/dev/null | sed 's/^/  /'
         head2 "Swap"; swapon --show 2>/dev/null | sed 's/^/  /' || echo "  none"
         pause ;;
      2) ps -eo pid,ppid,pcpu,pmem,rss,comm --sort=-pcpu 2>/dev/null | head -15 | sed 's/^/  /'; pause ;;
      3) if command -v ss >/dev/null; then ss -ltnp 2>/dev/null | head -25 | sed 's/^/  /'
         else warn "iproute2 is not installed (apt-get install iproute2)"; fi; pause ;;
      4) if command -v ufw >/dev/null; then ufw status verbose | sed 's/^/  /'
         else warn "ufw is not installed"; fi; pause ;;
      5) warn "every container stops and starts again; the bots are offline for a few seconds."
         confirm "Restart the Docker daemon?" && { systemctl restart docker && ok "restarted" || err "failed"; }; pause ;;
      6) warn "the whole server goes down, including anything else it hosts."
         confirm_typed "REBOOT" && { say "rebooting…"; sleep 1; reboot; }; pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 12 · SETTINGS
# ══════════════════════════════════════════════════════════════════════
# Keys whose values are safe to print. Everything else is masked — a console that echoes the bot
# token or the DB root password puts it in scrollback, in tmux history and in any screen recording.
SAFE_KEYS='APP_NAME|APP_ENV|APP_DEBUG|APP_URL|APP_TIMEZONE|APP_LOCALE|APP_FALLBACK_LOCALE|APP_FAKER_LOCALE|APP_MAINTENANCE_DRIVER|BCRYPT_ROUNDS|SERVER_NAME|APP_HTTP_PORT|COMPOSE_FILE|OCTANE_SERVER|LOG_CHANNEL|LOG_STACK|LOG_LEVEL|LOG_DEPRECATIONS_CHANNEL|DB_CONNECTION|DB_HOST|DB_PORT|DB_DATABASE|DB_USERNAME|DB_FORWARD_PORT|REDIS_CLIENT|REDIS_HOST|REDIS_PORT|QUEUE_CONNECTION|CACHE_STORE|BROADCAST_CONNECTION|FILESYSTEM_DISK|SESSION_DRIVER|SESSION_LIFETIME|SESSION_ENCRYPT|SESSION_PATH|SESSION_DOMAIN|HORIZON_HIGH_PROCESSES|HORIZON_DEFAULT_PROCESSES|HORIZON_BULK_PROCESSES|REDIS_QUEUE_RETRY_AFTER|TELEGRAM_BROADCAST_RATE|TELEGRAM_WEBHOOK_BASE_URL|TELEGRAM_PROXY|MYSQL_BUFFER_POOL|MYSQL_SLOW_LOG|MYSQL_LONG_QUERY_TIME|PANELS_BLOCK_PRIVATE_HOSTS|TRUSTED_PROXIES|CRYPTO_PROVIDER|TRON_NETWORK|NOWPAYMENTS_SANDBOX|USDT_IRT_RATE|USD_IRT_RATE|FX_REFRESH_MINUTES|MAIL_MAILER|MAIL_FROM_ADDRESS|MAIL_FROM_NAME|VITE_APP_NAME|BACKUP_TELEGRAM_MAX_MB'

settings_show() {
  head2 "Configuration ($APP_DIR/.env)"
  local line k v
  while IFS= read -r line; do
    [[ $line =~ ^[[:space:]]*# || -z $line ]] && continue
    [[ $line == *=* ]] || continue
    k=${line%%=*}; v=${line#*=}
    if [[ $k =~ (TOKEN|SECRET|PASSWORD|_KEY|KEYS|CREDENTIAL|SALT|HASH|DSN|SIGNATURE) ]]; then
      [[ -n $v ]] && printf '  %-28s %s\n' "$k" "${D}••••••••${R}" || printf '  %-28s %s\n' "$k" "${D}(empty)${R}"
    elif [[ $k =~ ^($SAFE_KEYS)$ ]]; then
      printf '  %-28s %s\n' "$k" "${v:-${D}(empty)${R}}"
    else
      [[ -n $v ]] && printf '  %-28s %s\n' "$k" "${D}••••••••${R}" || printf '  %-28s %s\n' "$k" "${D}(empty)${R}"
    fi
  done < .env
  echo
  printf '  %s\n' "${D}values for secret keys are masked on purpose; edit the file to see them${R}"
}

env_set() { # env_set <KEY> <VALUE> — in place, creating the key if it is absent
  local k=$1 v=$2
  if grep -qE "^${k}=" .env; then
    # `|` as the sed delimiter, and the value escaped, so a URL or a password with a slash in it
    # does not turn into a sed syntax error against the live configuration file.
    local esc=${v//\\/\\\\}; esc=${esc//|/\\|}; esc=${esc//&/\\&}
    sed -i -E "s|^${k}=.*|${k}=${esc}|" .env
  else
    printf '%s=%s\n' "$k" "$v" >>.env
  fi
}

menu_settings() {
  while :; do
    clear; banner
    cat <<'MENU'

  ── Settings ────────────────────────────────────────────────────────
   1) Show the current configuration   (secrets masked)
   2) Edit .env in an editor
   3) Change Horizon worker counts
   4) Set the outbound Telegram proxy
   5) MySQL slow-query log on / off
   b) Back

     Container environment is read at CREATE time: after any change here, recreate the
     containers (menu 2, option 9). A plain restart keeps the old values.
MENU
    local c='' hi de bu px cur
    read -r -p "  > " c
    case ${c,,} in
      1) settings_show | ${PAGER:-less -R}; pause ;;
      2) cp .env ".env.bak-$(date +%s)" && say "a copy was kept as .env.bak-*"
         ${EDITOR:-nano} .env
         confirm "Recreate the containers now so the changes take effect?" && \
           dc up -d --force-recreate --wait --wait-timeout 600 app horizon scheduler
         pause ;;
      3) head2 "Horizon workers"
         printf '  %s\n' "${D}high = paid-order provisioning · default = everything else · bulk = broadcasts${R}"
         printf '  now: high=%s default=%s bulk=%s\n\n' \
           "$(env_get HORIZON_HIGH_PROCESSES 10)" "$(env_get HORIZON_DEFAULT_PROCESSES 5)" "$(env_get HORIZON_BULK_PROCESSES 8)"
         ask hi "high processes"    "$(env_get HORIZON_HIGH_PROCESSES 10)" || { pause; continue; }
         ask de "default processes" "$(env_get HORIZON_DEFAULT_PROCESSES 5)" || { pause; continue; }
         ask bu "bulk processes"    "$(env_get HORIZON_BULK_PROCESSES 8)" || { pause; continue; }
         [[ $hi =~ ^[0-9]+$ && $de =~ ^[0-9]+$ && $bu =~ ^[0-9]+$ ]] || { err "numbers please"; pause; continue; }
         env_set HORIZON_HIGH_PROCESSES "$hi"
         env_set HORIZON_DEFAULT_PROCESSES "$de"
         env_set HORIZON_BULK_PROCESSES "$bu"
         ok "written to .env"
         confirm "Recreate horizon now?" && dc up -d --force-recreate --wait --wait-timeout 600 horizon
         pause ;;
      4) cur=$(env_get TELEGRAM_PROXY)
         printf '\n  current: %s\n' "${cur:-${D}direct${R}}"
         printf '  %s\n' "${D}e.g. socks5://127.0.0.1:1080 — leave as \"-\" to go direct${R}"
         ask px "Proxy URL" "${cur:--}" || { pause; continue; }
         [[ $px == '-' ]] && px=''
         env_set TELEGRAM_PROXY "$px"
         ok "written to .env"
         confirm "Recreate app, horizon and scheduler now?" && \
           dc up -d --force-recreate --wait --wait-timeout 600 app horizon scheduler
         pause ;;
      5) cur=$(env_get MYSQL_SLOW_LOG OFF)
         printf '\n  current: %s\n' "$cur"
         warn "the slow log writes an UNROTATED file into the data volume — turn it on to hunt a query, off again afterwards."
         if [[ ${cur^^} == ON ]]; then
           confirm "Turn the slow-query log OFF?" && { env_set MYSQL_SLOW_LOG OFF; confirm "Recreate mysql now?" && dc up -d --force-recreate mysql; }
         else
           confirm "Turn the slow-query log ON?" && { env_set MYSQL_SLOW_LOG ON; confirm "Recreate mysql now?" && dc up -d --force-recreate mysql; }
         fi; pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# 13 · DOMAIN & TLS
# ══════════════════════════════════════════════════════════════════════
# Changing the domain is not one edit, and the parts people forget are the parts that take the
# shop down silently:
#
#   · Telegram stores the webhook URL at ITS end. Point the server at a new name without re-arming,
#     and every bot simply stops receiving updates — no error anywhere, no container unhealthy, the
#     admin console still fine. That is why the wizard below re-arms before it claims success.
#   · Caddy asks Let's Encrypt for a certificate for whatever SERVER_NAME says, over port 80, at the
#     address the DNS points at. A record that has not been created yet turns a domain change into a
#     site with no HTTPS at all.
#   · Container environment is read at CREATE time, so `.env` alone changes nothing until the
#     containers are recreated.

current_domain() {
  local u; u=$(env_get APP_URL)
  u=${u#*://}; u=${u%%/*}; u=${u%%:*}
  [[ -n $u ]] && printf '%s' "$u" || env_get SERVER_NAME
}

# builtin = this app terminates TLS itself (docker-compose.tls.yml is in COMPOSE_FILE)
# proxy   = something in front terminates TLS and forwards to APP_HTTP_PORT
# dev     = no COMPOSE_FILE pin: a development checkout, not a deployment to re-point
tls_mode() {
  local cf; cf=$(env_get COMPOSE_FILE)
  if   [[ -z $cf ]];                          then printf 'dev'
  elif [[ $cf == *docker-compose.tls.yml* ]]; then printf 'builtin'
  else                                             printf 'proxy'; fi
}

public_ip() {
  curl -fsS --max-time 8 https://api.ipify.org 2>/dev/null \
    || curl -fsS --max-time 8 https://ifconfig.me 2>/dev/null \
    || printf ''
}

resolve_a() { # resolve_a <domain> → first A record, or empty
  # Three spellings because the answer matters more than the tool: getent is glibc (the server),
  # dig and host are bind9-dnsutils, which a minimal box may not have installed either.
  local out=''
  command -v getent >/dev/null 2>&1 && out=$(getent ahostsv4 "$1" 2>/dev/null | awk '{print $1; exit}')
  [[ -z $out ]] && command -v dig >/dev/null 2>&1 && out=$(dig +short A "$1" 2>/dev/null | awk '/^[0-9.]+$/{print; exit}')
  [[ -z $out ]] && command -v host >/dev/null 2>&1 && out=$(host -t A "$1" 2>/dev/null | awk '/has address/{print $4; exit}')
  printf '%s' "$out"
}

valid_domain() { [[ $1 =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$ ]]; }

cert_info() { # cert_info <domain>
  command -v openssl >/dev/null 2>&1 || { printf '  %s\n' "${D}openssl not installed — cannot read the certificate${R}"; return 1; }
  local out end days
  out=$(echo | openssl s_client -connect "${1}:443" -servername "$1" 2>/dev/null \
        | openssl x509 -noout -subject -issuer -enddate 2>/dev/null)
  [[ -z $out ]] && { printf '  %s\n' "${YEL}no TLS answer on ${1}:443${R}"; return 1; }
  printf '%s\n' "$out" | sed 's/^/  /'
  end=$(printf '%s\n' "$out" | sed -n 's/^notAfter=//p')
  if [[ -n $end ]]; then
    days=$(( ( $(date -d "$end" +%s 2>/dev/null || echo 0) - $(date +%s) ) / 86400 ))
    (( days > 0 )) && printf '  %-10s %s\n' "expires in" "${days} day(s)"
    # Caddy renews at ~30 days remaining, on its own, for as long as the domain still resolves here.
    (( days > 0 && days < 15 )) && warn "renewal has not happened yet — check that port 80 is still reachable from the internet"
  fi
}

domain_status() {
  local dom mode ip dns
  dom=$(current_domain); mode=$(tls_mode)
  head2 "Domain"
  printf '  %-16s %s\n' "domain" "${dom:-${D}not set${R}}"
  printf '  %-16s %s\n' "app url" "$(env_get APP_URL '-')"
  printf '  %-16s %s\n' "webhook base" "$(env_get TELEGRAM_WEBHOOK_BASE_URL '-')"
  case $mode in
    builtin) printf '  %-16s %s\n' "tls" "built-in — this app gets and renews its own Let's Encrypt certificate" ;;
    proxy)   printf '  %-16s %s\n' "tls" "terminated by your reverse proxy → 127.0.0.1:$(env_get APP_HTTP_PORT 8080)" ;;
    dev)     printf '  %-16s %s\n' "tls" "${YEL}dev stack (no COMPOSE_FILE pin in .env)${R}" ;;
  esac

  head2 "DNS"
  ip=$(public_ip); dns=$(resolve_a "$dom")
  printf '  %-16s %s\n' "this server" "${ip:-${D}could not determine${R}}"
  printf '  %-16s %s\n' "$dom" "${dns:-${RED}does not resolve${R}}"
  if [[ -n $ip && -n $dns && $ip != "$dns" ]]; then
    warn "the domain does not point at this server — a certificate cannot be issued over port 80 (a CDN in front is the usual innocent explanation)"
  elif [[ -n $ip && $ip == "$dns" ]]; then
    ok "the record points here"
  fi

  if [[ $mode == builtin ]]; then
    head2 "Certificate"
    cert_info "$dom"
  fi

  head2 "Serving"
  printf '  %-16s %s\n' "local /up" "$(probe_up)"
  if [[ -n $dom ]]; then
    local pub
    pub=$(curl -s -o /dev/null -w '%{http_code} %{time_total}s' -m 15 "https://${dom}/up" 2>/dev/null)
    # curl reports 000 when it never got an HTTP response at all — printing that next to a timing
    # reads like a status code, which it is not.
    [[ -z $pub || $pub == 000* ]] && pub="${RED}no answer over HTTPS${R}"
    printf '  %-16s %s\n' "public /up" "$pub"
  fi

  # Everything outside this box that holds a copy of the URL. Changing the domain does not reach any
  # of them, and each one fails quietly in its own way.
  head2 "Systems that hold this URL"
  printf '  %-16s %s\n' "telegram" "https://${dom}/bot/webhook/<per-bot secret>   ${D}(re-armed by option 2)${R}"
  printf '  %-16s %s\n' "payments" "https://${dom}/payments/...   ${D}(any IPN URL pasted into a gateway dashboard)${R}"
}

# The wizard. One question per step, cancelable at every prompt, nothing written until the summary
# is confirmed — same shape as the wizards in the bot itself.
domain_change() {
  local old new mode ip dns port
  old=$(current_domain); mode=$(tls_mode)

  if [[ $mode == dev ]]; then
    err "this checkout has no COMPOSE_FILE pin, so it is a dev stack — re-pointing a domain here is not meaningful"
    return 1
  fi

  head2 "Change the domain"
  printf '  current: %s\n\n' "${B}${old}${R}"
  echo "  Before you start, the new name must already have an A record pointing at this server."
  echo

  ask new "New domain (e.g. bot.example.com)" || { say "cancelled"; return 1; }
  valid_domain "$new" || { err "that does not look like a domain name"; return 1; }
  [[ $new == "$old" ]] && { say "that is already the domain"; return 1; }

  head2 "1/6 · checking DNS"
  ip=$(public_ip); dns=$(resolve_a "$new")
  printf '  %-14s %s\n' "this server" "${ip:-unknown}"
  printf '  %-14s %s\n' "$new" "${dns:-does not resolve}"
  if [[ -z $dns ]]; then
    warn "${new} does not resolve yet."
    [[ $mode == builtin ]] && echo "     Let's Encrypt validates over port 80 at the address the DNS points at, so HTTPS will fail."
    confirm "Continue anyway (the record is about to be created)?" || { say "cancelled — nothing was changed"; return 1; }
  elif [[ -n $ip && $dns != "$ip" ]]; then
    warn "${new} resolves to ${dns}, not to this server (${ip})."
    echo "     Fine behind a CDN; otherwise the certificate cannot be issued."
    confirm "Continue anyway?" || { say "cancelled — nothing was changed"; return 1; }
  else
    ok "${new} points at this server"
  fi

  head2 "2/6 · what will change"
  cat <<SUMMARY
    APP_URL                     https://${old}  →  ${GRN}https://${new}${R}
    SERVER_NAME                 ${old}  →  ${GRN}${new}${R}
    TELEGRAM_WEBHOOK_BASE_URL   https://${old}  →  ${GRN}https://${new}${R}

    Then: app, horizon and scheduler are recreated, $([[ $mode == builtin ]] && printf 'a new certificate is requested, ' )and
    every bot's webhook is re-armed at the new address.
SUMMARY
  echo
  warn "the bots are unreachable between the recreate and the re-arm — normally under a minute."
  [[ $mode == proxy ]] && warn "your reverse proxy must already serve ${new} and forward to 127.0.0.1:$(env_get APP_HTTP_PORT 8080)"
  [[ $mode == builtin ]] && printf '  %s\n' "${D}Let's Encrypt allows 5 certificates per domain per week — do not loop on this.${R}"
  confirm "Apply it now?" || { say "cancelled — nothing was changed"; return 1; }

  head2 "3/6 · writing .env"
  cp .env ".env.bak-$(date +%s)" && ok "kept a copy of the old .env"
  env_set APP_URL "https://${new}"
  env_set SERVER_NAME "$new"
  env_set TELEGRAM_WEBHOOK_BASE_URL "https://${new}"
  ok "configuration updated"

  head2 "4/6 · recreating the containers"
  # Not `restart`: env is read when the container is CREATED, so a restart would keep the old domain
  # while .env says otherwise — the most confusing possible state to debug.
  dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true
  if dc up -d --force-recreate --wait --wait-timeout 600 app horizon scheduler; then
    ok "running with the new domain"
  else
    err "the containers did not come up healthy."
    dc logs --tail=30 app
    warn "the old .env is saved as .env.bak-* — restore it and recreate to go back"
    return 1
  fi

  if [[ $mode == builtin ]]; then
    head2 "5/6 · certificate"
    say "asking Let's Encrypt for ${new} (validation over port 80, usually a few seconds)…"
    local got=0
    for _ in $(seq 1 30); do
      if curl -fsS --max-time 5 "https://${new}/up" >/dev/null 2>&1; then got=1; break; fi
      sleep 3
    done
    if (( got )); then
      ok "HTTPS is live at https://${new}"
    else
      err "HTTPS is not answering on ${new} yet. Almost always one of:"
      echo "     · the A record does not point at this server (${ip:-unknown})"
      echo "     · port 80 is blocked upstream, so the ACME challenge cannot complete"
      dc logs --tail=15 app 2>/dev/null | grep -iE 'acme|certificate|tls|challenge' | sed 's/^/     /' | tail -6
      warn "the webhooks are re-armed anyway below, but Telegram will refuse an address with no valid certificate"
    fi
  else
    head2 "5/6 · certificate"
    printf '  %s\n' "${D}your reverse proxy terminates TLS — issue or install the certificate for ${new} there${R}"
  fi

  head2 "6/6 · re-arming the bots"
  # The step that is invisible when it is skipped: Telegram keeps calling the OLD url until told
  # otherwise, so every bot goes quiet with nothing anywhere reporting a fault.
  dcx app php artisan tinker --execute='
    foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $t) {
        $r = app(App\Services\Provisioning\TenantProvisioner::class)->armTenantBot($t);
        printf("  %s %s%s", $r["ok"] ? "OK  " : "FAIL", $t->slug, PHP_EOL);
    }' 2>/dev/null || warn "could not re-arm the webhooks — do it from menu 8, option 3, once the domain answers"

  head2 "Done"
  printf '  console     https://%s/admin\n' "$new"
  printf '  webhooks    https://%s/bot/webhook/<secret>\n' "$new"
  echo
  echo "  Still to do by hand — nothing on this server can do these for you:"
  echo "    · payment gateways: any IPN/callback URL you pasted into a dashboard"
  grep -qE "^MAIL_FROM_ADDRESS=.*${old}" .env 2>/dev/null && echo "    · MAIL_FROM_ADDRESS still says ${old} (menu 12 → edit .env)"
  echo "    · the old certificate for ${old} stays in the caddy_data volume; harmless"
}

# Moving between "this app terminates TLS" and "something in front does". Both directions change
# COMPOSE_FILE, the published port and who is trusted to set X-Forwarded-For.
tls_switch() {
  local mode cf port proxies ver
  mode=$(tls_mode)
  [[ $mode == dev ]] && { err "no COMPOSE_FILE pin in .env — this is a dev stack"; return 1; }
  cf=$(env_get COMPOSE_FILE)

  if [[ $mode == builtin ]]; then
    head2 "Built-in HTTPS → behind your own reverse proxy"
    echo "  This app stops listening on 80/443 and serves plain HTTP on a local port instead."
    echo "  Your proxy must terminate TLS, forward the Host header, and set X-Forwarded-Proto: https"
    echo "  — without that, every generated URL (webhook, payment callbacks) comes out as http."
    ask port "Local port for the proxy to forward to" "8080" || return 1
    [[ $port =~ ^[0-9]+$ ]] || { err "not a port number"; return 1; }
    echo
    warn "TRUSTED_PROXIES is security-relevant: request()->ip() keys every rate limit, including the"
    echo "     admin login throttle, so anything listed here can spoof its address. Narrow it to your proxy."
    ask proxies "Addresses allowed to set X-Forwarded-For" "127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16" || return 1
    confirm "Switch to reverse-proxy mode now?" || { say "cancelled"; return 1; }
    cp .env ".env.bak-$(date +%s)"
    env_set COMPOSE_FILE "$(printf '%s' "$cf" | sed -e 's/:docker-compose\.tls\.yml//' -e 's/docker-compose\.tls\.yml://')"
    env_set APP_HTTP_PORT "$port"
    env_set TRUSTED_PROXIES "$proxies"
  else
    head2 "Behind a reverse proxy → built-in HTTPS"
    echo "  This app will take ports 80 and 443 and obtain its own Let's Encrypt certificate."
    # `ports: !override` in the TLS overlay needs Compose 2.24+. Older versions APPEND instead of
    # replacing, so the app ends up published twice — or refuses to start on the collision.
    ver=$(docker compose version --short 2>/dev/null)
    if [[ $ver =~ ^([0-9]+)\.([0-9]+) ]] && (( BASH_REMATCH[1] < 2 || (BASH_REMATCH[1] == 2 && BASH_REMATCH[2] < 24) )); then
      err "docker compose ${ver} is too old for the built-in-TLS stack (needs 2.24+ for 'ports: !override')"
      return 1
    fi
    if command -v ss >/dev/null 2>&1; then
      local p
      for p in 80 443; do
        if ss -Hltn "sport = :$p" 2>/dev/null | grep . >/dev/null; then
          # The app's own container is the one legitimate holder of :80 in proxy mode only if
          # APP_HTTP_PORT is 80; anything else here is a genuine conflict.
          err "port ${p} is already in use — free it first (your current proxy is the likely holder)"
          return 1
        fi
      done
      ok "80 and 443 are free"
    else
      warn "iproute2 is not installed, so a port conflict cannot be checked first"
    fi
    confirm "Switch to built-in HTTPS now?" || { say "cancelled"; return 1; }
    cp .env ".env.bak-$(date +%s)"
    [[ $cf == *docker-compose.tls.yml* ]] || env_set COMPOSE_FILE "${cf}:docker-compose.tls.yml"
    env_set APP_HTTP_PORT 80
    # Nothing is in front any more, so no forwarded header may be trusted.
    env_set TRUSTED_PROXIES ""
  fi

  ok "configuration updated"
  head2 "Recreating"
  # `down` first: the published port set itself changes, and Compose cannot re-map ports on a
  # container that already exists.
  dcx horizon php artisan horizon:terminate >/dev/null 2>&1 || true
  dc down --timeout 90
  if dc up -d --wait --wait-timeout 600; then
    ok "stack is up in $( [[ $mode == builtin ]] && echo 'reverse-proxy' || echo 'built-in HTTPS' ) mode"
    printf '  %-14s %s\n' "local /up" "$(probe_up)"
  else
    err "the stack did not come up — logs:"
    dc logs --tail=30 app
    warn "the previous .env is saved as .env.bak-*"
  fi
}

cert_reissue() {
  local dom mode
  dom=$(current_domain); mode=$(tls_mode)
  [[ $mode == builtin ]] || { err "TLS is not terminated here — reissue the certificate on your reverse proxy"; return 1; }
  head2 "Certificate for ${dom}"
  cert_info "$dom"
  echo
  warn "Let's Encrypt rate-limits this: 5 certificates per domain per week, and hitting the limit"
  echo "     means NO HTTPS until it rolls off. Only do this if the certificate is actually broken."
  echo "     A certificate that merely looks close to expiry is not broken — Caddy renews at ~30 days."
  confirm "Recreate the app container so Caddy re-checks and reissues if needed?" || return 1
  dc up -d --force-recreate --wait --wait-timeout 600 app || { dc logs --tail=30 app; return 1; }
  for _ in $(seq 1 20); do
    curl -fsS --max-time 5 "https://${dom}/up" >/dev/null 2>&1 && { ok "HTTPS is answering"; cert_info "$dom"; return 0; }
    sleep 3
  done
  err "still no answer on https://${dom} — recent ACME lines:"
  dc logs --tail=40 app 2>/dev/null | grep -iE 'acme|certificate|tls|challenge' | tail -8 | sed 's/^/     /'
}

menu_domain() {
  while :; do
    clear; banner
    printf '\n  %s  %s\n' "${B}$(current_domain)${R}" "${D}($(tls_mode) TLS)${R}"
    cat <<'MENU'

  ── Domain & TLS ────────────────────────────────────────────────────
   1) Domain, DNS and certificate status
   2) Change the domain            — wizard: DNS check → .env → recreate → cert → re-arm bots
   3) Switch TLS mode              — built-in Let's Encrypt ⇄ your own reverse proxy
   4) Check or reissue the certificate
   5) Re-arm every bot webhook     — after any URL change
   6) Show the URLs other systems need
   b) Back
MENU
    local c=''
    read -r -p "  > " c
    case ${c,,} in
      1) domain_status; pause ;;
      2) domain_change; pause ;;
      3) tls_switch; pause ;;
      4) cert_reissue; pause ;;
      5) require_running app && confirm "Re-point every bot at $(env_get APP_URL)?" && dcx app php artisan tinker --execute='
           foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $t) {
               $r = app(App\Services\Provisioning\TenantProvisioner::class)->armTenantBot($t);
               printf("  %s %s%s", $r["ok"] ? "OK  " : "FAIL", $t->slug, PHP_EOL);
           }' 2>/dev/null; pause ;;
      6) local d; d=$(current_domain)
         head2 "URLs"
         printf '  %-14s https://%s/admin\n' "console" "$d"
         printf '  %-14s https://%s/bot/webhook/<per-bot secret>\n' "telegram" "$d"
         printf '  %-14s https://%s/payments/...\n' "payments" "$d"
         printf '  %-14s https://%s/up\n' "health" "$d"
         pause ;;
      b|q|'') return ;;
    esac
  done
}

# ══════════════════════════════════════════════════════════════════════
# install / main
# ══════════════════════════════════════════════════════════════════════
install_command() {
  local target=/usr/local/bin/jir
  if [[ ! -w $(dirname "$target") ]]; then
    err "need root to write ${target} — try: sudo bash $APP_DIR/scripts/jir.sh --install"
    return 1
  fi
  # A shim rather than a symlink: it pins the install directory, so the command works from any cwd
  # and keeps working if a second checkout ever appears on the box.
  cat >"$target" <<SHIM
#!/usr/bin/env bash
# Jirjirak console. Written by scripts/jir.sh --install; edit that file, not this one.
exec env JIR_DIR="$APP_DIR" bash "$APP_DIR/scripts/jir.sh" "\$@"
SHIM
  chmod 0755 "$target"
  # `jirjirak` kept as an alias: it is the product's name, so it is what people type first.
  ln -sf "$target" /usr/local/bin/jirjirak 2>/dev/null || true
  ok "installed — type ${B}jir${R} from anywhere (jirjirak works too)"
}

banner() {
  local state
  if svc_running app; then state="${GRN}● running${R}"; else state="${RED}● stopped${R}"; fi
  printf '%s\n' "${MAG}${B}"'    ┌─ jir ──────────────────────────────────────────────────┐'"${R}"
  printf '%s\n' "${MAG}${B}"'    │  Jirjirak (جیرجیرک) — server console                   │'"${R}"
  printf '%s\n' "${MAG}${B}"'    └────────────────────────────────────────────────────────┘'"${R}"
  printf '     %s  %s @ %s  %s\n' "$state" "$(git_branch)" "$(git_sha)" "${D}${APP_DIR}${R}"
}

main_menu() {
  while :; do
    clear; banner
    cat <<'MENU'

   1) Status & health            8) Bots & webhooks
   2) Services                   9) Database & console
   3) Logs                      10) Admin & access
   4) Update & rollback         11) Server & system
   5) Backup & restore          12) Settings
   6) Cleanup & optimization    13) Domain & TLS
   7) Diagnostics (doctor)

   q) Quit
MENU
    local c=''
    read -r -p "  > " c
    case ${c,,} in
      1) menu_status ;;   2) menu_services ;;  3) menu_logs ;;
      4) menu_update ;;   5) menu_backup ;;    6) menu_cleanup ;;
      7) menu_doctor ;;   8) menu_bots ;;      9) menu_database ;;
      10) menu_admin ;;   11) menu_server ;;   12) menu_settings ;;
      13) menu_domain ;;
      q|exit) clear; exit 0 ;;
      *) ;;
    esac
  done
}

# ── one-shot subcommands (cron, scripts, ssh one-liners) ──────────────
case ${1:-} in
  --install|install) install_command; exit $? ;;
  status)  INTERACTIVE=0; status_report; exit 0 ;;
  doctor)  INTERACTIVE=0; doctor_report; exit 0 ;;
  backup)  INTERACTIVE=0
           # Keep the cron log from becoming the thing that fills the disk it is protecting.
           [[ -f /var/log/jir-backup.log ]] && { tmp=$(mktemp /var/log/.jjb.XXXXXX) && tail -n 2000 /var/log/jir-backup.log >"$tmp" && mv "$tmp" /var/log/jir-backup.log; } 2>/dev/null
           printf '\n=== %s ===\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
           backup_create scheduled || exit 1
           # Ten nightly dumps of a growing database is how a small disk disappears.
           while read -r f; do rm -f -- "$f"; done < <(ls -1t "$(backup_dir)"/scheduled-*.sql.gz 2>/dev/null | tail -n +11)
           exit 0 ;;
  update)  INTERACTIVE=0; exec bash "$APP_DIR/scripts/update.sh" --yes ;;
  -h|--help|help)
           sed -n '3,14p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
  '')      ;;
  *)       die "unknown command: $1 (try --help)" ;;
esac

[[ -t 0 ]] || die "jir needs a terminal — use 'jir status', 'backup', 'update' or 'doctor' for scripted runs"
main_menu
