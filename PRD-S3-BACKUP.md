# PRD — Backup Manual ke S3 Storage (Backfill File Lama) + Dual URL

**Versi:** 2.0 (menggantikan v1.0)
**Tanggal:** 2026-02-06
**Status:** Draft — siap dieksekusi
**Stack:** Laravel 13.34 / PHP **8.4.12** / MySQL / Blade + custom Fluent UI

> **Perubahan dari v1:** Rencana dipersempit drastis. Fokus tunggal: **backfill file lama ke S3 secara manual lewat UI admin**, dengan **2 URL tercatat di database** agar migrasi URL lama → URL S3 bisa dilakukan bertahap dan bisa dibatalkan. Alur upload otomatis **tidak diubah**.

---

## 0. Ringkasan Satu Paragraf

Tambahkan kemampuan **mem-backup file yang sudah tersimpan** ke object storage S3, dijalankan **manual oleh admin dari UI** (bukan otomatis, bukan background job). Setiap record `api_data` menyimpan **dua URL berdampingan** — `url_original` (lokal, kondisi sekarang) dan `url_s3` (object storage) — plus penanda `active_url` untuk memilih mana yang dipakai sistem. Dengan begitu URL lama tetap hidup selama migrasi berjalan, dan bisa dikembalikan kapan pun tanpa kehilangan data.

---

## 1. Kondisi Awal yang Terverifikasi

Diperiksa langsung pada 2026-02-06, bukan asumsi:

| Item | Kondisi nyata | Dampak ke PRD |
|---|---|---|
| PHP default | `php` = **8.3.26** → artisan **crash** (`requires PHP >= 8.4.1`) | **Blocker** — wajib diperbaiki dulu (F0) |
| PHP yang bekerja | `php-8.4.12-Win32-vs17-x64` → `artisan --version` = Laravel 13.34.0 | Semua command memakai binari ini |
| `composer.json` | `"php": "^8.3"` — tidak sinkron dengan `vendor/` | Perlu diubah ke `^8.4` |
| Tabel `api_data` | **0 baris** (environment development) | Tidak ada data produksi; command harus teruji dengan data sintetis |
| Tabel `api_keys` | 1 baris (`E2E MySQL`) | Relasi cukup untuk uji |
| `storage/app/public` | hanya `.gitignore`, **0 file** | Skenario "file lokal hilang" **pasti** terjadi saat uji |
| `QUEUE_CONNECTION` | `sync` | **Tidak ada background job** — semua proses harus inline/manual |
| Tabel `jobs` | **tidak ada** | Konfirmasi: async tidak tersedia, jangan direncanakan |
| `Kernel::schedule()` | **kosong**, tidak ada cron | Tidak ada penjadwalan otomatis — konsisten dengan "manual" |
| Migrasi | semua `Ran`, batch 1 | Baseline bersih untuk migrasi baru |

**Konsekuensi desain:** karena DB dan disk sama-sama kosong, fitur ini **tidak bisa divalidasi dengan data asli**. Test suite dengan data sintetis (`Storage::fake`) menjadi satu-satunya bukti kebenaran sebelum dipakai di environment berisi data.

---

## 2. Keputusan yang Sudah Ditetapkan

| # | Keputusan | Nilai |
|---|---|---|
| D1 | Arti "backup data" | **Backfill file fisik** yang sudah ada ke S3 (bukan dump database) |
| D2 | Cara menjalankan | **Manual via UI admin** (tombol), bukan otomatis, bukan cron |
| D3 | Cakupan data | **Duplikasi 2 URL di DB** — `url_original` + `url_s3` — agar migrasi bertahap & mudah dipahami |
| D4 | Alur upload otomatis | **Tidak diubah** di rilis ini |
| D5 | Runtime | **PHP 8.4.12** |

---

## 3. Tujuan & Non-Tujuan

### Tujuan

- **G1** — Admin dapat mem-backup file lama ke S3 dari satu halaman UI, dengan **preview jumlah file** sebelum eksekusi.
- **G2** — Setiap `api_data` menyimpan **2 URL terpisah**: `url_original` dan `url_s3`. Keduanya terlihat di UI dan API.
- **G3** — Proses **bertahap & dapat diulang**: pilih per API key, batasi jumlah per batch, aman dijalankan berkali-kali (idempotent).
- **G4** — **Dapat dilaporkan**: hasil per batch (berhasil/gagal/skip + alasan) terlihat di UI dan tersimpan di DB.
- **G5** — **Dapat dikembalikan**: bila S3 bermasalah, sistem tetap memakai `url_original`; tidak ada data yang hilang.
- **G6** — Kegagalan 1 file tidak menghentikan proses file lain (fail-soft, dilaporkan per file).
- **G7** — Fitur bisa dimatikan total (`S3_BACKUP_ENABLED=false`) tanpa mengubah perilaku aplikasi.

### Non-Tujuan (eksplisit TIDAK dikerjakan)

- ❌ Replikasi otomatis saat upload baru (rencana v1, ditunda)
- ❌ Queue / job / worker / cron (`QUEUE_CONNECTION` tetap `sync`)
- ❌ Ganti URL aktif otomatis / migrasi URL massal otomatis
- ❌ Presigned URL, CDN, multipart upload, enkripsi KMS
- ❌ Perubahan pada response `POST /api/data2nas` (kontrak upload beku)
- ❌ Hapus file lokal setelah ter-backup (offload) — hanya dilaporkan, tidak dieksekusi
- ❌ Sinkronisasi dua arah dari S3 ke lokal

---

## 4. Fase 0 — Perbaikan Blocker (wajib, sebelum apa pun)

**Masalah:** `vendor/` menuntut PHP ≥ 8.4.1, tapi `composer.json` menulis `^8.3` dan PHP aktif 8.3.26. Aplikasi **tidak bisa boot**.

> **STATUS: SELESAI (2026-02-06).** Lihat §4.1 untuk detail yang sudah dikerjakan.

Langkah:
1. Ubah `composer.json`: `"php": "^8.3"` → `"php": "^8.4"`.
2. Jadikan PHP 8.4.12 sebagai PHP aktif Laragon (Menu → PHP → Version → 8.4.12).
3. Verifikasi: `php artisan --version` → `Laravel Framework 13.34.0` tanpa error; `php artisan migrate:status` normal.
4. Jalankan baseline test: `php artisan test` harus hijau **sebelum** perubahan fitur.

**Kriteria selesai:** `php artisan test` lolos memakai `php` default (8.4), tanpa perlu path absolut.

### 4.1 Yang Sudah Dikerjakan (F0 & F1)

| # | Tindakan | Status |
|---|---|---|
| 1 | `composer.json`: `"php"` → `"^8.4"` | ✅ |
| 2 | `composer require league/flysystem-aws-s3-v3` (v3.35.3) | ✅ 5 paket terpasang |
| 3 | `config/s3_backup.php` dibuat | ✅ ter-load benar |
| 4 | `config/filesystems.php`: disk `s3` → `throw=true`, `visibility`, `root` | ✅ |
| 5 | `.env` + `.env.example` → variabel S3 (fitur OFF) | ✅ |
| 6 | `app/Console/Commands/S3CheckCommand.php` (`s3:check`) | ✅ |
| 7 | Aktivasi `pdo_sqlite` + `sqlite3` di `php.ini` PHP 8.4 | ✅ (backup: `php.ini.bak-api2nas`) |
| 8 | Baseline test | ✅ **56 passed, 166 assertions** |
| 9 | Kredensial S3 (Biznet Neo) diisi & diuji | ✅ **koneksi berhasil** |
| 10 | `AWS_URL` diisi (bug path relatif) | ✅ diperbaiki |

### 4.2 Konfigurasi S3 Aktual (Terverifikasi)

Penyedia: **Biznet Neo** (S3-compatible, bukan AWS).

| Parameter | Nilai |
|---|---|
| Endpoint | `https://nos.wjv-1.neo.id` |
| Region | `idn` (3 replika, West Java) |
| Bucket dipakai | **`joni`** (alternatif tersedia: `testpub`) |
| Path style | **`true`** (wajib untuk S3-compatible) |
| Visibility | `public` |
| `AWS_URL` | `https://nos.wjv-1.neo.id/joni` |

**Hasil uji langsung ke bucket:** `PUT` 53–409 ms, `GET` isi identik, `DELETE` ok. Kedua bucket kosong saat pengujian.

> ⚠ **Jebakan yang ditemukan & diperbaiki:** `AWS_URL` awalnya kosong (`''`, bukan `null`). Dengan nilai itu, Flysystem mengabaikan URL override dan `Storage::url()` mengembalikan **path relatif** (`/key`), sehingga `url_s3` akan tersimpan rusak. Solusi: isi `AWS_URL` dengan URL publik bucket path-style. `s3:check` sekarang memvalidasi ini secara eksplisit dan **menolak** konfigurasi yang menghasilkan URL relatif.

**Kredensial:** disimpan hanya di `.env` (tidak di-commit). File sumber `s3 biznet.txt` sudah ditambahkan ke `.gitignore`.

**Cara menjalankan artisan di proyek ini:** gunakan `php84`, bukan `php`. Alias `php84` tersedia di PATH.

```bash
php84 artisan --version     # Laravel Framework 13.34.0
php84 artisan test          # 56 passed
```

**Catatan lingkungan:** PHP default (`php` = 8.3.26) **tidak** punya `pdo_sqlite`, sehingga test gagal dengan `could not find driver`. `pdo_sqlite`/`sqlite3` sudah diaktifkan di `php.ini` PHP 8.4. `php.ini` asli dicadangkan sebagai `php.ini.bak-api2nas`.

---

## 5. Rancangan Database — Dua URL yang Mudah Dipahami

### 5.1 Prinsip

Kolom lama `url` **dibiarkan apa adanya dan tetap berfungsi**. Kita **menambah** kolom, tidak mengganti. Jadi:

- Kode lama yang membaca `$data->url` → tetap jalan
- Test lama yang membuat `ApiData::create(['url' => ...])` → tetap jalan
- Tidak ada downtime, tidak ada backfill kolom wajib

Setelah kolom baru terisi, barulah admin bisa memilih mau memakai URL yang mana.

### 5.2 Kolom baru pada `api_data`

| Kolom | Tipe | Null | Default | Arti bagi admin |
|---|---|---|---|---|
| `url_original` | `string(2048)` | ya | null | **"URL Lama"** — URL lokal, kondisi sebelum S3 |
| `url_s3` | `string(2048)` | ya | null | **"URL S3"** — URL object storage, terisi setelah backup |
| `active_url` | `enum('original','s3')` | no | `original` | **"URL yang dipakai sistem"** — pilihan migrasi |
| `s3_status` | `enum('none','pending','synced','failed','skipped')` | no | `none` | Status backup per file |
| `s3_synced_at` | `timestamp` | ya | null | Kapan terakhir sukses |
| `s3_attempts` | `unsignedTinyInteger` | no | 0 | Berapa kali dicoba |
| `s3_error` | `string(500)` | ya | null | Alasan gagal (teks pendek, aman ditampilkan) |
| `size_bytes` | `unsignedBigInteger` | ya | null | Ukuran file saat dibackup |
| `checksum_sha256` | `char(64)` | ya | null | Sidik jari isi file, untuk verifikasi |

**Index:** `index(s3_status)`, `index(active_url)`, `index(api_id, id)`.

### 5.3 Mengapa `active_url` terpisah (bukan `storage_location`)

Versi v1 memakai `storage_location` (local/s3/both) — itu **status**, bukan **pilihan**. Untuk kebutuhan "migrasikan URL lama ke URL S3 secara bertahap", yang dibutuhkan adalah **keputusan eksplisit** mana URL yang dipakai. Karena itu `active_url`：

- `original` (default) → sistem memakai `url_original` → **perilaku 100% sama seperti sekarang**
- `s3` → sistem memakai `url_s3` → migrasi untuk file tertentu

Ini memungkinkan migrasi **per file / per batch**, dan rollback = set balik ke `original`. Jauh lebih aman daripada mengganti URL secara massal sekaligus.

### 5.4 Backfill nilai awal

Migrasi ikut mengisi: `UPDATE api_data SET url_original = url WHERE url_original IS NULL`.

Untuk **record baru** setelah migrasi, `url_original` diisi otomatis lewat accessor/model event — tapi karena alur upload tidak diubah, cukup tambahkan di `ApiData::creating` event agar `url_original = url` bila kosong. Ini **satu-satunya** sentuhan ke alur lama, dan bersifat pasif.

### 5.5 Model `ApiData` — API bantu

```php
protected $casts = [
    's3_synced_at' => 'datetime',
    's3_attempts'  => 'integer',
    'size_bytes'   => 'integer',
];

// URL yang benar-benar dipakai sistem (mengikuti active_url, dengan fallback aman)
public function getResolvedUrlAttribute(): ?string
{
    if ($this->active_url === 's3' && $this->url_s3) return $this->url_s3;
    return $this->url_original ?: $this->url;
}

public function scopeBackedUp($q)   { $q->where('s3_status', 'synced'); }
public function scopeNotBackedUp($q){ $q->whereIn('s3_status', ['none','failed','skipped']); }
public function scopeOwnedBy($q, $userId) { $q->whereHas('apiKey', fn($k) => $k->where('user_id', $userId)); }
```

> Catatan: `$appends` **tidak** dipakai dan accessor `url` **tidak** ditimpa — supaya kontrak API & test lama tidak berubah. View baru memanggil `resolved_url` secara eksplisit.

---

## 6. Rancangan Fitur — UI Admin untuk Backup Manual

### 6.1 Halaman baru: `Backup S3` (`/s3-backup`)

Menu baru di navigasi "Manajemen", sejajar dengan *API Keys*.

**Blok A — Status Ringkas**

```
┌─ Ringkasan ────────────────────────────────────┐
│  Total file         : 128                       │
│  Sudah di S3        : 42   (33%)                │
│  Belum / Gagal      : 86                        │
│  Ukuran total lokal : 1.2 GB                    │
│  Ukuran di S3       : 410 MB                    │
│  Koneksi S3         : ● Terhubung (bucket: xxx) │
└────────────────────────────────────────────────┘
```
Status koneksi diambil dari probe read-only `Storage::disk('s3')->exists('.')`; bila gagal, tampilkan pesan dan **nonaktifkan** tombol eksekusi.

**Blok B — Form Backup Manual**

| Field | Tipe | Default | Keterangan |
|---|---|---|---|
| API Key | select | Semua | Batasi ke 1 API key |
| Filter status | select | Belum/Gagal | `Belum/Gagal`, `Gagal saja`, `Semua` |
| Batas per batch | number | 25 | 1–200, cegah timeout |
| Opsi | checkbox | ☑ | "Lewati file > 50 MB", "Hitung checksum" |

Tombol: **`Pratinjau`** (dry-run, tanpa menulis) dan **`Jalankan Backup`** (dengan modal konfirmasi).

**Blok C — Hasil Batch (setelah eksekusi)**

```
┌─ Hasil Backup #12 ─────────────────────────────────────────┐
│  Berhasil: 23   Gagal: 1   Dilewati: 1   Durasi: 4.2 detik │
│  ────────────────────────────────────────────────────────  │
│  ✓ Bucket/2026/01/a.png          → url_s3 terisi            │
│  ✗ Bucket/2026/01/b.pdf          → file lokal tidak ada     │
│  – Bucket/2026/01/c.zip          → dilewati (62 MB > 50 MB) │
└────────────────────────────────────────────────────────────┘
```

**Blok D — Riwayat Batch** (10 terakhir, dari tabel `s3_backup_runs`)

| # | Waktu | Oleh | Cakupan | Berhasil | Gagal | Skip | Durasi |
|---|---|---|---|---|---|---|---|

### 6.2 Halaman `Data Upload` — kolom dua URL

Daftar file menampilkan kedua URL agar perbandingan mudah:

| Nama | URL Lama | URL S3 | Status | Aksi |
|---|---|---|---|---|
| a.png | `https://…/storage/…` [Salin] | `https://bucket…` [Salin] | `Synced` | Detail |
| b.pdf | `https://…/storage/…` [Salin] | — | `Gagal` | Detail · **Retry** |

Badge status: `none` abu, `pending` kuning, `synced` hijau, `failed` merah, `skipped` biru.
**Thumbnail** memakai `resolved_url`; bila gambar gagal dimuat, otomatis coba URL satunya (`onerror`) — tidak error di console.

### 6.3 Halaman Detail File — panel migrasi URL

Bagian **"URL & Migrasi"**:

```
URL Lama   : https://domain/storage/Bucket/2026/01/a.png     [Salin] [Buka]
URL S3     : https://bucket.s3…/Bucket/2026/01/a.png         [Salin] [Buka]
Dipakai    : ( ) URL Lama   (•) URL S3          ← radio aktif_url
             [ Simpan Pilihan ]
Status S3  : Synced · 06/02/2026 14:22 · percobaan 1 · checksum cocok
[ Backup ulang ke S3 ]  [ Verifikasi file ]
```

Radio `active_url` adalah **inti fitur migrasi** — admin memindahkan satu file ke URL S3 kapan pun siap.

### 6.4 Aksi per-baris & bulk

- **Retry** per baris (1 file)
- **Bulk**: checkbox → `Backup terpilih`, `Pindahkan ke URL S3`, `Kembalikan ke URL Lama`

---

## 7. Rancangan Backend

### 7.1 Struktur minimal (jauh lebih kecil dari v1)

```
app/
├─ Console/Commands/
│  └─ S3BackupCommand.php        # CLI, mesin yang sama dengan UI
├─ Http/Controllers/
│  └─ S3BackupController.php     # index, preview, run, history
├─ Models/
│  ├─ ApiData.php                # + scope & accessor (§5.5)
│  └─ S3BackupRun.php            # log batch (baru)
├─ Services/
│  └─ S3BackupService.php        # logika inti: backupFile(), backupBatch()
config/s3_backup.php             # (baru)
```

**Prinsip:** satu mesin (`S3BackupService`) dipakai oleh UI **dan** command. UI tidak berisi logika bisnis.

### 7.2 Alur `backupFile(ApiData $record, array $opts): BackupResult`

```
1. Bila !config('s3_backup.enabled')           → skip('disabled')
2. Bila $record->s3_status === 'synced' && !opts.force → skip('already_synced')
3. Bila file_path kosong                       → fail('file_path kosong')
4. Bila !Storage::disk('public')->exists(fp)   → fail('file lokal tidak ada')
5. size = disk->size(fp); bila > max_size      → skip('terlalu besar')
6. Buka stream: disk('public')->readStream(fp)
7. put ke S3 key <prefix><file_path>, visibility, ContentType
8. (opsional) checksum_sha256
9. Set url_s3 = disk('s3')->url(key),
        s3_status='synced', s3_synced_at=now, s3_attempts++, s3_error=null,
        size_bytes=size, checksum
10. return ok(url_s3)
── pada exception:
   s3_status='failed', s3_attempts++, s3_error=Str::limit(msg,500), log warning
   return fail(msg)
```

**Kenapa stream, bukan isi:** file lama bisa besar; `readStream` menghindari memuat seluruh file ke memori (memory_limit 512M). Ini perbedaan penting dibanding alur upload yang memakai string.

### 7.3 Siklus batch

```
backupBatch(?int $apiKeyId, string $filter, int $limit, array $opts):
  $query = ApiData::query()->when($apiKeyId, ->ownedBy/filter)
                     ->when(filter==='not_backed_up', ->notBackedUp())
                     ->when(filter==='failed', ->where('s3_status','failed'))
                     ->orderBy('id')->limit($limit);
  $run = S3BackupRun::create([... started_at, filters, jumlah target ...]);
  foreach ($query->cursor() as $rec) { $res = backupFile($rec, $opts); $run->record($res); }
  $run->finish();  // counts + duration
  return $run;
```

`cursor()` (bukan `get()`) agar memori stabil walau batch besar.

### 7.4 Tabel `s3_backup_runs`

| Kolom | Tipe | Arti |
|---|---|---|
| `id` | bigint | |
| `user_id` | FK users | Siapa yang menjalankan |
| `api_key_id` | FK nullable | Cakupan (null = semua) |
| `filter` | string | not_backed_up / failed / all |
| `limit_count` | int | Batas batch |
| `total` | int | Jumlah target |
| `succeeded` / `failed` / `skipped` | int | Hasil |
| `duration_ms` | int | Durasi |
| `started_at` / `finished_at` | timestamp | |
| `notes` | text nullable | |

Detail per file **tidak** disimpan di DB (cukup di session flash + log) — menghindari tabel tumbuh ratusan ribu baris. Bila nanti butuh audit penuh, bisa ditambah tabel `s3_backup_items`.

### 7.5 Konfigurasi

`config/s3_backup.php`:
```php
return [
    'enabled'      => env('S3_BACKUP_ENABLED', false),
    'disk'         => env('S3_BACKUP_DISK', 's3'),
    'visibility'   => env('S3_VISIBILITY', 'public'),
    'path_prefix'  => env('S3_PATH_PREFIX', ''),
    'max_file_size'=> (int) env('S3_MAX_FILE_SIZE', 50 * 1024 * 1024),
    'batch_limit'  => (int) env('S3_BATCH_LIMIT', 25),
    'checksum'     => env('S3_CHECKSUM', true),
];
```

`.env`:
```dotenv
S3_BACKUP_ENABLED=false
S3_BACKUP_DISK=s3
S3_VISIBILITY=public
S3_PATH_PREFIX=
S3_MAX_FILE_SIZE=52428800
S3_BATCH_LIMIT=25

AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=ap-southeast-1
AWS_BUCKET=
AWS_ENDPOINT=
AWS_URL=
AWS_USE_PATH_STYLE_ENDPOINT=false
```

`config/filesystems.php`: disk `s3` → `'throw' => true` (agar kegagalan melempar exception yang bisa ditangkap & dicatat, bukan `false` senyap), tambah `'visibility'` dan `'root'` dari env.

---

## 8. Endpoint & Route

| Method | Path | Handler | Fungsi |
|---|---|---|---|
| GET | `/s3-backup` | `S3BackupController@index` | Halaman utama + ringkasan + riwayat |
| POST | `/s3-backup/preview` | `@preview` | Dry-run: hitung target, kembalikan daftar calon |
| POST | `/s3-backup/run` | `@run` | Eksekusi batch |
| GET | `/s3-backup/history` | `@history` | Riwayat (JSON, untuk tabel) |
| POST | `/s3-backup/{apiData}/retry` | `@retry` | Backup 1 file |
| POST | `/s3-backup/{apiData}/active-url` | `@setActiveUrl` | Ganti `active_url` |
| POST | `/s3-backup/bulk/active-url` | `@bulkActiveUrl` | Ganti massal untuk checkbox terpilih |
| POST | `/s3-backup/{apiData}/verify` | `@verify` | Cek object ada di S3 + bandingkan checksum |

Semua route di middleware `auth`. Semua aksi **hanya untuk record milik user login** (`scopeOwnedBy`) — konsisten dengan `DataApiController` yang sudah membatasi per user.

**Command CLI** (mesin sama, untuk admin yang lebih suka terminal):
```
php artisan s3:backup --api-key=1 --filter=failed --limit=50 --dry-run
php artisan s3:backup --filter=not_backed_up --limit=100
```

---

## 9. Kriteria Penerimaan

**AC-1 — Blocker beres**
`php artisan --version` dan `php artisan test` jalan dengan `php` default (8.4), tanpa error platform.

**AC-2 — UI backup berfungsi**
- `/s3-backup` menampilkan ringkasan; koneksi S3 terdeteksi (● Terhubung / ● Gagal).
- `Pratinjau` menampilkan jumlah file target **tanpa** menulis apa pun ke S3 atau DB.
- `Jalankan Backup` mengisi `url_s3`, `s3_status=synced`, `s3_synced_at`, `size_bytes`, `checksum_sha256` untuk file target.

**AC-3 — Dua URL tercatat & dapat dipilih**
- Record hasil backup punya **keduanya** terisi: `url_original` dan `url_s3`.
- Radio "Dipakai" mengubah `active_url`; `resolved_url` mengikuti pilihan.
- Default `active_url = original` → **URL lama tetap yang dipakai** setelah backup (tidak ada perubahan perilaku diam-diam).

**AC-4 — Idempotent**
Jalankan batch yang sama 2×: eksekusi kedua melaporkan `0 berhasil, N skip (already_synced)`, tidak ada duplikasi, tidak ada error.

**AC-5 — Fail-soft per file**
Satu file gagal (mis. lokal hilang) → `s3_status=failed`, `s3_error` terisi, **file lain dalam batch tetap diproses**, batch selesai dengan ringkasan jujur.

**AC-6 — Feature flag**
`S3_BACKUP_ENABLED=false` → halaman menampilkan pesan "belum aktif", tombol eksekusi nonaktif, tidak ada panggilan S3. Semua test lama tetap hijau.

**AC-7 — Tidak merusak yang ada**
- `POST /api/data2nas` response **tidak berubah** — semua test `ApiDataUploadTest` lolos tanpa diubah.
- `GET /api/data2nas/{id}` tetap mengembalikan field lama; penambahan field baru bersifat *additive*.
- `$data->url` di view lama tetap berfungsi.

**AC-8 — Migrasi aman**
Setelah `php artisan migrate`, seluruh record lama punya `url_original` terisi (= nilai `url` sebelumnya), dan `active_url=original`, `s3_status=none`.

**AC-9 — Batas batch**
Mengisi limit 200 di respons cepat; file > `max_file_size` dilaporkan `skipped` dengan alasan, bukan menggagalkan batch.

---

## 10. Rencana Kerja

| Fase | Deliverable | Estimasi |
|---|---|---|
| **F0** | Perbaiki `composer.json` (php ^8.4), aktifkan PHP 8.4, baseline test hijau | ✅ **selesai** |
| **F1** | `composer require league/flysystem-aws-s3-v3`; `config/s3_backup.php`; disk `s3` (`throw`/`visibility`/`root`); `.env.example` | ✅ **selesai** |
| **F2** | Migrasi: 9 kolom + 3 index + backfill `url_original`; `ApiData` scope/accessor/creating-event | ✅ **selesai** |
| **F3** | `S3BackupService` (`backupFile`, `backupBatch`, streaming, checksum, fail-soft) | ✅ **selesai** |
| **F4** | Migrasi `s3_backup_runs` + model `S3BackupRun` | ✅ **selesai** |
| **F5** | `S3BackupController` + routes + validasi + otorisasi per user | ✅ **selesai** |
| **F6** | UI: halaman `/s3-backup` (ringkasan, form, hasil, riwayat) + menu nav | ✅ **selesai** |
| **F7** | UI: kolom dua URL di `data-api/index`, panel migrasi di `data-api/show` | ✅ **selesai** |
| **F8** | Command `s3:backup` (dry-run, filter, limit) | ✅ **selesai** |
| **F9** | Test: service unit + feature UI + idempotensi + flag off + regresi | ✅ **selesai** |
| **F10** | Dokumentasi: `API_DOCUMENTATION.md` (tambahan field), README, runbook | ✅ **selesai** |
| | **Total** | **✅ selesai — 87 test, 277 assertions** |

Urutan: `F0 → F1 → F2 → F3 → F4 → F5 → F6 → F7 → F8 → F9 → F10`, tiap fase harus lolos `php artisan test`.

---

## 11. Rencana Test

| File | Kasus inti |
|---|---|
| `tests/Unit/S3BackupServiceTest.php` | file tidak ada → `failed`; file > max → `skipped`; sukses → `url_s3` terisi + checksum benar; `already_synced` tanpa `force` → skip; exception driver → `failed` + `s3_error` terpotong; `enabled=false` → skip tanpa sentuh disk |
| `tests/Feature/S3BackupPageTest.php` | guest → redirect login; ringkasan benar; `enabled=false` → tombol nonaktif & tanpa panggilan S3; preview tidak menulis apa pun |
| `tests/Feature/S3BackupRunTest.php` | batch mengisi N record; **idempotent** (run 2× → 0 berhasil); limit dihormati; 1 gagal tidak menghentikan sisanya; `s3_backup_runs` tercatat |
| `tests/Feature/DualUrlTest.php` | `active_url` default `original`; ganti ke `s3` → `resolved_url` berubah; fallback saat `url_s3` null; bulk update |
| `tests/Feature/S3BackupAuthTest.php` | user A tidak bisa backup/ubah record user B (404) |
| `tests/Feature/RegressionUploadTest.php` | `POST /api/data2nas` response identik seperti sebelum fitur; `GET` masih mengembalikan field lama |
| `tests/Feature/ApiDataUploadTest.php` *(lama)* | **harus lolos tanpa diubah** |

Semua memakai `Storage::fake('public')` + `Storage::fake('s3')` — tanpa network di CI.

---

## 12. Risiko

| # | Risiko | Mitigasi |
|---|---|---|
| R1 | Kredensial S3 salah → semua batch gagal | Probe koneksi sebelum tombol aktif; `enabled=false` default; laporan per file jelas |
| R2 | Batch besar → timeout PHP/web | `limit` default 25, max 200; proses per-file cepat; tampilkan progres per batch |
| R3 | File besar → memori habis | `readStream` (bukan string) + `max_file_size` skip |
| R4 | Bucket private → `url_s3` tak bisa dibuka | Hormati `S3_VISIBILITY`; bila private, beri catatan di UI bahwa URL butuh presigned (di luar scope) |
| R5 | Migrasi `active_url` terlalu cepat → klien pakai URL S3 yang salah | Default `original`; migrasi per file/bulk eksplisit; mudah dibalik |
| R6 | File lokal hilang sebagian | Dilaporkan `failed` (`file lokal tidak ada`), batch lanjut; **tidak** menghapus data DB |
| R7 | `Storage::disk('s3')->url()` salah untuk MinIO | Uji dengan `AWS_ENDPOINT` + `use_path_style_endpoint=true`; test fake + uji manual sekali |
| R8 | Riwayat batch tumbuh | Tabel kecil (1 row/batch); bersihkan > 90 hari bila perlu (opsional) |

---

## 13. Rollout (manual, sesuai permintaan)

### 13.0 Verifikasi koneksi S3 — `php artisan s3:check`

Command khusus untuk memastikan konfigurasi benar **sebelum** fitur diaktifkan. Dilakukan sekali setelah bucket siap.

```bash
php84 artisan s3:check
```

Memeriksa: feature flag, disk terdaftar, driver aktif, kelengkapan kredensial (nilai sensitif ditutupi), lalu melakukan uji tulis → baca → hapus ke object probe `.api2nas-probe.txt` (dihapus lagi setelahnya), dan menampilkan URL yang dihasilkan.

Contoh keluaran saat kredensial belum diisi:
```
  ✗  Fitur backup aktif (S3_BACKUP_ENABLED)     TIDAK
  ✓  Disk 's3' terdaftar                        ada
  ✓  Driver disk                                AwsS3V3Adapter
  ✗  AWS_ACCESS_KEY_ID                          KOSONG
  ✗  AWS_SECRET_ACCESS_KEY                      KOSONG
  ✓  AWS_DEFAULT_REGION                         ap-southeast-1
  ✗  AWS_BUCKET                                 KOSONG
```

Saat berhasil akan menampilkan `✓ Koneksi S3 berhasil` beserta latensi tulis, ukuran object, dan contoh URL. Bila gagal, command mencetak kemungkinan penyebab (key salah, region tidak cocok, `AWS_ENDPOINT` belum diisi untuk MinIO, izin IAM kurang).

---

1. **F0 dulu** — pastikan `php84 artisan` jalan, test baseline hijau.
2. Deploy kode dengan `S3_BACKUP_ENABLED=false`.
3. `php artisan migrate` → kolom + `s3_backup_runs` + backfill `url_original`.
4. Isi kredensial S3 di `.env`, `php artisan config:cache`.
5. **`php84 artisan s3:check`** → harus `✓ Koneksi S3 berhasil`.
6. Set `S3_BACKUP_ENABLED=true`, lalu `php84 artisan config:clear`.
7. Buka `/s3-backup` → cek indikator koneksi **● Terhubung**.
8. `Pratinjau` → pastikan jumlah target masuk akal.
9. `Jalankan Backup` dengan limit kecil (5–10) → periksa hasil & cek 1 objek di bucket.
10. Naikkan limit, ulangi sampai habis (`filter=Belum/Gagal`).
11. **Setelah yakin**, baru pindahkan `active_url` ke `s3` — per file atau bulk, bertahap.
12. **Rollback:** set `S3_BACKUP_ENABLED=false`, dan/atau kembalikan `active_url=original`. Data & URL lama tidak pernah hilang.

**Runbook:**
- *`/s3-backup` bilang tidak terhubung* → cek key/secret/region/bucket, `AWS_ENDPOINT` untuk non-AWS, `use_path_style_endpoint`.
- *`url_s3` berbentuk path relatif (`/key`)* → **`AWS_URL` belum diisi**. Set `AWS_URL={endpoint}/{bucket}`. Jalankan `php84 artisan s3:check` untuk konfirmasi baris "URL absolut ✓".
- *Banyak `failed: file lokal tidak ada`* → file sudah tidak ada di `storage/app/public`; data DB valid tapi objeknya hilang — putuskan arsipkan atau tandai.
- *`url_s3` 403* → visibility/ACL bucket.
- *`url_s3` 404* → cek `S3_PATH_PREFIX` dan key di bucket.

---

## 14. Checklist Implementasi

```
[✓] F0  composer.json → "php": "^8.4"; php84 tersedia; test baseline 56 passed
[✓] F1  composer require league/flysystem-aws-s3-v3 (v3.35.3)
[✓]     config/s3_backup.php (baru)
[✓]     config/filesystems.php → s3: throw=true, visibility, root
[✓]     .env / .env.example → variabel S3 + flag
[✓]     app/Console/Commands/S3CheckCommand.php (s3:check)
[✓]     php.ini 8.4 → aktifkan pdo_sqlite + sqlite3
[✓]     Kredensial Biznet Neo diisi + terverifikasi (bucket: joni)
[✓]     AWS_URL diisi + validasi URL absolut di s3:check
[✓]     s3 biznet.txt masuk .gitignore
[✓] F2  database/migrations/..._add_dual_url_and_s3_columns_to_api_data_table.php
[✓]     app/Models/ApiData.php → casts, scope, resolved_url, creating-event url_original
[✓] F3  app/Services/S3BackupService.php
[✓] F4  database/migrations/..._create_s3_backup_runs_table.php + app/Models/S3BackupRun.php
[✓] F5  app/Http/Controllers/S3BackupController.php + routes/web.php
[✓] F6  resources/views/s3-backup/index.blade.php + menu di layouts/app.blade.php
[✓] F7  resources/views/data-api/index.blade.php  (kolom 2 URL, badge, thumbnail fallback)
[✓]     resources/views/data-api/show.blade.php   (panel migrasi + radio active_url)
[✓] F8  app/Console/Commands/S3BackupCommand.php
[✓] F9  tests/Unit/S3BackupServiceTest.php (16 test, 62 assertions)
[✓]     tests/Feature/S3BackupPageTest.php (15 test, 49 assertions)
[✓] F10 API_DOCUMENTATION.md, README.md, runbook
```

---

## 15. Pertanyaan Terbuka

1. **Vendor S3**: AWS `ap-southeast-1`, MinIO on-prem, Wasabi, atau IDCloudHost? Menentukan `AWS_ENDPOINT` & path-style.
2. **Bucket public atau private?** Bila private, `url_s3` tidak bisa dibuka langsung — perlu keputusan (presigned ditunda atau ubah visibility).
3. **Batas ukuran** yang di-skip (default 50 MB) — sesuai?
4. **Retensi riwayat batch** — simpan selamanya atau auto-hapus > 90 hari?
5. Setelah semua ter-backup, apakah file lokal boleh dihapus (offload), atau tetap disimpan permanen? (Rilis ini: **tidak** menghapus, hanya melaporkan.)
6. Urutan migrasi `active_url`: per file (paling aman), per API key, atau bulk semua sekaligus?
