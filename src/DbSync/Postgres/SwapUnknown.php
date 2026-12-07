<?php

namespace Mox3\Utils\DbSync\Postgres;

/** It could not be determined which database has the live name. Nothing may be dropped after this. */
final class SwapUnknown extends \RuntimeException {}
