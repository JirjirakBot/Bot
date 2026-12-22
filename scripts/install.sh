#!/usr/bin/env bash
#
# Jirjirak (جیرجیرک) — one-line installer for a fresh Ubuntu / Debian server.
#
#   bash <(curl -Ls https://raw.githubusercontent.com/JirjirakBot/Bot/main/scripts/install.sh)
#
# Four questions, then it does everything else:
#   1. your domain (an A record pointing at this server)      3. your numeric Telegram id
#   2. the bot token from @BotFather                          4. your shop's name
#
# What it does, in order:
#   - checks the server (root, CPU, RAM, disk, free ports)
#   - installs Docker + the compose plugin if missing, tunes the kernel, adds swap on a small box
#   - downloads Jirjirak from GitHub (public repository, no token needed)
#   - writes .env with generated secrets (never a default password)
#   - starts everything, gets the HTTPS certificate, creates the web-panel login and your shop
#   - installs the `jir` command (menu, backup, update, ...)
#
# Safe to re-run: it never overwrites an existing .env without asking, and every step is idempotent.
#
# Optional environment variables (all have sensible defaults):
#   JIR_DIR=/opt/jirjirak   JIR_REPO=JirjirakBot/Bot   JIR_BRANCH=main
#   JIR_LANG=en             English-only messages (for terminals that cannot show Persian)
#   JIR_ADMIN_EMAIL=...     web-panel login name (default admin@<your domain>)
set -Eeuo pipefail

REPO_DEFAULT="${JIR_REPO:-JirjirakBot/Bot}"
BRANCH_DEFAULT="${JIR_BRANCH:-main}"
INSTALL_DIR_DEFAULT="${JIR_DIR:-/opt/jirjirak}"
# JIR_REF (tag or branch) / JIR_BRANCH are for developers; by default the newest published release is installed.
REF_OVERRIDE="${JIR_REF:-${JIR_BRANCH:-}}"

# ── output helpers ────────────────────────────────────────────────────
if [[ -t 1 ]]; then
  B=$'\033[1m'; D=$'\033[2m'; R=$'\033[0m'; GRN=$'\033[32m'; YEL=$'\033[33m'; RED=$'\033[31m'; CYA=$'\033[36m'
else
  B=''; D=''; R=''; GRN=''; YEL=''; RED=''; CYA=''
fi

# Every message is Persian first, English second. Many SSH terminals show Persian letters
# disconnected or in reverse order; the English line is there so nobody is ever lost. Set
# JIR_LANG=en to print English only.
LANGSEL=${JIR_LANG:-both}
# m <persian> <english>
m() { if [[ $LANGSEL == en ]]; then printf '%s\n' "$2"; else printf '%s\n' "$1"; printf '%s\n' "${D}$2${R}"; fi; }

say()  { printf '%s\n' "${CYA}▸${R} $*"; }
ok()   { printf '%s\n' "${GRN}✔${R} $*"; }
warn() { printf '%s\n' "${YEL}!${R} $*"; }
die()  { printf '%s\n' "${RED}✗${R} $*" >&2; exit 1; }
step() { printf '\n%s\n' "${B}── $* ${R}"; }

trap 'die "failed at line $LINENO — nothing further was changed / خطا در خط $LINENO"' ERR

# Prompts read from the terminal explicitly, so the script works when started as
# `bash <(curl ...)` or piped (curl | bash), where stdin is not the keyboard.
TTY=/dev/tty
ask() { # ask <var> <prompt> [default]
  local __var=$1 __prompt=$2 __default=${3-} __input=''
  if [[ -n $__default ]]; then
    printf '%s' "  ${B}${__prompt}${R} [${__default}]: " >"$TTY"
  else
    printf '%s' "  ${B}${__prompt}${R}: " >"$TTY"
  fi
  IFS= read -r __input <"$TTY" || true
  # trim spaces and stray carriage returns from pasted values
  __input=${__input//$'\r'/}; __input=${__input#"${__input%%[![:space:]]*}"}; __input=${__input%"${__input##*[![:space:]]}"}
  printf -v "$__var" '%s' "${__input:-$__default}"
}
confirm() { # confirm <prompt>  → 0 for yes (default no)
  local __a=''
  printf '%s' "  $1 [y/N]: " >"$TTY"
  IFS= read -r __a <"$TTY" || true
  [[ ${__a,,} == y || ${__a,,} == yes ]]
}
confirm_yes() { # confirm_yes <prompt>  → 0 unless the answer is n (default yes)
  local __a=''
  printf '%s' "  $1 [Y/n]: " >"$TTY"
  IFS= read -r __a <"$TTY" || true
  [[ ${__a,,} != n && ${__a,,} != no ]]
}

# Random alphanumeric string, used for every generated secret (DB passwords, the admin password).
#
# The obvious `tr -dc 'A-Za-z0-9' </dev/urandom | head -c N` is wrong twice over: `head` exits early,
# `tr` dies of SIGPIPE and the pipeline returns 141, which `pipefail` turns into a dead installer
# (intermittently — the kind of bug that works on your machine); and `tr` rejects /dev/urandom bytes
# as illegal multibyte sequences outside the C locale. Here `head` reads a fixed amount, nothing
# upstream can be killed, and LC_ALL is pinned.
rand() {
  local n=${1:-40} s=''
  while [ "${#s}" -lt "$n" ]; do
    s="${s}$(LC_ALL=C head -c 64 /dev/urandom | LC_ALL=C base64 | LC_ALL=C tr -cd 'A-Za-z0-9')"
  done
  printf '%s' "${s:0:n}"
}

cat <<BANNER

${B}  ┌────────────────────────────────────────────────────┐
  │   Jirjirak  ·  جیرجیرک                             │
  │   Free open-source Telegram VPN sales bot          │
  └────────────────────────────────────────────────────┘${R}

BANNER

# ── 1. host checks ────────────────────────────────────────────────────
step "1/6  Checking the server · بررسی سرور"

[[ $EUID -eq 0 ]] || die "run as root (sudo -i first) · با کاربر root اجرا کنید: sudo -i"

# Test that /dev/tty can be OPENED, not merely that it exists. Inside a container the device node is
# present but opening it fails, so an existence check passes and the script then dies on the first
# prompt with a raw bash error instead of this explanation.
{ : >"$TTY"; } 2>/dev/null \
  || die "no terminal available — run this from an interactive SSH session · از یک ترمینال SSH معمولی اجرا کنید"

case "$(uname -m)" in
  x86_64|amd64|aarch64|arm64) ;;
  *) die "unsupported CPU: $(uname -m) (need x86_64 or arm64)" ;;
esac

command -v apt-get >/dev/null 2>&1 || die "this installer supports Ubuntu 20.04+ and Debian 11+ (apt-get not found) · فقط اوبونتو و دبیان"

MEM_MB=$(awk '/MemTotal/{print int($2/1024)}' /proc/meminfo)
DISK_GB=$(df -BG --output=avail / | tail -1 | tr -dc '0-9')
ok "$(. /etc/os-release 2>/dev/null; echo "${PRETTY_NAME:-linux}") · ${MEM_MB} MB RAM · ${DISK_GB} GB free"

(( MEM_MB >= 1800 )) || warn "under 2 GB of RAM — it will run, but slowly; swap is added automatically · رم کم است، سواپ اضافه می‌شود"
(( DISK_GB >= 10 )) || die "need at least 10 GB free disk (have ${DISK_GB} GB) · حداقل ۱۰ گیگابایت فضای خالی لازم است"

# Packages first: `ss` (iproute2) answers the port check below, `curl`/`git` the rest. A minimal
# Debian/Ubuntu image ships none of them, and a port check that silently has no `ss` reports every
# port free exactly where a conflict is most likely — a fresh server.
export DEBIAN_FRONTEND=noninteractive
say "installing base packages · نصب ابزارهای پایه"
apt-get update -qq
apt-get install -y -qq ca-certificates curl git jq iproute2 tzdata >/dev/null
command -v ss >/dev/null 2>&1 || die "iproute2 did not install, so port conflicts cannot be checked"
port_busy() { [[ -n $(ss -Hltn "sport = :$1" 2>/dev/null) ]]; }

PUBLIC_IP=$(curl -fsS --max-time 8 https://api.ipify.org 2>/dev/null || curl -fsS --max-time 8 https://ifconfig.me 2>/dev/null || echo '')
[[ -n $PUBLIC_IP ]] && ok "public IP of this server: ${B}${PUBLIC_IP}${R}"

# ── 2. questions ──────────────────────────────────────────────────────
step "2/6  Four quick questions · چهار سؤال کوتاه"
m "با زدن Enter مقدار داخل [ ] پذیرفته می‌شود. اگر اشتباه وارد کنید دوباره می‌پرسیم." \
  "Press Enter to accept a [default]. If a value is wrong we simply ask again."

# Question 1 — the domain ------------------------------------------------------------------------
echo
echo "${B}1) Domain · دامنه${R}"
m "یک دامنه یا ساب‌دامین لازم است، مثلاً bot.example.com. در پنل دامنهٔ خود یک رکورد A بسازید که به IP این سرور (${PUBLIC_IP:-IP سرور}) اشاره کند." \
  "A domain or subdomain (e.g. bot.example.com) with an A record pointing at this server's IP (${PUBLIC_IP:-its IP}). It gives the bot HTTPS, which Telegram requires."
__go=''
while :; do
  ask DOMAIN "Domain · دامنه (e.g. bot.example.com)"
  DOMAIN=${DOMAIN#http://}; DOMAIN=${DOMAIN#https://}; DOMAIN=${DOMAIN%%/*}; DOMAIN=${DOMAIN,,}
  if [[ ! $DOMAIN =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$ ]]; then
    warn "that does not look like a domain · دامنه معتبر نیست؛ نمونه: bot.example.com"
    continue
  fi
  RESOLVED=$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk '{print $1; exit}' || true)
  if [[ -z $RESOLVED ]]; then
    warn "${DOMAIN} does not point anywhere yet · هنوز رکورد A این دامنه ساخته (یا پخش) نشده است"
    m "   رکورد A را بسازید، چند دقیقه صبر کنید و دوباره امتحان کنید (Enter = تلاش دوباره، c = ادامه بدون بررسی)." \
      "   Create the A record, wait a few minutes, then retry (Enter = retry, c = continue anyway)."
    ask __go "Retry or continue · تلاش دوباره یا ادامه" "retry"
    [[ ${__go,,} == c ]] && break
    continue
  fi
  if [[ -n $PUBLIC_IP && $RESOLVED != "$PUBLIC_IP" ]]; then
    warn "${DOMAIN} points to ${RESOLVED}, but this server is ${PUBLIC_IP} · دامنه به IP دیگری اشاره می‌کند"
    m "   اگر پشت CDN (مثل کلودفلر با ابر نارنجی) هستید ادامه دهید؛ در غیر این صورت رکورد A را اصلاح کنید و دوباره امتحان کنید (Enter = تلاش دوباره، c = ادامه)." \
      "   Fix the A record and retry (Enter), or continue if the domain is behind a CDN (c)."
    ask __go "Retry or continue · تلاش دوباره یا ادامه" "retry"
    [[ ${__go,,} == c ]] && break
    continue
  fi
  ok "${DOMAIN} → ${RESOLVED}"
  break
done

# HTTPS mode is decided by the ports, not by a question a shop owner cannot answer.
TLS_MODE=1
HTTP_PORT=80
if [[ ${JIR_TLS:-} == proxy ]] || port_busy 80 || port_busy 443; then
  TLS_MODE=2
  HTTP_PORT=8080
  while port_busy "$HTTP_PORT"; do HTTP_PORT=$((HTTP_PORT + 1)); done
  echo
  warn "ports 80/443 are already used by another program (nginx? apache?) · پورت ۸۰ یا ۴۴۳ پر است"
  m "   ربات روی پورت محلی ${HTTP_PORT} اجرا می‌شود؛ وب‌سرور خودتان باید دامنه را با HTTPS به http://127.0.0.1:${HTTP_PORT} پروکسی کند." \
    "   Jirjirak will listen on local port ${HTTP_PORT}; your own web server must proxy ${DOMAIN} (HTTPS) to http://127.0.0.1:${HTTP_PORT}."
fi
APP_URL="https://${DOMAIN}"

# Telegram reachability — only asked about when it is actually a problem ---------------------------
TELEGRAM_PROXY=${JIR_TELEGRAM_PROXY:-}
PROXY_RE="^(socks5h?|https?)://[^[:space:]'\"]+\$"
[[ -z $TELEGRAM_PROXY || $TELEGRAM_PROXY =~ $PROXY_RE ]] || die "JIR_TELEGRAM_PROXY must look like socks5://127.0.0.1:1080"
tg_reach() { curl -fsS --max-time 10 ${TELEGRAM_PROXY:+-x "$TELEGRAM_PROXY"} -o /dev/null https://api.telegram.org/ 2>/dev/null \
  || [[ $(curl -sS --max-time 10 ${TELEGRAM_PROXY:+-x "$TELEGRAM_PROXY"} -o /dev/null -w '%{http_code}' https://api.telegram.org/ 2>/dev/null || true) =~ ^[1-5] ]]; }
TG_OK=0
if tg_reach; then
  TG_OK=1
else
  echo
  warn "this server cannot reach api.telegram.org (blocked?) · این سرور به تلگرام دسترسی ندارد"
  m "   اگر سرور شما در ایران است معمولاً فیلتر است. یک پروکسی خروجی بدهید، مثلاً socks5://127.0.0.1:1080 — یا Enter بزنید تا بدون پروکسی ادامه دهیم (توصیه: سرور خارج از ایران بگیرید)." \
    "   Give an outbound proxy such as socks5://127.0.0.1:1080, or press Enter to continue without one (best: rent the server outside Iran)."
  while :; do
    ask TELEGRAM_PROXY "Proxy for Telegram · پروکسی (blank = none)" ""
    [[ -z $TELEGRAM_PROXY || $TELEGRAM_PROXY =~ $PROXY_RE ]] && break
    warn "format: socks5://host:port or http://host:port · قالب پروکسی درست نیست"
  done
  [[ -n $TELEGRAM_PROXY ]] && tg_reach && { TG_OK=1; ok "Telegram reachable through the proxy"; }
fi

# Question 2 — the bot token ---------------------------------------------------------------------
echo
echo "${B}2) Bot token · توکن ربات${R}"
m "در تلگرام به @BotFather پیام بدهید، دستور /newbot را بزنید، یک نام و یک نام کاربری (که به bot ختم شود) بدهید. BotFather یک توکن مثل 123456789:ABC-DEF... می‌دهد؛ آن را اینجا بچسبانید." \
  "In Telegram open @BotFather, send /newbot, pick a name and a username ending in 'bot'. It replies with a token like 123456789:ABC-DEF...; paste it here."
while :; do
  ask SHOP_BOT_TOKEN "Bot token · توکن ربات"
  if [[ ! $SHOP_BOT_TOKEN =~ ^[0-9]{6,}:[A-Za-z0-9_-]{30,}$ ]]; then
    warn "that does not look like a bot token · شبیه توکن نیست؛ کل متن BotFather را بدون فاصله کپی کنید"
    continue
  fi
  if (( TG_OK )); then
    # The token goes in through a curl config on stdin, so it never appears in `ps` or shell history.
    ME=$(printf 'url = "https://api.telegram.org/bot%s/getMe"\n' "$SHOP_BOT_TOKEN" \
      | curl -sS --max-time 15 ${TELEGRAM_PROXY:+-x "$TELEGRAM_PROXY"} -K - 2>/dev/null || true)
    if [[ $(jq -r '.ok // false' <<<"$ME" 2>/dev/null || echo false) == true ]]; then
      BOT_USERNAME=$(jq -r '.result.username' <<<"$ME")
      ok "bot found: @${BOT_USERNAME}"
      break
    fi
    warn "Telegram rejected this token · تلگرام این توکن را قبول نکرد (کامل و بدون فاصله کپی شده؟ یا با /revoke عوض شده؟)"
    continue
  fi
  warn "could not verify the token (no Telegram access) — continuing · بدون تأیید ادامه می‌دهیم"
  BOT_USERNAME=''
  break
done

# Question 3 — the owner's numeric id -------------------------------------------------------------
echo
echo "${B}3) Your Telegram numeric id · آیدی عددی شما${R}"
m "در تلگرام به @userinfobot پیام بدهید؛ عددی که برایتان می‌فرستد (مثلاً 123456789) آیدی عددی شماست. (نام کاربری با @ کار نمی‌کند.) شما مدیر ربات خواهید بود." \
  "Message @userinfobot in Telegram; the number it replies with (e.g. 123456789) is your id — not your @username. You become the bot's admin."
while :; do
  ask SHOP_ADMIN_ID "Your numeric id · آیدی عددی"
  [[ $SHOP_ADMIN_ID =~ ^[0-9]{5,}$ ]] && break
  warn "digits only · فقط عدد (حداقل ۵ رقم)، نه @username"
done

# Question 4 — the shop name ---------------------------------------------------------------------
echo
echo "${B}4) Shop name · نام فروشگاه${R}"
m "این نام به مشتری‌ها نشان داده می‌شود؛ بعداً از پنل قابل تغییر است." \
  "Shown to your customers; you can change it later from the panel."
while :; do
  ask SHOP_NAME "Shop name · نام فروشگاه" "فروشگاه من"
  [[ -n ${SHOP_NAME// } ]] && break
  warn "the shop needs a name · نام لازم است"
done

# Not asked: the web-panel login is generated (an e-mail-shaped name and a strong password, printed
# at the end). Nobody should be typing a password into a bare SSH session.
ADMIN_EMAIL=${JIR_ADMIN_EMAIL:-admin@${DOMAIN}}
ADMIN_PASSWORD=$(rand 20)
DB_DATABASE=jirjirak
DB_USERNAME=jirjirak
DB_PASSWORD=$(rand 32)
DB_ROOT_PASSWORD=$(rand 32)
REDIS_PASSWORD=$(rand 32)

# Queue pool sizes scaled to the box: the defaults in .env.example assume a roomy host, and 23
# Horizon processes on a 1 GB VPS simply thrash.
if   (( MEM_MB >= 7000 )); then H_HIGH=10; H_DEF=5; H_BULK=8
elif (( MEM_MB >= 3500 )); then H_HIGH=6;  H_DEF=3; H_BULK=4
elif (( MEM_MB >= 1800 )); then H_HIGH=3;  H_DEF=2; H_BULK=2
else                            H_HIGH=2;  H_DEF=1; H_BULK=1
fi

echo
say "Summary · خلاصه"
cat <<SUMMARY
    domain      ${DOMAIN}
    bot         ${BOT_USERNAME:+@${BOT_USERNAME}}
    shop        ${SHOP_NAME}
    admin id    ${SHOP_ADMIN_ID}
    https       $([[ $TLS_MODE == 2 ]] && echo "your web server → 127.0.0.1:${HTTP_PORT}" || echo "built-in (Let's Encrypt, automatic)")
    telegram    $([[ -n $TELEGRAM_PROXY ]] && echo "via ${TELEGRAM_PROXY}" || echo "direct")
    install in  ${INSTALL_DIR_DEFAULT}
SUMMARY
echo
confirm_yes "Install now? · شروع نصب؟" || die "cancelled · لغو شد"
INSTALL_DIR=$INSTALL_DIR_DEFAULT
REPO=$REPO_DEFAULT
BRANCH=$BRANCH_DEFAULT

# ── 3. Docker ─────────────────────────────────────────────────────────
step "3/6  Docker · نصب داکر"
if ! command -v docker >/dev/null 2>&1; then
  say "installing Docker from the official repository"
  install -m 0755 -d /etc/apt/keyrings
  . /etc/os-release
  curl -fsSL "https://download.docker.com/linux/${ID}/gpg" -o /etc/apt/keyrings/docker.asc
  chmod a+r /etc/apt/keyrings/docker.asc
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/${ID} ${VERSION_CODENAME} stable" \
    >/etc/apt/sources.list.d/docker.list
  apt-get update -qq
  apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin >/dev/null
  systemctl enable --now docker >/dev/null 2>&1 || true
fi
docker compose version >/dev/null 2>&1 || die "the docker compose plugin is missing"
COMPOSE_VER=$(docker compose version --short 2>/dev/null || echo '')
# The built-in-TLS overlay uses `ports: !override`, which older Compose does not understand — it
# ignores the tag, appends instead of replacing, and the app ends up published on a second port or
# refusing to start on a collision. Checked here rather than discovered at `up` time.
if [[ $TLS_MODE == 1 && $COMPOSE_VER =~ ^([0-9]+)\.([0-9]+) ]]; then
  if (( BASH_REMATCH[1] < 2 || (BASH_REMATCH[1] == 2 && BASH_REMATCH[2] < 24) )); then
    die "docker compose ${COMPOSE_VER} is too old (need 2.24+). Upgrade the compose plugin: apt-get install --only-upgrade docker-compose-plugin"
  fi
fi
ok "docker $(docker --version | awk '{print $3}' | tr -d ,) · compose ${COMPOSE_VER}"

# ── 5. host tuning ────────────────────────────────────────────────────
step "4/6  Tuning the server · بهینه‌سازی سرور"

# Redis' background save forks; with the default overcommit heuristic that fork fails on a box whose
# RAM is mostly the Redis dataset, and the save is silently lost. somaxconn/backlog bound the accept
# queue MySQL and Redis share under a burst of provisioning jobs.
cat >/etc/sysctl.d/99-jirjirak.conf <<'SYSCTL'
# Managed by the Jirjirak installer.
vm.overcommit_memory = 1
vm.swappiness = 10
net.core.somaxconn = 1024
net.ipv4.tcp_max_syn_backlog = 2048
net.ipv4.tcp_fin_timeout = 20
net.ipv4.ip_local_port_range = 10240 65535
fs.file-max = 1000000
fs.inotify.max_user_instances = 1024
SYSCTL
# BBR + fq pacing: nearly every byte this box sends is an API call to a panel or to Telegram across a
# lossy international route, which is where cubic backs off hardest. A kernel without the module keeps
# cubic — the file is still written, and the warning below says it did not take.
if modprobe tcp_bbr 2>/dev/null; then
  echo tcp_bbr >/etc/modules-load.d/bbr.conf
  printf 'net.core.default_qdisc = fq\nnet.ipv4.tcp_congestion_control = bbr\n' >/etc/sysctl.d/99-jirjirak-net.conf
fi
sysctl --system >/dev/null 2>&1 || warn "some sysctl values were not applied (a container host may forbid them)"
ok "kernel parameters"

# Transparent huge pages cost Redis latency and are what its own startup warning is about.
if [[ -w /sys/kernel/mm/transparent_hugepage/enabled ]]; then
  echo madvise >/sys/kernel/mm/transparent_hugepage/enabled 2>/dev/null || true
fi

cat >/etc/security/limits.d/99-jirjirak.conf <<'LIMITS'
# Managed by the Jirjirak installer.
*  soft  nofile  65535
*  hard  nofile  65535
LIMITS

# Swap keeps a small box from OOM-killing a Horizon worker mid-provision. Skipped when swap exists
# or the filesystem cannot host a swapfile (btrfs/zfs need different handling).
if (( MEM_MB < 4000 )) && [[ $(swapon --show --noheadings | wc -l) -eq 0 ]]; then
  FSTYPE=$(findmnt -no FSTYPE / || echo unknown)
  if [[ $FSTYPE == ext4 || $FSTYPE == xfs ]]; then
    SWAP_MB=$(( MEM_MB < 2048 ? 2048 : MEM_MB ))
    say "adding a ${SWAP_MB} MB swapfile"
    fallocate -l "${SWAP_MB}M" /swapfile 2>/dev/null || dd if=/dev/zero of=/swapfile bs=1M count="$SWAP_MB" status=none
    chmod 600 /swapfile && mkswap -q /swapfile && swapon /swapfile
    grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
    ok "swap enabled"
  else
    warn "root filesystem is ${FSTYPE}; skipping the swapfile (add one manually if RAM is tight)"
  fi
fi

timedatectl set-timezone Asia/Tehran >/dev/null 2>&1 || true

# Docker log growth is the usual cause of a full disk on a long-running bot host.
if [[ ! -f /etc/docker/daemon.json ]]; then
  mkdir -p /etc/docker
  cat >/etc/docker/daemon.json <<'DOCKERJSON'
{
  "log-driver": "json-file",
  "log-opts": { "max-size": "20m", "max-file": "5" },
  "live-restore": true
}
DOCKERJSON
  systemctl restart docker >/dev/null 2>&1 || true
  ok "docker log rotation"
else
  warn "/etc/docker/daemon.json exists — left alone; check that log rotation is configured"
fi

# Firewall: only touched when ufw is ALREADY active (so we never switch one on and lock you out of SSH).
# 80/443 must be open for HTTPS and for Let's Encrypt.
if command -v ufw >/dev/null 2>&1 && [[ $(ufw status 2>/dev/null | head -1) == 'Status: active' ]]; then
  ufw allow 80/tcp >/dev/null
  ufw allow 443/tcp >/dev/null
  ufw allow 443/udp >/dev/null
  ok "ufw: ports 80 and 443 opened"
fi

# ── 5. clone ──────────────────────────────────────────────────────────
step "5/6  Downloading Jirjirak · دریافت برنامه"

# A plain public clone: no credentials are asked for, stored or needed (and git must never prompt).
export GIT_TERMINAL_PROMPT=0

# What to install: the newest version tag (vX.Y.Z), unless JIR_REF / JIR_BRANCH say
# otherwise. A repository with no release yet falls back to the branch head.
REL_TAG=''
if [[ -z $REF_OVERRIDE ]]; then
  # The newest VERSION TAG, whether or not a GitHub Release object exists for it (a plain
  # `git tag v0.0.1 && git push --tags` is enough). Only plain x.y.z tags, optionally v-prefixed, count.
  # The Releases API is the fallback for other tag names. If both lookups fail, the tags that come with
  # the download decide; only a repository with no release at all installs the branch head.
  REL_TAG=$(git ls-remote --tags --refs "https://github.com/${REPO}.git" 2>/dev/null \
    | sed -n 's#.*refs/tags/\(v\{0,1\}\([0-9]\{1,\}\.[0-9]\{1,\}\.[0-9]\{1,\}\)\)$#\2 \1#p' \
    | sort -V -k1,1 | tail -n 1 | cut -d' ' -f2 || true)
  if [[ -z $REL_TAG ]]; then
    REL_TAG=$(curl -fsS --max-time 15 "https://api.github.com/repos/${REPO}/releases/latest" 2>/dev/null \
      | sed -n 's/.*"tag_name": *"\([^"]*\)".*/\1/p' | head -1 || true)
  fi
fi

if [[ -d $INSTALL_DIR/.git ]]; then
  say "existing checkout found — updating it"
  git -C "$INSTALL_DIR" remote set-url origin "https://github.com/${REPO}.git"
  git -C "$INSTALL_DIR" fetch --quiet --tags --force origin "$BRANCH"
  git -C "$INSTALL_DIR" checkout --quiet "$BRANCH"
  git -C "$INSTALL_DIR" reset --hard --quiet "origin/${BRANCH}"
else
  mkdir -p "$(dirname "$INSTALL_DIR")"
  git clone --quiet --branch "$BRANCH" "https://github.com/${REPO}.git" "$INSTALL_DIR" \
    || die "download failed — can this server reach github.com? · دانلود ناموفق؛ دسترسی سرور به github.com را بررسی کنید"
fi
if [[ -z $REF_OVERRIDE ]]; then
  if [[ -z $REL_TAG ]]; then
    REL_TAG=$(git -C "$INSTALL_DIR" tag --list | sed -n 's#^\(v\{0,1\}\([0-9]\{1,\}\.[0-9]\{1,\}\.[0-9]\{1,\}\)\)$#\2 \1#p' \
      | sort -V -k1,1 | tail -n 1 | cut -d' ' -f2 || true)
  fi
  [[ -n $REL_TAG ]] && ok "latest release: ${REL_TAG}" || warn "no published release yet — installing the ${BRANCH} branch"
fi
# Stay on the branch (update.sh expects one) but point it at the release commit.
if [[ -n $REL_TAG ]]; then
  git -C "$INSTALL_DIR" reset --hard --quiet "refs/tags/${REL_TAG}"
elif [[ -n $REF_OVERRIDE && $REF_OVERRIDE != "$BRANCH" ]]; then
  git -C "$INSTALL_DIR" fetch --quiet --tags origin "$REF_OVERRIDE" 2>/dev/null || true
  git -C "$INSTALL_DIR" reset --hard --quiet "$(git -C "$INSTALL_DIR" rev-parse --verify --quiet "refs/tags/${REF_OVERRIDE}^{commit}" || git -C "$INSTALL_DIR" rev-parse "origin/${REF_OVERRIDE}")"
fi
cd "$INSTALL_DIR"
ok "at $(git rev-parse --short HEAD)"

# ── 6. configure and start ────────────────────────────────────────────
step "6/6  Configuring and starting · راه‌اندازی"

COMPOSE_FILES="docker-compose.yml:docker-compose.prod.yml"
[[ $TLS_MODE == 1 ]] && COMPOSE_FILES="${COMPOSE_FILES}:docker-compose.tls.yml"

if [[ -f .env ]]; then
  if confirm ".env already exists — keep it (answer n to replace, a backup is kept)?"; then
    ok "keeping the existing .env"
    KEPT_ENV=1
  else
    cp .env ".env.backup.$(date +%Y%m%d%H%M%S)"
    warn "previous .env backed up"
  fi
fi

if [[ -z ${KEPT_ENV:-} ]]; then
  APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
  cat >.env <<ENVFILE
# Generated by scripts/install.sh on $(date -u +%Y-%m-%dT%H:%M:%SZ). Secrets live here and nowhere
# else: this file is gitignored, and nothing in the repository carries a real credential.

# Every docker compose command in this directory uses the production stack because of this line.
# Do not remove it.
COMPOSE_FILE=${COMPOSE_FILES}

APP_NAME="Jirjirak"
APP_ENV=production
APP_KEY=${APP_KEY}
APP_DEBUG=false
APP_URL=${APP_URL}
APP_TIMEZONE=Asia/Tehran
APP_LOCALE=fa
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=fa_IR
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=single
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=warning

# The domain Caddy answers for and obtains its certificate for.
SERVER_NAME=${DOMAIN}
APP_HTTP_PORT=${HTTP_PORT}
$(if [[ $TLS_MODE == 2 ]]; then
cat <<'PROXYNOTE'
# Behind a reverse proxy: these are the addresses allowed to set X-Forwarded-For. SECURITY-RELEVANT
# — request()->ip() keys every rate limit, including the admin login throttle, so a wildcard here
# lets any caller spoof its address and brute-force the console. Narrow it to your proxy.
TRUSTED_PROXIES=127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16
PROXYNOTE
else
cat <<'DIRECTNOTE'
# Exposed directly, with no proxy in front, so no X-Forwarded-For header is trusted. Leave empty.
TRUSTED_PROXIES=
DIRECTNOTE
fi)

# ── Database (reachable only on the Docker network) ───────────────────
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=${DB_DATABASE}
DB_USERNAME=${DB_USERNAME}
DB_PASSWORD=${DB_PASSWORD}
DB_ROOT_PASSWORD=${DB_ROOT_PASSWORD}

# ── Redis ─────────────────────────────────────────────────────────────
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PASSWORD=${REDIS_PASSWORD}
REDIS_PORT=6379

SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=redis
# Must be a SHARED store: the Telegram send-rate gate coordinates every worker through it.
CACHE_STORE=redis

# ── Queue workers, sized for this host (${MEM_MB} MB RAM) ─────────────
HORIZON_HIGH_PROCESSES=${H_HIGH}
HORIZON_DEFAULT_PROCESSES=${H_DEF}
HORIZON_BULK_PROCESSES=${H_BULK}
# Must stay above the largest supervisor timeout in config/horizon.php (bulk = 3600s).
REDIS_QUEUE_RETRY_AFTER=3900
TELEGRAM_BROADCAST_RATE=28

OCTANE_SERVER=frankenphp

# ── Telegram ──────────────────────────────────────────────────────────
# Public base URL Telegram and the payment gateways call back to.
TELEGRAM_WEBHOOK_BASE_URL=${APP_URL}
TELEGRAM_PROXY="${TELEGRAM_PROXY}"

# ── Payment gateways are configured inside the bot (admin menu → پرداخت و مالی) ──

USDT_IRT_RATE=90000
USD_IRT_RATE=60000
FX_REFRESH_MINUTES=30

MAIL_MAILER=log
MAIL_FROM_ADDRESS="hello@${DOMAIN}"
MAIL_FROM_NAME="\${APP_NAME}"

# Block panel URLs that resolve to private/loopback addresses, so a reseller cannot point one at this
# server's internal network. Set to false if your own panels live on a private address.
PANELS_BLOCK_PRIVATE_HOSTS=true
ENVFILE
  chmod 600 .env
  ok ".env written (mode 600)"
fi

# ── 8. build and start ────────────────────────────────────────────────
step "Building and starting (the first build takes several minutes) · ساخت و اجرا"
say "the first build compiles PHP extensions — several minutes is normal"
docker compose pull --quiet mysql redis 2>/dev/null || true
BOT_SERVICES=()
while IFS= read -r svc; do
  [[ -n $svc ]] && BOT_SERVICES+=("$svc")
done < <(docker compose config --services 2>/dev/null || true)
(( ${#BOT_SERVICES[@]} > 0 )) || die "could not list the compose services (docker compose config failed)"
docker compose build --quiet "${BOT_SERVICES[@]}"
# Create the shared storage volume through one service first: when app, horizon and scheduler all mount a
# brand-new volume at the same moment, Docker can fail with «mkdir …/_data/framework: file exists».
docker compose up -d app >/dev/null 2>&1 || true
docker compose up -d --wait --wait-timeout 300 "${BOT_SERVICES[@]}" \
  || { warn "first start did not settle — retrying once"; docker compose up -d --wait --wait-timeout 300 "${BOT_SERVICES[@]}"; } || {
  warn "the stack did not report healthy in time; recent logs:"
  docker compose logs --tail=40 app || true
  die "startup failed — fix the above, then re-run: cd ${INSTALL_DIR} && docker compose up -d"
}
ok "containers are up"

# ── 9. admin user ─────────────────────────────────────────────────────
step "Creating the web-console admin"
docker compose exec -T \
  -e ADMIN_EMAIL="$ADMIN_EMAIL" -e ADMIN_PASSWORD="$ADMIN_PASSWORD" \
  app php artisan bot:create-admin --email="$ADMIN_EMAIL" >/dev/null \
  || die "could not create the admin user — check: docker compose logs app"
ok "admin ready"

# ── 9a. the shop ──────────────────────────────────────────────────────
# One install = one shop. bot:create-shop refuses a second one, so a re-run of this installer keeps the
# shop it already made instead of failing.
step "Creating your shop"
SHOP_OUT=$(docker compose exec -T \
  -e SHOP_NAME="$SHOP_NAME" -e SHOP_ADMIN_ID="$SHOP_ADMIN_ID" -e SHOP_BOT_TOKEN="$SHOP_BOT_TOKEN" \
  app php artisan bot:create-shop 2>&1) && SHOP_RC=0 || SHOP_RC=$?
if (( SHOP_RC == 0 )); then
  printf '%s\n' "$SHOP_OUT" | sed 's/^/  /'
  ok "shop ready"
elif [[ $SHOP_OUT == *"already has its shop"* ]]; then
  ok "this install already has its shop — kept as it is"
else
  printf '%s\n' "$SHOP_OUT" >&2
  die "could not create the shop — fix the above, then run: cd ${INSTALL_DIR} && docker compose exec app php artisan bot:create-shop"
fi

# ── 9b. the operator console ──────────────────────────────────────────
# Everything below this line is done from a terminal on this box, and every one of those jobs —
# status, logs, update, backup, restore, reclaiming disk — is a docker compose incantation the
# operator would otherwise have to remember. `jir` is the menu that fronts them.
step "Installing the jir command"
if bash scripts/jir.sh --install >/dev/null 2>&1; then
  ok "type 'jir' on this server to manage it"
else
  warn "could not install /usr/local/bin/jir — run it by path: bash ${INSTALL_DIR}/scripts/jir.sh"
fi

# ── 10. TLS verification ──────────────────────────────────────────────
if [[ $TLS_MODE == 1 ]]; then
  step "Obtaining the TLS certificate"
  say "Let's Encrypt validation over port 80 — usually a few seconds"
  for _ in $(seq 1 30); do
    if curl -fsS --max-time 5 "https://${DOMAIN}/up" >/dev/null 2>&1; then
      ok "HTTPS is live at https://${DOMAIN}"
      TLS_OK=1
      break
    fi
    sleep 3
  done
  if [[ -z ${TLS_OK:-} ]]; then
    warn "HTTPS is not answering yet. Almost always one of:"
    echo "     · ${DOMAIN} does not resolve to this server ($(curl -fsS --max-time 5 ifconfig.me 2>/dev/null || echo 'unknown IP'))"
    echo "     · port 80 is blocked upstream, so the ACME challenge cannot complete"
    echo "     watch it with: cd ${INSTALL_DIR} && docker compose logs -f app"
  fi
else
  step "Reverse proxy"
  echo "  Point your proxy at http://127.0.0.1:${HTTP_PORT} and terminate TLS for ${DOMAIN}."
  echo "  It must forward the Host header and set X-Forwarded-Proto: https, or generated"
  echo "  URLs (webhook, payment callbacks) will come out as http."
fi

# ── done ──────────────────────────────────────────────────────────────
CREDS="${INSTALL_DIR}/install-credentials.txt"
{
  echo "Jirjirak — installed $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo
  echo "Web panel : ${APP_URL}/admin"
  echo "  login   : ${ADMIN_EMAIL}"
  echo "  password: ${ADMIN_PASSWORD}"
  [[ -n ${BOT_USERNAME:-} ]] && echo "Bot       : https://t.me/${BOT_USERNAME}"
  echo
  if [[ -z ${KEPT_ENV:-} ]]; then
    echo "MySQL root password: ${DB_ROOT_PASSWORD}"
    echo "MySQL app password : ${DB_PASSWORD}"
    echo
  fi
  echo "Delete this file once you have stored these somewhere safe."
} >"$CREDS"
chmod 600 "$CREDS"

BOT_LINK=''
[[ -n ${BOT_USERNAME:-} ]] && BOT_LINK="https://t.me/${BOT_USERNAME}"

echo
echo "${GRN}${B}════════════════════════════════════════════════════════════════${R}"
echo "${GRN}${B}  Installed · نصب کامل شد${R}"
echo "${GRN}${B}════════════════════════════════════════════════════════════════${R}"
echo
echo "  ${B}Your bot · ربات شما${R}"
echo "    ${BOT_LINK:-open your bot in Telegram}   (send /start — you are the admin / شما مدیر هستید)"
echo
echo "  ${B}Web panel · پنل وب${R}"
echo "    ${APP_URL}/admin"
echo "    login    : ${ADMIN_EMAIL}"
echo "    password : ${ADMIN_PASSWORD}"
echo "    (also saved in ${CREDS} — delete it once stored / پس از ذخیره پاک کنید)"
echo
echo "  ${B}Manage the server · مدیریت سرور${R}"
echo "    ${B}jir${R}             menu: status, logs, backup, restore, update, domain"
echo "    ${B}jir update${R}      update to the latest version (a backup is taken first)"
echo "    ${B}jir backup${R}      back up the database now"
echo "    ${B}jir status${R}      is everything running?"
echo "    ${B}jir doctor${R}      the bot does not answer? run this"
echo
m "اگر ربات جواب نداد: ${B}jir doctor${R} را بزنید یا در پنل وب، «تنظیمات فروشگاه» → «بررسی سلامت ربات». برای عوض‌کردن دامنه فقط از ${B}jir${R} → ۱۳ استفاده کنید." \
  "Bot silent? Run 'jir doctor'. To change the domain later use 'jir' → 13 (never edit .env by hand)."
[[ -n ${TELEGRAM_PROXY} ]] || { (( TG_OK )) || echo "  ${YEL}Note${R}: this server could not reach Telegram. Set TELEGRAM_PROXY in ${INSTALL_DIR}/.env, then run: jir → 8 (Bots & webhooks) → 3."; }
echo

exit 0
