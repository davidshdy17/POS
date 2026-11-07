<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class Pos
{
    public static function money(int|float|null $amount): string
    {
        return 'Rp '.number_format($amount ?? 0, 0, ',', '.');
    }

    public static function qty(int $amount): string
    {
        return rtrim(rtrim(number_format($amount / 1000, 3, ',', '.'), '0'), ',');
    }

    public static function quantity(string|int|float $input, string $unit): int
    {
        $value = str_replace(',', '.', (string) $input);
        if (! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $value)) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah harus berupa angka positif, maksimal 3 angka desimal.']);
        }
        $parts = explode('.', $value, 2);
        $qty = (int) $parts[0] * 1000 + (int) str_pad($parts[1] ?? '', 3, '0');
        if ($unit === 'pcs' && $qty % 1000 !== 0) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah satuan pcs harus bulat.']);
        }

        return $qty;
    }

    public static function ratio(int $value, int $quantity, int $denominator): int
    {
        if ($value < 0 || $quantity < 0 || $denominator <= 0) {
            throw new \InvalidArgumentException('Rasio persediaan tidak valid.');
        }

        return (int) bcdiv(bcadd(bcmul((string) $value, (string) $quantity, 0), (string) intdiv($denominator, 2), 0), (string) $denominator, 0);
    }
}
