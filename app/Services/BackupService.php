<?php

namespace App\Services;

use App\Models\User;
use App\Support\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class BackupService
{
    public const TABLES = ['users', 'products', 'transactions', 'transaction_items', 'stock_movements', 'expenses'];

    private const MOBILE_TABLES = ['mobile_devices', 'mobile_receipts'];

    private function tables(): array
    {
        $schema = DB::getSchemaBuilder();

        return $this->tableList($schema->hasTable('product_grades'), $schema->hasTable('mobile_receipts'));
    }

    private function tableList(bool $grades, bool $mobile): array
    {
        $tables = self::TABLES;
        if ($grades) {
            array_splice($tables, 2, 0, ['product_grades']);
        }

        return $mobile ? [...$tables, ...self::MOBILE_TABLES] : $tables;
    }

    public function create(): string
    {
        $payload = DB::transaction(function () {
            $tables = [];
            foreach ($this->tables() as $table) {
                $query = $table === 'users'
                    ? DB::table('users')->where(fn ($q) => $q->where('id', Store::ownerId())->orWhere('store_owner_id', Store::ownerId()))
                    : Store::table($table);
                $tables[$table] = $query->orderBy('id')->get()->map(function ($row) use ($table) {
                    $data = (array) $row;
                    if ($table === 'users') {
                        $data['remember_token'] = null;
                    }

                    return $data;
                })->all();
            }

            $version = 4;

            return ['version' => $version, 'owner_id' => Store::ownerId(), 'created_at' => now()->toIso8601String(), 'tables' => $tables,
                'store' => Store::table('settings')->whereIn('key', ['store_name', 'store_address', 'store_phone'])->pluck('value', 'key')->all()];
        });
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $document = json_encode(['checksum' => hash('sha256', $json), 'payload' => $json], JSON_THROW_ON_ERROR);
        File::ensureDirectoryExists(Store::backupDirectory());
        $name = 'pos-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.json.gz';
        $path = Store::backupDirectory().'/'.$name;
        File::put($path, gzencode($document, 9));

        return $path;
    }

    public function restore(string $path): void
    {
        if (User::whereNull('store_owner_id')->orWhereColumn('store_owner_id', 'id')->count() > 1) {
            throw new RuntimeException('Pemulihan seluruh database dinonaktifkan saat ada beberapa toko. Gunakan database tujuan kosong untuk pemulihan terisolasi.');
        }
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
        if (($data['owner_id'] ?? Store::ownerId()) !== Store::ownerId()) {
            throw new RuntimeException('Backup ini milik toko lain.');
        }
        $sourceTables = $data['tables'] ?? null;
        $destinationTables = $this->tables();
        $sourceMobile = is_array($sourceTables) && array_key_exists('mobile_receipts', $sourceTables);
        $expected = match ($version) {
            1 => self::TABLES,
            2 => $this->tableList(false, true),
            3, 4 => $this->tableList(true, $sourceMobile),
            default => [],
        };
        if (! is_array($sourceTables) || array_keys($sourceTables) !== $expected || empty($sourceTables['users'])
            || array_diff($expected, $destinationTables)) {
            throw new RuntimeException('Versi atau isi backup tidak didukung.');
        }
        if (! $sourceMobile && in_array('mobile_receipts', $destinationTables, true)) {
            if (DB::table('mobile_receipts')->exists()) {
                throw new RuntimeException('Backup lama tidak membawa receipt mobile. Pulihkan pada database tujuan kosong agar idempotency tidak hilang.');
            }
            $data['tables']['mobile_devices'] = [];
            $data['tables']['mobile_receipts'] = [];
        }
        if ($version < 3 && in_array('product_grades', $destinationTables, true)) {
            $data['tables']['product_grades'] = [];
        }

        $defaults = $this->legacyRowDefaults($version, $destinationTables);
        foreach ($destinationTables as $table) {
            $columns = DB::getSchemaBuilder()->getColumnListing($table);
            if (! is_array($data['tables'][$table])) {
                throw new RuntimeException('Tabel backup tidak valid.');
            }
            foreach ($data['tables'][$table] as &$row) {
                if (! is_array($row)) {
                    throw new RuntimeException('Struktur tabel '.$table.' tidak sesuai.');
                }
                $row += $defaults[$table] ?? [];
                if (array_diff(array_keys($row), $columns) || array_diff($columns, array_keys($row))) {
                    throw new RuntimeException('Struktur tabel '.$table.' tidak sesuai.');
                }
            }
            unset($row);
        }
        DB::transaction(function () use ($data, $destinationTables) {
            // Delete in child-first order, insert parent-first; any constraint error rolls everything back.
            Store::table('settings')->delete();
            DB::table('users')->update(['store_owner_id' => null]);
            foreach (array_reverse($destinationTables) as $table) {
                DB::table($table)->delete();
            }
            foreach ($destinationTables as $table) {
                foreach (array_chunk($data['tables'][$table], 50) as $rows) {
                    DB::table($table)->insert($rows);
                }
            }
            foreach (collect($data['store'] ?? [])->only(['store_name', 'store_address', 'store_phone']) as $key => $value) {
                Store::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $value]);
            }
            DB::table('sessions')->delete();
            if (DB::getSchemaBuilder()->hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->delete();
            }
        });
    }

    private function legacyRowDefaults(int $version, array $tables): array
    {
        $schema = DB::getSchemaBuilder();
        $defaults = ['users' => ['store_owner_id' => null]];
        foreach ($tables as $table) {
            if ($table !== 'users') {
                $defaults[$table] = ['owner_id' => Store::ownerId()];
            }
        }
        if ($schema->hasColumn('users', 'mobile_role')) {
            $defaults['users'] += ['mobile_role' => 'owner'];
        }
        if ($schema->hasColumn('transactions', 'cancelled_at')) {
            $defaults['transactions'] += ['cancelled_at' => null, 'cancelled_by' => null, 'cancellation_reason' => null];
        }
        if ($version < 3 && in_array('product_grades', $tables, true)) {
            $defaults['products'] += ['minimum_sale_price' => null];
            $defaults['transaction_items'] += ['grade_id' => null, 'grade_name' => null, 'is_custom_price' => false,
                'price_override_reason' => null, 'acquisition_cost' => null];
        }

        return $defaults;
    }

    public function secret(string $key): ?string
    {
        $value = Store::table('settings')->where('key', $key)->value('value');

        return $value ? Crypt::decryptString($value) : null;
    }

    public function setSecret(string $key, string $value): void
    {
        Store::table('settings')->updateOrInsert(['key' => $key], ['value' => Crypt::encryptString($value)]);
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
        Store::table('settings')->updateOrInsert(['key' => 'last_cloud_backup'], ['value' => now()->toDateTimeString()]);

        return $response->json();
    }
}
