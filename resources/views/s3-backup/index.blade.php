@extends('layouts.app')

@section('title', 'Backup S3')
@section('page_title', 'Backup S3')

@section('commands')
    <button type="button" class="win-cmd" data-refresh title="Segarkan">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 4v5h-5"/></svg>
        Segarkan
    </button>
    <button type="submit" form="backupForm" class="win-cmd primary" @disabled(!$enabled)>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
        Jalankan Backup
    </button>
@endsection

@section('status_left', number_format($stats['total']).' file · '.number_format($stats['synced']).' di S3')

@section('content')

@unless($enabled)
    <div class="win-listwrap p-3 mb-3 reveal" style="border-color:rgba(196,43,28,.35);">
        <div class="d-flex align-items-start gap-2">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="color:#c42b1c;flex:none;"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4M12 17h.01"/></svg>
            <div>
                <div class="fw-semibold small">Fitur backup S3 sedang nonaktif</div>
                <div class="text-muted small">Set <code class="inline">S3_BACKUP_ENABLED=true</code> di <code class="inline">.env</code>, lalu jalankan <code class="inline">php84 artisan config:clear</code>. Aplikasi tetap berjalan normal memakai URL lokal.</div>
            </div>
        </div>
    </div>
@endunless

{{-- Ringkasan --}}
<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3">
        <div class="win-tile reveal">
            <span class="win-tile-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h6l2 2h8v9a2 2 0 0 1-2 2H4z"/></svg>
            </span>
            <div>
                <div class="win-stat-value" data-count="{{ $stats['total'] }}">{{ number_format($stats['total']) }}</div>
                <div class="small text-muted">Total file</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="win-tile reveal">
            <span class="win-tile-icon green">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
            </span>
            <div>
                <div class="win-stat-value" data-count="{{ $stats['synced'] }}">{{ number_format($stats['synced']) }}</div>
                <div class="small text-muted">Sudah di S3</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="win-tile reveal">
            <span class="win-tile-icon amber">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
            </span>
            <div>
                <div class="win-stat-value" data-count="{{ $stats['pending'] }}">{{ number_format($stats['pending']) }}</div>
                <div class="small text-muted">Belum di-backup</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="win-tile reveal">
            <span class="win-tile-icon {{ $stats['failed'] > 0 ? 'amber' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4M12 17h.01"/></svg>
            </span>
            <div>
                <div class="win-stat-value" data-count="{{ $stats['failed'] }}">{{ number_format($stats['failed']) }}</div>
                <div class="small text-muted">Gagal</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    {{-- Panel kiri: form + status koneksi --}}
    <div class="col-lg-5">
        <div class="win-listwrap p-3 mb-3 reveal">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h2 class="h6 fw-semibold mb-0">Status Koneksi</h2>
                <span class="pill {{ $connection['ok'] ? 'pill-success' : 'pill-danger' }}">
                    <span class="pill-dot"></span>{{ $connection['ok'] ? 'Terhubung' : 'Bermasalah' }}
                </span>
            </div>
            <dl class="row mb-0 small">
                <dt class="col-4 fw-normal text-muted">Bucket</dt>
                <dd class="col-8 cell-mono text-break">{{ $connectionInfo['bucket'] ?: '—' }}</dd>
                <dt class="col-4 fw-normal text-muted">Region</dt>
                <dd class="col-8 cell-mono">{{ $connectionInfo['region'] ?: '—' }}</dd>
                @if($connectionInfo['endpoint'])
                    <dt class="col-4 fw-normal text-muted">Endpoint</dt>
                    <dd class="col-8 cell-mono text-break">{{ $connectionInfo['endpoint'] }}</dd>
                @endif
                <dt class="col-4 fw-normal text-muted">Visibility</dt>
                <dd class="col-8 cell-mono">{{ $connectionInfo['visibility'] }}</dd>
                <dt class="col-4 fw-normal text-muted">Prefix</dt>
                <dd class="col-8 cell-mono">{{ $connectionInfo['prefix'] ?: '(root bucket)' }}</dd>
            </dl>
            @unless($connection['ok'])
                <div class="alert alert-sm small mt-3 mb-0" style="background:rgba(196,43,28,.08);border:1px solid rgba(196,43,28,.25);border-radius:var(--win-radius-sm);padding:.5rem .75rem;">
                    {{ $connection['message'] }}
                </div>
            @endunless
        </div>

        <div class="win-listwrap p-3 reveal">
            <h2 class="h6 fw-semibold mb-3">Backup Manual</h2>

            <form id="backupForm" action="{{ route('s3-backup.run') }}" method="POST"
                  data-confirm="Jalankan backup ke S3 sekarang? Proses berjalan langsung dan mungkin butuh beberapa detik."
                  data-confirm-button="Jalankan"
                  data-backup-form>
                @csrf

                <div class="mb-3">
                    <label class="form-label small" for="api_key_id">API Key</label>
                    <select name="api_key_id" id="api_key_id" class="form-select" @disabled(!$enabled)>
                        <option value="">Semua API Key</option>
                        @foreach($apiKeys as $key)
                            <option value="{{ $key->id }}">{{ $key->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label small" for="filter">Cakupan file</label>
                    <select name="filter" id="filter" class="form-select" @disabled(!$enabled)>
                        <option value="not_backed_up">Belum / gagal</option>
                        <option value="failed">Gagal saja</option>
                        <option value="all">Semua file</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label small" for="limit">Batas per batch</label>
                    <input type="number" name="limit" id="limit" class="form-control"
                           min="1" max="{{ config('s3_backup.batch_limit_max') }}"
                           value="{{ config('s3_backup.batch_limit') }}" @disabled(!$enabled)>
                    <div class="form-text small">Maksimal {{ config('s3_backup.batch_limit_max') }} file per eksekusi, agar tidak timeout.</div>
                </div>

                <div class="form-check mb-3">
                    <input type="checkbox" name="force" value="1" id="force" class="form-check-input" @disabled(!$enabled)>
                    <label class="form-check-label small" for="force">Paksa unggah ulang walau sudah ada di S3</label>
                </div>

                <div class="p-2 mb-3 rounded small" style="background:var(--win-selected);" data-preview-box hidden>
                    <span data-preview-text></span>
                </div>

                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm flex-fill"
                            data-preview-url="{{ route('s3-backup.preview') }}" @disabled(!$enabled)>
                        Pratinjau
                    </button>
                    <button type="submit" class="btn btn-primary btn-sm flex-fill" @disabled(!$enabled)>
                        Jalankan
                    </button>
                </div>
                <div class="form-text small mt-2">Pratinjau hanya menghitung — tidak mengunggah apa pun.</div>
            </form>
        </div>
    </div>

    {{-- Panel kanan: riwayat + file bermasalah --}}
    <div class="col-lg-7">
        <div class="win-listwrap reveal mb-3">
            <div class="px-3 pt-3 pb-2 d-flex align-items-center justify-content-between">
                <h2 class="h6 fw-semibold mb-0">Riwayat Batch</h2>
                <span class="small text-muted">{{ $runs->count() }} terakhir</span>
            </div>
            <table class="win-list">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Cakupan</th>
                        <th class="text-center">Hasil</th>
                        <th class="text-end">Durasi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($runs as $run)
                        <tr>
                            <td class="cell-mono small">{{ $run->created_at->format('d/m H:i') }}</td>
                            <td class="small">
                                {{ $run->filter_label }}
                                <span class="text-muted">· {{ $run->source }}</span>
                            </td>
                            <td class="text-center small">
                                <span class="text-success">✓ {{ $run->succeeded }}</span>
                                @if($run->failed > 0)
                                    <span class="text-danger">✗ {{ $run->failed }}</span>
                                @endif
                                @if($run->skipped > 0)
                                    <span class="text-muted">– {{ $run->skipped }}</span>
                                @endif
                            </td>
                            <td class="text-end cell-mono small">
                                {{ $run->duration_ms < 1000 ? $run->duration_ms.' ms' : round($run->duration_ms/1000, 2).'s' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4">
                                <div class="win-empty">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/></svg>
                                    <div>Belum ada riwayat backup.</div>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($problemFiles->isNotEmpty())
            <div class="win-listwrap reveal">
                <div class="px-3 pt-3 pb-2">
                    <h2 class="h6 fw-semibold mb-0">Perlu Perhatian</h2>
                    <div class="small text-muted">File yang gagal atau dilewati pada batch terakhir.</div>
                </div>
                <table class="win-list">
                    <thead>
                        <tr>
                            <th>File</th>
                            <th>Status</th>
                            <th>Alasan</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($problemFiles as $file)
                            <tr>
                                <td class="text-truncate small" style="max-width:180px;" title="{{ $file->file_path }}">{{ $file->nama_file }}</td>
                                <td>
                                    <span class="pill {{ $file->s3_status === 'failed' ? 'pill-danger' : '' }}">
                                        {{ $file->s3_status }}
                                    </span>
                                </td>
                                <td class="small text-muted text-truncate" style="max-width:240px;" title="{{ $file->s3_error }}">{{ $file->s3_error ?: '—' }}</td>
                                <td class="text-end">
                                    <form action="{{ route('s3-backup.retry', $file->id) }}" method="POST" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-secondary" @disabled(!$enabled)>Retry</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
