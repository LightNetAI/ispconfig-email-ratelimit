# email_ratelimit — per-mailbox rate limiting for ISPConfig 3.3 + Rspamd

Rate limit **incoming and outgoing** mail per mailbox, per domain, server-wide, and
per external address or domain — with a GUI in the ISPConfig panel.

ISPConfig has no native mail rate limiting. This extension adds it as a proper
ISPConfig extension, replicating the feature set described in
[schaal-it's "Rate limit for incoming and outgoing mails"](https://schaal-it.dev/en/blog/rate-limit-for-incoming-and-outgoing-mails/)
as a self-contained addon.

* Targets **ISPConfig 3.3+** with `content_filter = rspamd` and Redis (the standard
  3.3 mail stack — nothing extra to install).
* **No core ISPConfig file is modified.** It uses the extension framework, the
  documented plugin events, the theme template override search path, and Rspamd's
  official `rspamd.local.lua` entry point. `git diff` of the panel stays empty,
  and ISPConfig updates do not clobber it.

---

## What it does

| Direction | Meaning |
|-----------|---------|
| **Outgoing** | messages sent **by** an authenticated mailbox (SASL user). This is the limit that stops a compromised account from blasting spam. |
| **Incoming** | messages delivered **to** a mailbox (per recipient). |

Limits are set in four places, each overriding the one above:

1. **Server wide** — `System > Server Config > Mail`, two independent switches
   *Ratelimit outgoing* and *Ratelimit incoming*, each with its own
   *Ratelimit Mails Out/In* and *Ratelimit Interval Out/In*. These are the
   defaults a domain inherits.
2. **Per domain** — `Mail > Domain` → *Ratelimit* panel: *Global Limits* (use the
   server values), *Unlimited* or *Custom Limits* for this domain only.
3. **Per mailbox** — `Mail > Email Mailbox` → *Ratelimit* panel: *Use Domain
   Limits* (default), *Unlimited* or *Custom Limits*.
4. **Explicit external limits** — `Mail > Ratelimit` (a domain like `@example.com`
   or a single address like `user@example.com`, direction *Incoming*, *Outgoing*
   or *In and Out*)

### Behaviour

* **Per recipient counting** — a message to 3 recipients counts as 3 for incoming.
* **Per-window counters** — every limit owns a fixed window (1 minute … 1 day).
  Keys embed the interval and the window number (`erl:<interval>:<window>:…`), so
  a new window starts empty with no cron job; the TTL only cleans up stale keys.
* **Only accepted mail counts** — the counter is checked and incremented
  atomically, so a rejected message never consumes quota. A message with several
  recipients can still spend quota for the recipients checked before the one that
  tripped the limit.
* **Soft reject (4xx), never a hard bounce** — the sending server queues and
  retries; nothing is lost.
* **Fail open** — if Redis is unreachable, mail is allowed. A counter outage
  never blocks mail.
* **Unlimited is the default** — nothing is limited until you enable it and set
  a limit greater than zero. A per-domain or per-mailbox limit is enforced even
  when the server-wide default for that direction is `0`.
* **External rules match the remote party** — *Incoming* is matched against the
  envelope sender, *Outgoing* against a destination recipient.
* **Unauthenticated mail is not counted** against outgoing limits (no SASL user
  → no outgoing bucket).

### Scope and limitations

* **External rules are administrator-only.** `Mail > Ratelimit` is server wide, so
  the page and its menu entry are restricted to admin accounts; a reseller cannot
  throttle another tenant's mail. Per-domain and per-mailbox limits remain
  available to resellers for their own domains.
* **Locally injected mail is not covered.** Outgoing limits key on the SASL user,
  so mail sent through `sendmail`, PHP `mail()` or a cron script is not counted.
  That closes the compromised-mailbox path, not the compromised-website path.
* **Incoming limits count spam too.** The limit caps everything delivered to a
  mailbox; it does not filter. Set it generously or leave it at `0`.
* **Single Redis only** (not Redis Cluster — the check script needs its key and
  TTL in one hash slot).

---

## Requirements

* ISPConfig **3.3+** (tested against 3.3.2p1)
* Rspamd as the Postfix content filter (`System > Server Config > Mail > Content Filter = Rspamd`)
* Redis (already required by Rspamd in a standard ISPConfig 3.3 setup)
* The installer adds a guarded two-line `dofile()` block to
  `/etc/rspamd/rspamd.local.lua` — the generated configuration **and** the
  enforcement module. Both files must exist: Rspamd aborts its config load on a
  `dofile()` of a missing path.
* Postfix wired to Rspamd as a milter — this is what ISPConfig does for rspamd,
  and it is what makes the SASL user visible to Rspamd:
  `smtpd_milters = inet:localhost:11332`, `milter_mail_macros = ... {auth_authen}`

Single Redis only (not Redis Cluster — the atomic check script needs both keys in
one hash slot).

## Install

```bash
# 1. place the extension in the extension directory
cp -a email_ratelimit /usr/local/ispconfig/extensions/

# 2. deploy it
cd /usr/local/ispconfig/extensions/email_ratelimit
php install/deploy.php install
```

> **Why not `ispc extension install`?** That command resolves the extension name
> against the online ISPConfig extension repository and only installs published
> extensions. `deploy.php` drives the same installer class and SQL files
> locally, which is the supported path for a privately built extension.

`install` performs, in order:

1. adds the `erl_*` columns to `server`, `mail_domain`, `mail_user`
2. deploys the files (see `install/file.list`) and creates the two `plugin.d`
   directories and two theme template directories that do not exist in a stock install
3. creates (and verifies) the `email_ratelimit` table in the master database;
   the installer exits non-zero if any SQL statement fails
4. appends the guarded `dofile()` block for the configuration *and* the module
   to `/etc/rspamd/rspamd.local.lua`, keeping a `.email_ratelimit.bak` copy of your file
5. generates `/etc/rspamd/email_ratelimit.conf.lua`, deploys
   `/etc/rspamd/email_ratelimit.lua` and reloads Rspamd

Then, in the panel:

* `System > Server Config > Mail` → **Ratelimit**: tick it, set *Ratelimit Mails Out*
  and the interval. Leave *Ratelimit Mails In* at `0` to leave receiving unlimited.
* optionally set per-domain and per-mailbox limits.
* optionally add external limits under `Mail > Ratelimit`.

### Staged rollout (recommended)

Rate limiting can surprise you if a limit is too low, so start by watching:

```bash
# see the config the panel generated
cat /etc/rspamd/email_ratelimit.conf.lua

# watch the counters live
redis-cli --scan --pattern 'erl:*'
redis-cli --scan --pattern 'erl:*' | xargs -r -n1 redis-cli get

# watch decisions
tail -f /var/log/rspamd/rspamd.log | grep erl
```

`erl ok ...` is an accepted, counted message. `erl DEFER ...` is a soft reject
that hit the limit.

## Updating

```bash
cd /usr/local/ispconfig/extensions/email_ratelimit
php install/deploy.php update
```

Updates are idempotent. If a file this extension owns has been changed by
something else, the previous content is kept as `<file>.email_ratelimit.bak`.

The panel reads `plugin.d` once per login session, so **log out of the panel and
back in** after installing or updating. Until you do, the Ratelimit panel is
missing (or shows empty fields) in an already open session even though the files
on disk are correct.

## Disable / uninstall

```bash
php install/deploy.php disable     # stop enforcing, keep everything in place
php install/deploy.php uninstall   # remove files, columns and the table
```

`uninstall` removes: the deployed files, the symlinks, the `erl_*` columns, the
`email_ratelimit` table, the generated Rspamd files and the `rspamd.local.lua`
include line. It **never touches core files** — the language and template
overrides are all new files of its own.

Two details that matter if you had customised a template before installing: a
file that was shadow-copied to `<file>.email_ratelimit.bak` is **restored**, not
deleted, and Rspamd is reloaded immediately so an uninstall actually stops
enforcement (a delayed reload would never be drained by a CLI run).

Redis counters are left behind (harmless, they expire); clear them with:

```bash
redis-cli --scan --pattern 'erl:*' | xargs -r redis-cli del
```

### If the install fails part way

An install can stop between adding columns and writing the Rspamd
configuration, or the extension's own PHP can be the broken part. `uninstall`
is written to survive that, but it still needs the ISPConfig bootstrap and a
working database. `install/rescue.php` needs neither — only PHP and root:

```bash
php install/rescue.php          # preview, changes nothing
php install/rescue.php --yes    # apply
```

It removes the `rspamd.local.lua` block first and aborts without deleting
anything if that fails (deleting the files while Rspamd still `dofile()`s them
would stop Rspamd from starting). Then it deletes the generated files, removes
the deployed files — restoring any `.email_ratelimit.bak` — drops the `erl_*`
columns and the table when the database is reachable, and reloads Rspamd.

It also works when the extension directory is half-extracted: if
`install/file.list` is missing it falls back to a built-in list of the files it
deploys. `--no-db` and `--no-reload` skip the last two steps. Exit code is `0`
only when everything succeeded, and it is safe to run twice.

## Seeing who hit a limit

```bash
php install/report.php            # configuration, last 20 hits, live counters
php install/report.php --hits 100 # more history
```

or straight from the sources:

* `grep 'erl DEFER' /var/log/rspamd/rspamd.log | tail -20` — one line per soft
  reject, with the counter and the limit that was hit.
* `redis-cli --scan --pattern 'erl:*'` then `redis-cli GET <key>` — messages
  counted in the current window. The window number is part of the key, so a new
  window starts empty; the TTL is only cleanup.
* `tail -f /var/log/rspamd/rspamd.log | grep erl` — watch hits live.

Only accepted mail is counted, so the message that trips the limit is not added
and the log shows the same number on both sides of the slash (`2/2`). The
`erl DEFER` lines age out with the rspamd log rotation.

## Troubleshooting

| Symptom | Check |
|---------|-------|
| Nothing is limited | *Ratelimit outgoing* / *Ratelimit incoming* in `System > Server Config > Mail` must be **on** for the direction you care about, and the matching limit must be **> 0** (or a per-domain/mailbox/external rule must exist). Then check both `dofile()` lines are in `/etc/rspamd/rspamd.local.lua` and `cat /etc/rspamd/email_ratelimit.conf.lua` shows `enabled = true`. |
| No `erl ok` / `erl DEFER` lines in the log at all | The module is not loaded. `grep email_ratelimit /etc/rspamd/rspamd.local.lua` must show two `dofile()` lines; `rspamadm configtest` must be clean. Re-run `php install/deploy.php update`. |
| `redis error … allowing mail` on every message | Rspamd cannot run the check script. Verify Redis is reachable and that the module deployed by `update` is the current one (`erl ok` lines should appear within one message). |
| Config on disk is stale | The cron job (`100-email_ratelimit.inc.php`, every 10 min) repairs a config that drifted while the server process was down. `/var/log/ispconfig/ispconfig.log` shows `email_ratelimit: configuration regenerated`. |
| Outgoing limit never triggers | Rspamd must see the SASL user. Confirm the milter macros include `{auth_authen}` (see Requirements) — without it every message looks unauthenticated and outgoing limits are skipped. |
| Incoming limit triggers on spam | Expected. An incoming limit caps everything delivered to a mailbox, it does not filter spam. Set it generously or leave it at `0`. |
| `ALTER command denied to user 'ispconfig'` during install | The app DB user is restricted to DML on this server. Install retries the DDL through a MySQL superuser client and logs `added column … (via root client)`. The fallback tries, in order: root over the local socket, the client's own defaults, the credentials ISPConfig stores in `server/lib/mysql_clientdb.conf`, a root password from the config/`ERL_MYSQL_ROOT_PASSWORD`/`--root-password`, `/etc/mysql/debian.cnf`, `/root/.my.cnf`. Grant it once as root to skip all of that: `GRANT ALTER, CREATE, DROP, INDEX ON \`dbispconfig\`.* TO 'ispconfig'@'localhost'; FLUSH PRIVILEGES;` |
| `root client: ERROR 1045 (28000): Access denied for user 'root'@'localhost' (using password: NO)` | MySQL root on this host has a password (it is not unix_socket auth). Since v1.0.8 the installer reads it from `/usr/local/ispconfig/server/lib/mysql_clientdb.conf`; if that file is missing, run `php install/deploy.php install --root-password='<mysql root password>'` (or export `ERL_MYSQL_ROOT_PASSWORD`), or grant the DDL rights to the panel user as shown in the row above. `--root-user=NAME` works too, e.g. for a dedicated admin account. |
| Everything is allowed (fail open) | Redis is unreachable. `redis-cli ping`. This is deliberate — mail is never blocked by a counter outage. |
| Panel shows no Ratelimit panel | The theme template override or the `plugin.d` file did not deploy. Re-run `php install/deploy.php update` and check `/usr/local/ispconfig/interface/web/mail/lib/plugin.d/`. If you use a theme other than `default`, copy the three files from `themes/default/templates/{mail,admin}/` into your theme's `templates/` directory. |
| Ratelimit block is there but the button and fields are empty | The session was opened before the plugin files were deployed (the panel caches plugins at login) or the page was opened in the wrong module context. Log out of the panel and back in, then open the form through the menu (`Mail > Domain`, not a bookmark). |
| `ERROR: no file list at /usr/local/ispconfig/extensions/email_ratelimit/install/file.list` | The extension lives in a folder with a different name (e.g. `email-rate-limit`). Since v1.0.9 the installer uses the folder it runs from, not the core convention. Update `install/installer.php` and `install/deploy.php`, then re-run; the database changes it already made are idempotent. |
| The Mail tab is blank / labels and dropdowns have no text | The tab template comes from the extension, but its field definitions come from `interface/web/admin/lib/plugin.d/email_ratelimit_server.inc.php`. If that file is missing or is an old copy (class name ending in `_plugin`), the placeholders render empty. Re-run `php install/deploy.php install` with the current tree, then **log out and back in**. |
| An old `.email_ratelimit.bak` keeps coming back | Before v1.1.0 the installer could back up the extension's own files, and `uninstall`/`rescue` would restore that stale copy (breaking the panel). v1.1.0 deletes such backups during install/update and `rescue` no longer restores them. |
| A setting saved in the panel has no effect | Server wide values live in the `[mail]` section of the server config INI (`SELECT config FROM server`), not in SQL columns. Check `erl_out_enabled=y` / `erl_in_enabled=y` there and that `cat /etc/rspamd/email_ratelimit.conf.lua` shows `enabled = true` after the next server run. `update` migrates the old single `erl_enabled` switch to the two new ones. |

## How it works

```
ISPConfig panel                    Server process                  Rspamd
───────────────                    ──────────────                  ──────
server_config / mail_domain /      email_ratelimit_plugin.inc.php
mail_user forms
  │ on_after_formdef injects         │ on server_*/mail_*_* events
  │ the erl_* fields                 │
  │                                  ▼
  │ core tform saves the tab fields   │ resolves effective limits
  │ (the erl_* columns)              │
  ├─ Mail > Ratelimit CRUD ────────► │ renders ERL_CONFIG Lua table
    (own table, datalog hook)        │ writes /etc/rspamd/*.conf.lua
                                     ▼
                              rspamd.local.lua ──dofile──► email_ratelimit.lua
                                                            │ prefilter ERL_CHECK
                                                            ▼
                                              atomic check+incr against Redis
                                              soft reject (4xx) when over limit
```

Limits are stored in columns on the **core** `server`, `mail_domain` and
`mail_user` tables, because ISPConfig already replicates those to every mail
server — so a multiserver setup needs nothing extra to propagate them.

The extension's own `email_ratelimit` table (the *Mail > Ratelimit* external
limits) is created by `install_master.sql` and therefore only exists in the
**master** database. On a slave it is read through `$app->dbmaster`, and
`install/master_grants.list` declares the `SELECT` right the slave's
`ispcsrv<id>` MySQL user needs on it. Note: on ISPConfig 3.3.1 nothing reads that
file — it targets a newer extension framework. On a multi-server setup, grant the
right manually (`GRANT SELECT ON db.email_ratelimit TO 'ispcsrv<id>'@'…'`), or
`deploy.php` runs as root on the master and the table simply is not replicated.

`install/file.list` is the file manifest. Note that ISPConfig's
`extension_installer` has `enable_files()`/`disable_files()` methods but nothing
in the core calls them, so the manifest is applied by this extension's own
`install()`/`uninstall()`.

## Layout

```
install/
  installer.php              install/update/enable/disable/uninstall + file deployment
  deploy.php                 CLI entry point (run from the extension directory)
  file.list                  file manifest: <action>:<source>:<target>
  install_master.sql         the email_ratelimit table
  uninstall_master.sql
  master_grants.list

server/
  lua/email_ratelimit.lua                        enforcement module (rspamd prefilter)
  lib/classes/email_ratelimit_sync.inc.php       effective-limit resolution + config generation
  lib/classes/cron.d/100-email_ratelimit.inc.php safety-net repair job
  plugins-available/email_ratelimit_plugin.inc.php  regenerates config on changes
  mods-available/email_ratelimit_module.inc.php     hooks the extension's table

interface/web/
  mail/email_ratelimit_{list,edit,del}.php       Mail > Ratelimit CRUD
  mail/form/email_ratelimit.tform.php
  mail/list/email_ratelimit.list.php
  mail/lib/menu.d/email_ratelimit.menu.php       menu entry
  mail/lib/plugin.d/email_ratelimit_{domain,user}.inc.php    form fields + persistence
  admin/lib/plugin.d/email_ratelimit_server.inc.php
  themes/default/templates/mail/*.htm            template overrides (domain + mailbox)
  themes/default/templates/admin/*.htm           template override (server config)
```

## Development

The enforcement module is plain Lua (Lua 5.1 / LuaJIT, as embedded by Rspamd) and
is covered by a dependency-free harness with an Rspamd API stub, so it can be
tested without a mail server:

```bash
for c in global_out override_only override_in extern_out extern_out_dedupe \
         extern_in soft_reject no_check_when_unlimited disabled; do
  lua5.1 tests/ratelimit_spec.lua "$c" server/lua/email_ratelimit.lua || exit 1
done

php tests/test_installer_php.php   # SQL loader, rspamd.local.lua block, idempotency
php tests/test_rescue_php.php      # standalone cleanup: restore, abort path, dry run
```

The Lua tests pin the behaviour that matters: the Redis call shape (`keys` vs
`args`), one script registration, per-mailbox overrides with the global default
off, per-window keys and TTLs, external rules matching the remote party,
de-duplication per message, soft reject, and the idle/disabled paths.

When changing `server/lua/email_ratelimit.lua`, re-run `php install/deploy.php update`
so the deployed copy is refreshed — the sync class installs it to
`/etc/rspamd/email_ratelimit.lua`.
