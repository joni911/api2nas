@extends('layouts.app')

@section('title', 'Data Upload')
@section('page_title', 'Data Upload')

@section('commands')
    <span class="win-cmd" style="cursor:default;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        Filter
    </span>
    <select class="form-select" style="width:auto;min-height:34px;" data-table-filter="#explorerList tbody" aria-label="Filter API key">
        <option value="">Semua API Key</option>
        @foreach($apiKeys as $key)
            <option value="{{ $key->id }}">{{ $key->name }}</option>
        @endforeach
    </select>

    <span class="win-cmd" style="cursor:default;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/></svg>
        S3
    </span>
    <select class="form-select" style="width:auto;min-height:34px;" data-table-filter="#explorerList tbody" data-filter-attr="data-s3-status" aria-label="Filter status S3">
        <option value="">Semua status S3</option>
        <option value="synced">Sudah di S3</option>
        <option value="failed">Gagal</option>
        <option value="none">Belum di-backup</option>
    </select>
@endsection

@section('status_left', $apiDatas->total().' item')

@section('content')
<div class="win-listwrap reveal">
    <table class="win-list" id="explorerList">
        <thead>
            <tr>
                <th>Nama</th>
                <th>API Key</th>
                <th>URL Lama</th>
                <th>URL S3</th>
                <th>Status</th>
                <th class="text-end">Aksi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($apiDatas as $data)
                @php
                    $isImage = (bool) preg_match('/\.(jpg|jpeg|png|gif|webp|bmp|svg)$/i', $data->nama_file);
                    $thumb = $data->resolved_url;
                    $fallback = $thumb === $data->url_s3 ? $data->url_original : $data->url_s3;
                @endphp
                <tr data-filter-value="{{ $data->api_id }}" data-s3-status="{{ $data->s3_status }}">
                    <td>
                        <div class="win-filecell">
                            @if($isImage && $thumb)
                                <img src="{{ $thumb }}"
                                     @if($fallback) data-img-fallback="{{ $fallback }}" @endif
                                     alt="" class="win-thumb" loading="lazy">
                            @else
                                <span class="win-fileicon">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                                </span>
                            @endif
                            <span class="text-truncate" style="max-width:200px;" title="{{ $data->nama_file }}">{{ $data->nama_file }}</span>
                        </div>
                    </td>
                    <td><span class="pill">{{ $data->apiKey->name ?? 'N/A' }}</span></td>

                    {{-- URL Lama --}}
                    <td>
                        @if($data->url_original)
                            <div class="d-flex align-items-center gap-1">
                                <button type="button" class="btn btn-sm btn-outline-secondary px-2 py-0" data-copy="{{ $data->url_original }}" title="Salin URL lama">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                </button>
                                <a href="{{ $data->url_original }}" target="_blank" rel="noopener" class="small text-truncate" style="max-width:130px;" title="{{ $data->url_original }}">Buka</a>
                            </div>
                        @else
                            <span class="text-muted small">—</span>
                        @endif
                    </td>

                    {{-- URL S3 --}}
                    <td>
                        @if($data->url_s3)
                            <div class="d-flex align-items-center gap-1">
                                <button type="button" class="btn btn-sm btn-outline-secondary px-2 py-0" data-copy="{{ $data->url_s3 }}" title="Salin URL S3">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                </button>
                                <a href="{{ $data->url_s3 }}" target="_blank" rel="noopener" class="small text-truncate" style="max-width:130px;" title="{{ $data->url_s3 }}">Buka</a>
                            </div>
                        @else
                            <span class="text-muted small">—</span>
                        @endif
                    </td>

                    {{-- Status --}}
                    <td>
                        @php
                            $badge = match ($data->s3_status) {
                                'synced' => ['pill-success', 'S3'],
                                'failed' => ['pill-danger', 'Gagal'],
                                'pending' => ['', 'Pending'],
                                'skipped' => ['', 'Dilewati'],
                                default => ['', 'Lokal'],
                            };
                        @endphp
                        <span class="pill {{ $badge[0] }}" title="{{ $data->s3_error ?: 'Status: '.$data->s3_status }}">
                            <span class="pill-dot"></span>{{ $badge[1] }}
                        </span>
                        @if($data->active_url === 's3')
                            <span class="pill" title="Sistem memakai URL S3">aktif: S3</span>
                        @endif
                    </td>

                    <td class="text-end">
                        <div class="d-inline-flex gap-1">
                            <a href="{{ route('data-api.show', $data->id) }}" class="btn btn-sm btn-outline-secondary">Detail</a>
                            <form action="{{ route('data-api.destroy', $data->id) }}" method="POST" data-confirm="Hapus file “{{ $data->nama_file }}”? File fisik di lokal dan S3 juga akan dihapus." data-confirm-button="Hapus">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Hapus</button>
                            </form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr data-empty-row>
                    <td colspan="6">
                        <div class="win-empty">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h6l2 2h8v9a2 2 0 0 1-2 2H4z"/></svg>
                            <div>Folder ini kosong. Kirim file lewat <span class="cell-mono">POST /api/data2nas</span>.</div>
                        </div>
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
    <div class="p-3 text-center text-muted small" data-search-empty hidden>Tidak ada file yang cocok.</div>
</div>

@if(method_exists($apiDatas, 'hasPages') && $apiDatas->hasPages())
    <div class="mt-3">{{ $apiDatas->links() }}</div>
@endif
@endsection
