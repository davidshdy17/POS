@props(['name' => 'grid'])
@php
$paths = [
 'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
 'cart' => '<path d="M3 3h2l2.5 12h11l2-8H6"/><circle cx="9" cy="20" r="1"/><circle cx="18" cy="20" r="1"/>',
 'box' => '<path d="m12 3 9 5v9l-9 5-9-5V8l9-5Z"/><path d="m3 8 9 5 9-5M12 13v9M8 5l9 5"/>',
 'bag' => '<path d="M5 7h14l1 14H4L5 7Z"/><path d="M8 8V6a4 4 0 0 1 8 0v2"/>',
 'chart' => '<path d="M4 3v17h17M8 15v-4M13 15V7M18 15V4"/>',
 'history' => '<path d="M3 11a9 9 0 1 1 2 7M3 5v6h6M12 7v5l3 2"/>',
 'wallet' => '<rect x="3" y="5" width="18" height="15" rx="2"/><path d="M3 8V5a2 2 0 0 1 2-2h12M21 11h-6v5h6"/><path d="M17 13.5h.01"/>',
 'settings' => '<path d="m9 3-1 3-3 1-2 5 2 5 3 1 1 3h6l1-3 3-1 2-5-2-5-3-1-1-3H9Z"/><circle cx="12" cy="12" r="3"/>',
 'arrow' => '<path d="M4 12h16m-6-6 6 6-6 6"/>',
 'plus' => '<path d="M12 5v14M5 12h14"/>',
 'search' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
 'logout' => '<path d="M9 3H4v18h5M13 8l5 4-5 4M8 12h13"/>',
 'leaf' => '<path d="M20 3C7 1 1 8 6 15s16 4 14-12Z"/><path d="M4 21 15 10"/>',
 'alert' => '<path d="m12 3 10 18H2L12 3Z"/><path d="M12 9v5m0 3h.01"/>',
 'cloud' => '<path d="M7 18a5 5 0 1 1 1-10 7 7 0 0 1 13 4 4 4 0 0 1-2 6M12 21V11m-4 4 4-4 4 4"/>',
 'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
 'check' => '<path d="m5 12 4 4L19 6"/>',
];
@endphp
<svg {{ $attributes->merge(['class' => 'icon']) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $paths[$name] ?? $paths['grid'] !!}</svg>
