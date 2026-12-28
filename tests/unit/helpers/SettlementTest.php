<?php
declare(strict_types=1);

namespace wmd\craftcorvuspay\tests\unit\helpers;

use craft\commerce\records\Transaction as TransactionRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wmd\craftcorvuspay\helpers\Settlement;
use wmd\craftcorvuspay\tests\Support\MemoryMutex;

final class SettlementTest extends TestCase
{
    private const GATEWAY = 3;

    protected function setUp(): void
    {
        MemoryMutex::reset();
    }

    public function testRunsTheCallbackAndReleasesTheLock(): void
    {
        $mutex = new MemoryMutex();

        self::assertSame('done', Settlement::withLock($mutex, 42, fn() => 'done', 0));
        self::assertSame('again', Settlement::withLock($mutex, 42, fn() => 'again', 0));
    }

    public function testASecondRequestDoesNotRunWhileTheFirstHoldsTheLock(): void
    {
        $first = new MemoryMutex();
        $second = new MemoryMutex();
        $ran = false;

        $result = Settlement::withLock($first, 42, fn() => Settlement::withLock($second, 42, function() use (&$ran) {
            $ran = true;
            return 'second';
        }, 0), 0);

        self::assertNull($result);
        self::assertFalse($ran);
    }

    public function testOtherOrdersAreNotBlocked(): void
    {
        $first = new MemoryMutex();
        $second = new MemoryMutex();

        $result = Settlement::withLock($first, 42, fn() => Settlement::withLock($second, 43, fn() => 'other order', 0), 0);

        self::assertSame('other order', $result);
    }

    public function testTheLockIsReleasedWhenTheCallbackThrows(): void
    {
        $mutex = new MemoryMutex();

        try {
            Settlement::withLock($mutex, 42, fn() => throw new RuntimeException('gateway down'), 0);
            self::fail('The exception should propagate.');
        } catch (RuntimeException) {
        }

        self::assertSame('free', Settlement::withLock(new MemoryMutex(), 42, fn() => 'free', 0));
    }

    public function testASuccessfulPurchaseFromThisGatewaySettlesTheOrder(): void
    {
        self::assertTrue(Settlement::isSettled([
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_REDIRECT),
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_SUCCESS),
        ], [self::GATEWAY]));
    }

    public function testGatewayIdsFromTheDatabaseMayBeStrings(): void
    {
        self::assertTrue(Settlement::isSettled([
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_SUCCESS, '3'),
        ], [self::GATEWAY]));
    }

    public function testNothingElseSettlesTheOrder(): void
    {
        self::assertFalse(Settlement::isSettled([], [self::GATEWAY]));
        self::assertFalse(Settlement::isSettled([
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_REDIRECT),
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_FAILED),
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_PROCESSING),
            $this->transaction(TransactionRecord::TYPE_REFUND, TransactionRecord::STATUS_SUCCESS),
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_SUCCESS, 7),
        ], [self::GATEWAY]));
    }

    /**
     * The shape every write path follows: lock, re-read, skip when settled,
     * record. Delivering the same success twice records it once.
     */
    public function testARepeatedSuccessIsRecordedOnce(): void
    {
        $transactions = [$this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_REDIRECT)];
        $deliver = function() use (&$transactions): bool {
            return (bool)Settlement::withLock(new MemoryMutex(), 42, function() use (&$transactions): bool {
                if (Settlement::isSettled($transactions, [self::GATEWAY])) {
                    return false;
                }
                $transactions[] = $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_SUCCESS);
                return true;
            }, 0);
        };

        self::assertTrue($deliver());
        self::assertFalse($deliver());

        $successes = array_filter($transactions, fn(object $t) => $t->status === TransactionRecord::STATUS_SUCCESS);
        self::assertCount(1, $successes);
    }

    public function testAPaymentBelongsToThePurchaseOfTheChargedAmount(): void
    {
        $purchases = [$this->purchase(1, 10.0), $this->purchase(2, 1000.0)];

        self::assertSame(1, Settlement::purchase($purchases, [self::GATEWAY], 10.0)?->id);
        self::assertSame(2, Settlement::purchase($purchases, [self::GATEWAY], 1000.0)?->id);
    }

    public function testTheNewestPurchaseWinsAmongEquals(): void
    {
        $purchases = [$this->purchase(5, 10.0), $this->purchase(7, 10.0), $this->purchase(6, 10.0)];

        self::assertSame(7, Settlement::purchase($purchases, [self::GATEWAY], 10.0)?->id);
        self::assertSame(7, Settlement::purchase($purchases, [self::GATEWAY], 12.0)?->id);
        self::assertSame(7, Settlement::purchase($purchases, [self::GATEWAY], null)?->id);
    }

    public function testWithoutAChargedAmountTheSmallestPurchaseIsTheCertainOne(): void
    {
        $purchases = [$this->purchase(1, 1000.0), $this->purchase(2, 10.0), $this->purchase(3, 500.0)];

        self::assertSame(2, Settlement::purchase($purchases, [self::GATEWAY], null)?->id);
    }

    public function testOnlyAnOpenedCheckoutOfThisGatewayIsAPurchase(): void
    {
        self::assertNull(Settlement::purchase([], [self::GATEWAY], null));
        self::assertNull(Settlement::purchase([
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_FAILED),
            $this->transaction(TransactionRecord::TYPE_REFUND, TransactionRecord::STATUS_REDIRECT),
            $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_REDIRECT, 7),
        ], [self::GATEWAY], 10.0));
    }

    private function purchase(int $id, float $amount): object
    {
        return $this->transaction(TransactionRecord::TYPE_PURCHASE, TransactionRecord::STATUS_REDIRECT, id: $id, amount: $amount);
    }

    private function transaction(string $type, string $status, int|string $gatewayId = self::GATEWAY, int $id = 1, float $amount = 10.0): object
    {
        return (object)['id' => $id, 'type' => $type, 'status' => $status, 'gatewayId' => $gatewayId, 'paymentAmount' => $amount];
    }
}
