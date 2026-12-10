<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SyncConflict;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|max:150', 'password' => 'required|string|max:250',
            'device_id' => 'required|uuid', 'device_name' => 'required|string|max:100']);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi tidak sesuai.']);
        }
        abort_unless(in_array($user->mobile_role, ['owner', 'cashier'], true), 403);

        return DB::transaction(function () use ($data, $user) {
            $deviceId = strtolower($data['device_id']);
            $primary = Store::table('mobile_devices', Store::ownerId($user))->where('primary_slot', 'primary')->lockForUpdate()->first();
            if ($primary && ($primary->id !== $deviceId || (int) $primary->user_id !== $user->id || ! $primary->enabled)) {
                throw new SyncConflict('primary_device_conflict', 'Toko sudah terikat pada satu perangkat kasir utama. Gunakan perangkat tersebut.');
            }
            if (! $primary) {
                Store::table('mobile_devices', Store::ownerId($user))->insert(['id' => $deviceId, 'user_id' => $user->id, 'name' => $data['device_name'],
                    'primary_slot' => 'primary', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $abilities = ['products:read', 'sales:write', 'sales:read', 'sync:read'];
            if ($user->mobile_role === 'owner') {
                $abilities[] = 'inventory:write';
                $abilities[] = 'reports:read';
            }
            $user->tokens()->where('name', 'mobile:'.$deviceId)->delete();
            $expires = now()->addDays(config('mobile.token_days'));
            $token = $user->createToken('mobile:'.$deviceId, $abilities, $expires);

            return response()->json(['token' => $token->plainTextToken, 'expires_at' => $expires->toIso8601String(),
                'server_id' => config('mobile.store_id'), 'device_id' => $deviceId,
                'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->mobile_role], 'abilities' => $abilities]);
        }, 3);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Token perangkat dicabut. Data offline tetap disimpan.']);
    }
}
