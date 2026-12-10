<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class Store
{
    public static function ownerId(?User $user = null): int
    {
        $user ??= Auth::user();
        abort_unless($user, 401);

        return (int) ($user->store_owner_id ?? $user->id);
    }

    public static function table(string $table, ?int $ownerId = null): StoreQuery
    {
        $ownerId ??= self::ownerId();
        $connection = DB::connection();
        $query = new StoreQuery($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
        $query->ownerId = $ownerId;
        $table = $table === 'settings' ? 'store_settings' : $table;

        return $query->from($table)->where($table.'.owner_id', $ownerId);
    }

    public static function backupDirectory(): string
    {
        $ownerId = self::ownerId();
        $owner = User::findOrFail($ownerId);
        $legacyStore = (int) $owner->store_owner_id === $ownerId;

        return storage_path('app/private/backups'.($legacyStore ? '' : '/store-'.$ownerId));
    }
}
