# Dokumentasi API - Image Storage System

## Base URL
```
https://your-domain.com/api
```

## Endpoint

### Health Check
#### GET /health
Memeriksa status kesehatan sistem.

##### Response 200
```json
{
  "status": "healthy",
  "timestamp": "2023-01-01T00:00:00.000000Z",
  "version": "1.0.0"
}
```

---

### Upload File
#### POST /data2nas
Upload file ke sistem dalam bentuk base64.

##### Headers
- `Content-Type: application/json`

##### Request Body
```json
{
  "file": "string (base64 encoded file)",
  "nama_sistem": "string (original filename)",
  "id_tabel": "string (record ID, opsional)",
  "tabel_name": "string (table name, opsional)",
  "apikey": "string (valid API key)",
  "extension": "string (opsional, paksa ekstensi)"
}
```

##### Response 201 (Created)
```json
{
  "message": "File uploaded successfully",
  "data": {
    "id": 1,
    "url": "https://your-domain.com/storage/uploads/2023/01/filename.jpg",
    "file_info": {
      "original_name": "nama_file_asli",
      "stored_name": "nama_file_asli_1672531200_random.jpg",
      "size": 12345,
      "mime_type": "image/jpeg"
    }
  }
}
```

> **Catatan:** Field `url` di sini **tidak berubah** dari sebelumnya — tetap URL lokal.
> Replikasi otomatis ke S3 bukan bagian dari alur upload; file lama di-backup
> manual melalui halaman `/s3-backup` (lihat bagian *Dua URL* di bawah).

##### Response 400 (Bad Request)
```json
{
  "error": "Invalid base64 format"
}
```

##### Response 401 (Unauthorized)
```json
{
  "error": "Invalid or inactive API key"
}
```

##### Response 422 (Unprocessable Entity)
```json
{
  "error": "The file field is required. (and 2 more errors)"
}
```

---

### Get File
#### GET /data2nas/{id}
Mendapatkan informasi file berdasarkan ID.

##### Path Parameters
- `id` (integer, required): ID file dari database

##### Response 200
```json
{
  "id": 1,
  "url": "https://your-domain.com/storage/uploads/2023/01/filename.jpg",
  "nama_file": "nama_file_asli_1672531200_random.jpg",
  "file_path": "uploads/2023/01/filename.jpg",
  "id_tabel": "id_record",
  "tabel_name": "nama_tabel",
  "created_at": "2023-01-01T00:00:00.000000Z"
}
```

##### Response 404 (Not Found)
```json
{
  "message": "Record not found"
}
```

---

## Dua URL pada Setiap File

Setiap record file menyimpan **dua URL berdampingan**. Fitur ini mendukung migrasi
bertahap dari penyimpanan lokal ke object storage S3 tanpa memutus akses.

| Kolom | Arti |
|---|---|
| `url` | URL lama — dipertahankan untuk kompatibilitas. Sama dengan `url_original`. |
| `url_original` | URL lokal (`storage/app/public`). Kondisi sebelum ada S3. |
| `url_s3` | URL object storage. Terisi **hanya setelah** backup manual dijalankan. |
| `active_url` | URL mana yang dipakai sistem: `original` (default) atau `s3`. |

**Perilaku default:** setelah file di-backup ke S3, sistem **tetap memakai URL lama**
(`active_url = original`). Tidak ada perubahan perilaku yang terjadi diam-diam.
Admin memindahkan file ke URL S3 secara eksplisit per file atau per batch.

**Fallback aman:** bila `active_url = s3` tetapi `url_s3` kosong (misalnya object
dihapus manual dari bucket), sistem otomatis kembali memakai `url_original`.

### Status backup (`s3_status`)

| Nilai | Arti |
|---|---|
| `none` | Belum pernah di-backup |
| `pending` | Menunggu proses |
| `synced` | Berhasil — `url_s3` terisi |
| `failed` | Gagal — lihat `s3_error` untuk alasannya |
| `skipped` | Dilewati (mis. melebihi batas ukuran) |

### Backup Manual

Backup **tidak berjalan otomatis**. Dua cara menjalankannya:

**Lewat UI admin:** buka `/s3-backup`, pilih cakupan, klik **Pratinjau** lalu **Jalankan**.

**Lewat terminal:**
```bash
php84 artisan s3:backup --dry-run              # lihat rencana tanpa menulis
php84 artisan s3:backup --limit=10             # proses 10 file
php84 artisan s3:backup --filter=failed        # ulangi yang gagal
php84 artisan s3:backup --api-key=1            # batasi per API key
php84 artisan s3:check                         # uji koneksi ke bucket
```

Batch bersifat **idempotent** — dijalankan ulang tidak akan mengunggah ganda.
Satu file gagal tidak menghentikan file lain dalam batch yang sama.

---

## Authentication
Beberapa endpoint memerlukan autentikasi API key. Anda bisa menyertakan API key dalam:
- Header: `X-API-Key: your_api_key_here`
- Query parameter: `?apikey=your_api_key_here`

---

## Error Codes
- `400`: Bad Request - Format data tidak valid
- `401`: Unauthorized - API key tidak valid atau tidak aktif
- `404`: Not Found - Resource tidak ditemukan
- `422`: Unprocessable Entity - Validasi input gagal
- `500`: Internal Server Error - Kesalahan server
