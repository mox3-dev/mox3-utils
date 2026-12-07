<?php

namespace Mox3\Utils\DbSync\Postgres;

/** A 0600 temp file for PGPASSFILE. Removed by remove() or when the object goes away. */
final class PgPassFile
{
    private bool $removed = false;

    private function __construct(private readonly string $path) {}

    public static function create(#[\SensitiveParameter] string $password): self
    {
        $contents = self::render($password);

        $path = tempnam(sys_get_temp_dir(), 'mox3pg_');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary Postgres password file.');
        }

        $file = new self($path);
        if (! chmod($path, 0600) || file_put_contents($path, $contents) !== strlen($contents)) {
            $file->remove();
            throw new \RuntimeException('Could not write the temporary Postgres password file.');
        }

        return $file;
    }

    /** File contents. An empty password gives an empty file, which still keeps libpq away from ~/.pgpass. */
    public static function render(#[\SensitiveParameter] string $password): string
    {
        if (strpbrk($password, "\n\r\0") !== false) {
            throw new \InvalidArgumentException('The Postgres password contains a line break or NUL, which a password file cannot hold.');
        }

        return $password === '' ? '' : '*:*:*:*:'.strtr($password, ['\\' => '\\\\', ':' => '\\:'])."\n";
    }

    public function path(): string
    {
        return $this->path;
    }

    public function remove(): void
    {
        if (! $this->removed) {
            $this->removed = true;
            @unlink($this->path);
        }
    }

    public function __destruct()
    {
        $this->remove();
    }
}
