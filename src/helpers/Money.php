<?php

namespace artmem\printfulstore\helpers;

/**
 * Decimal money handling via integer cents, so totals sent to PayPal always
 * equal the sum of their line items.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Money
{
    // Public Methods
    // =========================================================================

    /**
     * Converts a decimal amount ("29.99") to integer cents.
     *
     * @param string|int|float $amount
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public static function toCents(string|int|float $amount): int
    {
        return (int)round((float)$amount * 100);
    }

    /**
     * Converts integer cents to a two-decimal string ("29.99").
     *
     * @param int $cents
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Normalizes any decimal amount to a two-decimal string.
     *
     * @param string|int|float $amount
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public static function normalize(string|int|float $amount): string
    {
        return self::fromCents(self::toCents($amount));
    }
}
