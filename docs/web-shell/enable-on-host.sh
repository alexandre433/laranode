#!/usr/bin/env bash
# Laranode web shell: update the panel to a merged ref, provision the shell login, enable the feature,
# publish over `tailscale serve` (never Funnel). Run as root, ONCE, by the host owner:
#
#   sudo bash enable-on-host.sh <40-hex-commit-id> <shell-user>
#
# <shell-user> = the normal, NON-root login the web shell opens on this host. Root is refused.
# No passwordless sudo is added: root steps in the shell ask for that user's sudo password.
#
# Env (defaults in brackets):
#   RUNNER_IDLE_TIMEOUT [1800]  seconds to wait for the CI runner (Runner.Worker) to go idle; FAIL after
#   PANEL_PATH   [/home/laranode_ln/panel]   PANEL_USER [laranode_ln]
#   SERVE_PORT   [443]          tailscale serve https port     WEB_SHELL_ENABLE [1]
#   LOG          [<script dir>/run.log]
# Output ends with PASS/FAIL lines. Nothing here prints a secret.
set -uo pipefail

REF="${1:-}"; SHELL_USER="${2:-}"
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOG="${LOG:-$DIR/run.log}"
PANEL_PATH="${PANEL_PATH:-/home/laranode_ln/panel}"
PANEL_USER="${PANEL_USER:-laranode_ln}"
SERVE_PORT="${SERVE_PORT:-443}"
RUNNER_IDLE_TIMEOUT="${RUNNER_IDLE_TIMEOUT:-1800}"
WEB_SHELL_ENABLE="${WEB_SHELL_ENABLE:-1}"
CFG=/etc/laranode/web-shell
FAILS=0

exec > >(tee -a "$LOG") 2>&1
echo "== web shell enable $(date -u +%FT%TZ) ref=${REF:0:12} user=${SHELL_USER}"

pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; FAILS=$((FAILS+1)); }
die()  { fail "$*"; echo "RESULT: FAIL (stopped)"; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root (sudo bash $0 <ref> <user>)"
[[ "$REF" =~ ^[0-9a-f]{40}$ ]] || die "arg 1 must be the full 40-hex commit id of the merged ref"
[[ "$SHELL_USER" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || die "arg 2 must be a valid login name"
[ "$SHELL_USER" != root ] && [ "$(id -u "$SHELL_USER" 2>/dev/null || echo 0)" -ne 0 ] || die "shell user must be a normal non-root user that exists"
[ -d "$PANEL_PATH/.git" ] || die "no panel checkout at $PANEL_PATH"
command -v tailscale >/dev/null || die "tailscale not installed"
tailscale status >/dev/null 2>&1 || die "tailscale is not up (run: tailscale up)"
DNS="$(tailscale status --json 2>/dev/null | sed -n 's/.*"DNSName": *"\([^"]*\)".*/\1/p' | head -1 | sed 's/\.$//')"
[ -n "$DNS" ] || die "tailscale has no DNS name: enable MagicDNS"
tailscale status --json 2>/dev/null | tr -d ' \n' | grep -q '"CertDomains":\["' || die "tailscale HTTPS certificates are not enabled for the tailnet (admin console > DNS > HTTPS)"
pass "preconditions (tailscale up, https certs on, host $DNS)"

# --- 1. wait for the CI runner to be idle (the earlier run waited on a busy runner) -----------
waited=0
while pgrep -f 'Runner.Worker' >/dev/null 2>&1; do
  [ "$waited" -ge "$RUNNER_IDLE_TIMEOUT" ] && die "CI runner still busy after ${RUNNER_IDLE_TIMEOUT}s (Runner.Worker running); retry later"
  [ $((waited % 60)) -eq 0 ] && echo "waiting for runner idle (${waited}s)..."
  sleep 10; waited=$((waited+10))
done
pass "runner idle (waited ${waited}s)"

# --- 2. check out the merged ref as the panel user (installer needs checkout AT the ref, clean) --
runuser -u "$PANEL_USER" -- git -C "$PANEL_PATH" fetch --quiet origin 2>&1 || die "git fetch failed as $PANEL_USER"
runuser -u "$PANEL_USER" -- git -C "$PANEL_PATH" cat-file -e "${REF}^{commit}" 2>/dev/null || die "commit ${REF:0:12} not found after fetch (is it merged and pushed?)"
runuser -u "$PANEL_USER" -- git -C "$PANEL_PATH" checkout --quiet --detach "$REF" 2>&1 || die "git checkout $REF failed (dirty tree?)"
pass "checkout at ${REF:0:12}"

# --- 3. run the installer at that ref -----------------------------------------------------------
env LARANODE_UNATTENDED=1 LARANODE_DB_ENGINE=pgsql LARANODE_BIND=local LARANODE_HTTP_PORT=80 \
    LARANODE_DATA_DIR=/srv/hdd/laranode LARANODE_APP_URL=http://127.0.0.1 LARANODE_REF="$REF" \
    bash "$PANEL_PATH/laranode-scripts/bin/laranode-installer.sh" || die "installer failed (see $LOG)"
pass "installer finished"

# --- 4. provision the shell login (key for the web user, pinned host key, authorized_keys) ----
WEB_USER="$(ps -o user= -C php-fpm8.4 2>/dev/null | grep -v '^root$' | sort -u | head -1)"
[ -n "$WEB_USER" ] || WEB_USER="$(grep -E '^LARANODE_WEB_USER=' /etc/laranode/host.conf 2>/dev/null | cut -d= -f2)"
[ -n "$WEB_USER" ] && id "$WEB_USER" >/dev/null 2>&1 || die "cannot find the panel web user (php-fpm8.4 pool owner)"
install -d -m 0750 -o root -g "$WEB_USER" "$CFG"
if [ ! -f "$CFG/id_ed25519" ]; then
  ssh-keygen -q -t ed25519 -N '' -C "laranode-web-shell@$(hostname -s)" -f "$CFG/id_ed25519" || die "ssh-keygen failed"
fi
chown root:"$WEB_USER" "$CFG/id_ed25519" "$CFG/id_ed25519.pub"; chmod 0640 "$CFG/id_ed25519"; chmod 0644 "$CFG/id_ed25519.pub"
# pin this host's own ed25519 host key (read from disk, no network)
HK="/etc/ssh/ssh_host_ed25519_key.pub"
[ -r "$HK" ] || die "$HK missing (sshd without an ed25519 host key)"
{ printf '127.0.0.1 '; cut -d' ' -f1,2 "$HK"; printf '[127.0.0.1]:22 '; cut -d' ' -f1,2 "$HK"; } > "$CFG/known_hosts"
chown root:"$WEB_USER" "$CFG/known_hosts"; chmod 0640 "$CFG/known_hosts"
SHOME="$(getent passwd "$SHELL_USER" | cut -d: -f6)"
install -d -m 0700 -o "$SHELL_USER" -g "$(id -gn "$SHELL_USER")" "$SHOME/.ssh"
AK="$SHOME/.ssh/authorized_keys"; touch "$AK"; chown "$SHELL_USER" "$AK"; chmod 0600 "$AK"
PUB="$(cut -d' ' -f1,2 "$CFG/id_ed25519.pub")"
if ! grep -qF "$PUB" "$AK"; then
  echo "from=\"127.0.0.1,::1\",no-port-forwarding,no-agent-forwarding,no-X11-forwarding $PUB laranode-web-shell" >> "$AK"
fi
pass "shell login provisioned (key for $WEB_USER, pinned host key, authorized_keys for $SHELL_USER from loopback only; no sudo change)"

# --- 5. enable in the panel .env (as the panel user) --------------------------------------------
ENVF="$PANEL_PATH/.env"
set_env() { # set_env KEY VALUE (run as panel user; value is never a secret)
  runuser -u "$PANEL_USER" -- bash -c '
    f="$1"; k="$2"; v="$3"; t="$(mktemp "$f.XXXXXX")"
    grep -v "^${k}=" "$f" > "$t"; printf "%s=%s\n" "$k" "$v" >> "$t"
    cat "$t" > "$f"; rm -f "$t"' _ "$ENVF" "$1" "$2"
}
set_env WEB_SHELL_PVE_USER "$SHELL_USER"
set_env WEB_SHELL_SSH_KEY "$CFG/id_ed25519"
set_env WEB_SHELL_KNOWN_HOSTS "$CFG/known_hosts"
if [ "$WEB_SHELL_ENABLE" = 1 ]; then set_env WEB_SHELL_ENABLED true; else set_env WEB_SHELL_ENABLED false; fi
runuser -u "$PANEL_USER" -- php8.4 "$PANEL_PATH/artisan" config:clear >/dev/null 2>&1
pass "panel .env set (WEB_SHELL_ENABLED=$([ "$WEB_SHELL_ENABLE" = 1 ] && echo true || echo false))"

# --- 6. panel must be loopback-only before it is published; then tailscale serve (never Funnel) ----
if ss -ltnH 2>/dev/null | awk '{print $4}' | grep -E ':80$' | grep -vE '^(127\.0\.0\.1|\[::1\]):80$' | grep -q .; then
  fail "panel port 80 is listening on a non-loopback address: web shell stays unpublished (reinstall with LARANODE_BIND=local)"
else
  pass "panel bound to loopback only"
  tailscale serve --bg --https="$SERVE_PORT" http://127.0.0.1:80 || fail "tailscale serve failed"
  if tailscale funnel status 2>&1 | grep -qiE 'funnel on|https://.*\(Funnel'; then
    fail "Funnel is on: turn it off (tailscale funnel reset)"
  else
    pass "no Funnel (tailnet only)"
  fi
fi

# --- 7. result ---------------------------------------------------------------------------------
GOT="$(runuser -u "$PANEL_USER" -- git -C "$PANEL_PATH" rev-parse HEAD)"
[ "$GOT" = "$REF" ] && pass "installed git ref $GOT" || fail "installed git ref $GOT is not $REF"
URL="https://${DNS}$([ "$SERVE_PORT" = 443 ] || echo ":$SERVE_PORT")/admin/shell"
code="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:80/admin/shell || true)"
[ "$code" = 302 ] || [ "$code" = 200 ] && pass "panel answers /admin/shell (HTTP $code; 302 = login first)" || fail "panel /admin/shell answered HTTP $code"
echo "Open (tailnet only): $URL"
tailscale serve status 2>&1 | head -8
if [ "$FAILS" -eq 0 ]; then echo "RESULT: PASS ref=$GOT"; else echo "RESULT: FAIL ($FAILS check(s) failed, see above)"; exit 1; fi
