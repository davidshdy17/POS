<?php

namespace App\Http\Controllers;

use App\Services\InventoryService;
use App\Services\ReportService;
use App\Support\Pos;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PosController extends Controller
{
    public function dashboard(ReportService $reports): View
    {
        $today = today()->toDateString();

        return view('dashboard', [
            'summary' => $reports->summary($today, $today),
            'low' => DB::table('products')->where('active', true)->whereColumn('stock_qty', '<=', 'minimum_qty')->orderBy('stock_qty')->get(),
            'recent' => DB::table('transactions')->latest('id')->limit(6)->get(),
            'stockValue' => DB::table('products')->sum('stock_value'),
            'productCount' => DB::table('products')->where('active', true)->count(),
            'daily' => DB::table('transactions')->where('type', 'sale')->whereBetween('date', [today()->subDays(6)->toDateString(), $today])
                ->selectRaw('date, SUM(total) AS total')->groupBy('date')->pluck('total', 'date'),
        ]);
    }

    public function products(Request $request): View
    {
        $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:low,empty']);
        $query = DB::table('products')->orderBy('name');
        if ($request->filled('q')) {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$request->q.'%')->orWhere('sku', 'like', '%'.$request->q.'%'));
        }
        if ($request->status === 'low') {
            $query->whereColumn('stock_qty', '<=', 'minimum_qty');
        }
        if ($request->status === 'empty') {
            $query->where('stock_qty', 0);
        }

        return view('products', ['products' => $query->paginate(15)->withQueryString(),
            'edit' => $request->integer('edit') ? DB::table('products')->find($request->integer('edit')) : null]);
    }

    public function saveProduct(Request $request, ?int $id = null): RedirectResponse
    {
        if ($id) {
            abort_unless(DB::table('products')->find($id), 404);
        }
        $data = $request->validate([
            'name' => 'required|string|max:100', 'sku' => 'required|string|max:40|unique:products,sku'.($id ? ','.$id : ''),
            'category' => 'required|string|max:60', 'unit' => 'required|in:kg,pcs',
            'price' => 'required|integer|min:1|max:100000000', 'minimum' => 'required|numeric|min:0|max:9999999',
        ]);
        $minimum = $id ? 0 : Pos::quantity($data['minimum'], $data['unit']);
        $record = collect($data)->except('minimum')->all() + ['minimum_qty' => $minimum, 'updated_at' => now()];
        if ($id) {
            // Unit is immutable after creation so historical and current quantities retain their meaning.
            $product = DB::table('products')->find($id);
            $record['unit'] = $product->unit;
            $record['minimum_qty'] = Pos::quantity($data['minimum'], $product->unit);
            $record['active'] = $request->boolean('active');
            DB::table('products')->where('id', $id)->update($record);
        } else {
            DB::table('products')->insert($record + ['created_at' => now()]);
        }

        return redirect()->route('products')->with('success', 'Produk disimpan. Catat pembelian untuk menambahkan stok.');
    }

    public function register(Request $request): View
    {
        $type = $request->routeIs('purchase') ? 'purchase' : 'sale';

        return view('register', ['type' => $type, 'requestKey' => (string) Str::uuid(),
            'products' => DB::table('products')->where('active', true)->orderBy('name')->get()]);
    }

    public function checkout(Request $request, InventoryService $inventory): RedirectResponse
    {
        $data = $request->validate([
            'type' => 'required|in:sale,purchase', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'request_key' => 'required|uuid', 'party' => 'nullable|string|max:100', 'payment' => 'required|in:cash,qris,transfer',
            'discount' => 'nullable|integer|min:0|max:1000000000', 'paid' => 'nullable|integer|min:0|max:100000000000',
            'note' => 'nullable|string|max:1000', 'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0|max:9999999',
            'items.*.price' => 'required_if:type,purchase|nullable|integer|min:1|max:100000000',
        ]);
        $id = $inventory->transact($data, $request->user()->id);

        return redirect()->route('receipt', $id)->with('success', 'Transaksi berhasil disimpan. Stok telah diperbarui.');
    }

    public function history(Request $request): View
    {
        [$from, $to] = $this->period($request);
        $request->validate(['type' => 'nullable|in:sale,purchase']);

        return view('history', compact('from', 'to') + ['transactions' => DB::table('transactions')
            ->whereBetween('date', [$from, $to])->when($request->type, fn ($q, $type) => $q->where('type', $type))
            ->latest('id')->paginate(20)->withQueryString()]);
    }

    public function receipt(int $id): View
    {
        $transaction = DB::table('transactions')->find($id);
        abort_unless($transaction, 404);

        return view('receipt', compact('transaction') + [
            'items' => DB::table('transaction_items')->where('transaction_id', $id)->get(),
            'cashier' => DB::table('users')->where('id', $transaction->user_id)->value('name'),
            'cancellationEnabled' => property_exists($transaction, 'cancelled_at'),
            'cancelledBy' => ! empty($transaction->cancelled_by) ? DB::table('users')->where('id', $transaction->cancelled_by)->value('name') : null,
        ]);
    }

    public function cancelPurchase(Request $request, int $id, InventoryService $inventory): RedirectResponse
    {
        $data = $request->validate(['cancellation_reason' => 'required|string|min:5|max:500']);
        $cancelled = $inventory->cancelPurchase($id, $data['cancellation_reason'], $request->user()->id);

        return redirect()->route('receipt', $id)->with('success', $cancelled
            ? 'Pembelian dibatalkan. Stok, nilai persediaan dan laporan telah disesuaikan.'
            : 'Pembelian ini sudah dibatalkan sebelumnya.');
    }

    public function stock(): View
    {
        return view('stock', [
            'products' => DB::table('products')->where('active', true)->orderBy('name')->get(),
            'movements' => DB::table('stock_movements')->join('products', 'products.id', '=', 'stock_movements.product_id')
                ->select('stock_movements.*', 'products.name', 'products.unit')->orderByDesc('stock_movements.id')->paginate(20),
        ]);
    }

    public function waste(Request $request, InventoryService $inventory): RedirectResponse
    {
        $data = $request->validate(['product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|gt:0|max:9999999', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'note' => 'required|string|max:500']);
        $inventory->waste($data, $request->user()->id);

        return back()->with('success', 'Buah rusak dicatat. Stok dan nilai persediaan sudah dikurangi.');
    }

    public function expenses(Request $request): View
    {
        [$from, $to] = $this->period($request);

        return view('expenses', compact('from', 'to') + ['expenses' => DB::table('expenses')
            ->whereBetween('date', [$from, $to])->orderByDesc('date')->paginate(20)->withQueryString()]);
    }

    public function saveExpense(Request $request): RedirectResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'category' => 'required|string|max:60', 'description' => 'required|string|max:250',
            'amount' => 'required|integer|min:1|max:1000000000']);
        DB::table('expenses')->insert($data + ['user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Biaya operasional dicatat.');
    }

    public function reports(Request $request, ReportService $reports): View
    {
        [$from, $to] = $this->period($request);
        $summary = $reports->summary($from, $to);
        $daily = $reports->activeTransactions()->whereBetween('date', [$from, $to])->selectRaw(
            "date, SUM(CASE WHEN type = 'sale' THEN total ELSE 0 END) AS sales, SUM(CASE WHEN type = 'purchase' THEN total ELSE 0 END) AS purchases, SUM(CASE WHEN type = 'sale' THEN cost ELSE 0 END) AS cogs"
        )->groupBy('date')->orderByDesc('date')->get();
        $top = DB::table('transaction_items')->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transactions.type', 'sale')->whereBetween('transactions.date', [$from, $to])
            ->selectRaw('transaction_items.name, transaction_items.unit, SUM(qty) AS qty, SUM(transaction_items.total) AS total')
            ->groupBy('transaction_items.name', 'transaction_items.unit')->orderByDesc('total')->limit(8)->get();

        return view('reports', compact('from', 'to', 'summary', 'daily', 'top'));
    }

    public function export(Request $request, ReportService $reports): StreamedResponse
    {
        [$from, $to] = $this->period($request);

        return response()->streamDownload(function () use ($from, $to, $reports) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Tanggal', 'Jenis', 'Nomor', 'Pelanggan / pemasok / keterangan', 'Pembayaran', 'Subtotal', 'Diskon', 'Total', 'HPP / kerugian'], ';', '"', '');
            $safe = fn ($v) => preg_match('/^[=+\-@\t\r\n]/', (string) $v) ? "'".$v : $v;
            foreach ($reports->activeTransactions()->whereBetween('date', [$from, $to])->orderBy('date')->cursor() as $t) {
                fputcsv($f, [$t->date, $t->type === 'sale' ? 'Penjualan' : 'Pembelian', $t->id, $safe($t->party), $t->payment, $t->subtotal, $t->discount, $t->total, $t->cost], ';', '"', '');
            }
            foreach (DB::table('expenses')->whereBetween('date', [$from, $to])->cursor() as $e) {
                fputcsv($f, [$e->date, 'Biaya', $e->id, $safe($e->description), '', '', '', $e->amount, ''], ';', '"', '');
            }
            foreach (DB::table('stock_movements')->where('type', 'waste')->whereBetween('date', [$from, $to])->cursor() as $w) {
                fputcsv($f, [$w->date, 'Buah rusak', $w->id, $safe($w->note), '', '', '', '', -$w->value], ';', '"', '');
            }
            fclose($f);
        }, 'laporan-'.$from.'-'.$to.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function period(Request $request): array
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $from = $request->input('from', today()->startOfMonth()->toDateString());
        $to = $request->input('to', today()->toDateString());
        abort_if($from > $to, 422, 'Tanggal akhir harus setelah tanggal awal.');

        return [$from, $to];
    }
}
