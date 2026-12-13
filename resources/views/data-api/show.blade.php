@extends('layouts.app')

@php
    $resolvedUrl = $apiData->resolved_url;
    $resolvedFallback = $resolvedUrl === $apiData->url_s3 ? $apiData->url_original : $apiData->url_s3;
    $isPreviewable = (bool) preg_match('/\.(jpg|jpeg|png|gif|webp|bmp|svg)$/i', $apiData->nama_file);
@endphp

@section('title', 'Detail File')
@section('page_title', $apiData->nama_file)

@section('breadcrumb_extra')
    <a href="{{ route('data-api.index') }}" class="win-crumb">Data Upload</a>
    <span class="win-crumb-sep">›</span>
    <span class="win-crumb current text-truncate" style="max-width:240px;">{{ $apiData->nama_file }}</span>
@endsection

@section('commands')
    <a href="{{ route('data-api.index') }}" class="win-cmd">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
        Kembali
    </a>
    @if($resolvedUrl)
        <a href="{{ $resolvedUrl }}" target="_blank" rel="noopener" class="win-cmd primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6M10 14 21 3"/></svg>
            Buka
        </a>
        <button type="button" class="win-cmd" data-copy="{{ $resolvedUrl }}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
            Salin URL
        </button>
    @endif
@endsection

@section('status_left', '1 item dipilih')

@section('content')
<div class="row g-3">
    <div class="col-lg-6">
        <div class="win-listwrap p-3 text-center reveal">
            @if($isPreviewable && $resolvedUrl)
                <a href="{{ $resolvedUrl }}" target="_blank" rel="noopener">
                    <img src="{{ $resolvedUrl }}"
                         @if($resolvedFallback) data-img-fallback="{{ $resolvedFallback }}" @endif
                         alt="{{ $apiData->nama_file }}"
                         style="max-height:420px;max-width:100%;border-radius:var(--win-radius-sm);border:1px solid var(--win-border);">
                </a>
            @else
                <div class="win-empty">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                    <div>Pratinjau tidak tersedia untuk tipe file ini.</div>
                </div>
            @endif
        </div>

        <div class="win-listwrap p-3 mt-3 reveal">
            <h2 class="h6 fw-semibold mb-3">Properti</h2>
            <dl class="row mb-0 small">
                <dt class="col-5 fw-normal text-muted">ID</dt>
                <dd class="col-7 cell-mono">#{{ $apiData->id }}</dd>
                <dt class="col-5 fw-normal text-muted">Nama</dt>
                <dd class="col-7 text-break">{{ $apiData->nama_file }}</dd>
                <dt class="col-5 fw-normal text-muted">API Key</dt>
                <dd class="col-7"><span class="pill">{{ $apiData->apiKey->name ?? 'N/A' }}</span></dd>
                <dt class="col-5 fw-normal text-muted">IP Address</dt>
                <dd class="col-7 cell-mono">{{ $apiData->ip_address }}</dd>
                <dt class="col-5 fw-normal text-muted">ID Tabel</dt>
                <dd class="col-7 cell-mono">{{ $apiData->id_tabel ?? '-' }}</dd>
                <dt class="col-5 fw-normal text-muted">Nama Tabel</dt>
                <dd class="col-7 cell-mono">{{ $apiData->tabel_name ?? '-' }}</dd>
                <dt class="col-5 fw-normal text-muted">Ukuran</dt>
                <dd class="col-7 cell-mono">
                    @if($apiData->size_bytes)
                        {{ $apiData->size_bytes >= 1048576 ? round($apiData->size_bytes/1048576, 2).' MB' : round($apiData->size_bytes/1024, 1).' KB' }}
                    @else
                        -
                    @endif
                </dd>
                <dt class="col-5 fw-normal text-muted">Dibuat</dt>
                <dd class="col-7 cell-mono">{{ $apiData->created_at->format('d/m/Y H:i:s') }}</dd>
            </dl>
        </div>
    </div>

    <div class="col-lg-6">
        {{-- Panel dua URL + migrasi --}}
        <div class="win-listwrap p-3 reveal">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h2 class="h6 fw-semibold mb-0">URL &amp; Migrasi</h2>
                @php
                    $statusBadge = match ($apiData->s3_status) {
                        'synced' => ['pill-success', 'Synced'],
                        'failed' => ['pill-danger', 'Gagal'],
                        'pending' => ['', 'Pending'],
                        'skipped' => ['', 'Dilewati'],
                        default => ['', 'Belum di-backup'],
                    };
                @endphp
                <span class="pill {{ $statusBadge[0] }}">
                    <span class="pill-dot"></span>{{ $statusBadge[1] }}
                </span>
            </div>

            {{-- URL Lama --}}
            <div class="mb-3">
                <label class="form-label small text-muted mb-1">URL Lama</label>
                @if($apiData->url_original)
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control cell-mono" value="{{ $apiData->url_original }}" readonly>
                        <button class="btn btn-outline-secondary" type="button" data-copy="{{ $apiData->url_original }}">Salin</button>
                        <a class="btn btn-outline-secondary" href="{{ $apiData->url_original }}" target="_blank" rel="noopener">Buka</a>
                    </div>
                @else
                    <div class="small text-muted fst-italic">Tidak tersedia.</div>
                @endif
            </div>

            {{-- URL S3 --}}
            <div class="mb-3">
                <label class="form-label small text-muted mb-1">URL S3</label>
                @if($apiData->url_s3)
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control cell-mono" value="{{ $apiData->url_s3 }}" readonly>
                        <button class="btn btn-outline-secondary" type="button" data-copy="{{ $apiData->url_s3 }}">Salin</button>
                        <a class="btn btn-outline-secondary" href="{{ $apiData->url_s3 }}" target="_blank" rel="noopener">Buka</a>
                    </div>
                @else
                    <div class="small text-muted fst-italic">Belum ada. Jalankan backup untuk mengisi.</div>
                @endif
            </div>

            {{-- Status S3 --}}
            @if($apiData->s3_synced_at || $apiData->s3_error || $apiData->s3_attempts > 0)
                <div class="p-2 mb-3 rounded small" style="background:var(--win-selected);">
                    <div class="d-flex justify-content-between">
                        <span class="text-muted">Terakhir disinkron</span>
                        <span class="cell-mono">{{ $apiData->s3_synced_at?->format('d/m/Y H:i:s') ?? '—' }}</span>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span class="text-muted">Percobaan</span>
                        <span class="cell-mono">{{ $apiData->s3_attempts }}×</span>
                    </div>
                    @if($apiData->checksum_sha256)
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Checksum</span>
                            <span class="cell-mono text-truncate" style="max-width:160px;" title="{{ $apiData->checksum_sha256 }}">{{ substr($apiData->checksum_sha256, 0, 16) }}…</span>
                        </div>
                    @endif
                    @if($apiData->s3_error)
                        <div class="mt-1 text-danger">{{ $apiData->s3_error }}</div>
                    @endif
                </div>
            @endif

            <hr>

            {{-- Pilihan URL aktif --}}
            <form action="{{ route('s3-backup.active-url', $apiData->id) }}" method="POST">
                @csrf
                <label class="form-label small fw-semibold">URL yang dipakai sistem</label>
                <div class="mb-2">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="active_url" value="original"
                               id="activeOriginal" @checked($apiData->active_url === 'original')>
                        <label class="form-check-label small" for="activeOriginal">
                            URL Lama
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="active_url" value="s3"
                               id="activeS3" @checked($apiData->active_url === 's3') @disabled(blank($apiData->url_s3))>
                        <label class="form-check-label small" for="activeS3">
                            URL S3
                            @if(blank($apiData->url_s3))
                                <span class="text-muted">(belum tersedia)</span>
                            @endif
                        </label>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Simpan Pilihan</button>
            </form>

            <hr>

            <div class="d-flex flex-wrap gap-2">
                <form action="{{ route('s3-backup.retry', $apiData->id) }}" method="POST" class="d-inline"
                      data-confirm="Unggah ulang “{{ $apiData->nama_file }}” ke S3?" data-confirm-button="Unggah">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary btn-sm" @disabled(!config('s3_backup.enabled'))>
                        {{ $apiData->s3_status === 'synced' ? 'Unggah ulang ke S3' : 'Backup ke S3' }}
                    </button>
                </form>
                <form action="{{ route('s3-backup.verify', $apiData->id) }}" method="POST" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary btn-sm"
                            @disabled(blank($apiData->url_s3))>
                        Verifikasi file
                    </button>
                </form>
            </div>
        </div>

        {{-- Hapus --}}
        <div class="win-listwrap p-3 mt-3 reveal">
            <form action="{{ route('data-api.destroy', $apiData->id) }}" method="POST"
                  data-confirm="Hapus file “{{ $apiData->nama_file }}”? File fisik di lokal dan S3 juga akan dihapus."
                  data-confirm-button="Hapus">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger btn-sm">Hapus File</button>
            </form>
        </div>
    </div>
</div>
@endsection
