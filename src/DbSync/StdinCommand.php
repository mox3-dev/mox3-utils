<?php

namespace Mox3\Utils\DbSync;

/** A shell command plus the bytes to feed its stdin, for anything that must stay out of argv. */
final class StdinCommand
{
    public function __construct(
        public readonly string $command,
        #[\SensitiveParameter] public readonly string $stdin,
    ) {}
}
