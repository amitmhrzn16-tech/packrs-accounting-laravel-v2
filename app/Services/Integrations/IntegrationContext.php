<?php

namespace App\Services\Integrations;

/**
 * Marks the window in which we are writing data that came FROM a partner.
 *
 * Without it the two systems feed each other: their POST updates our vendor,
 * the observer sees a change and pushes it back, their side sees a change and
 * posts again. The marketing sync solves the same problem with
 * Vendor::withoutEvents, but that silences every observer including the audit
 * log, and it can't express "this particular connection is the one we must not
 * echo to". A flag the dispatcher checks keeps the other observers running.
 */
class IntegrationContext
{
    private static ?string $applyingConnectionId = null;

    /**
     * Run $callback with echo-suppression on for $connectionId.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function applying(string $connectionId, callable $callback): mixed
    {
        $previous = self::$applyingConnectionId;
        self::$applyingConnectionId = $connectionId;

        try {
            return $callback();
        } finally {
            // Restored rather than nulled: a pull that triggers a nested apply
            // must not hand control back with the guard already lifted.
            self::$applyingConnectionId = $previous;
        }
    }

    /** True when a change originated from this connection and must not be pushed back. */
    public static function isApplyingFor(string $connectionId): bool
    {
        return self::$applyingConnectionId === $connectionId;
    }

    public static function currentConnectionId(): ?string
    {
        return self::$applyingConnectionId;
    }
}
