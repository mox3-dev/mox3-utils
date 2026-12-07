# wp mox3 pull

Replaces a local WordPress database with a copy of production. It never writes to
production: the only things it runs there are one read-only query and one or two
`wp db export` calls to stdout.

    wp mox3 pull               # asks before replacing anything
    wp mox3 pull --dump-only   # downloads and checks the dump, changes no database
    wp mox3 pull --replace=<local database>   # replaces it without asking

There is no push, and no option that skips a refusal.

`--replace` is for a session with no terminal. It skips the question and nothing else,
and only when it names the local database the pull would replace (`DB_NAME` in
`wp-config.php`). It has to be typed for each pull: a wp-cli config file cannot set it.

**Agents: this replaces the local database, with no undo once it succeeds. Use `--replace` only after Steve says yes to
that specific import. A yes to an earlier one does not count.**

## Set up this Mac, once

Use a second clone pinned to a release tag. Switching branches in a working clone
could break every `wp` call and the safety file.

    git clone --branch <release tag> git@github.com:mox3-dev/mox3-utils.git ~/.local/share/mox3-utils

Then in `~/.wp-cli/config.yml`:

    require:
      - /Users/<you>/.local/share/mox3-utils/wp-sync/command.php

To update: `git -C ~/.local/share/mox3-utils fetch --tags`, then `checkout <tag>`.

## Set up a site

In the site's local `wp-config.php`, after the `DB_*` and `WP_ENVIRONMENT_TYPE`
lines and above "That's all, stop editing". Keep it out of the client's repo.

```php
define( 'MOX3_SYNC', [
  'ssh'  => 'example',            // ssh host or alias, key login only
  'path' => 'sites/example',      // WordPress folder on the server
  'url'  => 'https://example.org',// production's home address
  'structure_only' => [ 'actionscheduler_logs' ], // tables copied without rows, no prefix
  'clear_options'  => [ 'wp_mail_smtp' ],         // deleted after the import, % is a wildcard
  'clear_usermeta' => [],
] );
require '/Users/<you>/.local/share/mox3-utils/wp-sync/safety.php';
```

Scheduled jobs, transients, sessions and application passwords are always cleared.
The local site has to load before its first pull.

## When it refuses

- The environment type is not `local`, or the database server is not on this Mac. An
  ssh tunnel does not count as local. The server must be MySQL, not MariaDB.
- The safety file is not active for WP-CLI and for web requests.
- Either side is a multisite or has WooCommerce.
- The server's address or table prefix is not the expected one.
- The local site has a persistent object cache.
- The dump is incomplete.

## The safety file

`safety.php` does nothing unless the environment type is `local`. There it blocks:

- `wp_mail()`, including a mail plugin's replacement of it
- WP-Cron, Action Scheduler, and the `wp` commands that run them
- the WordPress HTTP API, except to localhost, `.test` and `.localhost`
- cURL and SDKs built on it, through a proxy address where nothing listens

Plugin updates, reCAPTCHA and sign-in with outside services stop working locally. A
missing file under `/wp-content/uploads/` redirects to production.

It cannot block:

- JavaScript in your browser: analytics tags, embedded forms, chat widgets. Clear
  their settings with `clear_options`, and do not submit an embedded form.
- PHP's own `mail()`, direct sockets (a plugin with its own SMTP code, Redis, Elasticsearch, an outside database), PHP streams
  (`file_get_contents( 'https://...' )`), or cURL code that sets its own proxy
- programs a plugin starts, if they ignore proxy variables
- PHP files that run without loading `wp-config.php`

## Backups and recovery

Files are in `~/.local/share/mox3-wp-sync/<database>/`, readable only by you. They
hold real customer data.

**There is no undo for a successful pull.** Its backup is deleted once the new database
is verified; if that fails, a warning names the file to delete. If you may want the old database back, export it yourself first.

Any failure or Ctrl-C before that puts the old database back and keeps the backup. A
later success does not delete it. Each failure keeps its own backup and the two newest
others.

If the restore fails, or after a power cut or `kill -9`, the local database may be
incomplete. The backup it needs has a `.needed` file next to it and is never deleted:

    wp --path=<site> db reset --yes && wp --path=<site> db import - < <backup file>

Use `db import -`, with the dash. Once the site works again, delete the backup, its
`.needed` file and any `production-*` or `.partial` file left over.

`--dump-only` files stay until you delete them.

## Logins

Local logins become production's. To set a local password:

    wp user update <login> --user_pass=<password> --skip-email

## Tests

`vendor/bin/phpunit --testsuite WpSync` builds two WordPress sites on a throwaway
MySQL in a temp folder. It needs `mysqld`, `wp`, `expect` and a WordPress 7 archive in
wp-cli's cache, and skips without them.
