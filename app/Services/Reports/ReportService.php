<?php

namespace App\Services\Reports;

use App\Models\DrugBatch;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Support\StoreContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function build(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->endOfDay();

        $sales = Sale::query()->whereBetween('created_at', [$start, $end]);
        $purchases = Purchase::query()->whereBetween('purchase_date', [$start->toDateString(), $end->toDateString()]);
        $returns = SaleReturn::query()->whereBetween('created_at', [$start, $end]);
        $movements = StockMovement::query()->whereBetween('created_at', [$start, $end]);

        return [
            'period' => ['from' => $start->toDateString(), 'to' => $end->toDateString()],
            'sales' => [
                'count' => (clone $sales)->where('status', 'COMPLETED')->count(),
                'total' => (float) (clone $sales)->where('status', 'COMPLETED')->sum('total'),
                'cancelled_count' => (clone $sales)->where('status', 'CANCELLED')->count(),
                'daily' => (clone $sales)->where('status', 'COMPLETED')
                    ->selectRaw('DATE(created_at) as date, COUNT(*) as count, SUM(total) as total')
                    ->groupByRaw('DATE(created_at)')->orderBy('date')->get()
                    ->map(fn ($row): array => ['date' => $row->date, 'count' => (int) $row->count, 'total' => (float) $row->total])
                    ->all(),
            ],
            'purchases' => [
                'count' => (clone $purchases)->count(),
                'total' => (float) (clone $purchases)->where('status', 'RECEIVED')->sum('total'),
                'by_status' => (clone $purchases)->select('status')->selectRaw('COUNT(*) as count, SUM(total) as total')
                    ->groupBy('status')->orderBy('status')->get()
                    ->map(fn ($row): array => ['status' => $row->status, 'count' => (int) $row->count, 'total' => (float) $row->total])
                    ->all(),
            ],
            'returns' => [
                'count' => (clone $returns)->count(),
                'refund_total' => (float) (clone $returns)->where('refund_status', 'REFUNDED')->sum('refund_amount'),
                'pending_count' => (clone $returns)->where('refund_status', 'PENDING')->count(),
            ],
            'inventory' => [
                'available_units' => (int) DrugBatch::query()->whereDate('expiry_date', '>=', today())->sum('quantity_available'),
                'low_stock_drugs' => DB::table('drugs')
                    ->leftJoin('drug_batches', function ($join): void {
                        $join->on('drugs.id', '=', 'drug_batches.drug_id')->whereDate('drug_batches.expiry_date', '>=', today());
                        $join->where('drug_batches.store_id', app(StoreContext::class)->id());
                    })
                    ->where('drugs.store_id', app(StoreContext::class)->id())
                    ->where('drugs.is_active', true)->whereNull('drugs.deleted_at')
                    ->groupBy('drugs.id', 'drugs.drug_name', 'drugs.reorder_level')
                    ->havingRaw('COALESCE(SUM(drug_batches.quantity_available), 0) <= drugs.reorder_level')
                    ->get(['drugs.id'])->count(),
                'expiring_batches' => DrugBatch::query()->where('quantity_available', '>', 0)
                    ->whereBetween('expiry_date', [today(), today()->addDays(30)])->count(),
                'movements_by_type' => (clone $movements)->select('movement_type')
                    ->selectRaw('COUNT(*) as count, SUM(quantity) as quantity')
                    ->groupBy('movement_type')->orderBy('movement_type')->get()
                    ->map(fn ($row): array => ['type' => $row->movement_type, 'count' => (int) $row->count, 'quantity' => (int) $row->quantity])
                    ->all(),
            ],
        ];
    }

    public function export(string $report, string $from, string $to): array
    {
        [$start, $end] = [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay()];

        return match ($report) {
            'sales' => Sale::query()->whereBetween('created_at', [$start, $end])
                ->orderBy('created_at')->get(['invoice_number', 'status', 'subtotal', 'discount', 'tax', 'total', 'created_at'])
                ->map(fn (Sale $row): array => [$row->invoice_number, $row->status->value ?? $row->status, $row->subtotal, $row->discount, $row->tax, $row->total, $row->created_at?->toDateTimeString()])->all(),
            'purchases' => Purchase::query()->whereBetween('purchase_date', [$start->toDateString(), $end->toDateString()])
                ->with('supplier:id,supplier_name')->orderBy('purchase_date')
                ->get(['invoice_number', 'supplier_id', 'status', 'subtotal', 'discount', 'tax', 'total', 'purchase_date'])
                ->map(fn (Purchase $row): array => [$row->invoice_number, $row->supplier?->supplier_name, $row->status->value ?? $row->status, $row->subtotal, $row->discount, $row->tax, $row->total, $row->purchase_date?->toDateString()])->all(),
            'returns' => SaleReturn::query()->whereBetween('created_at', [$start, $end])
                ->orderBy('created_at')->get(['return_number', 'status', 'refund_status', 'refund_method', 'refund_amount', 'reason', 'created_at'])
                ->map(fn (SaleReturn $row): array => [$row->return_number, $row->status, $row->refund_status, $row->refund_method, $row->refund_amount, $row->reason, $row->created_at?->toDateTimeString()])->all(),
            'inventory' => StockMovement::query()->whereBetween('created_at', [$start, $end])
                ->with('drug:id,drug_name', 'createdBy:id,username')->orderBy('created_at')
                ->get(['drug_id', 'created_by', 'movement_type', 'quantity', 'quantity_before', 'quantity_after', 'reference_type', 'reference_id', 'notes', 'created_at'])
                ->map(fn (StockMovement $row): array => [$row->drug?->drug_name, $row->movement_type->value, $row->quantity, $row->quantity_before, $row->quantity_after, $row->createdBy?->username, $row->reference_type, $row->reference_id, $row->notes, $row->created_at?->toDateTimeString()])->all(),
        };
    }

    public function exportHeaders(string $report): array
    {
        return match ($report) {
            'sales' => ['Invoice', 'Status', 'Subtotal', 'Discount', 'Tax', 'Total', 'Created at'],
            'purchases' => ['Invoice', 'Supplier', 'Status', 'Subtotal', 'Discount', 'Tax', 'Total', 'Purchase date'],
            'returns' => ['Return number', 'Status', 'Refund status', 'Refund method', 'Refund amount', 'Reason', 'Created at'],
            'inventory' => ['Drug', 'Movement type', 'Quantity', 'Before', 'After', 'User', 'Reference type', 'Reference ID', 'Notes', 'Created at'],
        };
    }
}