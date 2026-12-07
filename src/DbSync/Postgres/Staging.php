<?php

namespace Mox3\Utils\DbSync\Postgres;

/** A database being filled beside the live one. Made by LocalAdmin::stage(). */
final class Staging
{
    public function __construct(
        /** The name the copy gets in the end. */
        public readonly string $live,
        /** Object id of the database that has that name now, null when there is none. */
        public readonly ?int $liveOid,
        public readonly string $name,
        /** What the live database is renamed to before it is dropped. */
        public readonly string $old,
        public readonly int $oid,
        public readonly string $systemId,
        /** @var array<string, mixed> connection limit and settings to put on the copy, as in PgCatalog's 'database' fact */
        public readonly array $database,
    ) {
        if (preg_match('/^mox3sync_[0-9a-f]{12}_new$/D', $name) !== 1 || $old !== substr($name, 0, -3).'old' || $live === $name || $live === $old || $liveOid === $oid) {
            throw new \InvalidArgumentException('Not a staging database.');
        }
    }

    /** application_name of every session that works on this copy. */
    public function tag(): string
    {
        return substr($this->name, 0, -4);
    }
}
