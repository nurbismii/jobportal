@extends('layouts.app-pic')

@section('requires-sweetalert', 'true')

@push('styles')
<style>
    @media (max-width: 767.98px) {
        .assessment-link-actions {
            position: sticky;
            right: 0;
            background-color: #fff;
            box-shadow: -1px 0 #e3e6f0;
        }
    }
</style>
@endpush

@section('content-admin')
<div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
    <div>
        <h2 class="m-0 font-weight-bold text-primary">Link Asesmen</h2>
        <div class="small text-muted">Kelola tautan pengisian hasil tes untuk petugas.</div>
    </div>
    @if(auth()->user()->canAccessAdminRoute('assessment-links.create'))
    <a href="{{ route('assessment-links.create') }}" class="btn btn-primary btn-sm mt-2 mt-md-0"><i class="fas fa-plus"></i> Buat Link</a>
    @endif
</div>

@if(session('assessment_link_url'))
<div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between" role="alert">
    <div class="mr-2 text-break"><strong>URL publik baru:</strong> <span id="newAssessmentLinkUrl">{{ session('assessment_link_url') }}</span></div>
    <button type="button" class="btn btn-sm btn-outline-success mt-2 mt-md-0" data-copy-target="newAssessmentLinkUrl">Salin URL</button>
</div>
@endif

<div class="card shadow">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead><tr><th>Tipe</th><th>Pembuat</th><th>Lowongan / Posisi</th><th>Kedaluwarsa</th><th>Status</th><th>Kandidat</th><th class="assessment-link-actions">Aksi</th></tr></thead>
                <tbody>
                @forelse($links as $link)
                    @php($expired = $link->expires_at && $link->expires_at->lte(now('Asia/Makassar')))
                    @php($lowongans = $link->candidates->map(fn ($candidate) => optional($candidate->lamaran)->lowongan)->filter()->groupBy('id'))
                    <tr>
                        <td>{{ $link->type_label }}</td>
                        <td>{{ optional($link->creator)->name ?: '-' }}</td>
                        <td>
                            @forelse($lowongans as $candidatesByLowongan)
                                @php($lowongan = $candidatesByLowongan->first())
                                <div>{{ $lowongan->nama_lowongan }} - {{ $lowongan->created_at ? tanggalIndo($lowongan->created_at->toDateString()) : '-' }} ({{ $candidatesByLowongan->count() }})</div>
                            @empty
                                <span class="text-muted">-</span>
                            @endforelse
                        </td>
                        <td>{{ optional($link->expires_at)->format('d-m-Y H:i') ?: '-' }}</td>
                        <td>
                            @if(!$link->is_active)<span class="badge badge-secondary">Nonaktif</span>
                            @elseif($expired)<span class="badge badge-warning">Kedaluwarsa</span>
                            @else<span class="badge badge-success">Aktif</span>
                            @endif
                        </td>
                        <td>{{ $link->isDocumentOnly() ? 'Tidak diperlukan' : $link->candidates_count }}</td>
                        <td class="assessment-link-actions">
                            <div class="d-flex flex-column flex-md-row flex-wrap align-items-start">
                                @if(auth()->user()->canAccessAdminRoute('assessment-links.show'))
                                <a href="{{ route('assessment-links.show', $link) }}" class="btn btn-info btn-sm m-1">Detail</a>
                                @endif
                                @if(auth()->user()->canAccessAdminRoute('assessment-links.edit'))
                                <a href="{{ route('assessment-links.edit', $link) }}" class="btn btn-outline-primary btn-sm m-1">Edit</a>
                                @endif
                                @if(auth()->user()->canAccessAdminRoute('assessment-links.destroy'))
                                <form method="POST" action="{{ route('assessment-links.destroy', $link) }}" class="m-1">
                                    @csrf
                                    @method('DELETE')
                                    <button type="button" class="btn btn-outline-danger btn-sm" data-delete-assessment-link>Hapus</button>
                                </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">Belum ada link asesmen. Buat link baru untuk memilih kandidat.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $links->links() }}</div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-copy-target]').forEach(function (button) {
    button.addEventListener('click', function () {
        var value = document.getElementById(button.dataset.copyTarget).textContent.trim();
        if (navigator.clipboard) navigator.clipboard.writeText(value);
        button.textContent = 'Tersalin';
    });
});

document.querySelectorAll('[data-delete-assessment-link]').forEach(function (button) {
    button.addEventListener('click', async function () {
        const result = await Swal.fire({
            title: 'Hapus link asesmen?',
            text: 'Akses publik akan ditutup. Hasil kandidat dan dokumen tetap tersimpan.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Ya, hapus',
            confirmButtonColor: '#b42318',
            cancelButtonText: 'Batal',
            focusCancel: true
        });

        if (result.isConfirmed) {
            button.disabled = true;
            button.form.submit();
        }
    });
});
</script>
@endpush
