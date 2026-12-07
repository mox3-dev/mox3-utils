<?php

namespace Mox3\Utils\DbSync\Postgres;

final class PgResult
{
    public function __construct(
        public readonly int $exitCode,
        /** Empty when the output was streamed to a callback. */
        public readonly string $stdout,
        public readonly string $stderr,
    ) {}

    public function ok(): bool
    {
        return $this->exitCode === 0;
    }
}
