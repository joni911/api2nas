<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat satu eksekusi backup manual.
 *
 * @property int    $total
 * @property int    $succeeded
 * @property int    $failed
 * @property int    $skipped
 * @property int    $duration_ms
 */
class S3BackupRun extends Model
{
    protected $fillable = [
        'user_id',
        'api_key_id',
        'filter',
        'limit_count',
        'total',
        'succeeded',
        'failed',
        'skipped',
        'duration_ms',
        'source',
        'started_at',
        'finished_at',
        'notes',
    ];

    protected $casts = [
        'limit_count' => 'integer',
        'total' => 'integer',
        'succeeded' => 'integer',
        'failed' => 'integer',
        'skipped' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class, 'api_key_id');
    }

    /** Apakah batch ini berjalan tanpa kegagalan. */
    public function getIsCleanAttribute(): bool
    {
        return $this->failed === 0;
    }

    /** Label cakupan yang ramah dibaca. */
    public function getFilterLabelAttribute(): string
    {
        return match ($this->filter) {
            'not_backed_up' => 'Belum / Gagal',
            'failed' => 'Gagal saja',
            'all' => 'Semua file',
            default => $this->filter,
        };
    }
}
