<?php

namespace Mox3\Utils\Tests\Support;

/**
 * Puts a fake ssh (and fake remote mysql clients) first on PATH. Nothing leaves
 * this machine: the shim records a process listing, then runs the script it got
 * on stdin with bash, the way the remote would.
 */
final class SshShim
{
    public readonly string $dir;

    /** @var array<string, array{0:string|false, 1:mixed, 2:mixed}> */
    private array $saved = [];

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/mox3_shim_'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', 0700, true);

        $this->script('ssh', <<<'SH'
            echo "$*" >> "$SHIM_DIR/ssh.log"
            . "$SHIM_DIR/ps.sh"
            if [ -n "$SHIM_SSH_EXIT" ]; then exit "$SHIM_SSH_EXIT"; fi
            while [ $# -gt 0 ] && [ "$1" != bash ]; do shift; done
            [ $# -gt 0 ] || exit 0
            exec "$@"
            SH);

        // This run's processes only (the parent chain and its children), never
        // the whole machine's: other programs' arguments are not ours to log.
        file_put_contents($this->dir.'/ps.sh', <<<'SH'
            pid=$$
            for _ in 1 2 3 4 5 6; do
                ps -ww -o command= -p "$pid" >> "$SHIM_DIR/ps.log"
                for child in $(pgrep -P "$pid"); do ps -ww -o command= -p "$child" >> "$SHIM_DIR/ps.log"; done
                case "$(ps -o comm= -p "$pid")" in *php*) break;; esac
                pid=$(ps -o ppid= -p "$pid" | tr -d ' ')
            done

            SH);

        // A greedy client: it swallows its stdin, as a real one may.
        $this->script('mysqldump', <<<'SH'
            for a in "$@"; do case "$a" in --defaults-extra-file=*) cp "${a#*=}" "$SHIM_DIR/cnf.log"; echo "${a#*=}" > "$SHIM_DIR/cnfpath.log";; esac; done
            echo "$*" >> "$SHIM_DIR/mysqldump.log"
            cat >> "$SHIM_DIR/stolen.log"
            awk -v n="${SHIM_ROWS:-3}" 'BEGIN { for (i = 1; i <= n; i++) print "INSERT row " i }'
            exit "${SHIM_DUMP_EXIT:-0}"
            SH);

        $this->script('mysql', <<<'SH'
            echo "$*" >> "$SHIM_DIR/mysql.log"
            case "$*" in
                *IS_USED_LOCK*) echo "${SHIM_LOCK_SEEN}"; exit 0;;
                *moxmarker*) echo "moxmarker=${SHIM_SOURCE_MARKED:-0}"; exit 0;;
                *moxcontents*) [ -n "$SHIM_CONTENTS" ] || exit 1; echo "moxcontents=$SHIM_CONTENTS"; exit 0;;
                *DROP*|*--init-command*) cat >> "$SHIM_DIR/stolen.log"; exit 0;;
                *mox3_sync_target*) [ -n "$SHIM_MARKED" ]; exit;;
                *--unbuffered*) read -r sql; [ -n "$SHIM_LOCK_SEEN" ] || exit 1; echo moxheld=1; cat > /dev/null; exit 0;;
            esac
            cat >> "$SHIM_DIR/stolen.log"
            printf 'audit\tcreated_at\tdatetime\n'
            exit "${SHIM_QUERY_EXIT:-0}"
            SH);

        // Nothing listens, unless a test says what (after the dump: lsof-late.out).
        $this->script('lsof', <<<'SH'
            cat "$SHIM_DIR/lsof.out" 2>/dev/null
            if [ -f "$SHIM_DIR/mysqldump.log" ]; then cat "$SHIM_DIR/lsof-late.out" 2>/dev/null; fi
            SH);

        $this->env('SHIM_DIR', $this->dir);
        // A ~/.my.cnf could point a real client at a real server.
        $this->env('HOME', $this->dir);
        $this->env('PATH', $this->dir.'/bin:'.getenv('PATH'));
    }

    public function env(string $key, string $value): void
    {
        $this->saved[$key] ??= [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    public function log(string $name): string
    {
        $file = "{$this->dir}/{$name}.log";

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    public function restore(): void
    {
        foreach ($this->saved as $key => [$env, $e, $s]) {
            putenv($env === false ? $key : "{$key}={$env}");
            unset($_ENV[$key], $_SERVER[$key]);
            if ($e !== null) {
                $_ENV[$key] = $e;
            }
            if ($s !== null) {
                $_SERVER[$key] = $s;
            }
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function script(string $name, string $body): void
    {
        file_put_contents("{$this->dir}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/bin/{$name}", 0700);
    }
}
