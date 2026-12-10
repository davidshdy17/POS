# Usulan arsitektur POS V2

Status proposal Phase 0, 25 November 2026. Keputusan final dan implementasi menunggu persetujuan.

## Bentuk aplikasi

Backend Laravel 13 menjadi modular monolith. Blazor WebAssembly standalone merender halaman dan memanggil API JSON. Laravel memutuskan izin, stok, HPP, diskon, pembayaran dan laporan. Domain dibagi menjadi Identity/Business, Catalog, Purchasing, Inventory, Sales, Waste, Expenses dan Analytics. Gunakan services dalam struktur Laravel yang ada, tanpa framework modular tambahan.

```mermaid
flowchart LR
    B[Blazor WASM /app/] -->|cookie dan CSRF| W[API v2 + business context + policies]
    F[Flutter SQLite offline] -->|bearer dan UUID lama| M[Adapter API v1]
    W --> S[Shared domain services]
    M --> S
    S --> C[Catalog / Purchasing / Sales / Inventory / Finance]
    C --> D[(MySQL)]
    C --> L[Ledger / batch allocations / audit logs]
    L --> D
    D --> A[Read-only analytics queries]
    A --> W
```

Alur mutation melalui Form Request → authenticated business context → policy → service → transaction DB → Resource. Eloquent memodelkan relasi dan Query Builder tetap boleh dipakai untuk agregasi/locking yang jelas. Hindari generic repository yang hanya membungkus semua method Eloquent.

## Lokasi dan Git

Pertahankan backend pada `C:\0ASP\CODING\LARAVEL\AplikasiPOS\POS`. Usulan frontend development berada di sibling `C:\0ASP\CODING\LARAVEL\AplikasiPOS\POS-V2\frontend`, dengan solution dan repository frontend sendiri dahulu. Dokumentasi bersama berada di `POS\docs`. Ini menghindari pemindahan backend operasional yang peluncur dan profilnya sudah aktif. Konsekuensinya ada dua repository dengan contract version yang harus dicatat. Penyatuan ke satu root POS-V2 dapat dipertimbangkan setelah rehearsal deployment, bukan syarat V2.

Audit memakai branch `audit/pos-v2-phase-0-20261125`. Phase 1 dimulai setelah perubahan lokal lama ditinjau dan dibuat baseline, lalu branch `feature/pos-v2-foundation` dan development checkout terpisah dari launcher toko. Tidak menyalin `.env.mobile`, kunci produksi, backup, atau database toko ke Git.

## Kandidat stack yang diverifikasi

Laravel 13.39.0 dan PHP 8.3.30 saat ini sesuai dengan baseline mayor yang didukung. Usulan mempertahankan mayor tersebut dan meninjau patch melalui pipeline pengujian setelah approval. [Kebijakan Laravel](https://laravel.com/framework/docs/13.x/releases)

Blazor standalone menargetkan `net10.0`, dengan .NET 10 LTS dan SDK servicing yang dipilih pada Phase 1. SDK 10.0.204 sudah ada secara lokal, executable belum berada di PATH sesi ini. .NET 10 didukung hingga 14 November 2028. Runtime lokal terbaru yang ditemukan adalah 10.0.8, sehingga patch perlu ditinjau sebelum instalasi produksi. [Kebijakan .NET](https://dotnet.microsoft.com/en-us/platform/support/policy/dotnet-core)

MudBlazor 9.14.0 adalah kandidat UI .NET 10. Blazor-ApexCharts 8.0.0 adalah kandidat grafik dengan target .NET 10. Keduanya belum dipasang, direstore atau dibangun di proyek ini. Versi exact akan dikunci dan diuji setelah persetujuan. [MudBlazor](https://github.com/MudBlazor/MudBlazor), [paket MudBlazor](https://www.nuget.org/packages/MudBlazor/9.14.0), [paket grafik](https://www.nuget.org/packages/Blazor-ApexCharts/8.0.0)

Pemilihan ApexCharts untuk SaaS perlu meninjau lisensi engine yang dipakai wrapper. Proposal menerima alternatif chart yang kompatibel jika syarat distribusi tidak cocok. [Lisensi ApexCharts](https://apexcharts.com/license/)

## Deployment dan autentikasi web

Usulkan satu origin HTTPS. Static Blazor pada `/app/` dan Laravel pada `/api/v2/`, dengan fallback deep link hanya untuk `/app/*`. Endpoint Laravel, `/sanctum/csrf-cookie`, API dan aset tidak boleh tertangkap fallback SPA. Source Razor tetap di proyek frontend tersendiri. Server web melayani hasil build statis. [Hosting standalone WASM](https://learn.microsoft.com/en-us/aspnet/core/blazor/host-and-deploy/webassembly/?view=aspnetcore-10.0)

Blazor mengambil CSRF cookie sebelum login, melakukan URL-decode nilai XSRF-TOKEN dan menyertakan nilainya dalam header X-XSRF-TOKEN untuk mutation, bersama browser credentials. Session cookie HttpOnly, Secure pada HTTPS, Path=/ dan SameSite yang cocok dengan origin. `AuthenticationStateProvider` mengambil identitas dari `/api/v2/auth/me`. Laravel tetap mengecek izin pada setiap request. Mode development lintas origin perlu allowlist origin exact dan credentials, dengan CSRF/session integration test. [Sanctum SPA](https://laravel.com/framework/docs/13.x/sanctum), [Blazor HttpClient](https://learn.microsoft.com/en-us/aspnet/core/blazor/call-web-api?view=aspnetcore-10.0)

## Boundary mobile dan bisnis

API `/api/v1` sekarang mengharuskan token perangkat dan satu HP utama. Tambahkan `/api/v2` untuk web/business management agar kontrak Flutter yang sudah dipasang tetap eksplisit. Keduanya memanggil services yang sama sesuai aturan costing epoch. Bind business pada session web atau device/token membership, bukan menerima business_id bebas dari body.

Setiap query resource dan analytics dibatasi business ID. Gunakan scoped binding serta policy dan composite FK. Background job, export, cache key, backup, audit dan settings juga membawa business ID. Registrasi menciptakan user, bisnis dan owner membership atomik. Tidak membuka registrasi banyak bisnis sampai test isolasi selesai.

## Komponen Blazor

Gunakan `Pages`, `Components`, `Layouts`, `Contracts`, `Services/Api`, `Authentication`, `State`, dan `Resources`. DTO memakai `long` untuk uang rupiah dan kuantitas berskala. Nilai grafik boleh memakai floating point untuk rendering, tetapi response tetap membawa angka otoritatif integer. IDR memakai culture Indonesia, timezone laporan dari bisnis. Bangun sidebar, status loading/empty/error, validation mapping, confirmation dialog, toast dan tabel sortable sebagai komponen kecil.

Frontend awal membutuhkan koneksi ke server. Kemampuan offline tetap ditangani Flutter selama belum ada kebutuhan terkonfirmasi untuk offline Blazor. Usulan ini perlu konfirmasi pemilik sebelum menjadi batas scope final.
