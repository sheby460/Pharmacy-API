<?php

namespace App\Services\Sales;

use Illuminate\Validation\ValidationException;

class SaleMoney
{
    public const MAX_CENTS = 999999999999;

    public function toCents(mixed $value, string $field): int
    {
        if ((! is_string($value) && ! is_int($value) && ! is_float($value)) || (is_float($value) && ! is_finite($value))) {
            $this->fail($field, 'Enter a valid nonnegative monetary amount.');
        }
        $amount = trim((string) $value);
        if (! preg_match('/\A\d+(?:\.\d{1,2})?\z/', $amount)) {
            $this->fail($field, 'Enter a valid nonnegative monetary amount with at most two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = str_pad($fraction, 2, '0');
        if (strlen($whole) > 10 || (strlen($whole) === 10 && strcmp($whole, '9999999999') > 0)) {
            $this->fail($field, 'The monetary amount exceeds the maximum supported amount.');
        }
        $cents = ((int) $whole * 100) + (int) $fraction;
        if ($cents > self::MAX_CENTS) {
            $this->fail($field, 'The monetary amount exceeds the maximum supported amount.');
        }

        return $cents;
    }

    public function toDecimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    public function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
