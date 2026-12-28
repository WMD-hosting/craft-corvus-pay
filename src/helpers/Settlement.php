<?php

namespace wmd\craftcorvuspay\helpers;

use Closure;
use craft\commerce\records\Transaction as TransactionRecord;
use yii\mutex\Mutex;

/**
 * The guards every write of a payment result goes through: one request per
 * order at a time, and no second success for an order this gateway already
 * settled. Craft-free, so the rules are unit tested without an install.
 */
final class Settlement
{
    /** Seconds a second request waits for the first one to finish. */
    public const LOCK_TIMEOUT = 15;

    /**
     * Runs $fn holding the order's settle lock. Returns null when another
     * request still holds it after the timeout; $fn has not run then.
     *
     * @template T
     * @param Closure(): T $fn
     * @return T|null
     */
    public static function withLock(Mutex $mutex, int $orderId, Closure $fn, int $timeout = self::LOCK_TIMEOUT): mixed
    {
        $lock = 'corvus-pay-settle-' . $orderId;
        if (!$mutex->acquire($lock, $timeout)) {
            return null;
        }
        try {
            return $fn();
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * Whether a successful purchase from one of these gateways is already
     * recorded on the order. Pass freshly read transactions, not the order's
     * cached ones.
     *
     * @param iterable<object> $transactions objects with type, status and gatewayId
     * @param int[] $gatewayIds
     */
    public static function isSettled(iterable $transactions, array $gatewayIds): bool
    {
        foreach ($transactions as $transaction) {
            if (
                $transaction->status === TransactionRecord::STATUS_SUCCESS
                && in_array($transaction->type, [TransactionRecord::TYPE_PURCHASE, TransactionRecord::TYPE_CAPTURE], true)
                && in_array((int)$transaction->gatewayId, $gatewayIds, true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The purchase a payment belongs to. Every checkout of an order carries
     * the same order number, so the answer does not say which one was paid:
     * the charged amount does. Without it, the smallest amount the customer was
     * sent to pay is the only one certain to have been charged.
     *
     * @template T of object
     * @param iterable<T> $transactions objects with id, type, status, gatewayId and paymentAmount
     * @param int[] $gatewayIds
     * @return T|null null when no checkout was opened for the order
     */
    public static function purchase(iterable $transactions, array $gatewayIds, ?float $charged): ?object
    {
        $purchase = null;
        foreach ($transactions as $transaction) {
            if (
                $transaction->type !== TransactionRecord::TYPE_PURCHASE
                || $transaction->status !== TransactionRecord::STATUS_REDIRECT
                || !in_array((int)$transaction->gatewayId, $gatewayIds, true)
            ) {
                continue;
            }
            if ($purchase === null || self::rank($transaction, $charged) > self::rank($purchase, $charged)) {
                $purchase = $transaction;
            }
        }

        return $purchase;
    }

    /**
     * Sort key of a purchase for {@see self::purchase()}: the best match first,
     * the newest among equals.
     */
    private static function rank(object $transaction, ?float $charged): array
    {
        $amount = round((float)$transaction->paymentAmount, 2);

        return [$charged === null ? -$amount : (int)($amount === round($charged, 2)), (int)$transaction->id];
    }
}
