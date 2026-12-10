@extends('layouts.app')
@section('title', 'Detail transaksi')
@section('content')
@php $identity = \App\Support\Store::table('settings')->whereIn('key', ['store_name','store_address','store_phone'])->pluck('value','key'); @endphp
<div class="page-heading no-print"><div><div class="eyebrow">TRANSAKSI TERSIMPAN</div><h1>{{ $transaction->type === 'sale' ? 'Penjualan' : 'Pembelian' }} #{{ str_pad($transaction->id, 5, '0', STR_PAD_LEFT) }}</h1><p>{{ ($transaction->cancelled_at ?? null) ? 'Pembelian dibatalkan dan tidak dihitung dalam laporan.' : 'Stok telah disesuaikan dengan transaksi ini.' }}</p></div><div class="button-row">@if($transaction->type === 'purchase' && $cancellationEnabled && !($transaction->cancelled_at ?? null))<a class="btn danger" href="#cancel-purchase">Batalkan pembelian</a>@endif<a class="btn" href="{{ route('history') }}">Riwayat</a><button class="btn" id="print-button" type="button">Cetak struk</button><a class="btn primary" href="{{ route($transaction->type === 'sale' ? 'register' : 'purchase') }}"><x-icon name="plus"/> Transaksi baru</a></div></div><section class="panel receipt"><div class="receipt-heading"><span class="brand-mark"><x-icon name="leaf"/></span><h2>{{ $identity['store_name'] ?? 'Toko Buah' }}</h2><p>{{ $identity['store_address'] ?? '' }}<br>{{ $identity['store_phone'] ?? '' }}</p>@if($transaction->cancelled_at ?? null)<span class="badge red">DIBATALKAN</span> @endif<span class="badge blue">{{ $transaction->type === 'sale' ? 'STRUK PENJUALAN' : 'BUKTI PEMBELIAN' }}</span></div><div class="receipt-meta"><div><small>Nomor transaksi</small><strong>{{ $transaction->type === 'sale' ? 'PJ' : 'PB' }}-{{ str_pad($transaction->id, 5, '0', STR_PAD_LEFT) }}</strong><small>{{ \Carbon\Carbon::parse($transaction->date)->format('d/m/Y') }} · Dicatat {{ \Carbon\Carbon::parse($transaction->created_at)->format('H:i') }}</small></div><div class="right"><small>{{ $transaction->type === 'sale' ? 'Pelanggan' : 'Pemasok' }}</small><strong>{{ $transaction->party ?: 'Umum' }}</strong><small>Kasir: {{ $cashier }}</small></div></div><div class="table-wrap"><table><thead><tr><th>PRODUK</th><th class="right">JUMLAH</th><th class="right">HARGA</th><th class="right">TOTAL</th></tr></thead><tbody>@foreach($items as $item)<tr><td>
    {{ $item->name }}
    @if($item->grade_name ?? null)<small>Grade: {{ $item->grade_name }}</small>@endif
    @if($item->is_custom_price ?? false)
        <small>Harga custom</small>
        @if($item->price_override_reason ?? null)<small class="no-print">Alasan: {{ $item->price_override_reason }}</small>@endif
    @endif
    @if(($item->acquisition_cost ?? null) !== null)<small>Pembelian borongan</small>@endif
</td><td class="right">{{ \App\Support\Pos::qty($item->qty) }} {{ $item->unit }}</td><td class="right">
    @if(($item->acquisition_cost ?? null) !== null)
        <small>HPP borongan ≈</small>
    @endif
    {{ \App\Support\Pos::money($item->price) }}
    <small>per {{ $item->unit }}</small>
</td><td class="right strong">{{ \App\Support\Pos::money($item->total) }}</td></tr>@endforeach</tbody></table></div><div class="receipt-totals"><div class="summary-line"><span>Subtotal</span><strong>{{ \App\Support\Pos::money($transaction->subtotal) }}</strong></div><div class="summary-line"><span>Diskon</span><span>{{ \App\Support\Pos::money($transaction->discount) }}</span></div><div class="total-line"><span>Total</span><strong>{{ \App\Support\Pos::money($transaction->total) }}</strong></div><div class="summary-line"><span>{{ ['cash'=>'Tunai','qris'=>'QRIS','transfer'=>'Transfer'][$transaction->payment] }}</span><span>{{ \App\Support\Pos::money($transaction->paid) }}</span></div><div class="summary-line"><span>Kembalian</span><strong>{{ \App\Support\Pos::money($transaction->paid - $transaction->total) }}</strong></div></div>@if($transaction->note)<p class="receipt-note">Catatan: {{ $transaction->note }}</p>@endif<div class="receipt-footer">Terima kasih telah berbelanja.<br><small>Buah segar, hari yang lebih baik.</small></div></section>
@if($transaction->cancelled_at ?? null)
<section class="panel cancellation-panel cancellation-record">
    <h2>Pembelian dibatalkan</h2>
    <p>Dibatalkan {{ \Carbon\Carbon::parse($transaction->cancelled_at)->format('d/m/Y H:i') }} oleh {{ $cancelledBy ?: 'Pemilik toko' }}.</p>
    <p><strong>Alasan:</strong> {{ $transaction->cancellation_reason }}</p>
    <p>Stok dan nilai persediaan telah dikurangi kembali. Nilai transaksi asli tetap tersimpan sebagai riwayat dan tidak dihitung dalam laporan pembelian.</p>
</section>
@elseif($transaction->type === 'purchase' && $cancellationEnabled)
<section class="panel form-panel cancellation-panel no-print" id="cancel-purchase">
    <h2>Batalkan pembelian</h2>
    <p>Gunakan untuk membatalkan pencatatan pembelian yang keliru. Seluruh barang dan nilai persediaan dari transaksi ini akan dikurangi kembali; riwayat transaksi tetap tersimpan.</p>
    <div class="info-box">Sinkronkan HP kasir terlebih dahulu. Pembatalan ditolak jika produk sudah dijual atau stoknya dikurangi setelah pembelian ini, agar HPP yang sudah tercatat tetap benar.</div>
    <form method="POST" action="{{ route('purchases.cancel', $transaction->id) }}" data-confirm="Batalkan seluruh pembelian ini dan kurangi stoknya kembali? Tindakan pembatalan tidak dapat diurungkan lewat halaman ini.">
        @csrf
        <label>Alasan pembatalan<textarea name="cancellation_reason" required minlength="5" maxlength="500" rows="3" placeholder="Contoh: harga beli salah, akan dicatat ulang dengan harga yang benar">{{ old('cancellation_reason') }}</textarea></label>
        <button class="btn danger" type="submit">Batalkan pembelian ini</button>
    </form>
</section>
@endif
@endsection
