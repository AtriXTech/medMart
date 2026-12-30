<?php

declare(strict_types=1);

namespace App\Payments\Gateways\Monnify;

final class MonnifySignature
{
    public static function compute(string $rawBody, string $secretKey): string
    {
        return hash_hmac('sha512', $rawBody, $secretKey);
    }

    public static function matches(string $rawBody, string $secretKey, string $signature): bool
    {
        if ($secretKey === '' || $signature === '' || $rawBody === '') {
            return false;
        }

        return hash_equals(self::compute($rawBody, $secretKey), strtolower(trim($signature)));
    }
}
