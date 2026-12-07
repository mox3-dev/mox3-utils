<?php

namespace Mox3\WpSync;

use RuntimeException;

final class Urls
{
    /**
     * Production spellings and what each becomes: http/https, bare/www, and plain,
     * JSON-escaped or URL-encoded; then the same without a scheme.
     *
     * @return array<string, string>
     */
    public static function pairs(string $remote, string $local): array
    {
        [$host, $rest] = self::split($remote);
        [$localHost, $localRest] = self::split($local);
        if (str_contains($localHost, $host)) {
            // Replacing would match its own result.
            throw new RuntimeException("The local address {$local} contains the production address {$host}.");
        }

        $forms = [
            static fn (string $url): string => $url,
            static fn (string $url): string => str_replace('/', '\/', $url),
        ];
        $pairs = [];
        foreach ([$host, "www.{$host}"] as $name) {
            foreach (['https', 'http'] as $scheme) {
                foreach ([...$forms, rawurlencode(...)] as $form) {
                    $pairs[$form("{$scheme}://{$name}{$rest}")] = $form($local);
                }
            }
        }
        foreach ([$host, "www.{$host}"] as $name) {
            foreach ($forms as $form) {
                $pairs[$form("//{$name}{$rest}")] = $form(preg_replace('#\Ahttps?:#', '', $local));
            }
        }

        return $pairs;
    }

    /** @return array{0: string, 1: string} bare host, then port and path */
    private static function split(string $url): array
    {
        if (! preg_match('#\Ahttps?://(?:www\.)?([a-z0-9.-]+)((?::\d+)?(?:/[A-Za-z0-9_./-]*)?)\z#i', $url, $match)) {
            throw new RuntimeException("Not a site address: {$url}");
        }

        return [strtolower($match[1]), rtrim($match[2], '/')];
    }
}
