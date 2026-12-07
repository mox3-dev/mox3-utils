<?php

namespace Mox3\Utils\Tests\Unit;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\ShellCommands;
use Mox3\Utils\DbSync\StdinCommand;
use PHPUnit\Framework\TestCase;

/**
 * Pins the exact output of every public ShellCommands method and the MySQL
 * defaults of AccessSettings, so Postgres work cannot change MySQL behavior.
 */
class MysqlCommandPinsTest extends TestCase
{

    public function test_pins_tunnel(): void
    {
        $this->assertSame(
            ['ssh', '-o', 'StrictHostKeyChecking=no', '-o', 'ExitOnForwardFailure=yes', '-L', '13306:db.internal:3307', '-N', 'bastion@ec2'],
            ShellCommands::tunnelArgs('bastion@ec2', 'db.internal:3307', 13306)
        );
    }

    public function test_pins_tunneldefault(): void
    {
        $this->assertSame(
            ['ssh', '-o', 'StrictHostKeyChecking=no', '-o', 'ExitOnForwardFailure=yes', '-L', '13306:db.internal:3306', '-N', 'bastion@ec2'],
            ShellCommands::tunnelArgs('bastion@ec2', 'db.internal', 13306)
        );
    }

    public function test_pins_reset(): void
    {
        $this->assertSame(
            'SET FOREIGN_KEY_CHECKS=0; DROP DATABASE IF EXISTS `my``db`; CREATE DATABASE `my``db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; SET FOREIGN_KEY_CHECKS=1;',
            ShellCommands::resetDatabaseSql('my`db')
        );
    }

    public function test_pins_resetcs(): void
    {
        $this->assertSame(
            'SET FOREIGN_KEY_CHECKS=0; DROP DATABASE IF EXISTS `app`; CREATE DATABASE `app` CHARACTER SET latin1 COLLATE latin1_unicode_ci; SET FOREIGN_KEY_CHECKS=1;',
            ShellCommands::resetDatabaseSql('app', 'latin1')
        );
    }

    public function test_pins_dumpfull(): void
    {
        $this->assertSame(
            '--single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 --routines --triggers --events',
            ShellCommands::dumpOptions(false)
        );
    }

    public function test_pins_dumpdata(): void
    {
        $this->assertSame(
            '--single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 --no-create-info',
            ShellCommands::dumpOptions(true)
        );
    }

    public function test_pins_appfull(): void
    {
        $this->assertSame(
            '--single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4',
            ShellCommands::appendDumpOptions(false)
        );
    }

    public function test_pins_appdata(): void
    {
        $this->assertSame(
            '--single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 --no-create-info',
            ShellCommands::appendDumpOptions(true)
        );
    }

    public function test_pins_cut_dt(): void
    {
        $this->assertSame(
            '`created_at` >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)',
            ShellCommands::retentionCutoffSql('created_at', 'datetime', 30)
        );
    }

    public function test_pins_cut_int(): void
    {
        $this->assertSame(
            '`ts``x` >= UNIX_TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL 7 DAY))',
            ShellCommands::retentionCutoffSql('ts`x', 'int', 7)
        );
    }

    public function test_pins_direct(): void
    {
        $this->assertSame(
            '\'/usr/bin/mysqldump\' --defaults-extra-file=\'/tmp/a.cnf\' --opt \'app\' | gzip > \'/tmp/d.sql.gz\'',
            ShellCommands::directDumpCommand('/usr/bin/mysqldump', '/tmp/a.cnf', '--opt', 'app', '/tmp/d.sql.gz')
        );
    }

    public function test_pins_directign(): void
    {
        $this->assertSame(
            '\'/usr/bin/mysqldump\' --defaults-extra-file=\'/tmp/a.cnf\' --opt --ignore-table=\'app.logs\' --ignore-table=\'app.audit\' \'app\' | gzip > \'/tmp/d.sql.gz\'',
            ShellCommands::directDumpCommand('/usr/bin/mysqldump', '/tmp/a.cnf', '--opt', 'app', '/tmp/d.sql.gz', ['logs', 'audit'])
        );
    }

    public function test_pins_append(): void
    {
        $this->assertSame(
            '\'/usr/bin/mysqldump\' --defaults-extra-file=\'/tmp/a.cnf\' --opt --where=\'created_at >= 1\' \'app\' \'logs\' | gzip >> \'/tmp/d.sql.gz\'',
            ShellCommands::appendDumpCommand('/usr/bin/mysqldump', '/tmp/a.cnf', '--opt', 'app', 'logs', 'created_at >= 1', '/tmp/d.sql.gz')
        );
    }

    public function test_pins_sshdump(): void
    {
        $this->assertEquals(
            new StdinCommand(
                'ssh -o StrictHostKeyChecking=no \'user@host\' bash -s | gzip > \'/tmp/d.sql.gz\'',
                'CNF="$(mktemp)" || exit 1
chmod 600 "$CNF"
printf \'%s\' \'W2NsaWVudF0KdXNlcj0iZGJ1IgpwYXNzd29yZD0icCd3XCJkIgo=\' | base64 -d > "$CNF"
DB="$(printf \'%s\' \'YXBw\' | base64 -d)"
mysqldump --defaults-extra-file="$CNF" --opt -- "$DB" </dev/null
rc=$?
rm -f "$CNF"
exit $rc
'
            ),
            ShellCommands::sshDumpCommand('user@host', 'app', '--opt', 'dbu', "p'w\"d", '/tmp/d.sql.gz')
        );
    }

    public function test_pins_sshdumpign(): void
    {
        $this->assertEquals(
            new StdinCommand(
                'ssh -o StrictHostKeyChecking=no \'user@host\' bash -s | gzip > \'/tmp/d.sql.gz\'',
                'CNF="$(mktemp)" || exit 1
chmod 600 "$CNF"
printf \'%s\' \'W2NsaWVudF0KdXNlcj0iZGJ1IgpwYXNzd29yZD0icHciCg==\' | base64 -d > "$CNF"
DB="$(printf \'%s\' \'YXBw\' | base64 -d)"
IGN_RAW="$(printf \'%s\' \'bG9ncwphdWRpdA==\' | base64 -d)"
IGNARGS=()
while IFS= read -r t; do [ -n "$t" ] && IGNARGS+=(--ignore-table="$DB.$t"); done <<< "$IGN_RAW"
mysqldump --defaults-extra-file="$CNF" --opt "${IGNARGS[@]}" -- "$DB" </dev/null
rc=$?
rm -f "$CNF"
exit $rc
'
            ),
            ShellCommands::sshDumpCommand('user@host', 'app', '--opt', 'dbu', 'pw', '/tmp/d.sql.gz', ['logs', 'audit'])
        );
    }

    public function test_pins_sshappend(): void
    {
        $this->assertEquals(
            new StdinCommand(
                'ssh -o StrictHostKeyChecking=no \'user@host\' bash -s | gzip >> \'/tmp/d.sql.gz\'',
                'CNF="$(mktemp)" || exit 1
chmod 600 "$CNF"
printf \'%s\' \'W2NsaWVudF0KdXNlcj0iZGJ1IgpwYXNzd29yZD0icHciCg==\' | base64 -d > "$CNF"
DB="$(printf \'%s\' \'YXBw\' | base64 -d)"
TBL="$(printf \'%s\' \'bG9ncw==\' | base64 -d)"
WHERE="$(printf \'%s\' \'Y3JlYXRlZF9hdCA+PSAx\' | base64 -d)"
mysqldump --defaults-extra-file="$CNF" --opt --where="$WHERE" -- "$DB" "$TBL" </dev/null
rc=$?
rm -f "$CNF"
exit $rc
'
            ),
            ShellCommands::sshAppendCommand('user@host', 'app', 'logs', '--opt', 'dbu', 'pw', 'created_at >= 1', '/tmp/d.sql.gz')
        );
    }

    public function test_pins_sshquery(): void
    {
        $this->assertEquals(
            new StdinCommand(
                'ssh -o StrictHostKeyChecking=no \'user@host\' bash -s',
                'CNF="$(mktemp)" || exit 1
chmod 600 "$CNF"
printf \'%s\' \'W2NsaWVudF0KdXNlcj0iZGJ1IgpwYXNzd29yZD0icHciCg==\' | base64 -d > "$CNF"
SQL="$(printf \'%s\' \'U0VMRUNUIDE=\' | base64 -d)"
mysql --defaults-extra-file="$CNF" -N -e "$SQL" </dev/null
rc=$?
rm -f "$CNF"
exit $rc
'
            ),
            ShellCommands::sshQueryCommand('user@host', 'dbu', 'pw', 'SELECT 1')
        );
    }

    public function test_pins_definer(): void
    {
        $this->assertSame(
            'LC_ALL=C awk \'{ gsub(/DEFINER=`[^`]+`@`[^`]+`/, ""); print }\'',
            ShellCommands::definerStripFilter()
        );
    }

    public function test_pins_fk(): void
    {
        $this->assertSame(
            'LC_ALL=C awk \'{ if ($0 ~ /^[[:space:]]*CONSTRAINT `[^`]+` FOREIGN KEY/) next; if (h) { if ($0 ~ /^\\)/ && p ~ /,[[:space:]]*$/) sub(/,[[:space:]]*$/, "", p); print p } p=$0; h=1 } END { if (h) print p }\'',
            ShellCommands::foreignKeyStripFilter()
        );
    }

    public function test_pins_imp(): void
    {
        $this->assertSame(
            '( echo \'SET SESSION innodb_strict_mode=0; SET FOREIGN_KEY_CHECKS=0; SET SQL_MODE=\'\\\'\'NO_AUTO_VALUE_ON_ZERO\'\\\'\';\'; gunzip < \'/tmp/d.sql.gz\'; echo \'SET FOREIGN_KEY_CHECKS=1;\' ) | LC_ALL=C awk \'{ gsub(/DEFINER=`[^`]+`@`[^`]+`/, ""); print }\' | \'/usr/bin/mysql\' --defaults-extra-file=\'/tmp/a.cnf\' --max_allowed_packet=512M --net_buffer_length=16384 \'app\'',
            ShellCommands::importCommand('/usr/bin/mysql', '/tmp/a.cnf', 'app', '/tmp/d.sql.gz')
        );
    }

    public function test_pins_impfk(): void
    {
        $this->assertSame(
            '( echo \'SET SESSION innodb_strict_mode=0; SET FOREIGN_KEY_CHECKS=0; SET SQL_MODE=\'\\\'\'NO_AUTO_VALUE_ON_ZERO\'\\\'\';\'; gunzip < \'/tmp/d.sql.gz\'; echo \'SET FOREIGN_KEY_CHECKS=1;\' ) | LC_ALL=C awk \'{ gsub(/DEFINER=`[^`]+`@`[^`]+`/, ""); print }\' | LC_ALL=C awk \'{ if ($0 ~ /^[[:space:]]*CONSTRAINT `[^`]+` FOREIGN KEY/) next; if (h) { if ($0 ~ /^\\)/ && p ~ /,[[:space:]]*$/) sub(/,[[:space:]]*$/, "", p); print p } p=$0; h=1 } END { if (h) print p }\' | \'/usr/bin/mysql\' --defaults-extra-file=\'/tmp/a.cnf\' --max_allowed_packet=512M --net_buffer_length=16384 \'app\'',
            ShellCommands::importCommand('/usr/bin/mysql', '/tmp/a.cnf', 'app', '/tmp/d.sql.gz', true)
        );
    }

    public function test_pins_mysql_access_settings_defaults(): void
    {
        $s = AccessSettings::fromConnection('production', [], fn (string $k, mixed $d = null): mixed => $d);

        $this->assertSame('direct', $s->access);
        $this->assertSame('127.0.0.1', $s->host);
        $this->assertSame(3306, $s->port);
        $this->assertSame('', $s->username);
        $this->assertSame('', $s->password);
        $this->assertSame('', $s->database);
        $this->assertNull($s->sshTarget);
        $this->assertNull($s->tunnelRemote);
        $this->assertNull($s->tunnelLocalPort);
        $this->assertSame('127.0.0.1:3306', $s->identity());
        $this->assertSame(' @ 127.0.0.1:3306 (direct)', $s->describe());
    }

    public function test_pins_mysql_access_settings_ssh_and_tunnel(): void
    {
        $env = fn (array $m): callable => fn (string $k, mixed $d = null): mixed => $m[$k] ?? $d;
        $cfg = ['host' => 'Db.Example.com', 'username' => 'u', 'password' => 'p', 'database' => 'app'];

        $ssh = AccessSettings::fromConnection('production', $cfg, $env(['PRODUCTION_ACCESS' => 'ssh', 'PRODUCTION_SSH' => 'Me@Box']));
        $this->assertSame('me@box/db.example.com:3306', $ssh->identity());
        $this->assertSame('app @ Me@Box (ssh → remote MySQL)', $ssh->describe());

        $t = AccessSettings::fromConnection('production', $cfg, $env([
            'PRODUCTION_ACCESS' => 'tunnel', 'PRODUCTION_TUNNEL_SSH' => 'b@h',
            'PRODUCTION_TUNNEL_REMOTE' => 'DB.internal', 'PRODUCTION_TUNNEL_LOCAL_PORT' => '13306',
        ]));
        $this->assertSame('db.internal:3306', $t->identity());
        $this->assertSame('app @ DB.internal (tunnel via b@h, local :13306)', $t->describe());
        $this->assertSame('app2', $t->withDatabase('app2')->database);
    }
}
