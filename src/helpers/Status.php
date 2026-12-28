<?php

namespace wmd\craftcorvuspay\helpers;

/**
 * Reads the answer of CorvusPay's status API, the only source the customer's
 * browser cannot touch. Craft-free, so the rules are unit tested without an
 * install.
 */
final class Status
{
    /** What the API calls a payment whose money the store does not have. */
    private const NOT_PAID = ['declined', 'voided', 'reversed', 'refunded', 'canceled', 'cancelled', 'expired'];

    /**
     * Whether the API reports the payment as authorized.
     */
    public static function isAuthorized(array $status): bool
    {
        return self::name($status) === 'authorized';
    }

    /**
     * Whether a signed success post-back means the order is paid. The bank's
     * approval code is enough while the API cannot be read (no client
     * certificate); a payment the API calls refused or returned is not paid.
     */
    public static function isPaid(array $status, array $post): bool
    {
        return self::isAuthorized($status)
            || (!empty($post['approval_code']) && !in_array(self::name($status), self::NOT_PAID, true));
    }

    /**
     * The amount charged, which the API gives in cents, or null without one.
     */
    public static function chargedAmount(array $status): ?float
    {
        $cents = $status['transaction-amount'] ?? null;

        return is_scalar($cents) && ctype_digit((string)$cents) ? (int)$cents / 100 : null;
    }

    private static function name(array $status): string
    {
        return is_string($status['status'] ?? null) ? strtolower($status['status']) : '';
    }
}
