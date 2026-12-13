<?php

namespace App\Console\Commands;

use App\Models\ApiKey;
use App\Models\S3BackupRun;
use App\Services\S3BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class S3BackupCommand extends Command
{
    protected $signature = 's3:backup
                            {--api-key= : Batasi ke ID API key tertentu}
                            {--filter=not_backed_up : not_backed_up | failed | all}
                            {--limit=25 : Jumlah file maksimum per eksekusi}
                            {--force : Backup ulang walau sudah synced}
                            {--dry-run : Tampilkan rencana tanpa menulis ke S3}';

    protected $description = 'Backup manual file lama dari storage lokal ke S3';

    public function handle(S3BackupService $service): int
    {
        if (! config('s3_backup.enabled')) {
            $this->error('Fitur backup S3 nonaktif. Set S3_BACKUP_ENABLED=true di .env');

            return self::FAILURE;
        }

        $filter = (string) $this->option('filter');
        if (! in_array($filter, ['not_backed_up', 'failed', 'all'], true)) {
            $this->error("Filter tidak dikenal: {$filter}. Gunakan not_backed_up | failed | all");

            return self::FAILURE;
        }

        $apiKeyId = $this->option('api-key') !== null ? (int) $this->option('api-key') : null;
        if ($apiKeyId !== null && ! ApiKey::whereKey($apiKeyId)->exists()) {
            $this->error("API key #{$apiKeyId} tidak ditemukan.");

            return self::FAILURE;
        }

        $limit = max(1, min(
            (int) $this->option('limit'),
            (int) config('s3_backup.batch_limit_max')
        ));
        $dryRun = (bool) $this->option('dry-run');

        $this->newLine();
        $this->line('  <fg=cyan;options=bold>Backup S3 (manual)</>');
        $this->line('  ' . str_repeat('─', 58));
        $this->line('  Filter      : ' . $filter);
        $this->line('  API key     : ' . ($apiKeyId ?? 'semua'));
        $this->line('  Batas       : ' . $limit);
        $this->line('  Mode        : ' . ($dryRun ? 'DRY-RUN (tidak menulis)' : 'EKSEKUSI'));
        $this->newLine();

        $available = $service->previewCount($apiKeyId, $filter);

        if ($available === 0) {
            $this->info('  Tidak ada file yang perlu diproses.');

            return self::SUCCESS;
        }

        $this->line("  File yang cocok: {$available}");

        if ($available > $limit) {
            $this->line("  Akan diproses  : {$limit} (sisanya di batch berikutnya)");
        }

        $this->newLine();

        if ($dryRun) {
            $this->warn('  Dry-run: tidak ada file yang diunggah.');

            return self::SUCCESS;
        }

        if (! $this->confirm('  Lanjutkan backup?', true)) {
            $this->line('  Dibatalkan.');

            return self::SUCCESS;
        }

        $run = $service->backupBatch([
            'api_key_id' => $apiKeyId,
            'filter' => $filter,
            'limit' => $limit,
            'force' => (bool) $this->option('force'),
            'source' => 'cli',
        ]);

        $this->renderRun($run);

        return $run->failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function renderRun(S3BackupRun $run): void
    {
        $this->newLine();
        $this->line('  ' . str_repeat('─', 58));
        $this->line('  <fg=cyan;options=bold>Hasil</>');
        $this->line('  ' . str_repeat('─', 58));

        $this->line('  Berhasil : <fg=green>' . $run->succeeded . '</>');
        $this->line('  Gagal    : ' . ($run->failed > 0 ? '<fg=red>' . $run->failed . '</>' : '0'));
        $this->line('  Dilewati : ' . $run->skipped);
        $this->line('  Durasi   : ' . $this->formatDuration($run->duration_ms));

        // Tampilkan file bermasalah agar bisa ditindaklanjuti.
        $problems = \App\Models\ApiData::query()
            ->whereIn('s3_status', ['failed', 'skipped'])
            ->where('updated_at', '>=', $run->started_at ?? now()->subMinutes(5))
            ->limit(20)
            ->get(['id', 'file_path', 's3_status', 's3_error']);

        if ($problems->isNotEmpty()) {
            $this->newLine();
            $this->line('  <fg=yellow>Perlu perhatian:</>');
            foreach ($problems as $p) {
                $this->line(sprintf('   • #%d %s', $p->id, $p->file_path));
                $this->line(sprintf('     <fg=gray>%s</>', $p->s3_error));
            }
        }

        $this->newLine();

        if ($run->failed === 0) {
            $this->line('  <fg=green;options=bold>✓ Selesai tanpa kegagalan.</>');
        } else {
            $this->line('  <fg=yellow>Beberapa file gagal. Jalankan lagi dengan --filter=failed setelah diperbaiki.</>');
        }

        $this->newLine();
    }

    private function formatDuration(int $ms): string
    {
        return $ms < 1000 ? "{$ms} ms" : round($ms / 1000, 2) . ' detik';
    }
}
