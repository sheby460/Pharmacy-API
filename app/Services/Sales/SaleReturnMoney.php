<?php

namespace App\Services\Sales;

use InvalidArgumentException;
use OverflowException;

class SaleReturnMoney
{
    public function toCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new InvalidArgumentException('Money must be a non-negative decimal with at most two decimal places.');
        }

        $wholeString = ltrim($matches[1], '0');
        $wholeString = $wholeString === '' ? '0' : $wholeString;
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');
        $maxWhole = intdiv(PHP_INT_MAX - $fraction, 100);

        if (strlen($wholeString) > strlen((string) $maxWhole)
            || (strlen($wholeString) === strlen((string) $maxWhole) && strcmp($wholeString, (string) $maxWhole) > 0)) {
            throw new OverflowException('The monetary amount exceeds the supported range.');
        }

        return ((int) $wholeString * 100) + $fraction;
    }

    public function fromCents(int $cents): string
    {
        if ($cents < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }

        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public function add(int $left, int $right): int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new OverflowException('Money calculation overflow.');
        }

        return $left + $right;
    }

    public function multiply(int $left, int $right): int
    {
        if ($left < 0 || $right < 0) {
            throw new InvalidArgumentException('Money multiplication expects non-negative integers.');
        }
        if ($left !== 0 && $right > intdiv(PHP_INT_MAX, $left)) {
            throw new OverflowException('Money calculation overflow.');
        }

        return $left * $right;
    }

    public function proportional(int $amountCents, int $weight, int $totalWeight): int
    {
        if ($amountCents < 0 || $weight < 0 || $totalWeight <= 0 || $weight > $totalWeight) {
            throw new InvalidArgumentException('Invalid proportional money allocation.');
        }
        if ($weight === 0 || $amountCents === 0) {
            return 0;
        }
        if ($weight === $totalWeight) {
            return $amountCents;
        }

        $whole = intdiv($amountCents, $totalWeight);
        $remainder = $amountCents % $totalWeight;
        $base = $this->multiply($whole, $weight);
        $fractionNumerator = $this->multiply($remainder, $weight);
        $fraction = intdiv($fractionNumerator, $totalWeight);
        $leftover = $fractionNumerator % $totalWeight;

        if ($leftover >= intdiv($totalWeight, 2) + ($totalWeight % 2)) {
            $fraction++;
        }

        return $this->add($base, $fraction);
    }
}
