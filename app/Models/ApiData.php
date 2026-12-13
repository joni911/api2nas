<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string|null $url          URL lama (dipertahankan untuk kompatibilitas)
 * @property string|null $url_original URL lokal — kondisi sebelum ada S3
 * @property string|null $url_s3       URL object storage — terisi setelah backup
 * @property string      $active_url   'original' | 's3' — URL yang dipakai sistem
 * @property string      $s3_status    none|pending|synced|failed|skipped
 */
class ApiData extends Model
{
    use HasFactory;

    protected $fillable = [
        'api_id',
        'nama_file',
        'ip_address',
        'file_path',
        'url',
        'url_original',
        'url_s3',
        'active_url',
        's3_status',
        's3_synced_at',
        's3_attempts',
        's3_error',
        'size_bytes',
        'checksum_sha256',
        'status',
        'id_tabel',
        'tabel_name',
    ];

    protected $casts = [
        'id_tabel' => 'string',
        'tabel_name' => 'string',
        's3_synced_at' => 'datetime',
        's3_attempts' => 'integer',
        'size_bytes' => 'integer',
    ];

    protected $attributes = [
        'active_url' => 'original',
        's3_status' => 'none',
        's3_attempts' => 0,
    ];

    protected static function booted(): void
    {
        // Record baru: pastikan url_original selalu terisi.
        // Ini satu-satunya sentuhan ke alur lama, dan bersifat pasif —
        // tidak mengubah nilai `url` maupun perilaku upload.
        static::creating(function (ApiData $data) {
            if (blank($data->url_original) && filled($data->url)) {
                $data->url_original = $data->url;
            }
        });
    }

    /* ---------------------------------------------------------------------
     |  Relasi
     | ------------------------------------------------------------------- */

    public function apiKey()
    {
        return $this->belongsTo(ApiKey::class, 'api_id');
    }

    /* ---------------------------------------------------------------------
     |  URL
     | ------------------------------------------------------------------- */

    /**
     * URL yang benar-benar dipakai sistem, mengikuti pilihan `active_url`
     * dengan fallback yang aman.
     *
     * Aturan:
     *  - active_url = 's3'  -> pakai url_s3, tapi bila kosong jatuh ke original
     *  - active_url = 'original' -> pakai url_original, fallback ke `url` lama
     */
    public function getResolvedUrlAttribute(): ?string
    {
        if ($this->active_url === 's3' && filled($this->url_s3)) {
            return $this->url_s3;
        }

        return $this->url_original ?: $this->url;
    }

    /** Apakah file sudah punya salinan di S3. */
    public function getIsBackedUpAttribute(): bool
    {
        return $this->s3_status === 'synced' && filled($this->url_s3);
    }

    /** Apakah file punya salinan lokal (menurut catatan DB). */
    public function getHasOriginalAttribute(): bool
    {
        return filled($this->url_original) || filled($this->url);
    }

    /* ---------------------------------------------------------------------
     |  Scope
     | ------------------------------------------------------------------- */

    public function scopeBackedUp(Builder $query): Builder
    {
        return $query->where('s3_status', 'synced');
    }

    public function scopeNotBackedUp(Builder $query): Builder
    {
        return $query->whereIn('s3_status', ['none', 'failed', 'skipped']);
    }

    public function scopeFailedBackup(Builder $query): Builder
    {
        return $query->where('s3_status', 'failed');
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->whereHas('apiKey', fn (Builder $k) => $k->where('user_id', $userId));
    }

    public function scopeForApiKey(Builder $query, int $apiKeyId): Builder
    {
        return $query->where('api_id', $apiKeyId);
    }
}
