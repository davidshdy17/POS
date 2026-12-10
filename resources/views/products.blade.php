@extends('layouts.app')
@section('title', 'Produk & stok')
@section('content')
@php
    $productValue = function (string $field, $default) {
        $value = old($field);

        return old('grade_form') === null && is_scalar($value) ? $value : $default;
    };
@endphp
<div class="page-heading"><div><div class="eyebrow">PERSEDIAAN TOKO</div><h1>Produk & stok</h1><p>Kenali isi toko Anda. Isi ulang sebelum persediaan habis.</p></div><a class="btn primary" href="{{ route('purchase') }}"><x-icon name="plus"/> Tambah stok lewat pembelian</a></div>
<div class="split-grid"><section class="panel">
    <div class="panel-heading"><div><h2>{{ request('status') === 'archived' ? 'Arsip produk' : 'Katalog produk' }}</h2>
        @if(request('status') === 'archived')<p>Buka Edit dan centang Produk aktif untuk mengembalikan produk ke katalog.</p>@endif
    </div></div>
    <form class="filter-form" method="GET">
        <label class="search-field"><x-icon name="search"/><input name="q" value="{{ request('q') }}" placeholder="Cari nama atau kode produk" aria-label="Cari produk"></label>
        <select name="status" aria-label="Status stok">
            <option value="">Semua stok</option>
            <option value="low" @selected(request('status') === 'low')>Perlu restock</option>
            <option value="empty" @selected(request('status') === 'empty')>Stok habis</option>
            <option value="archived" @selected(request('status') === 'archived')>Arsip</option>
        </select>
        <button class="btn">Cari</button>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>PRODUK</th><th>HARGA JUAL</th><th>STOK</th><th>STATUS</th><th>AKSI</th></tr></thead>
        <tbody>
            @forelse($products as $p)
                @php
                    $emptyStock = (int) $p->stock_qty === 0;
                    $canRemove = $emptyStock && (int) $p->stock_value === 0;
                    $archived = !$p->active && $canRemove;
                    $low = $p->stock_qty <= $p->minimum_qty;
                @endphp
                <tr>
                    <td><strong>{{ $p->name }}</strong><small>{{ $p->sku }} · {{ $p->category }}</small></td>
                    <td>{{ \App\Support\Pos::money($p->price) }}<small>per {{ $p->unit }}</small></td>
                    <td class="strong">{{ \App\Support\Pos::qty($p->stock_qty) }} {{ $p->unit }}<small>Min. {{ \App\Support\Pos::qty($p->minimum_qty) }}</small></td>
                    <td><span class="badge {{ !$p->active ? 'gray' : ($emptyStock ? 'red' : ($low ? 'amber' : 'green')) }}">{{ $archived ? 'Arsip' : (!$p->active ? 'Nonaktif' : ($emptyStock ? 'Habis' : ($low ? 'Menipis' : 'Tersedia'))) }}</span></td>
                    <td>
                        <div class="button-row">
                            <a class="text-link" href="{{ route('products', ['edit' => $p->id, 'status' => request('status')]) }}">Edit</a>
                            @if($canRemove && !$archived)
                                <form method="POST" action="{{ route('products.remove', $p->id) }}" data-confirm="Keluarkan {{ $p->name }} dari katalog? Produk tanpa riwayat akan dihapus permanen. Produk dengan riwayat akan masuk Arsip.">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn danger small" type="submit">Hapus dari daftar</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><div class="empty"><x-icon name="box"/><strong>Belum ada produk yang sesuai</strong></div></td></tr>
            @endforelse
        </tbody>
    </table></div>
    {{ $products->links('partials.pagination') }}
</section>
<div class="side-stack"><section class="panel form-panel"><span class="section-icon"><x-icon name="box"/></span><h2>{{ $edit ? 'Edit produk' : 'Tambah produk' }}</h2><p class="muted">Stok bertambah saat Anda mencatat pembelian.</p><form method="POST" action="{{ $edit ? route('products.update', $edit->id) : route('products.store') }}">@csrf @if($edit) @method('PUT') @endif
<label>Nama produk<input name="name" required maxlength="100" value="{{ $productValue('name', $edit->name ?? '') }}" placeholder="Contoh: Apel Fuji"></label><div class="field-row"><label>Kode produk<input name="sku" required maxlength="40" value="{{ $productValue('sku', $edit->sku ?? '') }}" placeholder="APL-001"></label><label>Kategori<input name="category" required value="{{ $productValue('category', $edit->category ?? 'Buah') }}" maxlength="60" list="categories"><datalist id="categories"><option>Buah</option><option>Sayur</option><option>Lainnya</option></datalist></label></div>
<div class="field-row"><label>Satuan<select name="unit" @if($edit) disabled @endif><option value="kg" @selected($productValue('unit', $edit->unit ?? 'kg') === 'kg')>Kilogram (kg)</option><option value="pcs" @selected($productValue('unit', $edit->unit ?? '') === 'pcs')>Satuan (pcs)</option></select>@if($edit)<input type="hidden" name="unit" value="{{ $edit->unit }}">@endif</label><label>Stok minimum<input type="number" name="minimum" min="0" max="9999999" step="{{ ($edit->unit ?? '') === 'pcs' ? '1' : '0.001' }}" required value="{{ $productValue('minimum', isset($edit) ? $edit->minimum_qty / 1000 : 5) }}"></label></div><label>Harga jual per kg / pcs (Rp)<input type="number" name="price" min="1" max="100000000" step="1" required value="{{ $productValue('price', $edit->price ?? '') }}" placeholder="25000"></label>
@if($gradingEnabled)
    <label>Batas harga custom per kg / pcs (Rp, opsional)
        <input type="number" name="minimum_sale_price" min="1" max="100000000" step="1" value="{{ $productValue('minimum_sale_price', $edit->minimum_sale_price ?? '') }}">
    </label>
    <p class="hint">Kasir wajib mengisi alasan jika harga custom lebih rendah dari batas ini.</p>
@endif
@if($edit)<label class="checkbox"><input type="checkbox" name="active" value="1" @checked($productValue('active', $edit->active))>Produk aktif dan tersedia di kasir</label><p class="hint">Satuan tidak dapat diubah. Nonaktifkan produk lama dan buat produk baru jika satuannya berubah.</p>@endif
<button class="btn primary full">{{ $edit ? 'Simpan perubahan' : 'Tambahkan produk' }}</button>@if($edit)<a class="btn full mt" href="{{ route('products') }}">Batal edit</a>@endif</form></section>
@if($edit && $gradingEnabled)
    <section class="panel form-panel">
        <h2>Grade dan harga jual</h2>
        <p class="muted">Semua grade {{ $edit->name }} memakai stok produk yang sama.</p>
        @foreach($grades->push(null) as $grade)
            @php
                $gradeForm = $grade ? (string) $grade->id : 'new';
                $retry = old('grade_form') === $gradeForm;
            @endphp
            <details class="subform" @if($retry) open @endif>
                <summary>
                    @if($grade)
                        {{ $grade->name }} · {{ \App\Support\Pos::money($grade->price) }}
                        <span class="badge {{ $grade->active ? 'green' : 'gray' }}">{{ $grade->active ? 'Aktif' : 'Nonaktif' }}</span>
                    @else
                        Tambah grade
                    @endif
                </summary>
                <form method="POST" action="{{ $grade ? route('products.grades.update', [$edit->id, $grade->id]) : route('products.grades.store', $edit->id) }}">
                    @csrf
                    @if($grade) @method('PUT') @endif
                    <input type="hidden" name="grade_form" value="{{ $gradeForm }}">
                    <label>Nama grade
                        <input name="name" required maxlength="80" value="{{ $retry && is_string(old('name')) ? old('name') : ($grade->name ?? '') }}" placeholder="Contoh: Besar">
                    </label>
                    <label>Harga jual per {{ $edit->unit }} (Rp)
                        <input type="number" name="price" min="1" max="100000000" step="1" required value="{{ $retry && is_scalar(old('price')) ? old('price') : ($grade->price ?? '') }}">
                    </label>
                    <input type="hidden" name="active" value="0">
                    <label class="checkbox">
                        <input type="checkbox" name="active" value="1" @checked($retry ? old('active') === '1' : ($grade->active ?? true))>
                        Tersedia di kasir
                    </label>
                    <button class="btn primary full">{{ $grade ? 'Simpan grade' : 'Tambahkan grade' }}</button>
                </form>
            </details>
        @endforeach
    </section>
@endif
</div></div>
@endsection
