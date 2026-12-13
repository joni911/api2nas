<?php

namespace App\Http\Controllers;

use App\Models\ApiData;
use App\Models\ApiKey;
use App\Models\S3BackupRun;
use App\Services\S3BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class S3BackupController extends Controller
{
    public function __construct(private readonly S3BackupService $service)
    {
    }

    /**
     * Halaman utama backup S3.
     */
    public function index(): View
    {
        $userId = (int) Auth::id();

        $stats = $this->service->stats($userId);

        $apiKeys = ApiKey::where('user_id', $userId)->orderBy('name')->get();

        $runs = S3BackupRun::query()
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit((int) config('s3_backup.history.per_page', 10))
            ->get();

        // File bermasalah terakhir (gagal/dilewati) agar bisa di-retry.
        $problemFiles = ApiData::query()
            ->ownedBy($userId)
            ->whereIn('s3_status', ['failed', 'skipped'])
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        return view('s3-backup.index', [
            'stats' => $stats,
            'apiKeys' => $apiKeys,
            'runs' => $runs,
            'problemFiles' => $problemFiles,
            'enabled' => (bool) config('s3_backup.enabled'),
            'connection' => $this->probeConnection(),
            'connectionInfo' => [
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT') ?: null,
                'region' => env('AWS_DEFAULT_REGION'),
                'visibility' => config('s3_backup.visibility'),
                'prefix' => config('s3_backup.path_prefix') ?: null,
            ],
        ]);
    }

    /**
     * Pratinjau (dry-run). Tidak menulis apa pun.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'api_key_id' => ['nullable', 'integer'],
            'filter' => ['required', 'in:not_backed_up,failed,all'],
        ]);

        $userId = (int) Auth::id();
        $apiKeyId = $this->ownedApiKeyId($data['api_key_id'] ?? null, $userId);

        $available = $this->service->previewCount($apiKeyId, $data['filter'], $userId);
        $limit = (int) config('s3_backup.batch_limit', 25);

        return response()->json([
            'available' => $available,
            'will_process' => min($available, $limit),
            'limit' => $limit,
            'remaining_after' => max(0, $available - $limit),
        ]);
    }

    /**
     * Jalankan satu batch backup.
     */
    public function run(Request $request): RedirectResponse
    {
        if (! config('s3_backup.enabled')) {
            return back()->with('error', 'Fitur backup S3 sedang nonaktif.');
        }

        $data = $request->validate([
            'api_key_id' => ['nullable', 'integer'],
            'filter' => ['required', 'in:not_backed_up,failed,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . (int) config('s3_backup.batch_limit_max', 200)],
            'force' => ['nullable', 'boolean'],
        ]);

        $userId = (int) Auth::id();
        $apiKeyId = $this->ownedApiKeyId($data['api_key_id'] ?? null, $userId);

        $run = $this->service->backupBatch([
            'api_key_id' => $apiKeyId,
            'filter' => $data['filter'],
            'limit' => (int) ($data['limit'] ?? config('s3_backup.batch_limit', 25)),
            'force' => $request->boolean('force'),
            'user_id' => $userId,
            'source' => 'web',
        ]);

        $message = sprintf(
            'Batch #%d selesai: %d berhasil, %d gagal, %d dilewati (%s).',
            $run->id,
            $run->succeeded,
            $run->failed,
            $run->skipped,
            $this->formatDuration($run->duration_ms)
        );

        return back()->with(
            $run->failed > 0 ? 'error' : 'success',
            $message
        );
    }

    /**
     * Retry satu file.
     */
    public function retry(int $id): RedirectResponse
    {
        $data = ApiData::ownedBy((int) Auth::id())->findOrFail($id);

        $result = $this->service->backupFile($data, ['force' => true]);

        $variant = match ($result['status']) {
            S3BackupService::RESULT_OK => 'success',
            S3BackupService::RESULT_SKIPPED => 'info',
            default => 'error',
        };

        return back()->with($variant, $data->nama_file . ': ' . $result['message']);
    }

    /**
     * Ubah URL mana yang dipakai sistem untuk satu file.
     */
    public function setActiveUrl(Request $request, int $id): RedirectResponse
    {
        $data = ApiData::ownedBy((int) Auth::id())->findOrFail($id);

        $validated = $request->validate([
            'active_url' => ['required', 'in:original,s3'],
        ]);

        if ($validated['active_url'] === 's3' && blank($data->url_s3)) {
            return back()->with('error', 'File ini belum punya URL S3. Jalankan backup terlebih dahulu.');
        }

        $data->forceFill(['active_url' => $validated['active_url']])->save();

        return back()->with('success', sprintf(
            '%s sekarang memakai %s.',
            $data->nama_file,
            $validated['active_url'] === 's3' ? 'URL S3' : 'URL lama'
        ));
    }

    /**
     * Ubah URL aktif untuk banyak file sekaligus.
     */
    public function bulkActiveUrl(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'active_url' => ['required', 'in:original,s3'],
        ]);

        $query = ApiData::query()
            ->ownedBy((int) Auth::id())
            ->whereIn('id', $validated['ids']);

        if ($validated['active_url'] === 's3') {
            $query->whereNotNull('url_s3');
        }

        $affected = $query->update(['active_url' => $validated['active_url']]);
        $requested = count($validated['ids']);
        $skipped = max(0, $requested - $affected);

        $message = sprintf(
            '%d file dipindahkan ke %s.',
            $affected,
            $validated['active_url'] === 's3' ? 'URL S3' : 'URL lama'
        );

        if ($skipped > 0) {
            $message .= sprintf(' %d dilewati (belum punya URL S3).', $skipped);
        }

        return back()->with($affected > 0 ? 'success' : 'info', $message);
    }

    /**
     * Verifikasi keberadaan object di S3 + bandingkan checksum.
     */
    public function verify(int $id): RedirectResponse
    {
        $data = ApiData::ownedBy((int) Auth::id())->findOrFail($id);

        if (blank($data->file_path)) {
            return back()->with('error', 'File ini tidak punya file_path.');
        }

        try {
            $disk = Storage::disk(config('s3_backup.disk'));
            $key = $this->service->buildKey($data->file_path);

            if (! $disk->exists($key)) {
                $data->forceFill([
                    's3_status' => 'failed',
                    's3_error' => 'Object tidak ditemukan di S3 (mungkin dihapus manual).',
                ])->save();

                return back()->with('error', $data->nama_file . ': object tidak ditemukan di S3.');
            }

            $remoteHash = hash('sha256', (string) $disk->get($key));
            $matches = $data->checksum_sha256 === null || hash_equals($data->checksum_sha256, $remoteHash);

            $data->forceFill([
                's3_status' => 'synced',
                's3_error' => $matches ? null : 'Checksum tidak cocok dengan catatan.',
                'checksum_sha256' => $data->checksum_sha256 ?: $remoteHash,
            ])->save();

            return back()->with(
                $matches ? 'success' : 'error',
                $data->nama_file . ($matches
                    ? ': object ada di S3 dan checksum cocok.'
                    : ': object ada tapi checksum BERBEDA.')
            );
        } catch (Throwable $e) {
            return back()->with('error', $data->nama_file . ': ' . Str::limit($e->getMessage(), 200));
        }
    }

    /* ------------------------------------------------------------------
     |  Helper
     | ---------------------------------------------------------------- */

    /**
     * Probe koneksi read-only. Tidak pernah melempar exception.
     *
     * @return array{ok:bool, message:string}
     */
    private function probeConnection(): array
    {
        if (! config('s3_backup.enabled')) {
            return ['ok' => false, 'message' => 'Fitur nonaktif'];
        }

        try {
            $disk = Storage::disk(config('s3_backup.disk'));
            $url = $disk->url('');

            if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
                return ['ok' => false, 'message' => 'AWS_URL belum diisi'];
            }

            return ['ok' => true, 'message' => 'Terhubung'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => Str::limit($e->getMessage(), 90)];
        }
    }

    /**
     * Validasi bahwa API key milik user login.
     */
    private function ownedApiKeyId(mixed $apiKeyId, int $userId): ?int
    {
        if (empty($apiKeyId)) {
            return null;
        }

        $id = (int) $apiKeyId;

        if (! ApiKey::where('user_id', $userId)->whereKey($id)->exists()) {
            abort(403, 'API key bukan milik Anda.');
        }

        return $id;
    }

    private function formatDuration(int $ms): string
    {
        return $ms < 1000 ? "{$ms} ms" : round($ms / 1000, 2) . ' detik';
    }
}
