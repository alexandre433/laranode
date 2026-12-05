# Web shell (admin, off by default)

A terminal in the panel (`/admin/shell`), like the Proxmox Shell button. xterm.js in the browser, same-origin HTTP long-poll to the panel,
a detached bridge process per session that runs `ssh -tt` to the chosen machine over plain pipes (the pty is allocated on the remote side).

## Rules (each has a test in `tests/Feature/Shell/`)

- **Off by default.** `WEB_SHELL_ENABLED=false`; while off every `shell.*` route is 404 and the sidebar link is hidden.
- **Machines: allow-list in code.** `ShellNodes::ALLOWED = ['pve','laptop']`. The request only names a key. Anything else is refused where the
  ssh argv is built (and again in the bridge). The production box (DS) can never be reached: its address is refused even if env points a node at it,
  hosts must be loopback or tailnet (`100.64.0.0/10`, `fd7a:115c:a1e0::/48`, `*.ts.net`), and `WEB_SHELL_DENY_HOSTS` adds more.
- **Non-root, no free root.** The remote user is a normal user (`root`, uid-0 names and odd names are refused). No sudoers change is made:
  root steps ask for that user's sudo password in the terminal, every time. A panel login alone never gives root.
- **Who.** Admins only (`AdminMiddleware`), never while impersonating.
- **Re-auth.** Opening a shell needs the panel password re-entered within `WEB_SHELL_REAUTH_SECONDS` (60); one re-auth opens exactly one shell
  (HTTP 423 otherwise). Reauth attempts are throttled (6/min). There is no 2FA in the panel yet; this is the password re-check.
- **Tailnet only.** `WebShellGate` refuses a client address that is not loopback/tailnet. Behind `tailscale serve` or an SSH tunnel `REMOTE_ADDR`
  is the loopback proxy, so this only proves the panel is not exposed on a public address; the real boundary is the panel bound to loopback
  (`LARANODE_BIND=local`) and published only with `tailscale serve` (never Funnel). `WEB_SHELL_REQUIRE_TS_HEADER=true` additionally requires
  serve's `Tailscale-User-Login` header.
- **Timeouts live in the bridge**: idle (`WEB_SHELL_IDLE_SECONDS`, 300, no input), max (3600), orphan (browser stopped polling, 45 s).
- **Log.** Table `shell_sessions`: user, node, remote user, client ip, start, end, end reason. Never keystrokes or output. Input travels in POST
  bodies and a unix socket only (never a URL, never disk); terminal output sits in a 0600 file that is deleted when the session ends.
- **ssh hardening.** array argv, `-F /dev/null`, `IdentitiesOnly`, pinned `UserKnownHostsFile`, `StrictHostKeyChecking=yes`, no agent/X11/port forwards, key-only.

## Setup per host

`docs/web-shell/enable-on-host.sh <40-hex ref> <shell-user>` (root, once) updates the panel to the ref, creates a key for the panel web user in
`/etc/laranode/web-shell/`, pins the host key, adds the key to `<shell-user>`'s `authorized_keys` (from loopback only), sets `.env`, and runs
`tailscale serve`. Laptop (Windows): enable the OpenSSH Server optional feature, use a standard (non-administrator) Windows account and put the panel's public key in that user's `.ssh\authorized_keys` only
(never `administrators_authorized_keys`: that would give the panel an admin shell). Pin its host key into the known_hosts file under the
configured name: ssh connects to the checked IP with `HostKeyAlias=<configured host>`, so the entry must be keyed by that name. Then set
`WEB_SHELL_LAPTOP_HOST` (tailnet name), `WEB_SHELL_LAPTOP_USER`. The laptop sleeps: it is simply unreachable while asleep.

## Options not taken

- Websocket via Reverb: the Reverb host is baked at build time (`APP_URL` is 127.0.0.1); fails behind `tailscale serve`. Long-poll is same-origin.
- SSE: not proven to flush through Apache `proxy_fcgi`; the panel vhost template is on an exact-line allowlist.
- node-pty / ttyd / wetty sidecar: new native build and a second listening service on a machine whose installer refuses new surprises.
- Local pty (`script`/python): not needed, `ssh -tt` gets its pty on the remote side.
- Per-host agent with its own websocket (hub-and-spoke runner): bigger; ssh over the tailnet already exists on both machines.

## Known limits

- The bridge is a child of the php-fpm unit's cgroup: an fpm restart ends open shells (reason `orphan`/`error`).
- The panel web user can read the shell key (needed to log in): a panel RCE reaches the non-root shell user, but not root.
- Window resize is not forwarded (fixed size from the remote's defaults).
