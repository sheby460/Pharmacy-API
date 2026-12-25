<?php

namespace App\Services\Sales;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class SaleDateRangeFilter
{
    /**
     * Filter by inclusive calendar dates using an end-exclusive range.
     *
     * @param  array<string, mixed>  $filters
     */
    public function apply(Builder $query, array $filters): void
    {
        $dateFrom = $this->parse($filters['date_from'] ?? null, 'date_from');
        $dateTo = $this->parse($filters['date_to'] ?? null, 'date_to');

        if ($dateFrom !== null) {
            $query->where('created_at', '>=', $dateFrom->startOfDay()->toDateTimeString());
        }

        if ($dateTo !== null) {
            $query->where('created_at', '<', $dateTo->addDay()->startOfDay()->toDateTimeString());
        }
    }

    private function parse(mixed $value, string $field): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                $field => ['The date must use the YYYY-MM-DD format.'],
            ]);
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (InvalidFormatException) {
            $date = false;
        }

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([
                $field => ['The date must be a valid date in YYYY-MM-DD format.'],
            ]);
        }

        return $date;
    }
}
