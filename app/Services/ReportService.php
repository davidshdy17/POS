<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function activeTransactions(): Builder
    {
        $query = DB::table('transactions');
        if (DB::getSchemaBuilder()->hasColumn('transactions', 'cancelled_at')) {
            $query->whereNull('transactions.cancelled_at');
        }

        return $query;
    }

    public function summary(string $from, string $to): array
    {
        $transactions = $this->activeTransactions()->whereBetween('date', [$from, $to]);
        $sales = (clone $transactions)->where('type', 'sale');
        $revenue = (int) (clone $sales)->sum('total');
        $cogs = (int) (clone $sales)->sum('cost');
        $purchases = (int) (clone $transactions)->where('type', 'purchase')->sum('total');
        $expenses = (int) DB::table('expenses')->whereBetween('date', [$from, $to])->sum('amount');
        $waste = -(int) DB::table('stock_movements')->where('type', 'waste')->whereBetween('date', [$from, $to])->sum('value');

        return compact('revenue', 'cogs', 'purchases', 'expenses', 'waste') + [
            'gross' => $revenue - $cogs, 'net' => $revenue - $cogs - $expenses - $waste,
            'cashflow' => $revenue - $purchases - $expenses,
            'count' => (clone $sales)->count(),
            'discount' => (int) (clone $sales)->sum('discount'),
            'cash' => (int) (clone $sales)->where('payment', 'cash')->sum('total'),
            'noncash' => (int) (clone $sales)->where('payment', '!=', 'cash')->sum('total'),
        ];
    }
}
