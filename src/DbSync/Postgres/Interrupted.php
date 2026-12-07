<?php

namespace Mox3\Utils\DbSync\Postgres;

/** The user stopped the sync (Ctrl-C or SIGTERM). */
final class Interrupted extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Interrupted.');
    }
}
