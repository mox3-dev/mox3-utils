# Database Sync Utility

Two ways to pull a remote database down to local (and, for Laravel with MySQL, push
it to a remote target):

- **Laravel projects** — the `db:sync-production` Artisan command, shipped by the
  `mox3-dev/mox3-utils` Composer package. It works with MySQL and with Postgres (see
  "Postgres" below). The rest of the Laravel section describes MySQL.
- **WordPress / non-Laravel projects** — the `sync-db.sh` bash script (config-file driven).

## Laravel: `db:sync-production` (Composer package)

### Install (per project, one-time)

Add the repository and require the package:

```jsonc
// composer.json
"repositories": [
    { "type": "vcs", "url": "git@github.com:mox3-dev/mox3-utils.git" }
]
```

```bash
composer require mox3-dev/mox3-utils
```

The command auto-registers via Laravel package discovery — no `config/app.php` edit needed.

### Configure the source (and optional target) connection

Add a `production` connection in `config/database.php` (and a `staging` one if you
will use `--push-remote`), then set the connection + access details in `.env`.

```php
'production' => [
    'driver' => 'mysql',
    'host' => env('PRODUCTION_DB_HOST', '127.0.0.1'),
    'port' => env('PRODUCTION_DB_PORT', '3306'),
    'database' => env('PRODUCTION_DB_DATABASE'),
    'username' => env('PRODUCTION_DB_USERNAME'),
    'password' => env('PRODUCTION_DB_PASSWORD'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
],
```

### Access modes (per connection, via `.env`)

`<CONN>_ACCESS` chooses how the connection is reached (`<CONN>` is the connection
name upper-cased with `-` → `_`, e.g. `production` → `PRODUCTION`).

**Cloudways / Forge (`ssh` — run mysqldump on the remote host):**
```env
PRODUCTION_ACCESS=ssh
PRODUCTION_SSH=forge@your-server-ip
PRODUCTION_DB_DATABASE=your_db
PRODUCTION_DB_USERNAME=your_db_user
PRODUCTION_DB_PASSWORD=your_db_pass
```

**Tunnel (`tunnel` — auto-open an SSH tunnel, e.g. mortrack):**
```env
PRODUCTION_ACCESS=tunnel
PRODUCTION_TUNNEL_SSH=bastion-user@ec2-host
PRODUCTION_TUNNEL_REMOTE=db.internal:3306
PRODUCTION_TUNNEL_LOCAL_PORT=13306
PRODUCTION_DB_DATABASE=your_db
PRODUCTION_DB_USERNAME=your_db_user
PRODUCTION_DB_PASSWORD=your_db_pass
```

**Direct (`direct` — default; local mysqldump straight at host/port):**
```env
PRODUCTION_ACCESS=direct
PRODUCTION_DB_HOST=127.0.0.1
PRODUCTION_DB_PORT=3306
```

### Usage

```bash
# Mode 1 — just save a dump file (storage/app/exports/*.sql.gz)
php artisan db:sync-production --dump-only

# Mode 2 — dump remote → drop/recreate LOCAL → import (the default)
php artisan db:sync-production
php artisan db:sync-production --backup      # back up local first
php artisan db:sync-production --data-only   # skip table structure
php artisan db:sync-production --force        # skip the confirmation

# Mode 3 — dump remote → drop/recreate a REMOTE target → import
# (the target must be listed in mox3-utils.push_remote_targets)
php artisan db:sync-production --push-remote --target-connection=staging --force

# Multiple databases in one run (repeatable or comma-separated).
# Each target takes the source name unless you map it with source:target.
php artisan db:sync-production --databases=app,billing
php artisan db:sync-production --databases=prod_app:local_app --databases=prod_logs:local_logs

# Legacy schemas whose FKs reference non-unique columns (rejected by MySQL 8.4+/9.x)
php artisan db:sync-production --strip-foreign-keys

# Trim big log tables to the last N days instead of dumping them in full
php artisan db:sync-production --trim-logs                       # last 30 days (default)
php artisan db:sync-production --trim-logs --log-days=7          # last 7 days
php artisan db:sync-production --trim-logs --trim-table=logs_api_v3:timestamp
```

Note: the `--target-connection` for `--push-remote` must use `direct` or `tunnel`
access — `ssh`-access targets are rejected (a secure remote import cannot keep
credentials off the command line over ssh-exec). Use `tunnel` access to reach a
remote target's database.

Options: `--source-connection=` (default `production`), `--target-connection=`,
`--dump-only`, `--push-remote`, `--keep-dump`, `--backup`, `--data-only`,
`--databases=*` (repeatable/comma-separated; `db` or `source:target`),
`--strip-foreign-keys`, `--trim-logs`, `--log-days=` (default `30`),
`--trim-table=*` (repeatable; `table:column` or `db.table:column`),
`--read-only-source`, `--force`.

With `--databases`, every DB is synced independently: one dump file each, a
failure on one does not abort the rest, and a per-database result table is
printed at the end (the command exits non-zero if any database failed). DEFINER
clauses are always stripped on import; `--strip-foreign-keys` additionally drops
`CONSTRAINT … FOREIGN KEY` DDL for targets on MySQL 8.4+/9.x that reject legacy
foreign keys referencing non-unique columns.

### Read-only source login (`--read-only-source`)

By default the dump also carries routines, triggers and events, which need the
`EVENT` and `TRIGGER` privileges. Both also allow changes, so a login that must be
read-only should not have them. `--read-only-source` (or `'read_only_source' => true`
in `config/mox3-utils.php`, to set it once per project) leaves events, routines and
triggers out of the dump on every pass, including the `--trim-logs` append passes,
over direct, tunnel and ssh access. With it off, the dump commands are unchanged.

The login needs only this (the dump already uses `--single-transaction` and
`--no-tablespaces`, so no `LOCK TABLES`, `PROCESS`, `RELOAD` or `FLUSH_TABLES`):

```sql
GRANT SELECT, SHOW VIEW ON `app_db`.* TO 'dump_ro'@'%';
```

The local copy then has no production triggers, routines or events. `--backup` of
the local target is not affected and stays complete.

### Trimming large log tables (`--trim-logs`)

Some legacy schemas are dominated by dead log tables whose full dump is
impractical (hundreds of GB). `--trim-logs` dumps those tables filtered to the
last `--log-days` days (default `30`) while every other table dumps in full. It is
a read-only, dump-side filter — the source is never modified. Off by default; with
no configuration it is a no-op and the dump is identical to a full dump.

Mechanically it is a two-pass dump into one gzip file: pass 1 dumps the whole DB
with `--ignore-table` for each trimmed table; pass 2 appends each trimmed table
with a `--where` date filter. Integer/decimal date columns are treated as Unix
epoch seconds automatically. Introspection (to discover tables and column types)
runs over whichever access mode the source uses — `direct`, `tunnel`, **and**
`ssh` (the metadata queries run over the same SSH channel as the dump).

**The package does not hardcode which tables to trim — the consuming app supplies
the map.** Publish and edit the config:

```bash
php artisan vendor:publish --tag=mox3-utils-config
```

```php
// config/mox3-utils.php
'trim_tables' => [
    // Qualified `database.table => date column` — only trims that exact schema.
    'qualified' => [
        'mortrac.logs_api_v3' => 'timestamp',
        'mortrac.user_time'   => 'login',
    ],
    // Bare `table => date column` — applies in any source schema not excluded
    // below (handy for per-tenant `log` tables with unknown database names).
    'by_table' => [
        'log'           => 'createdOn',
        'pulse_entries' => 'timestamp', // int epoch
    ],
    // Schemas where `by_table` matches are skipped (does not affect `qualified`).
    'exclude_schemas' => ['pti_dw'],
],
```

Resolution precedence (first match wins): CLI `--trim-table` qualified → CLI
`--trim-table` bare → config `qualified` → config `by_table`. `--trim-table` is
repeatable and takes `table:column` or `db.table:column`.

Note: the main pass and each appended table are separate `mysqldump` invocations,
so each gets its own `--single-transaction` snapshot — a trimmed dump is not a
single point-in-time image across all tables (fine for append-only log tables,
which is what trimming targets).

**Missing-column policy:** under `--trim-logs`, if a matched table's configured
date column does not exist in that schema, an *explicit* match (a `qualified`
entry or a `--trim-table`) is a hard error (fix the config), while a *bare-name*
(`by_table`) match is treated as a coincidental name collision — it warns
(`⚠ <table>: configured trim column … not found — dumping in FULL`) and dumps that
one table in full.

### Safety

- Credentials for local `mysqldump`/`mysql` go through a temporary 0600
  `--defaults-extra-file`, never on the command line. The `ssh` path sends the
  remote script over SSH stdin, so no password appears in any process list.
- The command never runs in a production app (`APP_ENV` of `production` or `prod`),
  `--dump-only` included. Nothing overrides this, `--env` and `--force` included.
- The default import only erases a local database: the default connection must use
  `direct` access and a loopback or socket host, or a host listed in
  `mox3-utils.local_hosts`. `--force` does not override this.
- The default import also refuses, before the dump and again before the drop, when a
  tunnel or proxy (ssh, cloud-sql-proxy, kubectl and the like) is listening on the
  target's port. Close it, or use another port for local MySQL. Docker, OrbStack, Lima
  and Colima ports are fine. A `local_hosts` name is checked when it leads to this
  machine. It also asks the source and each production connection that is remote
  whether the target is their server, and refuses if so, whatever the database names.
- `--push-remote` is off unless the target connection is listed in
  `mox3-utils.push_remote_targets`. It also requires `--force`, and everything in
  "What `--push-remote` refuses" below.
- It refuses to overwrite a database it is dumping. All `--databases` pairs are
  checked before the first one runs. When a target has the same database name as a
  source, a local source is asked too, like the remote ones above: it asks both servers, before any dump, whether they are the same one
  (a named lock held on the target and looked up from the source). If they cannot
  answer, a local import continues with a warning. A push has stricter checks.
- It refuses a tunnel whose `TUNNEL_LOCAL_PORT` is also the other connection's local
  port, because the target could then be the source's server.

```php
// config/mox3-utils.php
'local_hosts' => ['mysql'],              // Docker or Sail service names
'push_remote_targets' => ['staging'],    // connections --push-remote may erase
```

### What `--push-remote` refuses

All of this runs before the first dump or drop. `--force` does not override it.

- **A production connection as the target.** Connections named `production` or
  `prod` (any case), and every name in `mox3-utils.production_connections`, can
  never be a target, even if listed in `push_remote_targets`.
- **Any database on a protected server.** The target may not be on the same server
  as the source or any production connection, whatever the database names. The
  settings are compared first, then each MySQL server is asked live (over its own
  tunnel or ssh). If one cannot answer, the push is refused, so production must be
  reachable during a push. A staging database on the production server cannot be a
  push target.
- **A target that does not say it may be erased.** Each target database must be
  missing, be empty, or hold a table named `mox3_sync_target`.
- **A tunnel whose local port is already in use.** Close the tunnel that has it.

```php
// config/mox3-utils.php: every connection that reaches production, under any name
'production_connections' => ['production', 'production_readonly'],
```

**One-time step per target database.** The first push into a database that has data
is refused and prints the SQL to run there:

```sql
CREATE TABLE `staging_app`.`mox3_sync_target` (id TINYINT PRIMARY KEY);
```

**Run it only on a database that is safe to erase, and never on production.** Check
which server you are on first (`SELECT @@hostname;`). Each push puts the table back,
so it is needed once. The table is never in a dump or a `--backup` file, and the push
warns if the source has it.

These checks lower the risk. The guarantee is production credentials that cannot
write: give every production connection a login with only `SELECT` and `SHOW VIEW`
(see `--read-only-source` above), and use a login for the target that does not exist
on production.

### Upgrading to 0.4.4

Only `--push-remote` changes. Projects that use it: list every production connection
in `production_connections`, then do the one-time step above for each target database.
A published config without the key gets the default.

### Upgrading to 0.4.2

Importing production into MySQL on `127.0.0.1` or `localhost` needs no change. A
published `config/mox3-utils.php` without the new keys gets the safe defaults (both
lists empty). Add the keys to it, or publish it first, if the project:

- **uses a Docker or Sail database host** (`DB_HOST=mysql`): add the host to
  `local_hosts`.
- **uses `--push-remote`**: add each target connection's name to
  `push_remote_targets`.
- **runs the command with `APP_ENV=production`** (a server-side `--dump-only`, for
  example): that no longer works. Run it from a development machine.

Run `php artisan config:clear` if the config is cached.

### Verification checklist

- `--dump-only` produces a non-empty `.sql.gz` in `storage/app/exports/`.
- Local import round-trips: source and local base-table counts match.
- `--push-remote` without `--force` (or without `--target-connection`) refuses.
- While a dump runs, `ps aux | grep mysqldump` shows no password.
- `tunnel` access opens the tunnel, dumps, then leaves no lingering `ssh -L` process.
- `--trim-logs` prints a `trimming <table> (last N days)` line per trimmed table and
  a `Log tables: trimmed to last N days` summary row; the resulting dump imports and
  the trimmed tables hold only rows within the window.

## Postgres

`db:sync-production` also syncs Postgres. The driver of the `--source-connection`
(`production` by default) decides which path runs. The Postgres path only ever
imports into the local default connection.

### Install

Released as v0.5.0:

```bash
composer require mox3-dev/mox3-utils:^0.5
```

Needs Postgres 14 or newer.

### Configure

```php
// config/database.php
'production' => [
    'driver' => 'pgsql',
    'host' => env('PRODUCTION_DB_HOST', '127.0.0.1'),
    'port' => env('PRODUCTION_DB_PORT', '5432'),
    'database' => env('PRODUCTION_DB_DATABASE'),
    'username' => env('PRODUCTION_DB_USERNAME'),
    'password' => env('PRODUCTION_DB_PASSWORD'),
    'sslmode' => env('PRODUCTION_DB_SSLMODE', 'prefer'),
],
```

The default connection (`DB_CONNECTION`) must be a `pgsql` connection too. Run
`php artisan config:clear` if the config is cached; the command refuses to run
otherwise.

### Access modes

Same `<CONN>_ACCESS` switch as MySQL. Use the direct host of the database, never a
connection pooler (the sync needs a read-only session, which a pooler may not give).

**ssh, Postgres on the server's own 127.0.0.1 (the usual production setup):**
```env
PRODUCTION_ACCESS=ssh
PRODUCTION_SSH=forge@your-server-ip
PRODUCTION_DB_HOST=127.0.0.1
PRODUCTION_DB_DATABASE=your_db
PRODUCTION_DB_USERNAME=your_db_user
PRODUCTION_DB_PASSWORD=your_db_pass
```
The server needs `psql`, `pg_dump`, `bash` and `base64`. Everything, the password
included, goes over ssh stdin; nothing is on a command line.

**tunnel:**
```env
PRODUCTION_ACCESS=tunnel
PRODUCTION_TUNNEL_SSH=bastion-user@host
PRODUCTION_TUNNEL_REMOTE=db.internal:5432
PRODUCTION_TUNNEL_LOCAL_PORT=15432
```

**direct (default):** local `pg_dump` straight at host and port.

### Production login

Create a login that can read everything and change nothing:

```sql
CREATE ROLE dump_ro LOGIN BYPASSRLS PASSWORD '...';
GRANT pg_read_all_data TO dump_ro;
```

`pg_read_all_data` does not bypass row level security, and `BYPASSRLS` is not
inherited through role membership, so the login needs the attribute itself.
Granting it takes a superuser. Without it, a table with row level security would
dump only the rows the login can see, so the sync refuses before dumping (`--dump-only`
too) and names the tables. A superuser login, or the owner of the tables (not
enough where `FORCE ROW LEVEL SECURITY` is set), also works.

### Local setup

The import needs a local superuser to create, rename and drop databases. Set it in
`.env`; it falls back to the default connection's own login:

```env
DB_SYNC_ADMIN_USERNAME=postgres
DB_SYNC_ADMIN_PASSWORD=secret
DB_SYNC_MAINTENANCE_DATABASE=postgres
DB_SYNC_PG_BIN_DIR=/opt/homebrew/opt/postgresql@18/bin
```

These map to `mox3-utils.postgres.admin_username`, `admin_password`,
`maintenance_database` (default `postgres`) and `bin_dir` (default: search the
PATH and the usual install folders). Host and port are always the default
connection's. A published `config/mox3-utils.php` must contain the `postgres` block
for the env names to apply; copy it from the package config.

The roles the source database uses (owners, grantees, policy roles) must exist
locally. If they do not, the command refuses and prints the `CREATE ROLE` SQL. Run
it as a local superuser, set passwords, and sync again.

A Docker or Sail Postgres server counts as local only if its host name or the
address it answers on is listed in the top-level `mox3-utils.local_hosts` (not under
`postgres`). Loopback and sockets are always local.

### What it checks

Before it touches anything it checks: the app is not in production; the default
connection is a local server reached directly; target and source are not the same
cluster (compared by system identifier, so a source at 127.0.0.1 over ssh is fine
even when the local server has the same host, port and database name); the target
is not `postgres`, `template0`, `template1` or the maintenance database; versions;
the source login can read every table, sequence and large object, and row level
security hides nothing from it; the local roles and extensions exist; the local
database has no prepared transactions, logical slots or subscriptions. Warnings:
role attribute or membership differences, foreign servers (the local copy could
reach what they point to, production included) and `pg_cron` (the local copy could
run the jobs).

### How the swap works

The dump goes to `storage/app/exports/<db>_<date>.dump` (custom format, mode 0600),
is read back whole to prove it is complete, and is restored with `pg_restore` into a
new database `mox3sync_<id>_new` on the local server. The restored copy is then
compared with what the source listed (schemas, tables, functions, grants, policies,
triggers, constraints, extensions) and the app login must be able to connect to
it. Only then do two renames in one transaction put it in place of the live
database, and the old one is dropped. If anything fails before the swap, the live
database is untouched and the staging copy is dropped. The dump is deleted after a
successful import unless `--keep-dump`. During the swap both copies exist, so the
local disk needs about twice the database size. Sessions connected to the local
database are ended right before the swap (the confirmation lists them); if some
keep reconnecting and the swap cannot get the lock, nothing changes.

### Options

| Option | Postgres |
| --- | --- |
| `--source-connection=` | works; default `production` |
| `--dump-only` | works; writes the `.dump` file and keeps it |
| `--backup` | works; backs up the local database first (needs a superuser) |
| `--keep-dump` | works |
| `--data-only` | `--dump-only` only; a data-only file cannot rebuild a database |
| `--force` | works; skips the question, never the safety checks |
| `--target-connection=` | refused; the target is always `database.default` |
| `--push-remote` | refused |
| `--databases=` | refused |
| `--strip-foreign-keys` | refused; a MySQL-only workaround |
| `--trim-logs`, `--trim-table=`, `--log-days=` | refused; pg_dump has no row filter |
| `--read-only-source` | refused; the source session is always read-only |

`read_only_source` in the config is ignored for Postgres. `trim_tables` and
`push_remote_targets` do not apply.

### Versions and limits

- Source major version must be the local major or older. The local `psql`,
  `pg_dump` and `pg_restore` must be the local server's major version. Over ssh, the
  server's `pg_dump` must be between the source's version and the local one.
- A second local Postgres made by a physical backup of production has production's
  system identifier and is refused as the same cluster.
- Never forward a local port or socket to another server and use it as the default
  connection. Before connecting, and again right before the swap, the import refuses
  if a known tunnel or proxy (ssh, cloud-sql-proxy, kubectl and the like) is listening
  on the target's port. For a TCP target on this machine it
  needs `lsof` for that, and refuses if `lsof` is missing or fails. It also
  refuses the source's own cluster and a server whose address is not local. It cannot
  see a forwarded socket, another user's tunnel, or a forwarder it does not know.
- A materialized view whose owner is subject to row level security fails the
  restore. The live database is untouched; fix the owner or the view on the source.
- Tablespaces are not restored. Foreign servers and `pg_cron` jobs come along and
  only warn.
- Tested on Postgres 18 only.

### End-to-end tests

The default `phpunit` run skips the E2E suite. It starts throwaway clusters with
`initdb` in a temp directory (127.0.0.1 only, deleted afterward) and never connects
to an existing server. It needs the Postgres 14+ binaries on the PATH
(`initdb`, `postgres`, `pg_ctl`, `psql`, `pg_dump`, `pg_restore`), or
`MOX3_PG_BIN=/path/to/bin`:

```bash
MOX3_PG_E2E=1 vendor/bin/phpunit tests/E2E
```

## WordPress / non-Laravel: `sync-db.sh`

A framework-agnostic bash script driven by a `.db-sync.conf` file. See the script
header for configuration. (Note: `sync-db.sh` and `.db-sync.conf.example` are being
restored separately.)

## License

MIT
