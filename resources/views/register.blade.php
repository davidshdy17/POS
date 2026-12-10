@extends('layouts.app')
@section('title', $type === 'sale' ? 'Kasir' : 'Pembelian')
@section('content')
<div class="page-heading"><div><div class="eyebrow">{{ $type === 'sale' ? 'LAYANI DENGAN MUDAH' : 'ISI KEMBALI PERSEDIAAN' }}</div><h1>{{ $type === 'sale' ? 'Kasir penjualan' : 'Catat pembelian' }}</h1><p>{{ $type === 'sale' ? 'Pilih produk, masukkan berat atau jumlah, lalu selesaikan pembayaran.' : 'Catat barang dari pemasok. Stok dan harga pokok diperbarui otomatis.' }}</p></div><a class="btn" href="{{ route('history') }}"><x-icon name="history"/> Riwayat transaksi</a></div>
<form id="checkout-form" action="{{ route('checkout') }}" method="POST">@csrf<input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
<div class="register-grid"><section class="panel catalog-panel">
    <div class="panel-heading"><h2>Pilih produk</h2><span class="badge blue">{{ $products->count() }} produk</span></div>
    <div class="catalog-search"><label class="search-field"><x-icon name="search"/><input type="search" id="product-search" placeholder="Cari buah atau kode produk…" aria-label="Cari produk"></label></div>
    <div class="product-grid" id="product-grid">
        @forelse($products as $p)
            <button type="button" class="product-tile" data-product="{{ $p->id }}" data-search="{{ mb_strtolower($p->name.' '.$p->sku) }}" @disabled($type === 'sale' && $p->stock_qty <= 0)>
                <div class="tile-top"><span class="fruit-icon"><x-icon name="leaf"/></span><span class="badge {{ $p->stock_qty === 0 ? 'red' : 'gray' }}">{{ \App\Support\Pos::qty($p->stock_qty) }} {{ $p->unit }}</span></div>
                <strong>{{ $p->name }}</strong><small>{{ $p->sku }} · {{ $p->category }}</small>
                <div class="tile-bottom">
                    @if($type === 'sale')
                        <span>{{ \App\Support\Pos::money($p->price) }}<small>/ {{ $p->unit }}</small></span>
                    @else
                        <span>Catat pembelian</span>
                    @endif
                    <span class="tile-add">+</span>
                </div>
            </button>
        @empty
            <div class="empty"><x-icon name="box"/><strong>Tambahkan produk terlebih dahulu</strong><p>Katalog Anda masih kosong.</p><a href="{{ route('products') }}" class="btn small">Buka produk</a></div>
        @endforelse
    </div>
    <p class="hint catalog-hint">{{ $type === 'sale' ? 'Klik produk untuk mengisi jumlah dan harga.' : 'Klik produk untuk mengisi jumlah dan biaya pembelian.' }}</p>
    <p class="empty" id="no-results" hidden>Produk tidak ditemukan.</p>
</section>
<aside class="panel cart-panel"><div class="panel-heading"><h2>{{ $type === 'sale' ? 'Keranjang belanja' : 'Daftar pembelian' }}</h2><span id="cart-count" class="count-badge">0</span></div>
<section id="line-editor" class="line-editor" hidden aria-labelledby="line-title">
    <h3 id="line-title"></h3>
    <p id="line-stock" class="hint" hidden></p>
    @if($type === 'sale')
        <label id="line-grade-field" hidden>Grade (opsional)
            <select id="line-grade"></select>
        </label>
    @elseif($pricingEnabled)
        <label>Cara memasukkan harga
            <select id="line-purchase-mode">
                <option value="bulk">Borongan (total biaya)</option>
                <option value="unit">Harga beli per kg / pcs</option>
            </select>
        </label>
    @endif
    <label><span id="line-quantity-label">Jumlah</span>
        <input type="number" id="line-quantity" inputmode="decimal">
    </label>
    @if($type === 'sale')
        <p id="line-catalogue-price" class="hint"></p>
        @if($pricingEnabled)
            <label class="checkbox"><input type="checkbox" id="line-custom">Gunakan harga custom</label>
        @endif
    @endif
    <label id="line-price-field" hidden><span id="line-price-label">Harga (Rp)</span>
        <input type="number" id="line-price" inputmode="numeric" min="1" step="1">
    </label>
    @if($type === 'sale')
        <label id="line-reason-field" hidden>
            <span id="line-reason-label">Alasan harga custom</span>
            <input id="line-reason" maxlength="500" autocomplete="off">
        </label>
    @endif
    <p id="line-bulk-help" class="hint" hidden>Masukkan total termasuk ongkos angkut bila dibebankan ke barang. Biaya yang sama cukup dicatat di sini.</p>
    <p id="line-hpp" class="hint" hidden></p>
    <div class="summary-line"><span>Subtotal item</span><strong id="line-subtotal" aria-live="polite">Rp 0</strong></div>
    <p id="line-error" class="notice error" role="alert" hidden></p>
    <div class="button-row">
        <button type="button" class="btn primary" id="line-save">Tambahkan ke daftar</button>
        <button type="button" class="btn" id="line-cancel">Batal</button>
    </div>
</section>
<div id="cart-items"></div><div id="cart-empty" class="empty compact"><x-icon name="cart"/><strong>Belum ada produk</strong><p>Klik produk untuk menambahkannya.</p></div><div class="cart-details"><div class="field-row"><label>Tanggal<input type="date" name="date" required max="{{ today()->toDateString() }}" value="{{ old('date', today()->toDateString()) }}"></label><label>{{ $type === 'sale' ? 'Pelanggan (opsional)' : 'Pemasok (opsional)' }}<input name="party" maxlength="100" value="{{ old('party') }}" placeholder="{{ $type === 'sale' ? 'Pelanggan umum' : 'Nama pemasok' }}"></label></div><label>Pembayaran<select name="payment" id="payment"><option value="cash" @selected(old('payment')==='cash')>Tunai</option><option value="qris" @selected(old('payment')==='qris')>QRIS</option><option value="transfer" @selected(old('payment')==='transfer')>Transfer bank</option></select></label><div class="summary-line"><span>Subtotal</span><strong id="subtotal">Rp 0</strong></div>
@if($type === 'sale')<label class="inline-label">Diskon (Rp)<input type="number" id="discount" name="discount" min="0" max="1000000000" value="{{ old('discount', 0) }}"></label>@endif
<div class="total-line"><span>Total {{ $type === 'sale' ? 'bayar' : 'pembelian' }}</span><strong id="total">Rp 0</strong></div>
@if($type === 'sale')<label id="paid-field">Uang diterima (Rp)<input type="number" name="paid" id="paid" min="0" max="100000000000" step="1" value="{{ old('paid') }}" placeholder="Masukkan uang pelanggan"></label><div class="summary-line change-line"><span>Kembalian</span><strong id="change">Rp 0</strong></div>@else<p class="hint">Pembelian dicatat lunas. Harga beli digunakan untuk nilai persediaan rata-rata.</p>@endif
<label>Catatan (opsional)<input name="note" maxlength="1000" value="{{ old('note') }}" placeholder="Catatan transaksi"></label><button id="checkout-button" class="btn primary full" type="submit" disabled><x-icon name="check"/>{{ $type === 'sale' ? 'Selesaikan pembayaran' : 'Simpan pembelian' }}</button><p class="hint centered">Pastikan rincian benar sebelum menyimpan.</p><noscript><p class="notice error">Aktifkan JavaScript untuk memakai kasir.</p></noscript></div></aside></div></form>
@endsection
@push('scripts')
<script type="application/json" id="register-data">{!! \Illuminate\Support\Js::encode([
    'type' => $type, 'pricingEnabled' => $pricingEnabled, 'products' => $products, 'old' => old('items', []),
]) !!}</script>
<script src="{{ asset('js/register.js') }}?v={{ filemtime(public_path('js/register.js')) }}" defer></script>
@endpush
