@php
 $store = \App\Support\Store::table('settings')->where('key', 'store_name')->value('value') ?: 'Toko Buah';
 $nav = [['dashboard','grid','Ringkasan'],['register','cart','Kasir'],['purchase','bag','Pembelian'],['products','box','Produk & stok'],['stock','leaf','Mutasi & buah rusak'],['history','history','Riwayat transaksi'],['expenses','wallet','Biaya operasional'],['reports','chart','Laporan keuangan']];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
 <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
 <meta name="theme-color" content="#2563eb"><meta name="csrf-token" content="{{ csrf_token() }}">
 <title>@yield('title', 'Ringkasan') · {{ $store }}</title>
 <link rel="stylesheet" href="{{ asset('css/pos.css') }}?v={{ filemtime(public_path('css/pos.css')) }}">
     <link rel="icon"
          type="image/png"
          href="{{ asset('POS.png') }}">
 <script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}" defer></script>
 @stack('head')
</head>
<body>
 <div class="sidebar-overlay" id="sidebar-overlay"></div>
 <aside class="sidebar" id="sidebar">
  <a class="brand" href="{{ route('dashboard') }}"><span class="brand-mark"><x-icon name="leaf"/></span><span>Buah<span class="brand-blue">POS</span><small>KELOLA TOKO, LEBIH MUDAH</small></span></a>
  <div class="store-label"><span class="store-dot"></span><span>{{ $store }}<small>Ruang kerja toko Anda</small></span></div>
  <p class="nav-label">MENU UTAMA</p>
  <nav aria-label="Menu utama">
   @foreach($nav as [$route, $icon, $label])
    <a href="{{ route($route) }}" class="nav-item {{ request()->routeIs($route) ? 'active' : '' }}"><x-icon :name="$icon"/><span>{{ $label }}</span>@if(request()->routeIs($route))<span class="active-dot"></span>@endif</a>
   @endforeach
  </nav>
  <div class="sidebar-bottom">
   <a href="{{ route('settings') }}" class="nav-item {{ request()->routeIs('settings') ? 'active' : '' }}"><x-icon name="settings"/>Pengaturan & backup</a>
   <div class="local-note"><span class="store-dot"></span>Data tersimpan di komputer toko</div>
   <div class="account"><span class="avatar">{{ mb_substr(auth()->user()->name, 0, 1) }}</span><span class="account-name">{{ auth()->user()->name }}<small>Pemilik toko</small></span><form method="POST" action="{{ route('logout') }}">@csrf<button class="icon-button" title="Keluar" aria-label="Keluar"><x-icon name="logout"/></button></form></div>
  </div>
 </aside>
 <div class="workspace">
  <header class="topbar"><div class="topbar-title"><button class="icon-button mobile-menu" id="menu-toggle" aria-label="Buka menu" aria-controls="sidebar" aria-expanded="false"><x-icon name="menu"/></button><span>Operasional toko <span class="slash">/</span> <strong>@yield('title', 'Ringkasan')</strong></span></div><div class="today"><span class="store-dot"></span>{{ now()->locale('id')->translatedFormat('l, d M Y') }}</div></header>
  <main>
   @if(session('success'))<div class="notice success" role="status"><x-icon name="check"/><span>{{ session('success') }}</span></div>@endif
   @if($errors->any())<div class="notice error" role="alert"><x-icon name="alert"/><div>@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div></div>@endif
   @yield('content')
  </main>
  <footer class="page-footer">BuahPOS <span>•</span> Semua angka dalam Rupiah <span class="footer-right">Usaha segar, catatan teratur.</span></footer>
 </div>
 @stack('scripts')
</body>
</html>
