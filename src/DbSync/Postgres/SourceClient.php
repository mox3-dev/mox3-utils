<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;

/**
 * The production side. Every session asks for default_transaction_read_only, and nothing here
 * writes. In tunnel mode the caller opens the tunnel first.
 */
final class SourceClient
{
    /** psql's exit code for an SQL error under ON_ERROR_STOP (2 is a connection failure, 255 is ssh). */
    private const SQL_ERROR = 3;

    private readonly PgEndpoint $endpoint;

    public function __construct(
        private readonly AccessSettings $access,
        private readonly PgBinaries $binaries,
        private readonly PgRunner $runner,
    ) {
        $this->endpoint = PgEndpoint::fromAccess($access);
    }

    /** Run a query that returns one JSON value. */
    public function query(string $sql): mixed
    {
        $result = $this->psql($sql);
        if (! $result->ok()) {
            throw $this->failure($result);
        }

        return PgCatalog::decode($result->stdout);
    }

    /** Null when the server refuses to say. Throws when the server cannot be reached. */
    public function systemId(): ?string
    {
        $result = $this->psql(PgCatalog::systemId());
        if ($result->exitCode === self::SQL_ERROR) {
            return null;
        }
        if (! $result->ok()) {
            throw $this->failure($result);
        }

        return (string) PgCatalog::decode($result->stdout);
    }

    /** @return array<string, mixed> what Preflight and LocalAdmin need to know about the source */
    public function facts(): array
    {
        return [
            ...$this->query(PgCatalog::sourceFacts()),
            'inventory' => $this->query(PgCatalog::inventory()),
            'system_id' => $this->systemId(),
        ];
    }

    /** @return array{pg_dump: int, psql: int} major versions on the ssh host */
    public function remoteVersions(): array
    {
        if (! $this->access->isSsh()) {
            throw new \LogicException('remoteVersions() is only for ssh access.');
        }

        $result = $this->runner->run($this->sshArgs(), stdin: PgCommands::remoteVersionScript(), throw: false);
        if (! $result->ok()) {
            throw $this->failure($result);
        }

        $versions = [];
        foreach (['pg_dump', 'psql'] as $name) {
            $line = preg_match('/^'.$name.' .*$/m', $result->stdout, $match) === 1 ? $match[0] : '';
            $versions[$name] = PgBinaries::parseMajor($line)
                ?? throw new \RuntimeException("Could not read the version of {$name} on the ssh host.");
        }

        return $versions;
    }

    /** Write a custom-format dump of the source database to a local file. */
    public function dump(string $file, bool $dataOnly, string $pgDumpBin): void
    {
        throw new \LogicException('The Postgres dump is not implemented yet.');
    }

    private function psql(string $sql): PgResult
    {
        if ($this->access->isSsh()) {
            $script = PgCommands::remoteScript($this->endpoint, true, PgCommands::psqlArgs('psql'), $sql);

            return $this->runner->run($this->sshArgs(), stdin: $script, throw: false);
        }

        $psql = $this->binaries->any('psql');
        $passFile = PgPassFile::create($this->endpoint->password);

        try {
            return $this->runner->run(
                PgCommands::psqlArgs($psql),
                PgCommands::env($this->endpoint, $passFile->path(), true),
                PgCommands::sql($sql),
                throw: false,
            );
        } finally {
            $passFile->remove();
        }
    }

    /** @return list<string> */
    private function sshArgs(): array
    {
        return PgCommands::sshArgs((string) $this->access->sshTarget);
    }

    private function failure(PgResult $result): \RuntimeException
    {
        $message = trim($result->stderr);
        if ($message === '') {
            $message = "The source query failed with exit code {$result->exitCode}.";
        }
        if (str_contains($message, 'unsupported startup parameter')) {
            $message .= "\nThis looks like a connection pooler. Use the direct host of the source database.";
        }

        return new \RuntimeException($message);
    }
}
