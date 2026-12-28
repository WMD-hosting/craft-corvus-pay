<?php
declare(strict_types=1);

namespace wmd\craftcorvuspay\tests\unit\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use wmd\craftcorvuspay\helpers\Status;

final class StatusTest extends TestCase
{
    private const APPROVED = ['approval_code' => '88888'];

    public function testAnAuthorizedPaymentIsPaid(): void
    {
        self::assertTrue(Status::isPaid(['status' => 'authorized'], []));
        self::assertTrue(Status::isPaid(['status' => 'AUTHORIZED'], self::APPROVED));
    }

    public function testTheApprovalCodeIsEnoughWhileTheApiCannotBeRead(): void
    {
        self::assertTrue(Status::isPaid([], self::APPROVED));
        self::assertFalse(Status::isPaid([], []));
        self::assertFalse(Status::isPaid([], ['approval_code' => '']));
    }

    #[DataProvider('notPaid')]
    public function testAPaymentTheApiCallsRefusedOrReturnedIsNotPaid(string $status): void
    {
        self::assertFalse(Status::isPaid(['status' => $status], self::APPROVED));
        self::assertFalse(Status::isAuthorized(['status' => $status]));
    }

    public static function notPaid(): array
    {
        return [['declined'], ['voided'], ['reversed'], ['refunded'], ['expired'], ['Declined']];
    }

    public function testTheChargedAmountIsGivenInCents(): void
    {
        self::assertEquals(10, Status::chargedAmount(['transaction-amount' => '1000']));
        self::assertSame(19.64, Status::chargedAmount(['transaction-amount' => '1964']));
    }

    public function testNoChargedAmountWithoutAPlainNumber(): void
    {
        self::assertNull(Status::chargedAmount([]));
        self::assertNull(Status::chargedAmount(['transaction-amount' => '']));
        self::assertNull(Status::chargedAmount(['transaction-amount' => []]));
        self::assertNull(Status::chargedAmount(['transaction-amount' => '19.64']));
    }
}
