<?php

declare(strict_types=1);

namespace App\Payments\Support;

use Illuminate\Http\Request;

final class CallbackReference
{
    public const KEYS = ['reference', 'trxref', 'orderReference', 'paymentReference', 'transactionReference'];

    public static function from(Request $request): string
    {
        foreach (self::KEYS as $key) {
            $value = $request->input($key);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    public static function rules(): array
    {
        $rules = [];

        foreach (self::KEYS as $key) {
            $others = implode(',', array_diff(self::KEYS, [$key]));
            $rules[$key] = $key === 'reference'
                ? ['required_without_all:' . $others, 'nullable', 'string', 'max:255']
                : ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }
}
