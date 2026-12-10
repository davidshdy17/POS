<?php

namespace App\Http\Controllers;

use App\Services\InventoryService;
use App\Services\ReportService;
use App\Support\Pos;
use App\Support\Store;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PosController extends Controller
{
    public function dashboard(ReportService $reports): View
    {
        $today = today()->toDateString();

        return view('dashboard', [
            'summary' => $reports->summary($today, $today),
            'low' => Store::table('products')->where('active', true)->whereColumn('stock_qty', '<=', 'minimum_qty')->orderBy('stock_qty')->get(),
            'recent' => Store::table('transactions')->latest('id')->limit(6)->get(),
            'stockValue' => Store::table('products')->sum('stock_value'),
            'productCount' => Store::table('products')->where('active', true)->count(),
            'daily' => Store::table('transactions')->where('type', 'sale')->whereBetween('date', [today()->subDays(6)->toDateString(), $today])
                ->selectRaw('date, SUM(total) AS total')->groupBy('date')->pluck('total', 'date'),
        ]);
    }

    public function products(Request $request): View
    {
        $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:low,empty,archived']);
        $query = Store::table('products')->orderBy('name');
        if ($request->status === 'archived') {
            $query->where('active', false)->where('stock_qty', 0)->where('stock_value', 0);
        } else {
            $query->where(fn ($q) => $q->where('active', true)->orWhere('stock_qty', '>', 0)->orWhere('stock_value', '>', 0));
        }
        if ($request->filled('q')) {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$request->q.'%')->orWhere('sku', 'like', '%'.$request->q.'%'));
        }
        if ($request->status === 'low') {
            $query->whereColumn('stock_qty', '<=', 'minimum_qty');
        }
        if ($request->status === 'empty') {
            $query->where('stock_qty', 0);
        }

        $edit = $request->integer('edit') ? Store::table('products')->find($request->integer('edit')) : null;
        abort_if($request->integer('edit') && ! $edit, 404);
        $gradingEnabled = Schema::hasTable('product_grades');
        $grades = $edit && $gradingEnabled
            ? Store::table('product_grades')->where('product_id', $edit->id)->orderBy('name')->get()
            : collect();

        return view('products', [
            'products' => $query->paginate(15)->withQueryString(),
            'edit' => $edit,
            'gradingEnabled' => $gradingEnabled,
            'grades' => $grades,
        ]);
    }

    public function saveProduct(Request $request, ?int $id = null): RedirectResponse
    {
        if ($id) {
            abort_unless(Store::table('products')->find($id), 404);
        }
        $gradingEnabled = Schema::hasTable('product_grades');
        $data = $request->validate([
            'name' => 'required|string|max:100', 'sku' => ['required', 'string', 'max:40', Rule::unique('products', 'sku')->where('owner_id', Store::ownerId())->ignore($id)],
            'category' => 'required|string|max:60', 'unit' => 'required|in:kg,pcs',
            'price' => 'required|integer|min:1|max:100000000', 'minimum' => 'required|numeric|min:0|max:9999999',
            'minimum_sale_price' => $gradingEnabled ? 'nullable|integer|min:1|max:100000000' : 'prohibited',
        ]);
        $minimum = $id ? 0 : Pos::quantity($data['minimum'], $data['unit']);
        $record = collect($data)->except('minimum')->all() + ['minimum_qty' => $minimum, 'updated_at' => now()];
        if (! $gradingEnabled) {
            unset($record['minimum_sale_price']);
        }
        if ($id) {
            // Unit is immutable after creation so historical and current quantities retain their meaning.
            $product = Store::table('products')->find($id);
            $record['unit'] = $product->unit;
            $record['minimum_qty'] = Pos::quantity($data['minimum'], $product->unit);
            $record['active'] = $request->boolean('active');
            Store::table('products')->where('id', $id)->update($record);
        } else {
            Store::table('products')->insert($record + ['created_at' => now()]);
        }

        return redirect()->route('products')->with('success', 'Produk disimpan. Catat pembelian untuk menambahkan stok.');
    }

    public function removeProduct(int $id, InventoryService $inventory): RedirectResponse
    {
        abort_unless(Store::table('products')->find($id), 404);
        $archived = $inventory->removeEmptyProduct($id);

        return redirect()->route('products')->with('success', $archived
            ? 'Produk dipindahkan ke Arsip. Riwayat transaksi dan mutasi tetap tersimpan.'
            : 'Produk dihapus dari katalog.');
    }

    public function saveGrade(Request $request, int $id, ?int $gradeId = null): RedirectResponse
    {
        abort_unless(Schema::hasTable('product_grades'), 404);
        DB::transaction(function () use ($request, $id, $gradeId) {
            abort_unless(Store::table('products')->where('id', $id)->lockForUpdate()->first(), 404);
            $grades = Store::table('product_grades')->where('product_id', $id);
            $nameRule = Rule::unique('product_grades', 'name')->where('product_id', $id);
            if ($gradeId !== null) {
                $grades->where('id', $gradeId);
                abort_unless($grades->exists(), 404);
                $nameRule->ignore($gradeId);
            }
            $data = $request->validate([
                'name' => ['required', 'string', 'max:80', $nameRule],
                'price' => 'required|integer|min:1|max:100000000',
                'active' => 'required|boolean',
            ]);
            $values = $data + ['updated_at' => now()];
            if ($gradeId !== null) {
                $grades->update($values);
            } else {
                $grades->insert($values + ['product_id' => $id, 'created_at' => now()]);
            }
        }, 3);

        return redirect()->route('products', ['edit' => $id])->with('success', 'Grade produk disimpan.');
    }

    public function register(Request $request): View
    {
        $type = $request->routeIs('purchase') ? 'purchase' : 'sale';
        $pricingEnabled = Schema::hasTable('product_grades');
        $products = Store::table('products')->where('active', true)->orderBy('name')->get();
        if ($type === 'sale' && $pricingEnabled) {
            $grades = Store::table('product_grades')->whereIn('product_id', $products->pluck('id'))
                ->where('active', true)->orderBy('name')->get(['id', 'product_id', 'name', 'price'])->groupBy('product_id');
            foreach ($products as $product) {
                $product->grades = $grades->get($product->id, collect())->values();
            }
        }

        return view('register', ['type' => $type, 'requestKey' => (string) Str::uuid(),
            'pricingEnabled' => $pricingEnabled, 'products' => $products]);
    }

    public function checkout(Request $request, InventoryService $inventory): RedirectResponse
    {
        $pricingEnabled = Schema::hasTable('product_grades');
        $data = $request->validate([
            'type' => 'required|in:sale,purchase', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'request_key' => 'required|uuid', 'party' => 'nullable|string|max:100', 'payment' => 'required|in:cash,qris,transfer',
            'discount' => 'nullable|integer|min:0|max:1000000000', 'paid' => 'nullable|integer|min:0|max:100000000000',
            'note' => 'nullable|string|max:1000', 'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('owner_id', Store::ownerId())],
            'items.*.quantity' => 'required|numeric|gt:0|max:9999999',
            'items.*.price' => 'nullable|integer|min:1|max:100000000',
            'items.*.acquisition_cost' => $pricingEnabled ? 'prohibited_unless:type,purchase|nullable|integer|min:1|max:1000000000000000' : 'prohibited',
            'items.*.grade_id' => $pricingEnabled ? 'prohibited_unless:type,sale|nullable|integer|min:1' : 'prohibited',
            'items.*.expected_price' => 'prohibited_unless:type,sale|nullable|integer|min:1|max:100000000',
            'items.*.custom_price' => $pricingEnabled ? 'prohibited_unless:type,sale|nullable|integer|min:1|max:100000000' : 'prohibited',
            'items.*.price_override_reason' => $pricingEnabled ? 'prohibited_unless:type,sale|nullable|string|max:500' : 'prohibited',
        ]);
        $id = $inventory->transact($data, $request->user()->id);

        return redirect()->route('receipt', $id)->with('success', 'Transaksi berhasil disimpan. Stok telah diperbarui.');
    }

    public function history(Request $request): View
    {
        [$from, $to] = $this->period($request);
        $request->validate(['type' => 'nullable|in:sale,purchase']);

        return view('history', compact('from', 'to') + ['transactions' => Store::table('transactions')
            ->whereBetween('date', [$from, $to])->when($request->type, fn ($q, $type) => $q->where('type', $type))
            ->latest('id')->paginate(20)->withQueryString()]);
    }

    public function receipt(int $id): View
    {
        $transaction = Store::table('transactions')->find($id);
        abort_unless($transaction, 404);

        return view('receipt', compact('transaction') + [
            'items' => Store::table('transaction_items')->where('transaction_id', $id)->get(),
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
            'products' => Store::table('products')->where('active', true)->orderBy('name')->get(),
            'opnameEnabled' => Schema::hasTable('product_grades'),
            'movements' => Store::table('stock_movements')->join('products', 'products.id', '=', 'stock_movements.product_id')
                ->select('stock_movements.*', 'products.name', 'products.unit')->orderByDesc('stock_movements.id')->paginate(20),
        ]);
    }

    public function waste(Request $request, InventoryService $inventory): RedirectResponse
    {
        $shrinkage = $request->routeIs('stock.shrinkage');
        abort_if($shrinkage && ! Schema::hasTable('product_grades'), 404);
        $data = $request->validate(['product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('owner_id', Store::ownerId())],
            'quantity' => 'required|numeric|gt:0|max:9999999', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'note' => 'required|string|max:500']);
        if ($shrinkage) {
            $inventory->shrinkage($data, $request->user()->id);

            return back()->with('success', 'Penyusutan dicatat. Stok dan nilai persediaan sudah dikurangi.');
        }
        $inventory->waste($data, $request->user()->id);

        return back()->with('success', 'Buah rusak dicatat. Stok dan nilai persediaan sudah dikurangi.');
    }

    public function adjustStock(Request $request, InventoryService $inventory): RedirectResponse
    {
        abort_unless(Schema::hasTable('product_grades'), 404);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('owner_id', Store::ownerId())],
            'quantity' => 'required|numeric|min:0|max:9999999',
            'expected_stock_qty' => 'required|integer|min:0',
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'note' => 'required|string|max:500',
        ]);
        $difference = $inventory->adjustStock($data, $request->user()->id);

        return back()->with('success', $difference === 0
            ? 'Stok fisik sesuai dengan catatan.'
            : 'Stock opname dicatat. Stok dan nilai persediaan telah disesuaikan.');
    }

    public function expenses(Request $request): View
    {
        [$from, $to] = $this->period($request);

        return view('expenses', compact('from', 'to') + ['expenses' => Store::table('expenses')
            ->whereBetween('date', [$from, $to])->orderByDesc('date')->paginate(20)->withQueryString()]);
    }

    public function saveExpense(Request $request): RedirectResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'category' => 'required|string|max:60', 'description' => 'required|string|max:250',
            'amount' => 'required|integer|min:1|max:1000000000']);
        Store::table('expenses')->insert($data + ['user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Biaya operasional dicatat.');
    }

    public function reports(Request $request, ReportService $reports): View
    {
        [$from, $to] = $this->period($request);
        $summary = $reports->summary($from, $to);
        $daily = $reports->activeTransactions()->whereBetween('date', [$from, $to])->selectRaw(
            "date, SUM(CASE WHEN type = 'sale' THEN total ELSE 0 END) AS sales, SUM(CASE WHEN type = 'purchase' THEN total ELSE 0 END) AS purchases, SUM(CASE WHEN type = 'sale' THEN cost ELSE 0 END) AS cogs"
        )->groupBy('date')->orderByDesc('date')->get();
        $top = Store::table('transaction_items')->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transactions.type', 'sale')->whereBetween('transactions.date', [$from, $to])
            ->selectRaw('transaction_items.name, transaction_items.unit, SUM(qty) AS qty, SUM(transaction_items.total) AS total')
            ->groupBy('transaction_items.name', 'transaction_items.unit')->orderByDesc('total')->limit(8)->get();

        $gradeSales = collect();
        if (Schema::hasColumn('transaction_items', 'grade_name')) {
            $gradeSales = Store::table('transaction_items')
                ->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
                ->where('transactions.type', 'sale')->whereBetween('transactions.date', [$from, $to])
                ->whereNotNull('transaction_items.grade_name')
                ->selectRaw('transaction_items.name, transaction_items.grade_name, transaction_items.unit, SUM(qty) AS qty, SUM(transaction_items.total) AS total, SUM(transaction_items.cost) AS cost')
                ->groupBy('transaction_items.product_id', 'transaction_items.grade_id', 'transaction_items.name', 'transaction_items.grade_name', 'transaction_items.unit')
                ->orderBy('transaction_items.name')->orderBy('transaction_items.grade_name')->get();
        }

        $request->validate(['product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('owner_id', Store::ownerId())]]);
        $productProfits = $reports->productProfits($from, $to);
        $products = Store::table('products')->orderBy('name')->get(['id', 'name']);
        $selectedProduct = $request->integer('product_id');
        if ($selectedProduct) {
            $productProfits = $productProfits->where('id', $selectedProduct);
        }

        return view('reports', compact('from', 'to', 'summary', 'daily', 'top', 'gradeSales', 'products', 'productProfits', 'selectedProduct'));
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
            foreach (Store::table('expenses')->whereBetween('date', [$from, $to])->cursor() as $e) {
                fputcsv($f, [$e->date, 'Biaya', $e->id, $safe($e->description), '', '', '', $e->amount, ''], ';', '"', '');
            }
            foreach (Store::table('stock_movements')->whereIn('type', ['waste', 'shrinkage', 'adjustment'])->whereBetween('date', [$from, $to])->cursor() as $w) {
                $label = match ($w->type) {
                    'waste' => 'Buah rusak',
                    'shrinkage' => 'Penyusutan',
                    'adjustment' => 'Stock opname',
                };
                fputcsv($f, [$w->date, $label, $w->id, $safe($w->note), '', '', '', '', -$w->value], ';', '"', '');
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
