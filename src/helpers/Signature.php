<?php

namespace wmd\craftcorvuspay\helpers;

/**
 * CorvusPay's HMAC-SHA256 signature over a parameter set: keys sorted,
 * concatenated as key+value, keyed with the store secret. The checkout POST
 * carries one, and so do both post-backs (success and cancel). Craft-free, so
 * the rules are unit tested without an install.
 */
final class Signature
{
    /**
     * @param array<string, scalar|null> $params without the signature itself
     */
    public static function calculate(array $params, string $secret): string
    {
        return hash_hmac('sha256', self::message($params), $secret);
    }

    /**
     * Whether a post-back carries a valid `signature`. Fails closed on a
     * missing signature, an unset store secret (anyone could sign with an
     * empty key), non-scalar values, which CorvusPay never sends, and the
     * signature of our own checkout form.
     */
    public static function verify(array $params, string $secret): bool
    {
        $signature = $params['signature'] ?? '';
        unset($params['signature']);

        if ($secret === '' || !is_string($signature) || $signature === '') {
            return false;
        }

        foreach ($params as $value) {
            if ($value !== null && !is_scalar($value)) {
                return false;
            }
        }

        return !self::isCheckoutForm($params) && hash_equals(self::calculate($params, $secret), $signature);
    }

    /**
     * The checkout form is signed with the same secret and handed to the
     * customer's browser. The signed string has no separators, so its fields
     * can be cut differently and still match; only the string itself tells the
     * two apart. The form's starts with the amount, and an approval code never
     * follows it there.
     */
    private static function isCheckoutForm(array $params): bool
    {
        return preg_match('/^amount[\d.]*+(?!approval_code)/', self::message($params)) === 1;
    }

    private static function message(array $params): string
    {
        ksort($params);
        $message = '';
        foreach ($params as $key => $value) {
            $message .= $key . $value;
        }

        return $message;
    }
}
