<?php
declare(strict_types=1);

namespace wmd\craftcorvuspay\tests\unit\helpers;

use PHPUnit\Framework\TestCase;
use wmd\craftcorvuspay\helpers\Signature;

final class SignatureTest extends TestCase
{
    private const SECRET = 'store-secret';

    /** A cancel post-back as CorvusPay sends it. */
    private const CANCEL = ['order_number' => '1234', 'language' => 'hr'];

    /** The fields CheckoutResponse signs; the address is the customer's own text. */
    private const CHECKOUT = [
        'amount' => '100.00',
        'cart' => 'orderId 1234',
        'currency' => 'EUR',
        'language' => 'hr',
        'order_number' => '1234',
        'require_complete' => 'false',
        'store_id' => '9',
        'version' => '1.4',
        'cardholder_address' => 'approval_code123456',
        'cardholder_city' => 'Zagreb',
    ];

    public function testSignsSortedKeyValuePairsWithHmacSha256(): void
    {
        self::assertSame(
            hash_hmac('sha256', 'languagehrorder_number1234', self::SECRET),
            Signature::calculate(self::CANCEL, self::SECRET),
        );
    }

    public function testAcceptsASignedPost(): void
    {
        self::assertTrue(Signature::verify($this->signed(self::CANCEL), self::SECRET));
    }

    public function testRefusesAnUnsignedPost(): void
    {
        self::assertFalse(Signature::verify(self::CANCEL, self::SECRET));
        self::assertFalse(Signature::verify(self::CANCEL + ['signature' => ''], self::SECRET));
    }

    public function testRefusesATamperedPost(): void
    {
        $post = $this->signed(self::CANCEL);
        $post['order_number'] = '1235';

        self::assertFalse(Signature::verify($post, self::SECRET));
    }

    public function testRefusesAPostSignedWithAnotherSecret(): void
    {
        $post = self::CANCEL + ['signature' => Signature::calculate(self::CANCEL, 'other')];

        self::assertFalse(Signature::verify($post, self::SECRET));
    }

    public function testFailsClosedWithoutAStoreSecret(): void
    {
        $post = self::CANCEL + ['signature' => Signature::calculate(self::CANCEL, '')];

        self::assertFalse(Signature::verify($post, ''));
    }

    /**
     * The checkout form is signed with the same secret and passes through the
     * customer's browser, so its signature must not open the post-back URLs,
     * however the signed string is cut into fields.
     */
    public function testRefusesOurOwnCheckoutFormAsAPostBack(): void
    {
        $form = $this->signed(self::CHECKOUT);
        self::assertFalse(Signature::verify($form, self::SECRET));

        $cut = $form;
        unset($cut['cardholder_address']);
        $cut['amount'] = '100.00cardholder_address';
        $cut['approval_code'] = '123456';
        self::assertSame($form['signature'], Signature::calculate(array_diff_key($cut, ['signature' => '']), self::SECRET));
        self::assertFalse(Signature::verify($cut, self::SECRET));
    }

    public function testRefusesTheCheckoutFormOfAnOrderWithoutAnAddress(): void
    {
        $form = array_diff_key(self::CHECKOUT, ['cardholder_address' => '', 'cardholder_city' => '']);

        self::assertFalse(Signature::verify($this->signed($form), self::SECRET));
    }

    public function testAcceptsExtraFieldsInASuccessPost(): void
    {
        $post = ['approval_code' => '88888', 'language' => 'hr', 'order_number' => '1234'];

        self::assertTrue(Signature::verify($this->signed($post), self::SECRET));
        self::assertTrue(Signature::verify($this->signed($post + ['account_id' => '12', 'subscription_exp_date' => '25092027']), self::SECRET));
        self::assertTrue(Signature::verify($this->signed($post + ['amount' => '100.00']), self::SECRET));
    }

    public function testRefusesNonScalarValues(): void
    {
        $post = ['order_number' => ['1234'], 'signature' => 'x'];

        self::assertFalse(Signature::verify($post, self::SECRET));
        self::assertFalse(Signature::verify(self::CANCEL + ['signature' => ['x']], self::SECRET));
    }

    private function signed(array $params): array
    {
        return $params + ['signature' => Signature::calculate($params, self::SECRET)];
    }
}
