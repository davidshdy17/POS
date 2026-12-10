@extends('layouts.app')
@section('title', 'Ringkasan')
@section('content')
<div class="page-heading"><div><div class="eyebrow">SEKILAS USAHA ANDA</div><h1>Selamat {{ now()->hour < 11 ? 'pagi' : (now()->hour < 15 ? 'siang' : (now()->hour < 18 ? 'sore' : 'malam')) }}, {{ explode(' ', auth()->user()->name)[0] }} <span class="wave">☀</span></h1><p>Pantau toko hari ini, lalu lanjutkan hal baik berikutnya.</p></div><a class="btn primary" href="{{ route('register') }}"><x-icon name="plus"/> Transaksi baru</a></div>
<div class="stats-grid">
 @foreach([['Penjualan hari ini',$summary['revenue'],'cart','Dari '.$summary['count'].' transaksi penjualan'],['Laba bersih hari ini',$summary['net'],'chart','Setelah HPP, biaya dan selisih stok'],['Pembelian hari ini',$summary['purchases'],'bag','Pembayaran pengadaan barang'],['Nilai persediaan',$stockValue,'box',$productCount.' produk aktif dalam katalog']] as [$label,$value,$icon,$sub])
 <article class="stat-card"><div class="stat-top"><span>{{ $label }}</span><span class="stat-icon"><x-icon :name="$icon"/></span></div><div class="stat-number">{{ \App\Support\Pos::money($value) }}</div><small>{{ $sub }}</small></article>
 @endforeach
</div>
<div class="dashboard-grid"><section class="panel"><div class="panel-heading"><div><h2>Penjualan 7 hari terakhir</h2><p>Gambaran aktivitas toko Anda</p></div><span class="badge blue">MINGGU INI</span></div>
@php
    $points = collect(range(6, 0))->map(function ($i) use ($daily) {
        $date = today()->subDays($i);
        return ['label' => $date->format('d/m'), 'value' => (int) ($daily[$date->toDateString()] ?? 0)];
    });
@endphp
<x-line-chart :points="$points" title="Penjualan 7 hari terakhir"/>
<div class="chart-footer"><span class="legend-dot"></span> Total penjualan setelah diskon <span class="push-right">{{ today()->subDays(6)->format('d M') }} – {{ today()->format('d M Y') }}</span></div></section>
<section class="panel restock-panel"><div class="panel-heading"><div><h2>Perlu restock</h2><p>Jaga rak tetap terisi</p></div><span class="count-badge">{{ $low->count() }}</span></div>
@forelse($low->take(5) as $p)<div class="stock-row"><span class="product-avatar"><x-icon name="leaf"/></span><div><strong>{{ $p->name }}</strong><small>Batas minimum {{ \App\Support\Pos::qty($p->minimum_qty) }} {{ $p->unit }}</small></div><span class="badge {{ $p->stock_qty === 0 ? 'red' : 'amber' }}">{{ $p->stock_qty === 0 ? 'Habis' : \App\Support\Pos::qty($p->stock_qty).' '.$p->unit }}</span></div>@empty<div class="empty compact"><x-icon name="check"/><strong>{{ $productCount ? 'Stok masih aman' : 'Katalog masih kosong' }}</strong><p>{{ $productCount ? 'Semua produk di atas batas minimum.' : 'Tambahkan produk dan catat pembelian pertama.' }}</p></div>@endforelse
<a class="panel-link" href="{{ route('products', ['status' => 'low']) }}">Lihat persediaan <x-icon name="arrow"/></a></section></div>
<section class="panel"><div class="panel-heading"><div><h2>Transaksi terbaru</h2><p>Catatan terakhir dari toko Anda</p></div><a class="text-link" href="{{ route('history') }}">Lihat semua <x-icon name="arrow"/></a></div><div class="table-wrap"><table><thead><tr><th>TRANSAKSI</th><th>PELANGGAN / PEMASOK</th><th>JENIS</th><th>PEMBAYARAN</th><th class="right">TOTAL</th><th></th></tr></thead><tbody>@forelse($recent as $t)<tr><td><a class="strong-link" href="{{ route('receipt', $t->id) }}">{{ $t->type === 'sale' ? 'PJ' : 'PB' }}-{{ str_pad($t->id, 5, '0', STR_PAD_LEFT) }}</a><small>{{ \Carbon\Carbon::parse($t->date)->format('d M Y') }}</small></td><td>{{ $t->party ?: 'Pelanggan umum' }}</td><td><span class="badge {{ $t->type === 'sale' ? 'green' : 'blue' }}">{{ $t->type === 'sale' ? 'Penjualan' : 'Pembelian' }}</span>@if($t->cancelled_at ?? null)<small><span class="badge red">Dibatalkan</span></small>@endif</td><td>{{ ['cash'=>'Tunai','qris'=>'QRIS','transfer'=>'Transfer'][$t->payment] }}</td><td class="right strong">@if($t->cancelled_at ?? null)<s>{{ \App\Support\Pos::money($t->total) }}</s>@else{{ \App\Support\Pos::money($t->total) }}@endif</td><td><a class="text-link" href="{{ route('receipt', $t->id) }}">Detail</a></td></tr>@empty<tr><td colspan="6"><div class="empty"><x-icon name="cart"/><strong>Siap untuk transaksi pertama?</strong><p>Catat pembelian untuk mengisi stok, lalu mulai berjualan.</p><a class="btn small" href="{{ route('purchase') }}">Catat pembelian <x-icon name="arrow"/></a></div></td></tr>@endforelse</tbody></table></div></section>
@endsection
