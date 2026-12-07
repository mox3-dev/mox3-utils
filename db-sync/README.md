# Database Sync Utility

Two ways to pull a remote MySQL database down to local (and, for Laravel, push it
to a remote target):

- **Laravel projects** — the `db:sync-production` Artisan command, shipped by the
  `mox3-dev/mox3-utils` Composer package.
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

## WordPress / non-Laravel: `sync-db.sh`

A framework-agnostic bash script driven by a `.db-sync.conf` file. See the script
header for configuration. (Note: `sync-db.sh` and `.db-sync.conf.example` are being
restored separately.)

## License

MIT
