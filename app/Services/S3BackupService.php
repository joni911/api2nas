<?php

namespace App\Services;

use App\Models\ApiData;
use App\Models\S3BackupRun;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mesin backup file lama ke object storage S3.
 *
 * Dipakai oleh UI admin (/s3-backup) DAN command artisan (s3:backup),
 * sehingga logika bisnis hanya ada di satu tempat.
 *
 * Prinsip:
 *  - Streaming: file dibaca via readStream(), tidak dimuat ke memori.
 *  - Fail-soft: satu file gagal tidak menghentikan file lain.
 *  - Idempotent: file yang sudah synced dilewati kecuali dipaksa.
 *  - Tidak pernah menghapus file lokal.
 */
class S3BackupService
{
    public const RESULT_OK = 'ok';
    public const RESULT_FAILED = 'failed';
    public const RESULT_SKIPPED = 'skipped';

    /**
     * Backup satu file.
     *
     * @param  array{force?:bool, charset?:string}  $options
     * @return array{status:string, message:string, url?:string|null, size?:int}
     */
    public function backupFile(ApiData $data, array $options = []): array
    {
        $config = config('s3_backup');

        // 1. Fitur nonaktif.
        if (! $config['enabled']) {
            return $this->result(self::RESULT_SKIPPED, 'Fitur backup S3 nonaktif');
        }

        $force = (bool) ($options['force'] ?? false);

        // 2. Sudah pernah sukses — lewati kecuali dipaksa.
        if (! $force && $data->s3_status === 'synced' && filled($data->url_s3)) {
            return $this->result(self::RESULT_SKIPPED, 'Sudah ada di S3');
        }

        // 3. Data dasar harus lengkap.
        if (blank($data->file_path)) {
            return $this->fail($data, 'file_path kosong');
        }

        $sourceDisk = $config['source_disk'];
        $source = Storage::disk($sourceDisk);

        if (! $source->exists($data->file_path)) {
            return $this->fail($data, "File lokal tidak ditemukan di disk '{$sourceDisk}'");
        }

        // 4. Batas ukuran.
        $size = (int) $source->size($data->file_path);
        $max = (int) $config['max_file_size'];

        if ($max > 0 && $size > $max) {
            return $this->skip(
                $data,
                sprintf('Dilewati: %s melebihi batas %s', $this->human($size), $this->human($max)),
                $size
            );
        }

        $key = $this->buildKey($data->file_path);
        $target = Storage::disk($config['disk']);
        $stream = null;

        try {
            // 5. Hitung checksum bila diminta (baca terpisah, hemat memori).
            $checksum = null;
            if ($config['checksum']) {
                $checksum = $this->sha256($source->path($data->file_path));
            }

            // 6. Unggah sebagai stream.
            $stream = $source->readStream($data->file_path);
            if ($stream === null) {
                return $this->fail($data, 'Gagal membuka file lokal untuk dibaca');
            }

            $target->writeStream($key, $stream, [
                'visibility' => $config['visibility'],
                'ContentType' => $this->guessMime($data->nama_file),
            ]);

            if (is_resource($stream)) {
                fclose($stream);
                $stream = null;
            }

            // 7. URL publik. Tolak URL relatif — akan menyimpan data rusak.
            $url = $target->url($key);
            $requireAbsolute = (bool) config('s3_backup.require_absolute_url', true);
            if ($requireAbsolute
                && ! str_starts_with($url, 'http://')
                && ! str_starts_with($url, 'https://')) {
                throw new \RuntimeException(
                    'URL S3 berbentuk relatif ("' . $url . '"). Isi AWS_URL di .env ' .
                    'dengan URL publik bucket, mis. {endpoint}/{bucket}.'
                );
            }

            // 8. Simpan hasil.
            $data->forceFill([
                'url_s3' => $url,
                's3_status' => 'synced',
                's3_synced_at' => now(),
                's3_attempts' => $data->s3_attempts + 1,
                's3_error' => null,
                'size_bytes' => $size,
                'checksum_sha256' => $checksum,
            ])->save();

            Log::info('S3 backup ok', [
                'api_data_id' => $data->id,
                'key' => $key,
                'size' => $size,
            ]);

            return $this->result(self::RESULT_OK, 'Berhasil diunggah ke S3', $url, $size);
        } catch (Throwable $e) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            return $this->fail($data, $e->getMessage(), $size);
        }
    }

    /**
     * Jalankan satu batch backup.
     *
     * @param  array{api_key_id?:int|null, filter?:string, limit?:int, force?:bool, user_id?:int|null, source?:string}  $params
     */
    public function backupBatch(array $params = []): S3BackupRun
    {
        $config = config('s3_backup');

        $filter = $params['filter'] ?? 'not_backed_up';
        $limit = max(1, min(
            (int) ($params['limit'] ?? $config['batch_limit']),
            (int) $config['batch_limit_max']
        ));
        $apiKeyId = $params['api_key_id'] ?? null;
        $userId = $params['user_id'] ?? null;
        $source = $params['source'] ?? 'web';

        $query = ApiData::query();

        if ($userId !== null) {
            $query->ownedBy((int) $userId);
        }
        if (! empty($apiKeyId)) {
            $query->forApiKey((int) $apiKeyId);
        }

        match ($filter) {
            'failed' => $query->failedBackup(),
            'all' => null,
            default => $query->notBackedUp(),
        };

        $query->orderBy('id');

        $startedAt = now();
        $start = microtime(true);

        $run = null;
        if ($config['history']['enabled']) {
            $run = S3BackupRun::create([
                'user_id' => $userId,
                'api_key_id' => $apiKeyId,
                'filter' => $filter,
                'limit_count' => $limit,
                'source' => $source,
                'started_at' => $startedAt,
            ]);
        }

        $succeeded = 0;
        $failed = 0;
        $skipped = 0;
        $total = 0;

        // cursor() menjaga memori stabil untuk batch besar.
        foreach ($query->limit($limit)->cursor() as $data) {
            $total++;
            $res = $this->backupFile($data, ['force' => (bool) ($params['force'] ?? false)]);

            match ($res['status']) {
                self::RESULT_OK => $succeeded++,
                self::RESULT_FAILED => $failed++,
                default => $skipped++,
            };
        }

        $durationMs = (int) round((microtime(true) - $start) * 1000);

        if ($run !== null) {
            $run->update([
                'total' => $total,
                'succeeded' => $succeeded,
                'failed' => $failed,
                'skipped' => $skipped,
                'duration_ms' => $durationMs,
                'finished_at' => now(),
            ]);
        }

        if ($run === null) {
            // Tetap kembalikan objek (tidak disimpan) agar pemanggil konsisten.
            $run = new S3BackupRun([
                'user_id' => $userId,
                'api_key_id' => $apiKeyId,
                'filter' => $filter,
                'limit_count' => $limit,
                'total' => $total,
                'succeeded' => $succeeded,
                'failed' => $failed,
                'skipped' => $skipped,
                'duration_ms' => $durationMs,
                'source' => $source,
                'started_at' => $startedAt,
                'finished_at' => now(),
            ]);
        }

        return $run;
    }

    /**
     * Hitung berapa file yang akan diproses tanpa menulis apa pun (dry-run).
     */
    public function previewCount(?int $apiKeyId, string $filter, ?int $userId = null): int
    {
        $query = ApiData::query();

        if ($userId !== null) {
            $query->ownedBy($userId);
        }
        if (! empty($apiKeyId)) {
            $query->forApiKey($apiKeyId);
        }

        match ($filter) {
            'failed' => $query->failedBackup(),
            'all' => null,
            default => $query->notBackedUp(),
        };

        return $query->count();
    }

    /**
     * Ringkasan angka untuk dashboard.
     *
     * @return array<string,int>
     */
    public function stats(?int $userId = null): array
    {
        $query = ApiData::query();
        if ($userId !== null) {
            $query->ownedBy($userId);
        }

        $row = (clone $query)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN s3_status = 'synced' THEN 1 ELSE 0 END) as synced")
            ->selectRaw("SUM(CASE WHEN s3_status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->selectRaw("SUM(CASE WHEN s3_status IN ('none','skipped') THEN 1 ELSE 0 END) as pending")
            ->selectRaw('COALESCE(SUM(size_bytes), 0) as bytes_s3')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'synced' => (int) ($row->synced ?? 0),
            'failed' => (int) ($row->failed ?? 0),
            'pending' => (int) ($row->pending ?? 0),
            'bytes_s3' => (int) ($row->bytes_s3 ?? 0),
        ];
    }

    /* ------------------------------------------------------------------
     |  Helper
     | ---------------------------------------------------------------- */

    /** Path key di S3, mengikuti struktur folder lokal + prefix opsional. */
    public function buildKey(string $filePath): string
    {
        $prefix = trim((string) config('s3_backup.path_prefix'), '/');
        $path = ltrim($filePath, '/');

        return $prefix === '' ? $path : $prefix . '/' . $path;
    }

    private function sha256(string $absolutePath): ?string
    {
        $hash = @hash_file('sha256', $absolutePath);

        return $hash === false ? null : $hash;
    }

    private function guessMime(string $fileName): string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            'pdf' => 'application/pdf',
            'txt', 'log' => 'text/plain',
            'csv' => 'text/csv',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'html', 'htm' => 'text/html',
            'zip' => 'application/zip',
            'gz' => 'application/gzip',
            default => 'application/octet-stream',
        };
    }

    private function human(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1) . ' MB';
        }

        return round($bytes / 1073741824, 2) . ' GB';
    }

    /**
     * @return array{status:string, message:string}
     */
    private function result(string $status, string $message, ?string $url = null, ?int $size = null): array
    {
        return array_filter(
            ['status' => $status, 'message' => $message, 'url' => $url, 'size' => $size],
            fn ($v) => $v !== null
        );
    }

    private function skip(ApiData $data, string $message, ?int $size = null): array
    {
        $data->forceFill([
            's3_status' => 'skipped',
            's3_attempts' => $data->s3_attempts + 1,
            's3_error' => Str::limit($message, (int) config('s3_backup.error_max_length')),
            'size_bytes' => $size ?? $data->size_bytes,
        ])->save();

        return $this->result(self::RESULT_SKIPPED, $message, null, $size);
    }

    private function fail(ApiData $data, string $message, ?int $size = null): array
    {
        $short = Str::limit($message, (int) config('s3_backup.error_max_length'));

        $data->forceFill([
            's3_status' => 'failed',
            's3_attempts' => $data->s3_attempts + 1,
            's3_error' => $short,
            'size_bytes' => $size ?? $data->size_bytes,
        ])->save();

        Log::warning('S3 backup gagal', [
            'api_data_id' => $data->id,
            'file_path' => $data->file_path,
            'error' => $short,
        ]);

        return $this->result(self::RESULT_FAILED, $short);
    }
}
