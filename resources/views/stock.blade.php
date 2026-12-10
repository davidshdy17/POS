@extends('layouts.app')
@section('title', 'Mutasi & buah rusak')
@section('content')
@php
    $stockValue = function (string $form, string $field, string $default = ''): string {
        $value = old($field);

        return old('stock_form') === $form && is_scalar($value) ? (string) $value : $default;
    };
@endphp
<div class="page-heading">
    <div>
        <div class="eyebrow">SETIAP BUAH TERHITUNG</div>
        <h1>Mutasi & buah rusak</h1>
        <p>Lacak stok masuk, stok keluar, dan hasil penghitungan fisik.</p>
    </div>
    <a class="btn" href="{{ route('products') }}"><x-icon name="box"/> Lihat stok</a>
</div>
<div class="split-grid">
    <section class="panel">
        <div class="panel-heading"><div><h2>Pergerakan persediaan</h2><p>Urutan pencatatan terbaru</p></div></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>TANGGAL / PRODUK</th><th>AKTIVITAS</th><th class="right">PERUBAHAN</th><th class="right">SISA STOK</th></tr></thead>
                <tbody>
                    @forelse($movements as $m)
                        @php
                            $labels = ['purchase' => 'Pembelian', 'sale' => 'Penjualan', 'waste' => 'Buah rusak', 'shrinkage' => 'Penyusutan', 'adjustment' => 'Stock opname', 'purchase_cancel' => 'Pembelian dibatalkan'];
                            $colors = ['purchase' => 'blue', 'sale' => 'green', 'waste' => 'red', 'shrinkage' => 'amber', 'adjustment' => 'blue', 'purchase_cancel' => 'red'];
                            $emptied = $m->type === 'adjustment' && $m->qty < 0 && (int) $m->balance === 0;
                        @endphp
                        <tr>
                            <td><strong>{{ $m->name }}</strong><small>{{ \Carbon\Carbon::parse($m->date)->format('d/m/Y') }} · {{ $m->note ?: 'Tanpa catatan' }}</small></td>
                            <td>
                                <span class="badge {{ $emptied ? 'red' : ($colors[$m->type] ?? 'gray') }}">{{ $emptied ? 'Pengosongan stok' : ($labels[$m->type] ?? $m->type) }}</span>
                                @if($m->transaction_id)<small><a class="text-link" href="{{ route('receipt', $m->transaction_id) }}">Transaksi #{{ $m->transaction_id }}</a></small>@endif
                            </td>
                            <td class="right {{ $m->qty > 0 ? 'positive' : ($m->qty < 0 ? 'negative' : '') }} strong">{{ $m->qty > 0 ? '+' : ($m->qty < 0 ? '−' : '') }}{{ \App\Support\Pos::qty(abs($m->qty)) }} {{ $m->unit }}</td>
                            <td class="right">{{ \App\Support\Pos::qty($m->balance) }} {{ $m->unit }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4"><div class="empty"><x-icon name="leaf"/><strong>Belum ada pergerakan stok</strong><p>Riwayat stok masuk dan keluar muncul di sini.</p></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $movements->links('partials.pagination') }}
    </section>
    <div class="side-stack">
        @if($opnameEnabled)
            <section class="panel form-panel">
                <span class="section-icon"><x-icon name="box"/></span>
                <h2>Stock opname</h2>
                <p class="muted">Masukkan stok fisik yang benar-benar tersedia. Sistem mencatat selisihnya.</p>
                <form method="POST" action="{{ route('stock.adjust') }}" id="opname-form" data-stock-count data-confirm="Simpan hasil stock opname dan sesuaikan stok?">
                    @csrf
                    <input type="hidden" name="stock_form" value="opname">
                    <input type="hidden" name="expected_stock_qty">
                    <label>Produk
                        <select name="product_id" required>
                            <option value="">Pilih produk</option>
                            @foreach($products as $p)
                                <option value="{{ $p->id }}" data-unit="{{ $p->unit }}" data-stock="{{ $p->stock_qty }}" @selected($stockValue('opname', 'product_id') === (string) $p->id)>{{ $p->name }} · {{ \App\Support\Pos::qty($p->stock_qty) }} {{ $p->unit }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="field-row">
                        <label>Stok fisik (kg / pcs)<input name="quantity" type="number" inputmode="decimal" step="0.001" min="0" max="9999999" value="{{ $stockValue('opname', 'quantity') }}" required placeholder="23.5"></label>
                        <label>Tanggal<input name="date" type="date" value="{{ $stockValue('opname', 'date', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></label>
                    </div>
                    <label>Alasan penyesuaian<textarea name="note" required maxlength="500" rows="3" placeholder="Contoh: koreksi setelah hitung stok akhir hari">{{ $stockValue('opname', 'note') }}</textarea></label>
                    <div class="info-box" id="opname-preview" aria-live="polite" hidden></div>
                    <button class="btn primary full" type="submit" disabled>Simpan stock opname</button>
                    <button class="btn danger full" type="button" data-stock-clear disabled>Kosongkan stok</button>
                    <noscript><p class="notice error">Aktifkan JavaScript untuk melihat selisih dan menyimpan stock opname.</p></noscript>
                </form>
            </section>
        @endif
        <section class="panel form-panel">
            <span class="section-icon amber-icon"><x-icon name="leaf"/></span>
            <h2>Catat stok keluar</h2>
            <p class="muted">Pilih aktivitas sesuai penyebabnya. Nilai barang keluar dihitung dari harga pokok rata-rata.</p>
            @foreach($opnameEnabled ? ['waste' => 'Buah rusak', 'shrinkage' => 'Penyusutan'] : ['waste' => 'Buah rusak'] as $form => $title)
                <details class="subform" @if(old('stock_form') === $form || ($form === 'waste' && old('stock_form') !== 'shrinkage')) open @endif>
                    <summary>{{ $title }}</summary>
                    <form method="POST" action="{{ route($form === 'waste' ? 'waste' : 'stock.shrinkage') }}" data-stock-outflow data-confirm="Catat {{ mb_strtolower($title) }} dan kurangi stok?">
                        @csrf
                        <input type="hidden" name="stock_form" value="{{ $form }}">
                        <label>Produk
                            <select name="product_id" required>
                                <option value="">Pilih produk</option>
                                @foreach($products as $p)
                                    <option value="{{ $p->id }}" data-unit="{{ $p->unit }}" data-stock="{{ $p->stock_qty }}" @selected($stockValue($form, 'product_id') === (string) $p->id)>{{ $p->name }} · sisa {{ \App\Support\Pos::qty($p->stock_qty) }} {{ $p->unit }}</option>
                                @endforeach
                            </select>
                        </label>
                        <div class="field-row">
                            <label>Jumlah (kg / pcs)<input name="quantity" type="number" inputmode="decimal" step="0.001" min="0.001" max="9999999" value="{{ $stockValue($form, 'quantity') }}" required placeholder="0.5"></label>
                            <label>Tanggal<input name="date" type="date" value="{{ $stockValue($form, 'date', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></label>
                        </div>
                        <label>Penyebab / keterangan<textarea name="note" required maxlength="500" rows="3" placeholder="{{ $form === 'waste' ? 'Contoh: pisang terlalu matang dan busuk' : 'Contoh: berat berkurang saat penyimpanan' }}">{{ $stockValue($form, 'note') }}</textarea></label>
                        <button class="btn primary full">Simpan {{ mb_strtolower($title) }}</button>
                    </form>
                </details>
            @endforeach
        </section>
    </div>
</div>
@endsection
