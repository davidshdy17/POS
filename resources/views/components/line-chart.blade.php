@props(['points', 'title'])
@php
    $maximum = max(1, $points->max('value'));
    $coordinates = $points->values()->map(fn ($point, $index) => (40 + $index * 620 / max(1, $points->count() - 1)).','. (210 - $point['value'] / $maximum * 170))->implode(' ');
@endphp
<div class="line-chart">
    <svg viewBox="0 0 700 260" role="img" aria-label="{{ $title }}: {{ $points->map(fn ($point) => $point['label'].' '.\App\Support\Pos::money($point['value']))->implode('; ') }}">
        <title>{{ $title }}</title>
        @foreach([0, 0.5, 1] as $fraction)
            <line x1="40" y1="{{ 210 - $fraction * 170 }}" x2="660" y2="{{ 210 - $fraction * 170 }}" class="chart-grid"/>
            <text x="40" y="{{ 202 - $fraction * 170 }}" class="chart-axis">{{ \App\Support\Pos::money(round($maximum * $fraction)) }}</text>
        @endforeach
        <polyline points="{{ $coordinates }}" class="sales-line"/>
        @foreach($points->values() as $point)
            @php $x = 40 + $loop->index * 620 / max(1, $points->count() - 1); $y = 210 - $point['value'] / $maximum * 170; @endphp
            <circle cx="{{ $x }}" cy="{{ $y }}" r="5" class="sales-point" tabindex="0"><title>{{ $point['label'] }}: {{ \App\Support\Pos::money($point['value']) }}</title></circle>
            <text x="{{ $x }}" y="242" text-anchor="middle" class="chart-axis">{{ $point['label'] }}</text>
        @endforeach
    </svg>
</div>
