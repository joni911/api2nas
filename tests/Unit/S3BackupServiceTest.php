<?php

namespace Tests\Unit;

use App\Models\ApiData;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\S3BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class S3BackupServiceTest extends TestCase
{
    use RefreshDatabase;

    private S3BackupService $service;
    private ApiKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('s3');

        config([
            's3_backup.enabled' => true,
            's3_backup.disk' => 's3',
            's3_backup.source_disk' => 'public',
            's3_backup.visibility' => 'public',
            's3_backup.path_prefix' => '',
            's3_backup.max_file_size' => 1024 * 1024,
            's3_backup.checksum' => true,
            's3_backup.history.enabled' => true,
            // Disk fake menghasilkan URL relatif ('/storage/...'), jadi validasi
            // URL absolut dinonaktifkan di test. Perilaku produksi tetap aktif.
            's3_backup.require_absolute_url' => false,
        ]);

        $this->service = app(S3BackupService::class);

        $this->key = ApiKey::create([
            'user_id' => User::factory()->create()->id,
            'api_key' => 'api_' . uniqid(),
            'name' => 'Test Bucket',
            'is_active' => true,
        ]);
    }

    private function makeData(string $path = 'Test/2026/02/file.png', array $attrs = []): ApiData
    {
        return ApiData::create(array_merge([
            'api_id' => $this->key->id,
            'nama_file' => basename($path),
            'ip_address' => '127.0.0.1',
            'file_path' => $path,
            'url' => 'http://localhost/storage/' . $path,
            'status' => 'uploaded',
        ], $attrs));
    }

    private function putLocal(string $path, string $content = 'isi file'): void
    {
        Storage::disk('public')->put($path, $content);
    }

    /* ---------------------------------------------------------------
     |  Kasus sukses
     | ------------------------------------------------------------- */

    public function test_it_backs_up_a_file_and_fills_both_urls(): void
    {
        $path = 'Test/2026/02/file.png';
        $this->putLocal($path, 'konten gambar');
        $data = $this->makeData($path);

        $result = $this->service->backupFile($data);

        $this->assertSame('ok', $result['status']);
        Storage::disk('s3')->assertExists($path);

        $data->refresh();
        $this->assertSame('synced', $data->s3_status);
        $this->assertNotNull($data->url_s3);
        $this->assertNotNull($data->url_original);
        $this->assertSame($data->url, $data->url_original);
        $this->assertSame(1, $data->s3_attempts);
        $this->assertNotNull($data->s3_synced_at);
        $this->assertNull($data->s3_error);
        $this->assertSame(strlen('konten gambar'), $data->size_bytes);
        $this->assertSame(hash('sha256', 'konten gambar'), $data->checksum_sha256);
    }

    public function test_is_idempotent_without_force(): void
    {
        $path = 'Test/2026/02/file.png';
        $this->putLocal($path);
        $data = $this->makeData($path);

        $this->service->backupFile($data);

        $second = $this->service->backupFile($data->fresh());

        $this->assertSame('skipped', $second['status']);
        $this->assertStringContainsString('Sudah ada di S3', $second['message']);
        // attempts tidak bertambah karena dilewati sebelum upload.
        $this->assertSame(1, $data->fresh()->s3_attempts);
    }

    public function test_force_reuploads_even_when_already_synced(): void
    {
        $path = 'Test/2026/02/file.png';
        $this->putLocal($path);
        $data = $this->makeData($path);

        $this->service->backupFile($data);
        $result = $this->service->backupFile($data->fresh(), ['force' => true]);

        $this->assertSame('ok', $result['status']);
        $this->assertSame(2, $data->fresh()->s3_attempts);
    }

    public function test_it_applies_the_path_prefix(): void
    {
        config(['s3_backup.path_prefix' => 'arsip']);
        $path = 'Test/2026/02/file.png';
        $this->putLocal($path);
        $data = $this->makeData($path);

        $this->service->backupFile($data);

        Storage::disk('s3')->assertExists('arsip/' . $path);
        $this->assertStringContainsString('arsip/' . $path, $data->fresh()->url_s3);
    }

    /* ---------------------------------------------------------------
     |  Kasus gagal / dilewati
     | ------------------------------------------------------------- */

    public function test_it_fails_when_local_file_is_missing(): void
    {
        $data = $this->makeData('Test/2026/02/ghost.png');

        $result = $this->service->backupFile($data);

        $this->assertSame('failed', $result['status']);
        $data->refresh();
        $this->assertSame('failed', $data->s3_status);
        $this->assertStringContainsString('tidak ditemukan', $data->s3_error);
        $this->assertSame(1, $data->s3_attempts);
        $this->assertNull($data->url_s3);
    }

    public function test_it_skips_files_larger_than_the_limit(): void
    {
        config(['s3_backup.max_file_size' => 10]);

        $path = 'Test/2026/02/big.bin';
        $this->putLocal($path, str_repeat('x', 500));
        $data = $this->makeData($path);

        $result = $this->service->backupFile($data);

        $this->assertSame('skipped', $result['status']);
        $data->refresh();
        $this->assertSame('skipped', $data->s3_status);
        $this->assertStringContainsString('melebihi batas', $data->s3_error);
        Storage::disk('s3')->assertMissing($path);
    }

    public function test_it_skips_everything_when_feature_is_disabled(): void
    {
        config(['s3_backup.enabled' => false]);

        $path = 'Test/2026/02/file.png';
        $this->putLocal($path);
        $data = $this->makeData($path);

        $result = $this->service->backupFile($data);

        $this->assertSame('skipped', $result['status']);
        $this->assertStringContainsString('nonaktif', $result['message']);
        Storage::disk('s3')->assertMissing($path);
        $this->assertSame('none', $data->fresh()->s3_status);
    }

    public function test_it_fails_when_s3_url_comes_back_relative(): void
    {
        // Aktifkan kembali validasi URL absolut (default produksi).
        config(['s3_backup.require_absolute_url' => true]);

        $path = 'Test/2026/02/file.png';
        $this->putLocal($path);
        $data = $this->makeData($path);

        $result = $this->service->backupFile($data);

        $this->assertSame('failed', $result['status']);
        $data->refresh();
        $this->assertSame('failed', $data->s3_status);
        $this->assertNull($data->url_s3);
        $this->assertStringContainsString('relatif', $data->s3_error);
    }

    /* ---------------------------------------------------------------
     |  Batch
     | ------------------------------------------------------------- */

    public function test_batch_processes_multiple_files_and_records_history(): void
    {
        foreach (['a.png', 'b.png', 'c.png'] as $name) {
            $path = 'Test/2026/02/' . $name;
            $this->putLocal($path);
            $this->makeData($path);
        }

        $run = $this->service->backupBatch(['filter' => 'not_backed_up', 'limit' => 10]);

        $this->assertSame(3, $run->total);
        $this->assertSame(3, $run->succeeded);
        $this->assertSame(0, $run->failed);
        $this->assertNotNull($run->finished_at);
        $this->assertDatabaseCount('s3_backup_runs', 1);
        $this->assertSame(3, ApiData::backedUp()->count());
    }

    public function test_batch_respects_the_limit(): void
    {
        foreach (['a.png', 'b.png', 'c.png'] as $name) {
            $path = 'Test/2026/02/' . $name;
            $this->putLocal($path);
            $this->makeData($path);
        }

        $run = $this->service->backupBatch(['limit' => 2]);

        $this->assertSame(2, $run->total);
        $this->assertSame(1, ApiData::notBackedUp()->count());
    }

    public function test_one_failure_does_not_stop_the_batch(): void
    {
        $this->putLocal('Test/2026/02/a.png');
        $this->makeData('Test/2026/02/a.png');
        $this->makeData('Test/2026/02/missing.png'); // lokal tidak ada
        $this->putLocal('Test/2026/02/c.png');
        $this->makeData('Test/2026/02/c.png');

        $run = $this->service->backupBatch(['limit' => 10]);

        $this->assertSame(3, $run->total);
        $this->assertSame(2, $run->succeeded);
        $this->assertSame(1, $run->failed);
        Storage::disk('s3')->assertExists('Test/2026/02/c.png');
    }

    public function test_running_the_same_batch_twice_syncs_nothing_the_second_time(): void
    {
        $path = 'Test/2026/02/a.png';
        $this->putLocal($path);
        $this->makeData($path);

        $first = $this->service->backupBatch(['limit' => 10]);
        $second = $this->service->backupBatch(['limit' => 10]);

        $this->assertSame(1, $first->succeeded);
        $this->assertSame(0, $second->total);
    }

    public function test_filter_failed_only_retries_failed_records(): void
    {
        $this->putLocal('Test/2026/02/ok.png');
        $this->makeData('Test/2026/02/ok.png');
        $failed = $this->makeData('Test/2026/02/missing.png');
        $failed->forceFill(['s3_status' => 'failed', 's3_error' => 'x'])->save();

        $run = $this->service->backupBatch(['filter' => 'failed', 'limit' => 10]);

        $this->assertSame(1, $run->total);
        $this->assertSame(1, $run->failed);
    }

    public function test_batch_is_scoped_to_the_owning_user(): void
    {
        $mine = $this->makeData('Test/2026/02/mine.png');
        Storage::disk('public')->put('Test/2026/02/mine.png', 'x');

        $otherKey = ApiKey::create([
            'user_id' => User::factory()->create()->id,
            'api_key' => 'api_' . uniqid(),
            'name' => 'Other',
            'is_active' => true,
        ]);
        ApiData::create([
            'api_id' => $otherKey->id,
            'nama_file' => 'theirs.png',
            'ip_address' => '127.0.0.1',
            'file_path' => 'Test/2026/02/theirs.png',
            'url' => 'http://localhost/storage/Test/2026/02/theirs.png',
            'status' => 'uploaded',
        ]);

        $run = $this->service->backupBatch([
            'user_id' => $this->key->user_id,
            'limit' => 10,
        ]);

        $this->assertSame(1, $run->total);
        $this->assertSame('synced', $mine->fresh()->s3_status);
        $this->assertSame('none', ApiData::where('nama_file', 'theirs.png')->first()->s3_status);
    }

    /* ---------------------------------------------------------------
     |  Preview & stats
     | ------------------------------------------------------------- */

    public function test_preview_count_matches_the_filter(): void
    {
        $this->makeData('Test/2026/02/a.png');
        $this->makeData('Test/2026/02/b.png');
        $this->makeData('Test/2026/02/c.png', ['s3_status' => 'synced']);

        $this->assertSame(2, $this->service->previewCount(null, 'not_backed_up'));
        $this->assertSame(3, $this->service->previewCount(null, 'all'));
        $this->assertSame(0, $this->service->previewCount(null, 'failed'));
    }

    public function test_stats_reports_counts(): void
    {
        $this->makeData('Test/2026/02/a.png');
        $this->makeData('Test/2026/02/b.png', ['s3_status' => 'synced', 'size_bytes' => 100]);
        $this->makeData('Test/2026/02/c.png', ['s3_status' => 'failed']);

        $stats = $this->service->stats();

        $this->assertSame(3, $stats['total']);
        $this->assertSame(1, $stats['synced']);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(1, $stats['pending']);
        $this->assertSame(100, $stats['bytes_s3']);
    }
}
