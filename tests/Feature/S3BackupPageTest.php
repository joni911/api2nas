<?php

namespace Tests\Feature;

use App\Models\ApiData;
use App\Models\ApiKey;
use App\Models\S3BackupRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class S3BackupPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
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
            's3_backup.checksum' => true,
            's3_backup.require_absolute_url' => false,
            's3_backup.batch_limit' => 25,
        ]);

        $this->user = User::factory()->create();
        $this->key = ApiKey::create([
            'user_id' => $this->user->id,
            'api_key' => 'api_' . uniqid(),
            'name' => 'Bucket Saya',
            'is_active' => true,
        ]);
    }

    private function makeData(string $path, array $attrs = []): ApiData
    {
        Storage::disk('public')->put($path, 'isi');

        return ApiData::create(array_merge([
            'api_id' => $this->key->id,
            'nama_file' => basename($path),
            'ip_address' => '127.0.0.1',
            'file_path' => $path,
            'url' => 'http://localhost/storage/' . $path,
            'status' => 'uploaded',
        ], $attrs));
    }

    /* -------------------------------------------------------------
     |  Akses
     | ----------------------------------------------------------- */

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('s3-backup.index'))->assertRedirect('/login');
        $this->post(route('s3-backup.run'))->assertRedirect('/login');
    }

    public function test_page_loads_and_shows_summary(): void
    {
        $this->makeData('B/2026/02/a.png');
        $this->makeData('B/2026/02/b.png', ['s3_status' => 'synced', 'url_s3' => 'https://x/s3']);

        $this->actingAs($this->user)
            ->get(route('s3-backup.index'))
            ->assertOk()
            ->assertViewHas('stats')
            ->assertSee('Backup Manual')
            ->assertSee('Riwayat Batch');
    }

    public function test_stats_only_count_own_files(): void
    {
        $this->makeData('B/2026/02/mine.png');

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
            'file_path' => 'O/2026/02/theirs.png',
            'url' => 'http://localhost/storage/O/theirs.png',
            'status' => 'uploaded',
        ]);

        $response = $this->actingAs($this->user)->get(route('s3-backup.index'));

        $this->assertSame(1, $response->viewData('stats')['total']);
    }

    /* -------------------------------------------------------------
     |  Pratinjau
     | ----------------------------------------------------------- */

    public function test_preview_counts_without_writing(): void
    {
        $this->makeData('B/2026/02/a.png');
        $this->makeData('B/2026/02/b.png');

        $this->actingAs($this->user)
            ->postJson(route('s3-backup.preview'), ['filter' => 'not_backed_up'])
            ->assertOk()
            ->assertJsonPath('available', 2);

        // Tidak ada yang diunggah.
        Storage::disk('s3')->assertMissing('B/2026/02/a.png');
        $this->assertSame(0, ApiData::backedUp()->count());
    }

    public function test_preview_respects_limit(): void
    {
        config(['s3_backup.batch_limit' => 1]);
        $this->makeData('B/2026/02/a.png');
        $this->makeData('B/2026/02/b.png');

        $this->actingAs($this->user)
            ->postJson(route('s3-backup.preview'), ['filter' => 'not_backed_up'])
            ->assertOk()
            ->assertJsonPath('available', 2)
            ->assertJsonPath('will_process', 1)
            ->assertJsonPath('remaining_after', 1);
    }

    /* -------------------------------------------------------------
     |  Eksekusi
     | ----------------------------------------------------------- */

    public function test_run_backs_up_files_and_records_history(): void
    {
        $this->makeData('B/2026/02/a.png');
        $this->makeData('B/2026/02/b.png');

        $this->actingAs($this->user)
            ->post(route('s3-backup.run'), ['filter' => 'not_backed_up', 'limit' => 10])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(2, ApiData::backedUp()->count());
        $this->assertDatabaseCount('s3_backup_runs', 1);

        $run = S3BackupRun::first();
        $this->assertSame(2, $run->succeeded);
        $this->assertSame($this->user->id, $run->user_id);
        $this->assertSame('web', $run->source);
    }

    public function test_run_is_blocked_when_feature_disabled(): void
    {
        config(['s3_backup.enabled' => false]);
        $this->makeData('B/2026/02/a.png');

        $this->actingAs($this->user)
            ->post(route('s3-backup.run'), ['filter' => 'not_backed_up'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, ApiData::backedUp()->count());
    }

    public function test_run_cannot_touch_another_users_api_key(): void
    {
        $otherKey = ApiKey::create([
            'user_id' => User::factory()->create()->id,
            'api_key' => 'api_' . uniqid(),
            'name' => 'Not mine',
            'is_active' => true,
        ]);

        $this->actingAs($this->user)
            ->post(route('s3-backup.run'), ['filter' => 'all', 'api_key_id' => $otherKey->id])
            ->assertForbidden();
    }

    /* -------------------------------------------------------------
     |  Retry & verify
     | ----------------------------------------------------------- */

    public function test_retry_backs_up_a_single_file(): void
    {
        $data = $this->makeData('B/2026/02/a.png', ['s3_status' => 'failed', 's3_error' => 'boom']);

        $this->actingAs($this->user)
            ->post(route('s3-backup.retry', $data->id))
            ->assertRedirect()
            ->assertSessionHas('success');

        $data->refresh();
        $this->assertSame('synced', $data->s3_status);
        $this->assertNull($data->s3_error);
    }

    public function test_cannot_retry_another_users_file(): void
    {
        $otherKey = ApiKey::create([
            'user_id' => User::factory()->create()->id,
            'api_key' => 'api_' . uniqid(),
            'name' => 'Other',
            'is_active' => true,
        ]);
        $foreign = ApiData::create([
            'api_id' => $otherKey->id,
            'nama_file' => 'x.png',
            'ip_address' => '127.0.0.1',
            'file_path' => 'O/x.png',
            'url' => 'http://localhost/storage/O/x.png',
            'status' => 'uploaded',
        ]);

        $this->actingAs($this->user)
            ->post(route('s3-backup.retry', $foreign->id))
            ->assertNotFound();
    }

    public function test_verify_detects_missing_object_in_s3(): void
    {
        $data = $this->makeData('B/2026/02/a.png', [
            's3_status' => 'synced',
            'url_s3' => 'https://x/s3',
        ]);

        // Object TIDAK ada di disk s3 (fake kosong).
        $this->actingAs($this->user)
            ->post(route('s3-backup.verify', $data->id))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('failed', $data->fresh()->s3_status);
    }

    public function test_verify_confirms_matching_checksum(): void
    {
        $path = 'B/2026/02/a.png';
        $data = $this->makeData($path);
        Storage::disk('s3')->put($path, 'isi');

        $data->forceFill([
            's3_status' => 'synced',
            'url_s3' => 'https://x/s3',
            'checksum_sha256' => hash('sha256', 'isi'),
        ])->save();

        $this->actingAs($this->user)
            ->post(route('s3-backup.verify', $data->id))
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    /* -------------------------------------------------------------
     |  Pemilihan URL
     | ----------------------------------------------------------- */

    public function test_it_switches_active_url_to_s3(): void
    {
        $data = $this->makeData('B/2026/02/a.png', [
            's3_status' => 'synced',
            'url_s3' => 'https://bucket/s3/a.png',
        ]);

        $this->actingAs($this->user)
            ->post(route('s3-backup.active-url', $data->id), ['active_url' => 's3'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $data->refresh();
        $this->assertSame('s3', $data->active_url);
        $this->assertSame('https://bucket/s3/a.png', $data->resolved_url);
    }

    public function test_it_rejects_s3_when_url_s3_is_empty(): void
    {
        $data = $this->makeData('B/2026/02/a.png');

        $this->actingAs($this->user)
            ->post(route('s3-backup.active-url', $data->id), ['active_url' => 's3'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('original', $data->fresh()->active_url);
    }

    public function test_bulk_active_url_skips_files_without_url_s3(): void
    {
        $ready = $this->makeData('B/2026/02/a.png', ['url_s3' => 'https://b/a.png', 's3_status' => 'synced']);
        $notReady = $this->makeData('B/2026/02/b.png');

        $this->actingAs($this->user)
            ->post(route('s3-backup.bulk-active-url'), [
                'ids' => [$ready->id, $notReady->id],
                'active_url' => 's3',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('s3', $ready->fresh()->active_url);
        $this->assertSame('original', $notReady->fresh()->active_url);
    }
}
