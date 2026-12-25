<?php

namespace App\Services\Dashboard;

use App\Enums\SaleStatus;
use App\Models\Drug;
use App\Models\DrugBatch;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Customer;
use App\Support\StoreContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    public function getOverview(int $trendDays = 7): array
    {
        $today = CarbonImmutable::today();
        $completedSales = Sale::query()
            ->where('status', SaleStatus::COMPLETED->value);

        $trend = $this->salesTrend($trendDays, $today);
        $lowStockQuery = $this->lowStockQuery($today);
        $expiringBatchesQuery = $this->expiringBatchesQuery($today);

        return [
            'period' => [
                'from' => $today->subDays($trendDays - 1)->toDateString(),
                'to' => $today->toDateString(),
                'days' => $trendDays,
            ],
            'summary' => [
                'sales_today' => [
                    'count' => (clone $completedSales)
                        ->whereDate('created_at', $today)
                        ->count(),
                    'total' => (float) (clone $completedSales)
                        ->whereDate('created_at', $today)
                        ->sum('total'),
                ],
                'sales_this_month' => [
                    'count' => (clone $completedSales)
                        ->whereBetween('created_at', [
                            $today->startOfMonth(),
                            $today->endOfDay(),
                        ])
                        ->count(),
                    'total' => (float) (clone $completedSales)
                        ->whereBetween('created_at', [
                            $today->startOfMonth(),
                            $today->endOfDay(),
                        ])
                        ->sum('total'),
                ],
                'customers_count' => Customer::query()->count(),
                'active_drugs_count' => Drug::query()
                    ->where('is_active', true)
                    ->count(),
                'pending_purchases_count' => Purchase::query()
                    ->where('status', 'DRAFT')
                    ->count(),
            ],
            'sales_trend' => $trend,
            'inventory' => [
                'stock_units' => $this->availableStockUnits($today),
                'low_stock_count' => (clone $lowStockQuery)->count(),
                'low_stock' => (clone $lowStockQuery)
                    ->orderByRaw('COALESCE(batch_stock.stock_on_hand, 0) asc')
                    ->limit(5)
                    ->get()
                    ->map(fn (object $drug): array => [
                        'id' => (int) $drug->id,
                        'drug_name' => $drug->drug_name,
                        'drug_code' => $drug->drug_code,
                        'stock_on_hand' => (int) $drug->stock_on_hand,
                        'reorder_level' => (int) $drug->reorder_level,
                    ])
                    ->values(),
                'expiring_batches_count' => (clone $expiringBatchesQuery)->count(),
                'expiring_batches' => (clone $expiringBatchesQuery)
                    ->with('drug:id,drug_name,drug_code')
                    ->orderBy('expiry_date')
                    ->limit(5)
                    ->get([
                        'id',
                        'drug_id',
                        'batch_number',
                        'expiry_date',
                        'quantity_available',
                    ])
                    ->map(fn (DrugBatch $batch): array => [
                        'id' => $batch->id,
                        'drug' => [
                            'id' => $batch->drug->id,
                            'name' => $batch->drug->drug_name,
                            'code' => $batch->drug->drug_code,
                        ],
                        'batch_number' => $batch->batch_number,
                        'expiry_date' => $batch->expiry_date->toDateString(),
                        'quantity_available' => $batch->quantity_available,
                    ])
                    ->values(),
            ],
            'recent_sales' => Sale::query()
                ->where('status', SaleStatus::COMPLETED->value)
                ->with('customer:id,customer_name')
                ->latest('created_at')
                ->limit(5)
                ->get([
                    'id',
                    'invoice_number',
                    'customer_id',
                    'total',
                    'created_at',
                ])
                ->map(fn (Sale $sale): array => [
                    'id' => $sale->id,
                    'invoice_number' => $sale->invoice_number,
                    'customer_name' => $sale->customer?->customer_name,
                    'total' => (float) $sale->total,
                    'created_at' => $sale->created_at?->toISOString(),
                ])
                ->values(),
        ];
    }

    private function salesTrend(int $days, CarbonImmutable $today): array
    {
        $start = $today->subDays($days - 1)->startOfDay();
        $dailySales = Sale::query()
            ->where('status', SaleStatus::COMPLETED->value)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $today->addDay()->startOfDay())
            ->selectRaw('DATE(created_at) as sales_date, COUNT(*) as sales_count, SUM(total) as sales_total')
            ->groupByRaw('DATE(created_at)')
            ->get()
            ->keyBy('sales_date');

        return collect(range(0, $days - 1))
            ->map(function (int $offset) use ($start, $dailySales): array {
                $date = $start->addDays($offset)->toDateString();
                $day = $dailySales->get($date);

                return [
                    'date' => $date,
                    'sales_count' => (int) ($day->sales_count ?? 0),
                    'sales_total' => (float) ($day->sales_total ?? 0),
                ];
            })
            ->all();
    }

    private function availableStockUnits(CarbonImmutable $today): int
    {
        return (int) DB::table('drug_batches')
            ->join('drugs', 'drugs.id', '=', 'drug_batches.drug_id')
            ->where('drug_batches.store_id', app(StoreContext::class)->id())
            ->where('drugs.store_id', app(StoreContext::class)->id())
            ->where('drugs.is_active', true)
            ->whereNull('drugs.deleted_at')
            ->whereDate('drug_batches.expiry_date', '>=', $today)
            ->sum('drug_batches.quantity_available');
    }

    private function lowStockQuery(CarbonImmutable $today): Builder
    {
        $batchStock = DB::table('drug_batches')
            ->select('drug_id')
            ->selectRaw('SUM(quantity_available) as stock_on_hand')
            ->whereDate('expiry_date', '>=', $today)
            ->where('store_id', app(StoreContext::class)->id())
            ->groupBy('drug_id');

        return DB::table('drugs')
            ->leftJoinSub($batchStock, 'batch_stock', function ($join): void {
                $join->on('drugs.id', '=', 'batch_stock.drug_id');
            })
            ->where('drugs.is_active', true)
            ->where('drugs.store_id', app(StoreContext::class)->id())
            ->whereNull('drugs.deleted_at')
            ->whereRaw('COALESCE(batch_stock.stock_on_hand, 0) <= drugs.reorder_level')
            ->select([
                'drugs.id',
                'drugs.drug_name',
                'drugs.drug_code',
                'drugs.reorder_level',
            ])
            ->selectRaw('COALESCE(batch_stock.stock_on_hand, 0) as stock_on_hand');
    }

    private function expiringBatchesQuery(CarbonImmutable $today)
    {
        return DrugBatch::query()
            ->where('quantity_available', '>', 0)
            ->whereBetween('expiry_date', [
                $today,
                $today->addDays(30),
            ]);
    }
}
