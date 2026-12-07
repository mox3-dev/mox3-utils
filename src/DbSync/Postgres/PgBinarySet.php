<?php

namespace Mox3\Utils\DbSync\Postgres;

/** psql, pg_dump and pg_restore of one major version, from one directory. */
final class PgBinarySet
{
    public function __construct(
        public readonly string $dir,
        public readonly int $major,
    ) {}

    public function psql(): string
    {
        return $this->dir.'/psql';
    }

    public function pgDump(): string
    {
        return $this->dir.'/pg_dump';
    }

    public function pgRestore(): string
    {
        return $this->dir.'/pg_restore';
    }
}
