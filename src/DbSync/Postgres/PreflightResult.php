<?php

namespace Mox3\Utils\DbSync\Postgres;

final class PreflightResult
{
    /**
     * @param  list<string>  $problems  each one stops the sync
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly array $problems,
        public readonly array $warnings,
    ) {}

    public function ok(): bool
    {
        return $this->problems === [];
    }
}
