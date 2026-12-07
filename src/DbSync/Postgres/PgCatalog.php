<?php

namespace Mox3\Utils\DbSync\Postgres;

/**
 * Catalog queries. Each returns exactly one JSON value, runs on Postgres 14 to 18 with
 * search_path = pg_catalog, and needs no more than a plain login.
 *
 * Columns that only some versions have are read as to_jsonb(row) ->> 'column'.
 */
final class PgCatalog
{
    /** A text literal. As text, not unknown: a name comparison would cut an unknown literal to 63 bytes. */
    public static function literal(string $value): string
    {
        self::refuseNul($value);

        // E'' means the same with standard_conforming_strings on or off.
        return "E'".strtr($value, ['\\' => '\\\\', "'" => "''"])."'::text";
    }

    public static function ident(string $name): string
    {
        self::refuseNul($name);
        if ($name === '') {
            throw new \InvalidArgumentException('A Postgres name cannot be empty.');
        }

        return '"'.str_replace('"', '""', $name).'"';
    }

    public static function decode(string $output): mixed
    {
        if (trim($output) === '') {
            throw new \RuntimeException('The Postgres query returned nothing.');
        }

        try {
            return json_decode($output, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new \RuntimeException('The Postgres query returned something other than JSON ('.$e->getMessage().'). Over ssh, check that the remote shell startup files print nothing.');
        }
    }

    /** Kept apart from the facts: some servers do not let a login run it. */
    public static function systemId(): string
    {
        return "SELECT to_jsonb(system_identifier::text) FROM pg_control_system();\n";
    }

    /** Everything about the source except its system identifier and inventory. */
    public static function sourceFacts(): string
    {
        $objects = self::objectCtes();

        $required = self::names(<<<'SQL'
            SELECT rolname FROM pg_roles WHERE rolname !~ '^pg_' AND oid IN (
                SELECT s.refobjid FROM pg_shdepend s
                WHERE s.dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
                  AND s.refclassid = 'pg_authid'::regclass
                  AND s.deptype IN ('o', 'a', 'r')
                  AND s.classid <> 'pg_extension'::regclass
                  AND NOT EXISTS (SELECT 1 FROM ext WHERE ext.classid = s.classid AND ext.objid = s.objid)
                  AND NOT EXISTS (
                      SELECT 1 FROM pg_class c
                      WHERE s.classid = 'pg_class'::regclass AND c.oid = s.objid AND c.relpersistence = 't')
                -- pg_shdepend leaves out the bootstrap superuser, so also look directly.
                UNION SELECT owner FROM obj
                UNION SELECT x FROM obj, aclexplode(obj.acl) a, unnest(ARRAY[a.grantee, a.grantor]) x
                UNION SELECT x FROM obj
                    JOIN pg_attribute t ON t.attrelid = obj.objid AND obj.classid = 'pg_class'::regclass,
                    aclexplode(t.attacl) a, unnest(ARRAY[a.grantee, a.grantor]) x
                UNION SELECT x FROM obj
                    JOIN pg_policy p ON p.polrelid = obj.objid AND obj.classid = 'pg_class'::regclass,
                    unnest(p.polroles) x
                UNION SELECT lomowner FROM pg_largeobject_metadata
                UNION SELECT umuser FROM pg_user_mappings
                -- pg_dump does write grants on extension members that the extension did not make itself.
                UNION SELECT a.grantee FROM (
                        SELECT 'pg_class'::regclass::oid, oid, 0, relowner, relacl FROM pg_class
                        UNION ALL SELECT 'pg_class'::regclass, c.oid, t.attnum, c.relowner, t.attacl
                            FROM pg_class c JOIN pg_attribute t ON t.attrelid = c.oid
                        UNION ALL SELECT 'pg_proc'::regclass, oid, 0, proowner, proacl FROM pg_proc
                        UNION ALL SELECT 'pg_type'::regclass, oid, 0, typowner, typacl FROM pg_type
                        UNION ALL SELECT 'pg_namespace'::regclass, oid, 0, nspowner, nspacl FROM pg_namespace
                    ) m (classid, objid, subid, owner, acl)
                    JOIN ext ON ext.classid = m.classid AND ext.objid = m.objid,
                    aclexplode(m.acl) a
                    WHERE a.grantee <> m.owner AND NOT EXISTS (
                        SELECT 1 FROM pg_init_privs i, aclexplode(i.initprivs) b
                        WHERE i.classoid = m.classid AND i.objoid = m.objid AND i.objsubid = m.subid
                          AND b.grantee = a.grantee AND b.privilege_type = a.privilege_type)
            )
            SQL);

        $databaseRoles = self::names(<<<'SQL'
            SELECT r.rolname FROM pg_roles r, pg_database d
            WHERE d.datname = current_database() AND r.rolname !~ '^pg_' AND (
                r.oid = d.datdba
                OR r.oid IN (SELECT a.grantee FROM aclexplode(d.datacl) a)
                OR r.oid IN (SELECT s.setrole FROM pg_db_role_setting s WHERE s.setdatabase = d.oid))
            SQL);

        $schemas = self::names("SELECT DISTINCT format('%I', nspname) FROM dumped WHERE NOT has_schema_privilege(nsoid, 'USAGE')");
        $tables = self::names("SELECT format('%I.%I', nspname, relname) FROM dumped WHERE relkind <> 'S' AND NOT has_table_privilege(oid, 'SELECT')");
        // CASE, because AND does not promise to check relkind first and a table is an error here.
        $sequences = self::names("SELECT format('%I.%I', nspname, relname) FROM dumped WHERE CASE WHEN relkind = 'S' THEN NOT has_sequence_privilege(oid, 'SELECT') ELSE false END");
        $rls = self::names("SELECT format('%I.%I', nspname, relname) FROM dumped WHERE relkind <> 'S' AND row_security_active(oid)");
        $extensions = self::names("SELECT extname FROM pg_extension WHERE extname <> 'plpgsql'");
        $servers = self::names('SELECT srvname FROM pg_foreign_server');
        $roles = self::roles("WHERE r.rolname !~ '^pg_'");
        $memberships = self::memberships();
        $database = self::database('d.datname = current_database()');

        return <<<SQL
            WITH {$objects},
            dumped AS (
                SELECT c.oid, c.relkind, c.relname, n.oid AS nsoid, n.nspname
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE c.relkind IN ('r', 'p', 'S')
                  AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  AND (NOT EXISTS (SELECT 1 FROM ext WHERE ext.classid = 'pg_class'::regclass AND ext.objid = c.oid)
                       OR c.oid IN (SELECT unnest(extconfig) FROM pg_extension))
            ),
            me AS (SELECT * FROM pg_roles WHERE rolname = current_user)
            SELECT jsonb_build_object(
                'major', current_setting('server_version_num')::int / 10000,
                'user', current_user,
                'superuser', (SELECT rolsuper FROM me),
                'bypassrls', (SELECT rolbypassrls FROM me),
                'read_only', current_setting('default_transaction_read_only') = 'on',
                'has_public', EXISTS (SELECT 1 FROM pg_namespace WHERE nspname = 'public'),
                'required_roles', {$required},
                'database_roles', {$databaseRoles},
                'roles', {$roles},
                'memberships', {$memberships},
                'database', {$database},
                'unreadable', jsonb_build_object(
                    'schemas', {$schemas},
                    'tables', {$tables},
                    'sequences', {$sequences},
                    'large_objects', (
                        SELECT count(*) FROM pg_largeobject_metadata l
                        WHERE NOT (SELECT rolsuper FROM me)
                          AND current_setting('lo_compat_privileges') <> 'on'
                          AND NOT pg_has_role(l.lomowner, 'USAGE')
                          AND NOT EXISTS (
                              SELECT 1 FROM aclexplode(l.lomacl) a
                              WHERE a.privilege_type = 'SELECT'
                                AND CASE WHEN a.grantee = 0 THEN true ELSE pg_has_role(a.grantee, 'USAGE') END))
                ),
                'rls_tables', {$rls},
                'extensions', {$extensions},
                'foreign_servers', {$servers},
                'pg_cron', EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'pg_cron')
            );

            SQL;
    }

    /** Everything about the local server except its system identifier. Run in the maintenance database. */
    public static function localFacts(string $database): string
    {
        $name = self::literal($database);
        $roles = self::roles('');
        $memberships = self::memberships();
        $facts = self::database("d.datname = {$name}");
        $extensions = self::names('SELECT name FROM pg_available_extensions');
        $prepared = self::names("SELECT gid FROM pg_prepared_xacts WHERE database = {$name}");
        $slots = self::names("SELECT slot_name FROM pg_replication_slots WHERE database = {$name}");
        $subscriptions = self::names("SELECT s.subname FROM pg_subscription s JOIN pg_database d ON d.oid = s.subdbid WHERE d.datname = {$name}");
        $leftovers = self::names("SELECT datname FROM pg_database WHERE datname LIKE 'mox3sync\\_%'");

        return <<<SQL
            SELECT jsonb_build_object(
                'major', current_setting('server_version_num')::int / 10000,
                'user', current_user,
                'superuser', (SELECT rolsuper FROM pg_roles WHERE rolname = current_user),
                'server_addr', host(inet_server_addr()),
                'roles', {$roles},
                'memberships', {$memberships},
                'available_extensions', {$extensions},
                'database', {$facts},
                'prepared_transactions', {$prepared},
                'logical_slots', {$slots},
                'subscriptions', {$subscriptions},
                'connections', coalesce((
                    SELECT jsonb_agg(jsonb_build_object(
                        'pid', a.pid, 'user', a.usename, 'application', a.application_name, 'client', host(a.client_addr)
                    ) ORDER BY a.pid)
                    FROM pg_stat_activity a
                    WHERE a.datname = {$name} AND a.pid <> pg_backend_pid()
                ), '[]'::jsonb),
                'leftovers', {$leftovers}
            );

            SQL;
    }

    /**
     * Sorted list of strings describing the structure, owners and grants of the current database,
     * the same on both sides after a faithful restore.
     *
     * @param  bool  $ignoreMaintain  when the source is older than 17, which has no MAINTAIN privilege
     */
    public static function inventory(bool $ignoreMaintain = false): string
    {
        $objects = self::objectCtes();
        $maintain = $ignoreMaintain ? "AND a.privilege_type <> 'MAINTAIN'" : '';
        $grantee = "CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END";
        $priv = "a.privilege_type || CASE WHEN a.is_grantable THEN ' WITH GRANT OPTION' ELSE '' END";

        // Restoring can move casts and parentheses around in an expression (IN lists on varchar do), so
        // policies are compared without them.
        $expr = static fn (string $column): string => "coalesce(regexp_replace(regexp_replace(pg_get_expr(p.{$column}, p.polrelid),"
            .' \'::(?:"[^"]*"|[a-z0-9_. ])+(?:\([0-9, ]+\))?(?:\[\])*\', \'\', \'g\'), \'[()[:space:]]\', \'\', \'g\'), \'\')';
        $using = $expr('polqual');
        $check = $expr('polwithcheck');

        $list = self::names(<<<SQL
            SELECT type || ' ' || identity || ' owner ' || quote_ident(pg_get_userbyid(owner)) FROM named
            UNION
            SELECT type || ' ' || identity || ' grant ' || {$priv} || ' to ' || {$grantee}
            FROM named, aclexplode(coalesce(acl, acldefault(acltype::"char", owner))) a
            WHERE acltype IS NOT NULL AND a.grantee <> owner {$maintain}
            UNION
            SELECT type || ' ' || identity || ' column ' || quote_ident(t.attname) || ' grant ' || {$priv} || ' to ' || {$grantee}
            FROM named JOIN pg_attribute t ON t.attrelid = objid AND t.attnum > 0 AND NOT t.attisdropped, aclexplode(t.attacl) a
            WHERE classid = 'pg_class'::regclass AND a.grantee <> owner
            UNION
            SELECT type || ' ' || identity || ' row security ' || c.relrowsecurity::text || ', forced ' || c.relforcerowsecurity::text
            FROM named JOIN pg_class c ON c.oid = objid
            WHERE classid = 'pg_class'::regclass AND c.relkind IN ('r', 'p')
            UNION
            SELECT 'policy ' || quote_ident(p.polname) || ' on ' || identity || ' ' || p.polcmd::text
                || CASE WHEN p.polpermissive THEN ' permissive' ELSE ' restrictive' END
                || ' to ' || (SELECT string_agg(CASE WHEN x = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(x)) END, ', '
                                                ORDER BY CASE WHEN x = 0 THEN '' ELSE pg_get_userbyid(x)::text END COLLATE "C")
                              FROM unnest(p.polroles) x)
                || ' using ' || {$using} || ' check ' || {$check}
            FROM named JOIN pg_policy p ON p.polrelid = objid
            WHERE classid = 'pg_class'::regclass
            UNION
            SELECT 'index ' || quote_ident(c.relname) || ' on ' || identity
            FROM named JOIN pg_index i ON i.indrelid = objid JOIN pg_class c ON c.oid = i.indexrelid
            WHERE classid = 'pg_class'::regclass
            UNION
            SELECT 'trigger ' || quote_ident(t.tgname) || ' on ' || identity
            FROM named JOIN pg_trigger t ON t.tgrelid = objid
            WHERE classid = 'pg_class'::regclass AND NOT t.tgisinternal AND t.tgparentid = 0
            UNION
            SELECT 'constraint ' || quote_ident(k.conname) || ' ' || k.contype::text || ' on ' || identity
            FROM named JOIN pg_constraint k
              ON (classid = 'pg_class'::regclass AND k.conrelid = objid) OR (classid = 'pg_type'::regclass AND k.contypid = objid)
            WHERE k.contype <> 'n' AND k.conparentid = 0
            UNION
            SELECT 'extension ' || quote_ident(extname) FROM pg_extension
            SQL);

        return <<<SQL
            WITH {$objects},
            named AS MATERIALIZED (
                SELECT obj.*, i.type, i.identity
                FROM obj, pg_identify_object(obj.classid, obj.objid, 0) i
                WHERE i.identity IS NOT NULL
            )
            SELECT {$list};

            SQL;
    }

    /**
     * ext: members of extensions. obj: every object pg_dump restores with an owner, outside system
     * schemas and extensions (large objects aside, there can be millions). acltype is acldefault()'s
     * object type, null where there is nothing to grant.
     */
    private static function objectCtes(): string
    {
        $plain = '';
        foreach ([
            'pg_proc' => ['proowner', 'pronamespace', 'proacl', "'f'"],
            'pg_operator' => ['oprowner', 'oprnamespace', 'NULL', 'NULL'],
            'pg_opclass' => ['opcowner', 'opcnamespace', 'NULL', 'NULL'],
            'pg_opfamily' => ['opfowner', 'opfnamespace', 'NULL', 'NULL'],
            'pg_collation' => ['collowner', 'collnamespace', 'NULL', 'NULL'],
            'pg_conversion' => ['conowner', 'connamespace', 'NULL', 'NULL'],
            'pg_ts_config' => ['cfgowner', 'cfgnamespace', 'NULL', 'NULL'],
            'pg_ts_dict' => ['dictowner', 'dictnamespace', 'NULL', 'NULL'],
            'pg_statistic_ext' => ['stxowner', 'stxnamespace', 'NULL', 'NULL'],
            'pg_language' => ['lanowner', null, 'lanacl', "'l'"],
            'pg_foreign_data_wrapper' => ['fdwowner', null, 'fdwacl', "'F'"],
            'pg_foreign_server' => ['srvowner', null, 'srvacl', "'S'"],
            'pg_publication' => ['pubowner', null, 'NULL', 'NULL'],
            'pg_event_trigger' => ['evtowner', null, 'NULL', 'NULL'],
        ] as $catalog => [$owner, $namespace, $acl, $type]) {
            // 16384 is the first object id that is not built in.
            $where = $namespace === null ? 'o.oid >= 16384' : "o.{$namespace} IN (SELECT oid FROM ns)";
            $plain .= "    UNION ALL SELECT '{$catalog}'::regclass, o.oid, {$owner}, {$acl}, {$type} FROM {$catalog} o WHERE {$where}\n";
        }

        return <<<SQL
            ext AS MATERIALIZED (SELECT DISTINCT classid, objid FROM pg_depend WHERE deptype = 'e'),
            ns AS MATERIALIZED (SELECT oid, nspowner, nspacl FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'),
            every (classid, objid, owner, acl, acltype) AS (
                SELECT 'pg_namespace'::regclass::oid, oid, nspowner, nspacl, 'n'::text FROM ns
                UNION ALL SELECT 'pg_class'::regclass, oid, relowner, relacl, CASE relkind WHEN 'S' THEN 's' ELSE 'r' END
                    FROM pg_class WHERE relnamespace IN (SELECT oid FROM ns) AND relkind IN ('r', 'p', 'v', 'm', 'S', 'f', 'c')
                -- Not the types Postgres makes by itself: row, array and multirange types.
                UNION ALL SELECT 'pg_type'::regclass, t.oid, t.typowner, t.typacl, 'T'
                    FROM pg_type t
                    WHERE t.typnamespace IN (SELECT oid FROM ns) AND t.typtype <> 'm'
                      AND (t.typrelid = 0 OR EXISTS (SELECT 1 FROM pg_class c WHERE c.oid = t.typrelid AND c.relkind = 'c'))
                      AND NOT EXISTS (SELECT 1 FROM pg_type e WHERE e.typarray = t.oid)
            {$plain}
                UNION ALL SELECT 'pg_default_acl'::regclass, d.oid, d.defaclrole, d.defaclacl,
                    CASE d.defaclobjtype WHEN 'S' THEN 's' ELSE d.defaclobjtype::text END FROM pg_default_acl d
            ),
            obj AS MATERIALIZED (
                SELECT * FROM every WHERE NOT EXISTS (
                    SELECT 1 FROM ext WHERE ext.classid = every.classid AND ext.objid = every.objid)
            )
            SQL;
    }

    /** One pg_database row as JSON, or JSON null. */
    private static function database(string $where): string
    {
        return <<<SQL
            coalesce((
                SELECT jsonb_build_object(
                    'name', d.datname,
                    'oid', d.oid::bigint,
                    'owner', pg_get_userbyid(d.datdba),
                    'connection_limit', d.datconnlimit,
                    'encoding', pg_encoding_to_char(d.encoding),
                    'collate', d.datcollate,
                    'ctype', d.datctype,
                    'locale_provider', coalesce(to_jsonb(d) ->> 'datlocprovider', 'c'),
                    'locale', coalesce(to_jsonb(d) ->> 'datlocale', to_jsonb(d) ->> 'daticulocale'),
                    'icu_rules', to_jsonb(d) ->> 'daticurules',
                    'acl', CASE WHEN d.datacl IS NOT NULL THEN coalesce((
                        SELECT jsonb_agg(jsonb_build_object(
                            'grantee', CASE WHEN a.grantee = 0 THEN NULL ELSE pg_get_userbyid(a.grantee) END,
                            'grantor', pg_get_userbyid(a.grantor),
                            'privilege', a.privilege_type,
                            'grantable', a.is_grantable))
                        FROM aclexplode(d.datacl) a), '[]'::jsonb) END,
                    'settings', coalesce((
                        SELECT jsonb_agg(jsonb_build_object(
                            'role', CASE WHEN s.setrole = 0 THEN NULL ELSE pg_get_userbyid(s.setrole) END,
                            'config', to_jsonb(s.setconfig)) ORDER BY s.setrole)
                        FROM pg_db_role_setting s WHERE s.setdatabase = d.oid), '[]'::jsonb))
                FROM pg_database d WHERE {$where}
            ), 'null'::jsonb)
            SQL;
    }

    /** Role name => attributes. */
    private static function roles(string $where): string
    {
        return <<<SQL
            (SELECT jsonb_object_agg(r.rolname, jsonb_build_object(
                'login', r.rolcanlogin,
                'superuser', r.rolsuper,
                'bypassrls', r.rolbypassrls,
                'createrole', r.rolcreaterole,
                'createdb', r.rolcreatedb,
                'inherit', r.rolinherit,
                'search_path', (SELECT substr(c, length('search_path=') + 1) FROM unnest(r.rolconfig) c WHERE c LIKE 'search\\_path=%')
            )) FROM pg_roles r {$where})
            SQL;
    }

    /**
     * [role, member] pairs whose member is not a built-in role. Postgres 16 gives the creator of a role
     * a membership with neither INHERIT nor SET, which carries no rights, so those are left out.
     */
    private static function memberships(): string
    {
        return <<<'SQL'
            coalesce((
                SELECT jsonb_agg(DISTINCT jsonb_build_array(pg_get_userbyid(m.roleid), pg_get_userbyid(m.member)))
                FROM pg_auth_members m
                WHERE pg_get_userbyid(m.member) !~ '^pg_'
                  AND (coalesce((to_jsonb(m) ->> 'inherit_option')::boolean, true)
                       OR coalesce((to_jsonb(m) ->> 'set_option')::boolean, true))
            ), '[]'::jsonb)
            SQL;
    }

    /** JSON list of the one text column of a query, sorted bytewise. */
    private static function names(string $select): string
    {
        return "coalesce((SELECT jsonb_agg(x::text ORDER BY x::text COLLATE \"C\") FROM ({$select}) q (x)), '[]'::jsonb)";
    }

    private static function refuseNul(string $value): void
    {
        if (str_contains($value, "\0")) {
            throw new \InvalidArgumentException('A Postgres value cannot contain a NUL byte.');
        }
    }
}
