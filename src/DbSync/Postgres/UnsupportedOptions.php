<?php

namespace Mox3\Utils\DbSync\Postgres;

/**
 * Options the Postgres path refuses. Pure: takes the option values, returns
 * one message per refused option.
 */
final class UnsupportedOptions
{
    /**
     * @param  array<string, mixed>  $options  command options keyed by name (no leading dashes)
     * @return list<string>
     */
    public static function problems(array $options, bool $logDaysPassed): array
    {
        $problems = [];

        if (! empty($options['push-remote'])) {
            $problems[] = '--push-remote is not supported for Postgres: the import only ever goes into the local default connection.';
        }

        if (! empty($options['target-connection'])) {
            $problems[] = '--target-connection is not supported for Postgres: the target is always the local default connection (database.default).';
        }

        if (! empty($options['databases'])) {
            $problems[] = '--databases is not supported for Postgres: database names come from the source and default connections.';
        }

        if (! empty($options['strip-foreign-keys'])) {
            $problems[] = '--strip-foreign-keys is not supported for Postgres: it works around a MySQL-only restriction.';
        }

        if (! empty($options['trim-logs'])) {
            $problems[] = '--trim-logs is not supported for Postgres: pg_dump has no row filter, so a trimmed dump cannot be made safely.';
        }

        if (! empty($options['trim-table'])) {
            $problems[] = '--trim-table is not supported for Postgres: pg_dump has no row filter, so a trimmed dump cannot be made safely.';
        }

        if (! empty($options['read-only-source'])) {
            $problems[] = '--read-only-source is not supported for Postgres: the source session is already read-only.';
        }

        if ($logDaysPassed) {
            $problems[] = '--log-days is not supported for Postgres: there is no log trimming, so a retention window has no meaning.';
        }

        if (! empty($options['data-only']) && empty($options['dump-only'])) {
            $problems[] = '--data-only is only supported with --dump-only for Postgres: a data-only file cannot rebuild a database, so the import is refused.';
        }

        return $problems;
    }
}
