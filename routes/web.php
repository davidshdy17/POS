<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/daftar', [AuthController::class, 'registration'])->name('auth.register');
    Route::post('/daftar', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::get('/login', [AuthController::class, 'form'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/setup', [AuthController::class, 'setup'])->middleware('throttle:5,1')->name('setup');
});
Route::middleware(['auth', 'owner'])->group(function () {
    Route::get('/', [PosController::class, 'dashboard'])->name('dashboard');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::put('/password', [AuthController::class, 'password'])->name('password');
    Route::get('/produk', [PosController::class, 'products'])->name('products');
    Route::post('/produk', [PosController::class, 'saveProduct'])->name('products.store');
    Route::put('/produk/{id}', [PosController::class, 'saveProduct'])->whereNumber('id')->name('products.update');
    Route::delete('/produk/{id}', [PosController::class, 'removeProduct'])->whereNumber('id')->name('products.remove');
    Route::post('/produk/{id}/grade', [PosController::class, 'saveGrade'])->whereNumber('id')->name('products.grades.store');
    Route::put('/produk/{id}/grade/{gradeId}', [PosController::class, 'saveGrade'])->whereNumber(['id', 'gradeId'])->name('products.grades.update');
    Route::get('/kasir', [PosController::class, 'register'])->name('register');
    Route::get('/pembelian', [PosController::class, 'register'])->name('purchase');
    Route::post('/transaksi', [PosController::class, 'checkout'])->name('checkout');
    Route::get('/transaksi', [PosController::class, 'history'])->name('history');
    Route::get('/transaksi/{id}', [PosController::class, 'receipt'])->whereNumber('id')->name('receipt');
    Route::post('/pembelian/{id}/batalkan', [PosController::class, 'cancelPurchase'])->whereNumber('id')->name('purchases.cancel');
    Route::get('/stok', [PosController::class, 'stock'])->name('stock');
    Route::post('/stok/rusak', [PosController::class, 'waste'])->name('waste');
    Route::post('/stok/susut', [PosController::class, 'waste'])->name('stock.shrinkage');
    Route::post('/stok/opname', [PosController::class, 'adjustStock'])->name('stock.adjust');
    Route::get('/biaya', [PosController::class, 'expenses'])->name('expenses');
    Route::post('/biaya', [PosController::class, 'saveExpense'])->name('expenses.store');
    Route::get('/laporan', [PosController::class, 'reports'])->name('reports');
    Route::get('/laporan/unduh', [PosController::class, 'export'])->name('reports.export');
    Route::get('/pengaturan', [SettingsController::class, 'index'])->name('settings');
    Route::put('/pengaturan', [SettingsController::class, 'store'])->name('settings.store');
    Route::post('/backup', [SettingsController::class, 'backup'])->middleware('throttle:5,1')->name('backup');
    Route::get('/backup/unduh/{name}', [SettingsController::class, 'download'])->name('backup.download');
    Route::post('/backup/google', [SettingsController::class, 'credentials'])->name('google.credentials');
    Route::post('/backup/google/connect', [SettingsController::class, 'connect'])->name('google.connect');
    Route::get('/backup/google/callback', [SettingsController::class, 'callback'])->name('google.callback');
    Route::delete('/backup/google', [SettingsController::class, 'disconnect'])->name('google.disconnect');
});
