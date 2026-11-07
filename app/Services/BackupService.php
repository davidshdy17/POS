<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class BackupService
{
    public const TABLES = ['users', 'products', 'transactions', 'transaction_items', 'stock_movements', 'expenses'];

    private function tables(): array
    {
        return DB::getSchemaBuilder()->hasTable('mobile_receipts')
            ? [...self::TABLES, 'mobile_devices', 'mobile_receipts'] : self::TABLES;
    }

    public function create(): string
    {
        $payload = DB::transaction(function () {
            $tables = [];
            foreach ($this->tables() as $table) {
                $tables[$table] = DB::table($table)->orderBy('id')->get()->map(function ($row) use ($table) {
                    $data = (array) $row;
                    if ($table === 'users') {
                        $data['remember_token'] = null;
                    }

                    return $data;
                })->all();
            }

            return ['version' => count($tables) > count(self::TABLES) ? 2 : 1, 'created_at' => now()->toIso8601String(), 'tables' => $tables,
                'store' => DB::table('settings')->whereIn('key', ['store_name', 'store_address', 'store_phone'])->pluck('value', 'key')->all()];
        });
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $document = json_encode(['checksum' => hash('sha256', $json), 'payload' => $json], JSON_THROW_ON_ERROR);
        File::ensureDirectoryExists(storage_path('app/private/backups'));
        $name = 'pos-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.json.gz';
        $path = storage_path('app/private/backups/'.$name);
        File::put($path, gzencode($document, 9));

        return $path;
    }

    public function restore(string $path): void
    {
        $raw = file_get_contents($path);
        if ($raw === false || strlen($raw) > 50 * 1024 * 1024) {
            throw new RuntimeException('Backup terlalu besar atau tidak dapat dibaca.');
        }
        $document = @gzdecode($raw, 100 * 1024 * 1024);
        if ($document === false) {
            throw new RuntimeException('Format backup tidak valid.');
        }
        $envelope = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
        if (! isset($envelope['payload'], $envelope['checksum']) || ! hash_equals(hash('sha256', $envelope['payload']), $envelope['checksum'])) {
            throw new RuntimeException('Checksum backup tidak sesuai.');
        }
        $data = json_decode($envelope['payload'], true, 512, JSON_THROW_ON_ERROR);
        $version = $data['version'] ?? null;
        $expected = $version === 1 ? self::TABLES : $this->tables();
        if (! in_array($version, [1, 2], true) || array_keys($data['tables'] ?? []) !== $expected || empty($data['tables']['users'])) {
            throw new RuntimeException('Versi atau isi backup tidak didukung.');
        }
        if ($version === 1 && DB::getSchemaBuilder()->hasTable('mobile_receipts')) {
            if (DB::table('mobile_receipts')->exists()) {
                throw new RuntimeException('Backup lama tidak membawa receipt mobile. Pulihkan pada database tujuan kosong agar idempotency tidak hilang.');
            }
            $data['tables']['mobile_devices'] = [];
            $data['tables']['mobile_receipts'] = [];
        }
        foreach ($data['tables']['users'] as &$user) {
            if (DB::getSchemaBuilder()->hasColumn('users', 'mobile_role')) {
                $user['mobile_role'] ??= 'owner';
            }
        }
        unset($user);
        if (DB::getSchemaBuilder()->hasColumn('transactions', 'cancelled_at')) {
            foreach ($data['tables']['transactions'] as &$transaction) {
                $transaction += ['cancelled_at' => null, 'cancelled_by' => null, 'cancellation_reason' => null];
            }
            unset($transaction);
        }
        foreach ($this->tables() as $table) {
            $columns = DB::getSchemaBuilder()->getColumnListing($table);
            if (! is_array($data['tables'][$table])) {
                throw new RuntimeException('Tabel backup tidak valid.');
            }
            foreach ($data['tables'][$table] as $row) {
                if (! is_array($row) || array_diff(array_keys($row), $columns) || array_diff($columns, array_keys($row))) {
                    throw new RuntimeException('Struktur tabel '.$table.' tidak sesuai.');
                }
            }
        }
        DB::transaction(function () use ($data) {
            // Delete in child-first order, insert parent-first; any constraint error rolls everything back.
            foreach (array_reverse($this->tables()) as $table) {
                DB::table($table)->delete();
            }
            foreach ($this->tables() as $table) {
                foreach (array_chunk($data['tables'][$table], 50) as $rows) {
                    DB::table($table)->insert($rows);
                }
            }
            foreach (collect($data['store'] ?? [])->only(['store_name', 'store_address', 'store_phone']) as $key => $value) {
                DB::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $value]);
            }
            DB::table('sessions')->delete();
            if (DB::getSchemaBuilder()->hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->delete();
            }
        });
    }

    public function secret(string $key): ?string
    {
        $value = DB::table('settings')->where('key', $key)->value('value');

        return $value ? Crypt::decryptString($value) : null;
    }

    public function setSecret(string $key, string $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => Crypt::encryptString($value)]);
    }

    public function upload(string $path): array
    {
        if (! $this->secret('google_refresh_token')) {
            throw new RuntimeException('Google Drive belum terhubung.');
        }
        $token = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->secret('google_client_id'), 'client_secret' => $this->secret('google_client_secret'),
            'refresh_token' => $this->secret('google_refresh_token'), 'grant_type' => 'refresh_token',
        ]);
        if (! $token->successful() || ! $token->json('access_token')) {
            throw new RuntimeException('Sambungan Google kedaluwarsa. Hubungkan ulang akun Google.');
        }
        $boundary = 'pos_'.Str::random(32);
        $metadata = json_encode(['name' => basename($path), 'description' => 'Backup aplikasi Toko Buah POS'], JSON_THROW_ON_ERROR);
        $body = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$metadata}\r\n--{$boundary}\r\nContent-Type: application/gzip\r\n\r\n".File::get($path)."\r\n--{$boundary}--";
        $response = Http::withToken($token->json('access_token'))->timeout(120)
            ->withBody($body, 'multipart/related; boundary='.$boundary)
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,webViewLink');
        if (! $response->successful()) {
            throw new RuntimeException('Unggahan ke Google Drive gagal. Backup lokal tetap tersimpan.');
        }
        DB::table('settings')->updateOrInsert(['key' => 'last_cloud_backup'], ['value' => now()->toDateTimeString()]);

        return $response->json();
    }
}
