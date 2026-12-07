<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;

/** One Postgres login and database, as seen from the machine that runs the client. */
final class PgEndpoint
{
    public function __construct(
        /** '' means libpq's default socket. */
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly string $database,
        public readonly ?string $sslmode = null,
        public readonly ?string $sslcert = null,
        public readonly ?string $sslkey = null,
        public readonly ?string $sslrootcert = null,
    ) {}

    public static function fromAccess(AccessSettings $access): self
    {
        $ssh = $access->isSsh();

        return new self(
            host: $ssh ? $access->host : $access->effectiveHost(),
            port: $ssh ? $access->port : $access->effectivePort(),
            username: $access->username,
            password: $access->password,
            database: $access->database,
            sslmode: $access->sslmode,
            // Certificate paths are local files; they mean nothing on the ssh host.
            sslcert: $ssh ? null : $access->sslcert,
            sslkey: $ssh ? null : $access->sslkey,
            sslrootcert: $ssh ? null : $access->sslrootcert,
        );
    }

    public function withDatabase(string $database): self
    {
        return $this->copy($this->username, $this->password, $database);
    }

    public function withCredentials(string $username, #[\SensitiveParameter] string $password): self
    {
        return $this->copy($username, $password, $this->database);
    }

    private function copy(string $username, #[\SensitiveParameter] string $password, string $database): self
    {
        return new self(
            host: $this->host,
            port: $this->port,
            username: $username,
            password: $password,
            database: $database,
            sslmode: $this->sslmode,
            sslcert: $this->sslcert,
            sslkey: $this->sslkey,
            sslrootcert: $this->sslrootcert,
        );
    }
}
