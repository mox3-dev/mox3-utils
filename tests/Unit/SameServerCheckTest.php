<?php

namespace Mox3\Utils\Tests\Unit;

use Mox3\Utils\DbSync\SameServerCheck;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SameServerCheckTest extends TestCase
{
    /** Stand-in client: answers the first line it reads, then stays connected until stdin closes. */
    private const CLIENT = ['bash', '-c', 'read -r line; echo "$line"; cat > /dev/null'];

    public function test_lock_is_held_while_the_source_is_asked(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lock');
        $client = ['bash', '-c', 'read -r line; echo "$line"; echo held > "$0"; cat > /dev/null', $file];
        $seen = null;
        $result = SameServerCheck::run($client, 'HELD', '/HELD/', function () use ($file, &$seen): string {
            usleep(200_000);
            $seen = trim(file_get_contents($file));

            return "noise\nmoxlock=1\n";
        });

        $this->assertTrue($result);
        $this->assertSame('held', $seen);
        unlink($file);
    }

    public function test_lock_not_seen_means_another_server(): void
    {
        $this->assertFalse(SameServerCheck::run(self::CLIENT, 'HELD', '/HELD/', fn (): string => 'moxlock=0'));
    }

    public function test_anything_unclear_is_null(): void
    {
        $this->assertNull(SameServerCheck::run(self::CLIENT, 'HELD', '/HELD/', fn (): string => 'what'));
        $this->assertNull(SameServerCheck::run(self::CLIENT, 'HELD', '/HELD/', fn () => throw new RuntimeException('down')));
        $asked = false;
        $ask = function () use (&$asked): string { $asked = true; return 'moxlock=0'; };
        $this->assertNull(SameServerCheck::run(['bash', '-c', 'exit 1'], 'HELD', '/HELD/', $ask));
        $this->assertNull(SameServerCheck::run(['bash', '-c', 'cat >/dev/null'], 'HELD', '/HELD/', $ask, 1));
        $this->assertFalse($asked, 'no lock, no question');
        // The lock holder went away while the source was asked: "not seen" proves nothing.
        $this->assertNull(SameServerCheck::run(['bash', '-c', 'echo HELD; sleep 0.2'], 'HELD', '/HELD/', function (): string {
            usleep(600_000);

            return 'moxlock=0';
        }));
    }
}
