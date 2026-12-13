<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class S3CheckCommand extends Command
{
    protected $signature = 's3:check';

    protected $description = 'Verifikasi konfigurasi & koneksi ke disk S3 sebelum menjalankan backup';

    public function handle(): int
    {
        $config = config('s3_backup');
        $diskName = $config['disk'];

        $this->newLine();
        $this->line('  <fg=cyan;options=bold>Pemeriksaan Konfigurasi S3</>');
        $this->line('  ' . str_repeat('─', 58));

        // 1. Feature flag
        $enabled = (bool) $config['enabled'];
        $this->statusLine('Fitur backup aktif (S3_BACKUP_ENABLED)', $enabled, $enabled ? 'ya' : 'TIDAK');

        // 2. Disk terdaftar
        $disks = array_keys(config('filesystems.disks', []));
        $exists = in_array($diskName, $disks, true);
        $this->statusLine("Disk '{$diskName}' terdaftar", $exists, $exists ? 'ada' : 'TIDAK ADA');

        if (! $exists) {
            $this->newLine();
            $this->error("  Disk '{$diskName}' tidak ada di config/filesystems.php.");
            return self::FAILURE;
        }

        $disk = Storage::disk($diskName);
        $adapter = $disk->getAdapter();
        $this->statusLine('Driver disk', true, class_basename($adapter));

        // 3. Kredensial wajib
        $credentials = [
            'AWS_ACCESS_KEY_ID' => env('AWS_ACCESS_KEY_ID'),
            'AWS_SECRET_ACCESS_KEY' => env('AWS_SECRET_ACCESS_KEY'),
            'AWS_DEFAULT_REGION' => env('AWS_DEFAULT_REGION'),
            'AWS_BUCKET' => env('AWS_BUCKET'),
        ];

        $missing = [];
        foreach ($credentials as $key => $value) {
            $isSet = is_string($value) && trim($value) !== '';
            $this->statusLine($key, $isSet, $isSet ? $this->mask($key, $value) : 'KOSONG');
            if (! $isSet) {
                $missing[] = $key;
            }
        }

        // 4. Opsional
        $endpoint = env('AWS_ENDPOINT');
        if (is_string($endpoint) && trim($endpoint) !== '') {
            $this->statusLine('AWS_ENDPOINT (custom)', true, $endpoint);
            $this->statusLine(
                'AWS_USE_PATH_STYLE_ENDPOINT',
                true,
                env('AWS_USE_PATH_STYLE_ENDPOINT') ? 'true' : 'false'
            );

            // Untuk S3-compatible, AWS_URL wajib diisi. Bila kosong,
            // Storage::url() mengembalikan path relatif (/key) sehingga
            // kolom url_s3 rusak.
            $awsUrl = (string) env('AWS_URL', '');
            $hasUrl = trim($awsUrl) !== '';
            $this->statusLine(
                'AWS_URL (URL publik bucket)',
                $hasUrl,
                $hasUrl ? $awsUrl : 'KOSONG — url_s3 akan rusak'
            );

            if (! $hasUrl) {
                $bucket = (string) env('AWS_BUCKET', 'namabucket');
                $this->newLine();
                $this->warn('  Disk S3-compatible butuh AWS_URL. Tambahkan ke .env:');
                $this->line('    <fg=yellow>AWS_URL=' . rtrim($endpoint, '/') . '/' . $bucket . '</>');
                $this->newLine();
                return self::FAILURE;
            }
        }

        $this->newLine();

        if ($missing !== []) {
            $this->warn('  Kredensial belum lengkap: ' . implode(', ', $missing));
            $this->line('  Isi variabel tersebut di file <fg=yellow>.env</>, lalu jalankan ulang perintah ini.');
            $this->newLine();
            return self::FAILURE;
        }

        // 5. Uji tulis/baca/hapus sungguhan
        $this->line('  <fg=cyan;options=bold>Uji koneksi ke bucket</>');
        $this->line('  ' . str_repeat('─', 58));

        $probePath = trim(($config['path_prefix'] ? $config['path_prefix'] . '/' : '') . '.api2nas-probe.txt', '/');
        $payload = 'api2nas connection test ' . now()->toIso8601String();

        try {
            $start = microtime(true);

            $disk->put($probePath, $payload, ['visibility' => $config['visibility']]);
            $elapsedPut = round((microtime(true) - $start) * 1000);

            $readBack = $disk->get($probePath);
            $readable = $readBack === $payload;

            $url = $disk->url($probePath);
            $size = $disk->size($probePath);

            // Validasi URL absolut — cegah url_s3 tersimpan sebagai path relatif.
            $urlAbsolute = str_starts_with($url, 'http://') || str_starts_with($url, 'https://');

            $disk->delete($probePath);
            $deleted = ! $disk->exists($probePath);

            $this->statusLine('Tulis object (put)', true, "ok, {$elapsedPut} ms, {$size} byte");
            $this->statusLine('Baca kembali (get)', $readable, $readable ? 'isi identik' : 'ISI BERBEDA');
            $this->statusLine('Hapus object (delete)', $deleted, $deleted ? 'ok' : 'GAGAL dihapus');
            $this->statusLine('URL absolut', $urlAbsolute, $urlAbsolute ? $url : 'RELATIF — set AWS_URL');

            $ok = $readable && $deleted && $urlAbsolute;

            $this->newLine();
            if ($ok) {
                $this->line('  <fg=green;options=bold>✓ Koneksi S3 berhasil.</> Siap menjalankan backup.');
                $this->line('  Langkah berikutnya: set <fg=yellow>S3_BACKUP_ENABLED=true</>.');
                $this->newLine();
                return self::SUCCESS;
            }

            $this->error('  ✗ Sebagian pengujian gagal. Periksa kebijakan bucket (PutObject/GetObject/DeleteObject) dan AWS_URL.');
            $this->newLine();
            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('  ✗ Gagal terhubung: ' . Str::limit($e->getMessage(), 300));
            $this->newLine();
            $this->line('  Kemungkinan penyebab:');
            $this->line('   • Key/secret salah atau kedaluwarsa');
            $this->line('   • Region tidak cocok dengan bucket');
            $this->line('   • Nama bucket salah');
            $this->line('   • Untuk MinIO/Wasabi: AWS_ENDPOINT belum diisi atau');
            $this->line('     AWS_USE_PATH_STYLE_ENDPOINT harus true');
            $this->line('   • Izin IAM belum mencakup s3:PutObject/GetObject/DeleteObject');
            $this->newLine();
            return self::FAILURE;
        }
    }

    private function statusLine(string $label, bool $ok, string $detail): void
    {
        $icon = $ok ? '<fg=green>✓</>' : '<fg=red>✗</>';
        $this->line(sprintf('  %s  %-42s <fg=gray>%s</>', $icon, $label, $detail));
    }

    private function mask(string $key, string $value): string
    {
        if (str_contains($key, 'SECRET')) {
            return strlen($value) > 8
                ? substr($value, 0, 4) . str_repeat('•', 8)
                : 'terisi (pendek)';
        }

        if (str_contains($key, 'KEY_ID')) {
            return strlen($value) > 8
                ? substr($value, 0, 4) . str_repeat('•', 6) . substr($value, -4)
                : 'terisi';
        }

        return $value;
    }
}
