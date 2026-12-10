<?php

namespace App\Services;

use App\Support\Pos;
use App\Support\Store;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function activeTransactions(): Builder
    {
        $query = Store::table('transactions');
        if (DB::getSchemaBuilder()->hasColumn('transactions', 'cancelled_at')) {
            $query->whereNull('transactions.cancelled_at');
        }

        return $query;
    }

    public function productProfits(string $from, string $to): Collection
    {
        $rows = Store::table('products')->orderBy('name')->get()->keyBy('id')->map(function (object $product): object {
            return (object) ['id' => $product->id, 'name' => $product->name, 'unit' => $product->unit,
                'qty' => 0, 'revenue' => 0, 'discount' => 0, 'cogs' => 0, 'waste' => 0,
                'shrinkage' => 0, 'adjustment' => 0, 'profit' => 0, 'activity' => false];
        });
        $items = Store::table('transaction_items')
            ->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transactions.owner_id', Store::ownerId())->where('transactions.type', 'sale')
            ->whereNull('transactions.cancelled_at')->whereBetween('transactions.date', [$from, $to])
            ->select('transaction_items.*', 'transactions.subtotal', 'transactions.discount as header_discount')
            ->orderBy('transaction_items.transaction_id')->orderBy('transaction_items.id')->cursor();
        $transactionId = null;
        $cumulative = 0;
        $allocated = 0;
        foreach ($items as $item) {
            if ($transactionId !== $item->transaction_id) {
                $transactionId = $item->transaction_id;
                $cumulative = 0;
                $allocated = 0;
            }
            $cumulative += (int) $item->total;
            $next = $item->subtotal > 0 ? Pos::ratio((int) $item->header_discount, $cumulative, (int) $item->subtotal) : 0;
            $discount = $next - $allocated;
            $allocated = $next;
            $row = $rows->get($item->product_id);
            if ($row) {
                $row->activity = true;
                $row->qty += (int) $item->qty;
                $row->discount += $discount;
                $row->revenue += (int) $item->total - $discount;
                $row->cogs += (int) $item->cost;
            }
        }
        $movements = Store::table('stock_movements')->whereIn('type', ['waste', 'shrinkage', 'adjustment'])
            ->whereBetween('date', [$from, $to])->selectRaw('product_id, type, SUM(value) as value')
            ->groupBy('product_id', 'type')->get();
        foreach ($movements as $movement) {
            if ($row = $rows->get($movement->product_id)) {
                $row->activity = true;
                $row->{$movement->type} += $movement->type === 'adjustment' ? (int) $movement->value : -(int) $movement->value;
            }
        }

        return $rows->map(function (object $row): object {
            $row->profit = $row->revenue - $row->cogs - $row->waste - $row->shrinkage + $row->adjustment;

            return $row;
        })->values();
    }

    public function summary(string $from, string $to): array
    {
        $transactions = $this->activeTransactions()->whereBetween('date', [$from, $to]);
        $sales = (clone $transactions)->where('type', 'sale');
        $revenue = (int) (clone $sales)->sum('total');
        $cogs = (int) (clone $sales)->sum('cost');
        $purchases = (int) (clone $transactions)->where('type', 'purchase')->sum('total');
        $expenses = (int) Store::table('expenses')->whereBetween('date', [$from, $to])->sum('amount');
        $waste = -(int) Store::table('stock_movements')->where('type', 'waste')->whereBetween('date', [$from, $to])->sum('value');
        $shrinkage = -(int) Store::table('stock_movements')->where('type', 'shrinkage')->whereBetween('date', [$from, $to])->sum('value');
        $adjustment = (int) Store::table('stock_movements')->where('type', 'adjustment')->whereBetween('date', [$from, $to])->sum('value');

        return compact('revenue', 'cogs', 'purchases', 'expenses', 'waste', 'shrinkage', 'adjustment') + [
            'gross' => $revenue - $cogs, 'net' => $revenue - $cogs - $expenses - $waste - $shrinkage + $adjustment,
            'cashflow' => $revenue - $purchases - $expenses,
            'count' => (clone $sales)->count(),
            'discount' => (int) (clone $sales)->sum('discount'),
            'cash' => (int) (clone $sales)->where('payment', 'cash')->sum('total'),
            'noncash' => (int) (clone $sales)->where('payment', '!=', 'cash')->sum('total'),
        ];
    }
}
