<?php

use App\Services\BackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('pos:backup {--cloud : Unggah juga ke Google Drive}', function (BackupService $backups) {
    $path = $backups->create();
    $this->info('Backup lokal: '.$path);
    if ($this->option('cloud')) {
        $backups->upload($path);
        $this->info('Backup Google Drive selesai.');
    }
})->purpose('Membuat backup lengkap data toko');

Artisan::command('pos:restore {file} {--force : Lewati konfirmasi penggantian data}', function (BackupService $backups) {
    if (! $this->option('force') && ! $this->confirm('Semua data toko akan diganti dengan isi backup. Lanjutkan?', false)) {
        return 1;
    }
    $safety = $backups->create();
    $this->info('Salinan sebelum pemulihan: '.$safety);
    $backups->restore($this->argument('file'));
    $this->info('Data dipulihkan. Login kembali menggunakan akun di backup.');
})->purpose('Memulihkan data dari file backup POS, mengganti data yang ada');

Schedule::command('pos:backup')->dailyAt('21:00')->withoutOverlapping();
