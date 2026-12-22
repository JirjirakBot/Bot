#!/usr/bin/env bash
#
# Jirjirak (جیرجیرک) — update an installed bot to the latest version.
#
#   bash <(curl -Ls https://raw.githubusercontent.com/JirjirakBot/Bot/main/scripts/update.sh)
#
# …or, once installed, simply:   jir update
#
# No arguments are needed: the installation is found automatically (/opt/jirjirak, or wherever the
# installer put it). Optional flags:
#
#   --branch <name>   update to the head of a branch instead of the latest release (developers)
#   --no-backup       skip the pre-update database dump (not advised)
#   --force           update even with local modifications (they are stashed)
#   --yes             don't ask for confirmation
#   --if-changed      do nothing when there are no new commits (for schedulers)
#
# By default it installs the newest version tag (vX.Y.Z — a GitHub Release object is not required), not
# whatever is on the branch.
# JIR_REF=<tag|branch> overrides that.
#
# Your data is never touched: .env, the database, Redis and uploaded files live outside the code and
# are kept. A database backup is taken first (storage/app/backups/pre-update, last 10 kept).
#
# Running this with no new commits rebuilds and redeploys the current commit in full, because a
# current checkout does not mean a current container. Use --if-changed to skip instead.
#
# Order matters. The database is dumped BEFORE anything changes, the new image is built BEFORE the
# running one is touched, and the containers are only replaced once that build has succeeded — so a
# broken commit or a failed build leaves the current version serving. If the new version fails its
# health check, this rolls back to the previous commit and image on its own.
set -Eeuo pipefail

# git must never stop to ask for credentials (a renamed or private repository would hang a cron run).
export GIT_TERMINAL_PROMPT=0

if [[ -t 1 ]]; then
  B=$'\033[1m'; R=$'\033[0m'; GRN=$'\033[32m'; YEL=$'\033[33m'; RED=$'\033[31m'; CYA=$'\033[36m'
else
  B=''; R=''; GRN=''; YEL=''; RED=''; CYA=''
fi
say()  { printf '%s\n' "${CYA}▸${R} $*"; }
ok()   { printf '%s\n' "${GRN}✔${R} $*"; }
warn() { printf '%s\n' "${YEL}!${R} $*"; }
die()  { printf '%s\n' "${RED}✗${R} $*" >&2; exit 1; }
step() { printf '\n%s\n' "${B}── $* ${R}"; }

# Any unhandled failure says WHERE, instead of just ending.
#
# `set -e` plus `pipefail` is the right default for a deploy script, but its failure mode is a script
# that stops mid-run and hands back a prompt with no output — indistinguishable from "finished", and
# exactly how a broken `.env` key check quietly did nothing for a whole release. `set -E` (already
# on) propagates this into functions and subshells, so it covers every command in the file, including
# the ones added later.
on_err() {
  local rc=$1 line=$2
  # Report from the top level only. A failing pipeline inside `VAR=$(...)` trips this in the subshell
  # first and then again in the parent, and two identical lines read like two separate problems.
  (( BASH_SUBSHELL == 0 )) || exit "$rc"
  printf '%s\n' "${RED}✗${R} update aborted at line ${line} (exit ${rc}). Nothing was changed unless a step above reported it." >&2
  exit "$rc"
}
trap 'on_err "$?" "$LINENO"' ERR

BRANCH='' ; BRANCH_FORCED='' ; DO_BACKUP=1 ; FORCE=0 ; ASSUME_YES=0 ; IF_CHANGED=0
while [[ $# -gt 0 ]]; do
  case $1 in
    --branch) BRANCH=${2:?--branch needs a value}; BRANCH_FORCED=1; shift 2 ;;
    --no-backup) DO_BACKUP=0; shift ;;
    --force) FORCE=1; shift ;;
    --yes|-y) ASSUME_YES=1; shift ;;
    --if-changed) IF_CHANGED=1; shift ;;
    -h|--help) sed -n '2,25p' "$0" 2>/dev/null | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "unknown option: $1" ;;
  esac
done

# No terminal at all (cron, CI) means nobody can answer: behave as --yes, but never wave through the
# questions that guard against data loss (those check ASSUME_YES themselves).
{ : </dev/tty; } 2>/dev/null || ASSUME_YES=1

confirm() { # default NO — used for the questions that guard against losing something
  (( ASSUME_YES )) && return 0
  local a=''
  printf '%s' "  $1 [y/N]: "
  IFS= read -r a </dev/tty || true
  [[ ${a,,} == y || ${a,,} == yes ]]
}
confirm_yes() { # default YES — the ordinary «go ahead?»
  (( ASSUME_YES )) && return 0
  local a=''
  printf '%s' "  $1 [Y/n]: "
  IFS= read -r a </dev/tty || true
  [[ ${a,,} != n && ${a,,} != no ]]
}

# ── where are we ──────────────────────────────────────────────────────
[[ $EUID -eq 0 ]] || die "run as root · با کاربر root اجرا کنید (sudo -i)"

is_install_dir() { [[ -n ${1:-} && -f "$1/docker-compose.yml" && -f "$1/artisan" && -d "$1/.git" ]]; }

# Where is the installation? In order: an explicit JIR_APP_DIR / JIR_DIR, the checkout this script
# lives in (when it is run from one), the directory the `jir` command was installed for, then the
# usual places — the current default first, older default names after it.
find_install_dir() {
  local cand self
  for cand in "${JIR_APP_DIR:-}" "${JIR_DIR:-}"; do
    is_install_dir "$cand" && { printf '%s' "$cand"; return 0; }
  done
  self=${BASH_SOURCE[0]:-$0}
  if [[ -f $self ]]; then
    cand=$(dirname "$(dirname "$(readlink -f "$self" 2>/dev/null || printf '%s' "$self")")")
    is_install_dir "$cand" && { printf '%s' "$cand"; return 0; }
  fi
  if [[ -r /usr/local/bin/jir ]]; then
    cand=$(sed -n 's/.*JIR_DIR="\([^"]*\)".*/\1/p' /usr/local/bin/jir | head -1)
    is_install_dir "$cand" && { printf '%s' "$cand"; return 0; }
  fi
  for cand in /opt/jirjirak /srv/jirjirak "$HOME/jirjirak" "$PWD"; do
    is_install_dir "$cand" && { printf '%s' "$cand"; return 0; }
  done
  return 1
}

APP_DIR=$(find_install_dir) || die "cannot find the installation. Was it installed with install.sh? Point to it with: JIR_DIR=/opt/jirjirak bash <(curl -Ls https://raw.githubusercontent.com/JirjirakBot/Bot/main/scripts/update.sh)"
cd "$APP_DIR"

# When started from the checkout itself (`jir update`, or `bash scripts/update.sh`), the update
# rewrites this very file under a running bash — which reads scripts as it goes and would then
# execute a mixture of old and new lines. So run from a private copy, and let the checkout change.
if [[ -z ${JIR_UPDATE_COPY:-} && -f ${BASH_SOURCE[0]:-} && $(readlink -f "${BASH_SOURCE[0]}") == "$APP_DIR"/* ]]; then
  COPY=$(mktemp /tmp/jirjirak-update.XXXXXX)
  cp "${BASH_SOURCE[0]}" "$COPY"
  JIR_UPDATE_COPY=$COPY JIR_APP_DIR=$APP_DIR exec bash "$COPY" "$@"
fi
[[ -n ${JIR_UPDATE_COPY:-} ]] && trap 'rm -f "$JIR_UPDATE_COPY"' EXIT

[[ -f .env  ]] || die "no .env in $APP_DIR — nothing to update"
command -v docker >/dev/null || die "docker is not installed"

# COMPOSE_FILE lives in .env, so every command below uses the same stack the installer chose. If it
# is missing, plain `docker compose` would run only the base file — without the production settings
# (log caps, no source mount) the installer wrote.
if ! grep -q '^COMPOSE_FILE=' .env; then
  warn "COMPOSE_FILE is not set in .env, so docker compose would not use the production stack here."
  confirm_yes "Add COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml to .env?" \
    && printf '\n# Added by scripts/update.sh — keeps docker compose on the production stack.\nCOMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml\n' >>.env \
    || die "refusing to continue with an ambiguous compose stack"
fi

# Redis now requires a password. An older install has none (REDIS_PASSWORD=null or absent): add a random
# one. The containers are recreated further down (compose notices the changed redis command), which
# is what makes it take effect.
rand() {
  local n=${1:-32} s=''
  while [ "${#s}" -lt "$n" ]; do
    s="${s}$(LC_ALL=C head -c 64 /dev/urandom | LC_ALL=C base64 | LC_ALL=C tr -cd 'A-Za-z0-9')"
  done
  printf '%s' "${s:0:n}"
}
CUR_REDIS_PW=$(grep -E '^REDIS_PASSWORD=' .env | tail -1 | cut -d= -f2- | tr -d '"' || true)
if [[ -z $CUR_REDIS_PW || $CUR_REDIS_PW == null ]]; then
  NEW_REDIS_PW=$(rand 32)
  if grep -qE '^REDIS_PASSWORD=' .env; then
    sed -i.bak-redis "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=${NEW_REDIS_PW}|" .env && rm -f .env.bak-redis
  else
    printf '\n# Added by update: redis now requires a password.\nREDIS_PASSWORD=%s\n' "$NEW_REDIS_PW" >>.env
  fi
  ok "a Redis password was generated and saved in .env"
fi

BRANCH=${BRANCH:-${JIR_BRANCH:-$(git rev-parse --abbrev-ref HEAD)}}
[[ $BRANCH == HEAD ]] && BRANCH=main
[[ -n ${JIR_BRANCH:-} ]] && BRANCH_FORCED=1
FROM_SHA=$(git rev-parse HEAD)
say "$APP_DIR on ${BRANCH} at ${FROM_SHA:0:8}"

# ── local modifications ───────────────────────────────────────────────
if [[ -n $(git status --porcelain --untracked-files=no) ]]; then
  if (( FORCE )); then
    STASH="pre-update $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    git stash push --quiet --message "$STASH"
    warn "local changes stashed — recover them with: git stash list / git stash pop"
  else
    git status --short --untracked-files=no
    die "local modifications present. Commit them, or re-run with --force to stash them."
  fi
fi

# ── what's new ────────────────────────────────────────────────────────
step "Fetching"
git fetch --quiet --tags --force origin "$BRANCH" || die "fetch failed — can this server reach github.com?"

# What to update TO. By default the newest PUBLISHED RELEASE (a tagged, reviewed version), never the
# tip of a branch. Developers can force a ref: JIR_REF=<tag|branch> or --branch <name>. A repository
# with no release yet falls back to the branch head.
REPO_SLUG=$(git remote get-url origin 2>/dev/null | sed -E 's#^.*github\.com[:/]([^/]+/[^/]+)$#\1#; s#\.git$##')
TARGET_DESC="branch ${BRANCH}"
if [[ -n ${JIR_REF:-} ]]; then
  git fetch --quiet --tags --force origin "$JIR_REF" 2>/dev/null || true
  TO_SHA=$(git rev-parse --verify --quiet "refs/tags/${JIR_REF}^{commit}" || git rev-parse --verify --quiet "origin/${JIR_REF}^{commit}" || true)
  [[ -n $TO_SHA ]] || die "JIR_REF=${JIR_REF} is not a tag or branch of this repository"
  TARGET_DESC=$JIR_REF
elif [[ -n $BRANCH_FORCED ]]; then
  TO_SHA=$(git rev-parse "origin/${BRANCH}")
else
  # The newest VERSION TAG wins, whether or not a GitHub Release object was ever made for it: a plain
  # `git tag v0.0.1 && git push --tags` is a release for this script. Only plain x.y.z (optionally
  # v-prefixed) tags count, so `v1.0.0-rc1` never beats `v1.0.0`. The Releases API is the fallback for a
  # repository whose releases carry some other tag naming; a repository with no release at all uses the
  # branch head. A lookup that FAILED is not «no release»: that would put unreleased code on a live bot.
  REL_TAG=$(git ls-remote --tags --refs origin 2>/dev/null \
    | sed -n 's#.*refs/tags/\(v\{0,1\}\([0-9]\{1,\}\.[0-9]\{1,\}\.[0-9]\{1,\}\)\)$#\2 \1#p' \
    | sort -V -k1,1 | tail -n 1 | cut -d' ' -f2 || true)
  if [[ -z $REL_TAG ]]; then
    # The fetch above already brought the tags, so one dropped connection here changes nothing.
    REL_TAG=$(git tag --list | sed -n 's#^\(v\{0,1\}\([0-9]\{1,\}\.[0-9]\{1,\}\.[0-9]\{1,\}\)\)$#\2 \1#p' \
      | sort -V -k1,1 | tail -n 1 | cut -d' ' -f2 || true)
  fi
  if [[ -z $REL_TAG ]]; then
    REL_TAG=$(curl -fsS --max-time 15 "https://api.github.com/repos/${REPO_SLUG}/releases/latest" 2>/dev/null \
      | sed -n 's/.*"tag_name": *"\([^"]*\)".*/\1/p' | head -1 || true)
  fi
  if [[ -n $REL_TAG ]] && git rev-parse --verify --quiet "refs/tags/${REL_TAG}^{commit}" >/dev/null; then
    TO_SHA=$(git rev-parse "refs/tags/${REL_TAG}^{commit}")
    TARGET_DESC="release ${REL_TAG}"
    # Never move BACKWARDS onto an older release than what is already checked out.
    if [[ $TO_SHA != "$FROM_SHA" ]] && git merge-base --is-ancestor "$TO_SHA" "$FROM_SHA" 2>/dev/null; then
      warn "this install is already newer than the latest release (${REL_TAG}) — staying on it"
      TO_SHA=$FROM_SHA
      TARGET_DESC="the version already installed"
    fi
  else
    [[ -z $REL_TAG ]] || die "release ${REL_TAG} could not be downloaded — nothing was changed, try again"
    git ls-remote --tags --refs origin >/dev/null 2>&1 \
      || die "could not read the list of releases from GitHub — nothing was changed, try again"
    TO_SHA=$(git rev-parse "origin/${BRANCH}")
    warn "no published release found — using the ${BRANCH} branch"
  fi
fi
say "updating to ${TARGET_DESC} (${TO_SHA:0:8})"

COUNT=$(git rev-list --count "${FROM_SHA}..${TO_SHA}")

# No new commits is NOT a reason to do nothing.
#
# The checkout being current says nothing about what is actually RUNNING. An image can be older than
# the code sitting next to it: a build that failed halfway, a container never recreated, an image
# from before an .env edit, a migration that never ran because the entrypoint exited. That is exactly
# the state an operator is in when they re-run the updater — it is the first thing anyone tries — and
# answering it with a process list and exit 0 leaves the box on stale code while reporting success.
#
# So the default is a full pass every time: backup, rebuild, recreate, migrate, health-check, with
# the same rollback as any other run. `--if-changed` restores the old skip, for a scheduler that
# polls and should stay quiet when there is genuinely nothing to do.
if (( COUNT == 0 )); then
  if (( IF_CHANGED )); then
    ok "already up to date at ${FROM_SHA:0:8} — nothing to do (--if-changed)"
    docker compose ps
    exit 0
  fi
  echo
  say "no new commits — rebuilding and redeploying ${FROM_SHA:0:8} in full"
else
  echo
  # `|| true` because head closes the pipe after 30 lines and git then dies of SIGPIPE, which
  # pipefail would turn into an aborted update on any release longer than thirty commits.
  git --no-pager log --oneline --no-decorate "${FROM_SHA}..${TO_SHA}" | head -30 || true
  echo
  say "${COUNT} new commit(s) → ${TO_SHA:0:8}"
fi

# Migrations are the part that is not automatically reversible, so they are called out by name.
MIGRATIONS=$(git diff --name-only --diff-filter=A "${FROM_SHA}..${TO_SHA}" -- database/migrations | wc -l | tr -d ' ')
(( MIGRATIONS > 0 )) && warn "${MIGRATIONS} new migration(s) — these are NOT undone by a rollback"

# Configuration keys THIS UPDATE introduces that the live .env does not have.
#
# Nothing else in this script looked at .env.example, so a release that added a variable landed on a
# server whose .env simply lacked it. That does not fail loudly: Laravel falls back to config()
# defaults and env() returns null, so a feature is quietly off — or, for anything docker compose
# reads, it interpolates to the EMPTY STRING and the container starts misconfigured. The built-in-TLS
# overlay is exactly that shape: no SERVER_NAME, no certificate.
#
# Scoped to keys ADDED IN THIS UPDATE RANGE, deliberately. Comparing the whole of .env.example against
# .env instead reports every optional key the operator has ever chosen to leave out — nine of them on
# this repository today — which trains them to ignore the warning. A quiet check that speaks only when
# something actually changed is one that still gets read.
# Every grep below needs `|| true`, and the reason is the whole bug this replaced.
#
# `set -o pipefail` is on, and grep exits 1 when it matches nothing — which is the NORMAL case here,
# because most releases do not touch .env.example. A failing pipeline inside `VAR=$(...)` makes the
# assignment itself fail, and `set -e` then killed the script with no message at all, right after
# printing the commit list. The operator saw the new commits, then their prompt back, and nothing
# updated. It passed review because the release that introduced it DID add .env keys, so the greps
# matched and the check only ever ran down its happy path.
NEW_KEYS=''
if git cat-file -e "${TO_SHA}:.env.example" 2>/dev/null; then
  ADDED_KEYS=$(git diff "${FROM_SHA}..${TO_SHA}" -- .env.example 2>/dev/null \
    | grep -E '^\+[A-Z_][A-Z0-9_]*=' | sed 's/^+//' | grep -oE '^[A-Z_][A-Z0-9_]*' | sort -u || true)
  if [[ -n $ADDED_KEYS ]]; then
    # A commented key in .env counts as PRESENT: somebody has already seen it and left it off.
    LIVE_KEYS=$(grep -oE '^#? *[A-Z_][A-Z0-9_]*=' .env | tr -d '#= ' | sort -u || true)
    NEW_KEYS=$(comm -23 <(printf '%s\n' "$ADDED_KEYS") <(printf '%s\n' "$LIVE_KEYS") | grep -v '^$' || true)
  fi
fi

if [[ -n $NEW_KEYS ]]; then
  echo
  warn "this update adds configuration keys your .env does not have:"
  while IFS= read -r k; do
    [[ -z $k ]] && continue
    printf '     %s\n' "$(git show "${TO_SHA}:.env.example" 2>/dev/null | grep -E "^${k}=" | head -1)"
  done <<<"$NEW_KEYS"
  echo "     They will be appended to .env, commented out, so you can set the ones you need."
fi

confirm_yes "$( (( COUNT == 0 )) && printf 'Rebuild and redeploy now? · بازسازی؟' || printf 'Update now? · به‌روزرسانی انجام شود؟' )" || die "cancelled"

# ── backup ────────────────────────────────────────────────────────────
if (( DO_BACKUP )); then
  step "Backing up the database"
  # A dump holds every customer: readable by root only.
  umask 077
  BACKUP_DIR=$APP_DIR/storage/app/backups/pre-update
  mkdir -p "$BACKUP_DIR"
  chmod 0700 "$BACKUP_DIR"
  BACKUP="$BACKUP_DIR/db-$(date -u +%Y%m%d%H%M%S)-${FROM_SHA:0:8}.sql.gz"
  # Read the credentials out of .env rather than assuming the defaults. `|| true` for the same reason
  # as the key check above: a .env without one of these lines would otherwise fail the pipeline and
  # take the whole script down here, silently, instead of falling through to "the dump failed".
  DB_NAME=$(grep -E '^DB_DATABASE=' .env | cut -d= -f2- || true)
  DB_ROOT=$(grep -E '^DB_ROOT_PASSWORD=' .env | cut -d= -f2- || true)
  if docker compose exec -T -e MYSQL_PWD="$DB_ROOT" mysql \
      mysqldump --user=root --single-transaction --quick --routines --triggers "$DB_NAME" 2>/dev/null | gzip >"$BACKUP"
  then
    ok "$(du -h "$BACKUP" | cut -f1) → ${BACKUP#$APP_DIR/}"
    # Keep the last ten; a dump per update fills a small disk surprisingly fast.
    ls -1t "$BACKUP_DIR"/db-*.sql.gz 2>/dev/null | tail -n +11 | xargs -r rm --
  else
    rm -f "$BACKUP"
    warn "the dump failed (is MySQL up?)"
    # Not waved through by --yes: an unattended deploy (GitHub Actions always passes it) would run
    # the release's migrations with no way back. Skipping the dump is a decision — --no-backup.
    (( ASSUME_YES )) && die "no database dump — rerun with --no-backup to deploy without one"
    confirm "Continue WITHOUT a backup?" || die "cancelled"
  fi
fi

# ── room to build ─────────────────────────────────────────────────────
# A build needs space for a whole new image beside the running one and its :previous tag. It used
# to find out at the very end — «failed to extract layer … no space left on device» four minutes in —
# on a 25 GB disk the build cache alone had grown to 6 GB, because nothing ever pruned it. Make room
# first (cache only: never an image, never a volume), and refuse clearly if there still is none.
free_mb() { df -Pm /var/lib/docker 2>/dev/null | awk 'NR==2 {print $4}'; }
NEED_MB=3072
if (( $(free_mb || echo 0) < NEED_MB )); then
  step "Freeing disk space"
  warn "only $(free_mb) MB free — pruning the Docker build cache"
  docker builder prune -af >/dev/null 2>&1 || true
  ok "$(free_mb) MB free"
  (( $(free_mb || echo 0) >= NEED_MB )) || die "still under ${NEED_MB} MB free after pruning the build cache — free disk space on the server (docker system df, du -sh /var/lib/*), then run the update again"
fi

# ── build the new version before disturbing the old one ───────────────
step "Building ${TO_SHA:0:8}"
# The image name comes from the compose file itself (jirjirak-app:latest), so a renamed stack still works.
APP_IMAGE=$(docker compose config --format json 2>/dev/null | jq -r '.services.app.image // empty' 2>/dev/null || true)
APP_IMAGE=${APP_IMAGE:-jirjirak-app:latest}
PREV_IMAGE="${APP_IMAGE%%:*}:previous"
docker image tag "$APP_IMAGE" "$PREV_IMAGE" 2>/dev/null && ok "tagged the running image as :previous" || true

git checkout --quiet "$BRANCH"
git reset --hard --quiet "$TO_SHA"

# Append the new keys with their example values, now that the new .env.example is checked out.
# Commented out rather than active: a placeholder that looks like a real setting is worse than an
# absent one — it would start the app on a value nobody chose. This makes the key visible where an
# operator will find it, next to what the release expects it to look like.
if [[ -n $NEW_KEYS ]]; then
  {
    printf '\n# ── Added by scripts/update.sh on %s ──\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf '# Keys introduced by this update. Uncomment and set the ones you need; the app falls back\n'
    printf '# to its defaults for anything left commented.\n'
    while IFS= read -r k; do
      [[ -z $k ]] && continue
      printf '# %s\n' "$(grep -E "^${k}=" .env.example | head -1)"
    done <<<"$NEW_KEYS"
  } >>.env
  ok "$(printf '%s\n' "$NEW_KEYS" | grep -cv '^$') new key(s) appended to .env, commented out"
fi

# The base images are floating tags — dunglas/frankenphp:php8.6, composer:2, node:22-alpine — and a
# plain build reuses whatever copy this server downloaded first: PHP never received a patch release
# however often the bot was deployed. So they are pulled first, each with a time limit (from here the
# registry is sometimes unreachable, and a blackholed connection hangs rather than fails). A base
# that cannot be pulled is built on its cached copy and SAID; a build failure after that is a real
# failure and rolls back — never retried on stale bases, which would hide a broken new base image.
BASES=$(awk '/^FROM /{print $2} /COPY --from=/{if (match($0, /--from=[^ ]+/)) print substr($0, RSTART+7, RLENGTH-7)}' Dockerfile | grep -E '[:/]' | sort -u || true)
STALE=''
for img in $BASES; do
  timeout 300 docker pull --quiet "$img" >/dev/null 2>&1 || STALE="$STALE $img"
done
if [[ -n $STALE ]]; then
  warn "could not refresh base image(s):${STALE} — building on the cached copies"
else
  [[ -n $BASES ]] && ok "base images refreshed"
fi

BOT_SERVICES=()
while IFS= read -r svc; do
  [[ -n $svc ]] && BOT_SERVICES+=("$svc")
done < <(docker compose config --services 2>/dev/null || true)
(( ${#BOT_SERVICES[@]} > 0 )) || die "could not list the compose services (docker compose config failed)"

if ! docker compose build --quiet "${BOT_SERVICES[@]}"; then
  warn "build failed — rolling the checkout back; the running version was never touched"
  git reset --hard --quiet "$FROM_SHA"
  die "update aborted at the build step"
fi
ok "image built"
# Said, so «which PHP is production on?» has an answer in every deploy log.
PHP_VER=$(docker run --rm --entrypoint php "$APP_IMAGE" -r 'echo PHP_VERSION;' 2>/dev/null || true)
[[ -n $PHP_VER ]] && ok "PHP ${PHP_VER}"

# ── swap in ───────────────────────────────────────────────────────────
step "Restarting"

# Recreate app / horizon / scheduler WITHOUT `docker compose up --force-recreate`.
#
# Compose recreates in parallel, and Horizon's stop_grace_period is 300s. The old
# <project>-horizon-1 is still allocated while Compose tries to create the new one, Docker
# returns "The container name is already in use", `up` fails, and the rollback hits the SAME name
# conflict — so the stack stays down. That is the failure this replaced.
#
# Stop + rm the PHP containers first (mysql and redis stay up), then `up` allocates the names on
# empty slots. A leftover from a previous failed swap is force-removed by name/label before `up`.
PHP_SERVICES=(app horizon scheduler)

compose_project_name() {
  local n=''
  n=$(docker compose config 2>/dev/null | awk '/^name:/{print $2; exit}' | tr -d '"') || n=''
  printf '%s' "${n:-jirjirak}"
}

reclaim_php_container_names() {
  local project svc id
  project=$(compose_project_name)
  for svc in "${PHP_SERVICES[@]}"; do
    docker rm -f "${project}-${svc}-1" >/dev/null 2>&1 || true
    while read -r id; do
      [[ -z $id ]] && continue
      docker rm -f "$id" >/dev/null 2>&1 || true
    done < <(docker ps -aq \
      --filter "label=com.docker.compose.project=${project}" \
      --filter "label=com.docker.compose.service=${svc}" 2>/dev/null || true)
  done
}

bring_stack_up() {
  if docker compose up -d --wait --wait-timeout 900 "${BOT_SERVICES[@]}"; then
    return 0
  fi
  warn "compose up failed — freeing leftover container names and retrying once"
  reclaim_php_container_names
  if docker compose up -d --wait --wait-timeout 900 "${BOT_SERVICES[@]}"; then
    return 0
  fi
  return 1
}

swap_php_containers() {
  say "cycling app, horizon and scheduler (mysql and redis stay up)"
  # Drain first so `stop` rarely sits on Horizon's full 300s grace. Jobs that outlive the 90s
  # stop timeout are SIGKILL'd and retry from Redis — better than taking the stack down.
  docker compose exec -T horizon php artisan horizon:terminate >/dev/null 2>&1 || true
  docker compose stop --timeout 90 "${PHP_SERVICES[@]}" || true
  docker compose rm -f "${PHP_SERVICES[@]}" || true
  reclaim_php_container_names
  bring_stack_up
}

# The app container carries RUN_MIGRATIONS=true, so migrations run in its entrypoint as it comes up.
if swap_php_containers; then
  ok "healthy on ${TO_SHA:0:8}"
else
  warn "the new version did not become healthy — rolling back"
  docker compose logs --tail=60 app || true
  git reset --hard --quiet "$FROM_SHA"
  ROLLBACK_HINT="cd $APP_DIR && docker rm -f \$(docker ps -aq --filter name=horizon) && docker compose up -d"
  if docker image inspect "$PREV_IMAGE" >/dev/null 2>&1; then
    docker image tag "$PREV_IMAGE" "$APP_IMAGE"
    reclaim_php_container_names
    bring_stack_up \
      && warn "rolled back to ${FROM_SHA:0:8}" \
      || die "ROLLBACK FAILED — the stack is down. Restore with: $ROLLBACK_HINT"
  else
    docker compose build --quiet "${BOT_SERVICES[@]}" || true
    reclaim_php_container_names
    bring_stack_up \
      && warn "rebuilt and rolled back to ${FROM_SHA:0:8}" \
      || die "ROLLBACK FAILED — the stack is down. Restore with: $ROLLBACK_HINT"
  fi
  (( MIGRATIONS > 0 )) && warn "the ${MIGRATIONS} new migration(s) already ran and were NOT undone; the backup above is the way back"
  # `:latest` now points at the same image, so this only drops the extra tag — and it stops a failed
  # run leaving state behind that makes the NEXT run behave differently from a clean one.
  docker image rm "$PREV_IMAGE" >/dev/null 2>&1 || true
  die "update failed and was rolled back"
fi

# ── post-update ───────────────────────────────────────────────────────
step "Refreshing caches and workers"

# The entrypoint already did the caching as each container booted (config, routes, events
# everywhere; views, icons and Filament components on the primary). Deliberately NOT repeated here:
# a second `optimize` would rewrite the caches UNDER the Octane workers now serving from them.
#
# `cache:clear` is also deliberately absent. It empties the shared Redis store, which is not just
# view fragments — it holds the fleet-wide Telegram send-rate gate and the webhook→tenant lookups.
# Flushing it after every deploy invites a 429 storm from workers that all think the rate budget is
# free. Application caches carry short TTLs and expire on their own.

# What actually puts new code live here is the container REPLACEMENT above, not this reload.
#
# Worth being precise, because the reverse is easy to assume and wrong in production. Octane's
# frankenphp reload PATCHes Caddy's admin API, which restarts the frankenphp module inside the SAME OS
# process — so the PHP opcache survives it, and `opcache.validate_timestamps=0` (what the entrypoint
# sets for APP_ENV=production, correctly, since code inside an image never changes) means the old
# bytecode keeps being served. A reload alone therefore does NOT pick up a new release.
#
# It is still run: it costs nothing, it is the right thing if a future change ever reuses the
# container, and it makes the worker state consistent. But it is not what makes the deploy take
# effect, and anyone reaching for `octane:reload` by hand after editing code in a running production
# container should know it will appear to do nothing.
#
# Reported rather than swallowed. Both of these used to be `>/dev/null 2>&1 || true` followed by an
# unconditional "workers cycling onto it" — so when either failed, the operator was told it had
# worked. "Horizon did not restart" is exactly the failure that message hid.
if docker compose exec -T app php artisan octane:reload >/dev/null 2>&1; then
  ok "octane workers reloaded"
else
  warn "octane:reload did not run (fine on a dev stack using artisan serve; otherwise check: docker compose logs app)"
fi

# Horizon workers cache job, service and adapter classes for the life of the process. A worker that
# survived the deploy would keep running the OLD payment provider or panel adapter against the new
# database — terminate makes each finish its current job and respawn on the new code.
if docker compose exec -T horizon php artisan horizon:terminate >/dev/null 2>&1; then
  ok "horizon workers cycling onto the new code"
else
  warn "horizon:terminate FAILED — workers may still be running the old code. Check: docker compose logs horizon"
fi

ok "new code is live via the container replacement"

# A queue that keeps growing after a deploy is the first sign something in the new build throws on
# every job, and it is invisible until a customer complains their service never arrived.
PENDING=$(docker compose exec -T app php artisan tinker --execute='echo (int) Illuminate\Support\Facades\Redis::llen("queues:high");' 2>/dev/null | tr -dc '0-9' || echo '')
[[ -n $PENDING && $PENDING -gt 50 ]] && warn "${PENDING} jobs waiting on the high queue — watch: docker compose logs -f horizon"

# Telegram holds the webhook URL, not us — so it survives an update untouched. Worth a look anyway,
# because a wrong or expired URL is invisible until a customer messages the bot and nothing happens.
#
# ACTIVE shops only, and only the ones with something wrong. It walked every tenant that ever had a
# token — most of them suspended shops with no webhook or a revoked token — which
# took two minutes per deploy and buried the one line that mattered under a hundred «WARN».
step "Checking the bots"
BOT_CHECK_ERR=$(mktemp)
docker compose exec -T app php artisan tinker --execute='
$base = rtrim((string) config("services.telegram.webhook_base_url"), "/");
echo "public base: " . ($base ?: "NOT SET") . PHP_EOL;
$ok = 0;
$tenants = App\Models\Tenant::where("status", "active")->whereNotNull("bot_token")->get();
foreach ($tenants as $t) {
    try {
        $info = App\Bot\BotFactory::make($t->bot_token)->getWebhookInfo();
        $good = $base !== "" && str_starts_with((string) $info->url, $base);
        // A 521 logged while the containers were being swapped is this update, not a fault.
        $fresh = $info->last_error_date && $info->last_error_date > time() - 60 && ! str_contains((string) $info->last_error_message, "521");
        if ($good && ! $fresh && (int) $info->pending_update_count <= 20) { $ok++; continue; }
        printf("  WARN %s  url=%s pending=%d%s%s", $t->slug, $info->url ?: "NONE",
            (int) $info->pending_update_count,
            $info->last_error_message ? "  last_error=" . $info->last_error_message : "",
            PHP_EOL);
    } catch (Throwable $e) {
        printf("  WARN %s  unreachable: %s%s", $t->slug, $e->getMessage(), PHP_EOL);
    }
}
printf("  %d of %d active bots OK%s", $ok, $tenants->count(), PHP_EOL);' 2>"$BOT_CHECK_ERR" || {
  # The reason, not just the fact. This was `2>/dev/null`, so a check that never ran looked the same
  # as a check that ran and found nothing.
  warn "could not query Telegram (blocked, or no TELEGRAM_PROXY set)"
  [[ -s $BOT_CHECK_ERR ]] && sed 's/^/     /' "$BOT_CHECK_ERR" | head -5
}
rm -f "$BOT_CHECK_ERR"

docker image rm "$PREV_IMAGE" >/dev/null 2>&1 || true
docker image prune -f --filter 'until=168h' >/dev/null 2>&1 || true
# …and the build cache, which nothing pruned before and which had reached 6 GB: keep a week of it, so
# the next build still reuses the composer and npm layers.
docker builder prune -f --filter 'until=168h' >/dev/null 2>&1 || true

# Refresh the `jir` shim. It only ever points at this checkout, so this matters on two
# occasions: the first update after the console was introduced, and an install that was moved.
bash "$APP_DIR/scripts/jir.sh" --install >/dev/null 2>&1 || true

step "Done · به‌روزرسانی کامل شد"
cat <<DONE
  ${FROM_SHA:0:8} → ${B}${TO_SHA:0:8}${R}  (${COUNT} commit(s))

  jir                            the server console (status, logs, backup, restore, cleanup)
  docker compose ps              status
  docker compose logs -f app     follow logs
DONE
(( MIGRATIONS > 0 )) && echo "  ${YEL}${MIGRATIONS} migration(s) ran.${R} Pre-update dump: ${BACKUP:-none}"
[[ -n $(git stash list 2>/dev/null | head -1) ]] && echo "  ${YEL}A stash is waiting${R} — see: git stash list"
exit 0
