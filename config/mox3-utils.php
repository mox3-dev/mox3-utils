<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Log-table trimming for db:sync-production --trim-logs
    |--------------------------------------------------------------------------
    |
    | The package supplies the *mechanism* for trimming large log tables to the
    | last N days at dump time; the consuming app supplies the *table → date
    | column* map here. With nothing configured (and no --trim-table), --trim-logs
    | is a no-op and the dump is byte-identical to a full dump.
    |
    | Resolution precedence (first match wins): CLI --trim-table qualified,
    | CLI --trim-table bare, config `qualified`, config `by_table`.
    |
    | Integer/decimal date columns are treated as Unix epoch seconds
    | automatically (the cutoff is wrapped in UNIX_TIMESTAMP()).
    |
    */

    'trim_tables' => [

        // Qualified `database.table => date column`. Only trims that exact schema.
        'qualified' => [
            // 'mortrac.logs_api_v3' => 'timestamp',
            // 'mortrac.user_time'   => 'login',
        ],

        // Bare `table => date column`. Applies in any source schema NOT listed in
        // `exclude_schemas` below — useful for per-tenant `log` tables whose
        // database names aren't known ahead of time.
        'by_table' => [
            // 'log'           => 'createdOn',
            // 'pulse_entries' => 'timestamp', // int epoch
        ],

        // Schemas where `by_table` matches are NOT applied (e.g. a warehouse
        // schema that happens to have a same-named table). Does not affect
        // `qualified` entries.
        'exclude_schemas' => [
            // 'pti_dw',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Hosts that count as local
    |--------------------------------------------------------------------------
    |
    | A default import erases the default connection's database, so it only runs
    | when that database is local: loopback, a socket, or a host listed here
    | (exact name, for example the Docker or Sail service 'mysql'). For Postgres
    | an entry also matches the address the target server answers on, so a Docker
    | Postgres server's address works too. Top-level key, shared by both drivers.
    | Never list a server that is not this machine. --force does not override this.
    |
    */

    'local_hosts' => [],

    /*
    |--------------------------------------------------------------------------
    | Connections --push-remote may erase
    |--------------------------------------------------------------------------
    |
    | Connection names allowed as --target-connection with --push-remote. Empty
    | turns --push-remote off. Never list production. The target database must
    | also be empty or hold the mox3_sync_target table (see db-sync/README.md).
    |
    */

    'push_remote_targets' => [],

    /*
    |--------------------------------------------------------------------------
    | Production connections
    |--------------------------------------------------------------------------
    |
    | --push-remote never erases anything on these connections' servers. List
    | every connection that reaches production under any name. 'production' and
    | 'prod' are always included.
    |
    */

    'production_connections' => ['production'],

    /*
    |--------------------------------------------------------------------------
    | Read-only source login
    |--------------------------------------------------------------------------
    |
    | true leaves events, routines and triggers out of the dump, so the source
    | login needs only SELECT and SHOW VIEW (EVENT and TRIGGER also allow
    | changes). The local copy then has no production triggers, routines or
    | events. The --read-only-source option turns it on for one run. A --backup
    | of the local target is always complete.
    |
    */

    'read_only_source' => false,

    /*
    |--------------------------------------------------------------------------
    | Postgres
    |--------------------------------------------------------------------------
    |
    | Only used when --source-connection is a pgsql connection. A published copy
    | of this file must contain this block for the env names below to apply.
    |
    | admin_username / admin_password: the local superuser that recreates the
    | database. Empty means the default connection's own login. Host and port
    | always come from the default connection.
    |
    | maintenance_database: where the admin connects to create and rename.
    |
    | bin_dir: folder with psql, pg_dump and pg_restore. Empty means search.
    |
    */

    'postgres' => [
        'admin_username' => env('DB_SYNC_ADMIN_USERNAME'),
        'admin_password' => env('DB_SYNC_ADMIN_PASSWORD'),
        'maintenance_database' => env('DB_SYNC_MAINTENANCE_DATABASE', 'postgres'),
        'bin_dir' => env('DB_SYNC_PG_BIN_DIR'),
    ],

];
