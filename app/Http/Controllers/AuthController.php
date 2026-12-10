<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Store;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function form(): View
    {
        return view('auth', ['setup' => ! User::exists()]);
    }

    public function setup(Request $request): RedirectResponse
    {
        abort_if(User::exists(), 403);
        $data = $request->validate([
            'name' => 'required|string|max:80', 'email' => 'required|email|max:150|unique:users',
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'store_name' => 'required|string|max:100',
        ]);

        return $this->registerStore($request, $data);
    }

    public function registration(): View
    {
        return view('auth', ['setup' => true, 'registration' => true]);
    }

    public function register(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:80', 'email' => 'required|email|max:150|unique:users',
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'store_name' => 'required|string|max:100',
        ]);

        return $this->registerStore($request, $data);
    }

    private function registerStore(Request $request, array $data): RedirectResponse
    {
        $user = DB::transaction(function () use ($data) {
            $user = User::create(collect($data)->only(['name', 'email', 'password'])->all());
            Store::table('settings', $user->id)->insert(['key' => 'store_name', 'value' => $data['store_name']]);

            return $user;
        });
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', 'Toko siap digunakan. Tambahkan produk pertama Anda.');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $key = 'login:'.hash('sha256', strtolower($data['email']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Terlalu banyak percobaan. Coba lagi dalam '.RateLimiter::availableIn($key).' detik.']);
        }
        if (! Auth::attempt($data, $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi tidak sesuai.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate(['current_password' => 'required|current_password',
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()]]);
        $request->user()->forceFill(['password' => Hash::make($data['password']),
            'remember_token' => Str::random(60)])->save();
        if (Schema::hasTable('personal_access_tokens')) {
            $request->user()->tokens()->delete();
        }
        DB::table('sessions')->where('user_id', $request->user()->id)
            ->where('id', '!=', $request->session()->getId())->delete();
        $request->session()->regenerate();

        return back()->with('success', 'Kata sandi berhasil diperbarui.');
    }
}
