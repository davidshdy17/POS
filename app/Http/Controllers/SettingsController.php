<?php

namespace App\Http\Controllers;

use App\Services\BackupService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SettingsController extends Controller
{
    public function index(BackupService $backups): View
    {
        $directory = storage_path('app/private/backups');
        $files = File::isDirectory($directory) ? collect(File::files($directory))->sortByDesc(fn ($f) => $f->getMTime()) : collect();

        return view('settings', ['settings' => DB::table('settings')->whereNotIn('key', ['google_client_id', 'google_client_secret', 'google_refresh_token'])->pluck('value', 'key'),
            'files' => $files->take(30), 'connected' => (bool) $backups->secret('google_refresh_token'),
            'configured' => (bool) $backups->secret('google_client_id')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['store_name' => 'required|string|max:100', 'store_address' => 'nullable|string|max:250', 'store_phone' => 'nullable|string|max:40']);
        foreach ($data as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }

        return back()->with('success', 'Identitas toko disimpan.');
    }

    public function backup(Request $request, BackupService $backups): RedirectResponse
    {
        $path = $backups->create();
        if ($request->boolean('cloud')) {
            try {
                $backups->upload($path);
            } catch (RuntimeException $e) {
                return back()->withErrors(['backup' => $e->getMessage()]);
            } catch (ConnectionException $e) {
                return back()->withErrors(['backup' => 'Koneksi Google gagal. Backup lokal tetap tersimpan.']);
            }
        }

        return back()->with('success', $request->boolean('cloud') ? 'Backup tersimpan di komputer dan Google Drive.' : 'Backup lokal berhasil dibuat. Klik Unduh untuk menyimpan salinannya.');
    }

    public function download(string $name): BinaryFileResponse
    {
        abort_unless(preg_match('/^pos-\d{8}-\d{6}-[a-z0-9]{6}\.json\.gz$/', $name), 404);
        $path = storage_path('app/private/backups/'.$name);
        abort_unless(File::exists($path), 404);

        return response()->download($path);
    }

    public function credentials(Request $request, BackupService $backups): RedirectResponse
    {
        $data = $request->validate(['client_id' => 'required|string|max:250|ends_with:.apps.googleusercontent.com',
            'client_secret' => 'required|string|max:250', 'current_password' => 'required|current_password']);
        $backups->setSecret('google_client_id', $data['client_id']);
        $backups->setSecret('google_client_secret', $data['client_secret']);
        DB::table('settings')->where('key', 'google_refresh_token')->delete();

        return back()->with('success', 'Konfigurasi Google disimpan. Klik Hubungkan Google Drive.');
    }

    public function connect(Request $request, BackupService $backups): RedirectResponse
    {
        if (! $backups->secret('google_client_id')) {
            return back()->withErrors(['google' => 'Simpan Client ID dan Client Secret terlebih dahulu.']);
        }
        $state = Str::random(64);
        $request->session()->put('google_state', $state);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $backups->secret('google_client_id'), 'redirect_uri' => route('google.callback'),
            'response_type' => 'code', 'scope' => 'https://www.googleapis.com/auth/drive.file',
            'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]));
    }

    public function callback(Request $request, BackupService $backups): RedirectResponse
    {
        $state = $request->session()->pull('google_state');
        abort_unless(is_string($state) && is_string($request->query('state')) && hash_equals($state, $request->query('state')), 403);
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('settings')->withErrors(['google' => 'Sambungan Google dibatalkan.']);
        }
        try {
            $response = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
                'client_id' => $backups->secret('google_client_id'), 'client_secret' => $backups->secret('google_client_secret'),
                'redirect_uri' => route('google.callback'), 'code' => $request->query('code'), 'grant_type' => 'authorization_code',
            ]);
        } catch (ConnectionException $e) {
            return redirect()->route('settings')->withErrors(['google' => 'Tidak dapat menghubungi Google. Silakan coba lagi.']);
        }
        if (! $response->successful() || ! $response->json('refresh_token')) {
            return redirect()->route('settings')->withErrors(['google' => 'Google belum memberikan akses backup. Coba hubungkan kembali.']);
        }
        $backups->setSecret('google_refresh_token', $response->json('refresh_token'));

        return redirect()->route('settings')->with('success', 'Google Drive berhasil dihubungkan.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => 'required|current_password']);
        DB::table('settings')->where('key', 'google_refresh_token')->delete();

        return back()->with('success', 'Sambungan Google Drive dilepas dari aplikasi.');
    }
}
