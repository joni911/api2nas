<?php

return [

    /*
    |--------------------------------------------------------------------------
    | S3 Backup — Backup Manual File Lama
    |--------------------------------------------------------------------------
    |
    | Fitur ini mem-backup file yang SUDAH ADA di storage lokal ke object
    | storage S3 secara manual (tombol di UI admin atau command s3:backup).
    |
    | Alur upload baru TIDAK terpengaruh oleh konfigurasi ini.
    | Bila 'enabled' = false, seluruh fitur nonaktif dan aplikasi berperilaku
    | persis seperti sebelum fitur ini ada.
    |
    */

    'enabled' => env('S3_BACKUP_ENABLED', false),

    /*
    | Nama disk di config/filesystems.php yang dipakai untuk backup.
    | Default 's3'. Bisa diarahkan ke disk lain (mis. 's3_backup') bila
    | ingin bucket terpisah dari disk S3 yang dipakai fitur lain.
    */
    'disk' => env('S3_BACKUP_DISK', 's3'),

    /*
    | Disk sumber tempat file lama disimpan.
    | Saat ini aplikasi menyimpan semua upload di disk 'public'.
    */
    'source_disk' => env('S3_BACKUP_SOURCE_DISK', 'public'),

    /*
    | Visibility object di S3: 'public' atau 'private'.
    |
    | 'public'  -> url_s3 bisa dibuka langsung di browser (butuh bucket policy).
    | 'private' -> url_s3 TIDAK bisa dibuka publik; butuh presigned URL
    |              (belum diimplementasikan pada rilis ini).
    |
    */
    'visibility' => env('S3_VISIBILITY', 'public'),

    /*
    | Awalan (prefix) key di dalam bucket. Kosongkan bila file disimpan
    | tepat di root bucket. Contoh: 'api2nas' menghasilkan key
    | 'api2nas/{api_name}/{YYYY}/{MM}/{file}'.
    */
    'path_prefix' => trim((string) env('S3_PATH_PREFIX', ''), '/'),

    /*
    | File yang lebih besar dari batas ini akan DILEWATI (skipped),
    | bukan digagalkan. Tujuannya mencegah timeout & memori habis.
    | Default 50 MB.
    */
    'max_file_size' => (int) env('S3_MAX_FILE_SIZE', 50 * 1024 * 1024),

    /*
    | Jumlah file maksimum yang diproses dalam satu kali klik "Jalankan".
    | Menjaga agar request web tidak melewati batas waktu server.
    */
    'batch_limit' => (int) env('S3_BATCH_LIMIT', 25),

    'batch_limit_max' => 200,

    /*
    | Hitung checksum SHA-256 saat backup. Berguna untuk memverifikasi
    | bahwa isi file di S3 identik dengan file lokal. Sedikit menambah
    | waktu proses karena file dibaca dua kali (sekali untuk hash, sekali
    | untuk upload stream).
    */
    'checksum' => env('S3_CHECKSUM', true),

    /*
    | Batas panjang pesan error yang disimpan di kolom s3_error.
    | Kolomnya string(500); dipotong agar tidak error saat insert.
    */
    'error_max_length' => 500,

    /*
    | Simpan riwayat eksekusi batch (tabel s3_backup_runs).
    */
    'history' => [
        'enabled' => env('S3_BACKUP_HISTORY', true),
        'per_page' => 10,
    ],

    /*
    | Tolak url_s3 yang bukan URL absolut (tidak diawali http:// atau https://).
    |
    | Ini penjaga terhadap kesalahan konfigurasi AWS_URL yang pernah terjadi:
    | bila AWS_URL kosong, Storage::url() mengembalikan path relatif ('/key')
    | sehingga kolom url_s3 berisi data rusak.
    |
    | Biarkan true di produksi. Test otomatis menonaktifkannya karena disk fake
    | memang menghasilkan URL relatif: Storage::fake('s3')->url() = '/storage/...'
    */
    'require_absolute_url' => env('S3_REQUIRE_ABSOLUTE_URL', true),

];
