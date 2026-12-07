<?php

namespace Mox3\Utils\DbSync\Postgres;

/** Ctrl-C, SIGTERM and SIGHUP handling for one sync. Does nothing without the pcntl extension. */
final class Signals
{
    /** @var array<int, mixed> handlers to put back, by signal */
    private array $previous = [];

    private bool $async = false;

    private function __construct(private readonly \Closure $handler) {}

    /** @param  callable(): mixed  $handler  runs inside the signal handler, so it should only set a flag */
    public static function install(callable $handler): self
    {
        $signals = new self(static function () use ($handler): void {
            $handler();
        });

        if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals') && function_exists('pcntl_signal_get_handler')) {
            $signals->async = pcntl_async_signals();
            pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                $signals->previous[$signal] = pcntl_signal_get_handler($signal);
            }
            $signals->set($signals->handler);
        }

        return $signals;
    }

    /**
     * Run something that blocks, such as a prompt. PHP runs no handler while it waits for input, so
     * there the signals get their default effect: they end the process.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withDefaults(callable $callback): mixed
    {
        if ($this->previous === []) {
            return $callback();
        }

        $this->set(SIG_DFL);

        try {
            return $callback();
        } finally {
            $this->set($this->handler);
        }
    }

    public function restore(): void
    {
        foreach ($this->previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        if ($this->previous !== []) {
            pcntl_async_signals($this->async);
        }
        $this->previous = [];
    }

    private function set(callable|int $handler): void
    {
        foreach (array_keys($this->previous) as $signal) {
            pcntl_signal($signal, $handler);
        }
    }
}
