@extends('layouts.app-pic')

@section('content-admin')
<div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
    <div>
        <h2 class="m-0 font-weight-bold text-primary">Edit Link Asesmen</h2>
        <div class="small text-muted">{{ $link->type_label }}</div>
    </div>
    <a href="{{ route('assessment-links.show', $link) }}" class="btn btn-secondary btn-sm mt-2 mt-md-0">Kembali ke detail</a>
</div>

@if($link->is_active)
<div class="card shadow mb-3">
    <div class="card-body">
        <h3 class="h6">{{ $link->isDocumentOnly() ? 'Perpanjang masa berlaku link klinik' : 'Ubah masa berlaku' }}</h3>
        @if($link->expires_at)
        <p class="small text-muted">Kedaluwarsa saat ini {{ $link->expires_at->format('d-m-Y H:i') }} WITA.</p>
        @endif
        <form method="POST" action="{{ route('assessment-links.expiry', $link) }}">
            @csrf
            @method('PATCH')
            <div class="form-group">
                <label for="expiresOn">Tanggal kedaluwarsa</label>
                <input id="expiresOn" name="expires_on" type="date" class="form-control @error('expires_on') is-invalid @enderror"
                    value="{{ old('expires_on', $link->isDocumentOnly() ? '' : $link->expires_at?->toDateString()) }}"
                    min="{{ now('Asia/Makassar')->toDateString() }}" aria-describedby="expiresOnHelp{{ $errors->has('expires_on') ? ' expiresOnError' : '' }}" required>
                <small id="expiresOnHelp" class="form-text text-muted">Link berlaku sampai akhir tanggal yang dipilih (WITA).</small>
                @error('expires_on')<div id="expiresOnError" class="invalid-feedback" role="alert">{{ $message }}</div>@enderror
            </div>
            <button class="btn btn-primary" type="submit">{{ $link->isDocumentOnly() ? 'Perpanjang link' : 'Simpan tanggal' }}</button>
        </form>
    </div>
</div>
@else
<div class="alert alert-secondary" role="status">Link ini telah dinonaktifkan.</div>
@endif

<div class="card shadow mb-3">
    <div class="card-body">
        <h3 class="h6">Ubah PIN asesmen</h3>
        <p class="small text-muted">Setelah disimpan, petugas perlu membuka link dan memasukkan PIN baru.</p>
        <form method="POST" action="{{ route('assessment-links.pin.update', $link) }}" id="updatePinForm">
            @csrf
            @method('PATCH')
            <div class="row">
                @foreach(['pin' => 'PIN baru', 'pin_confirmation' => 'Konfirmasi PIN baru'] as $field => $label)
                <div class="col-md-6 mb-3">
                    <label for="update-{{ $field }}">{{ $label }}</label>
                    <div class="input-group">
                        <input id="update-{{ $field }}" name="{{ $field }}" type="password" class="form-control" required minlength="6" maxlength="32" autocomplete="new-password" spellcheck="false" autocapitalize="none">
                        <div class="input-group-append"><button type="button" class="btn btn-outline-secondary" data-toggle-pin aria-controls="update-{{ $field }}" aria-pressed="false" aria-label="Tampilkan {{ $label }}">Tampilkan</button></div>
                    </div>
                </div>
                @endforeach
            </div>
            @error('pin')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
            <button type="submit" class="btn btn-primary">Simpan PIN baru</button>
        </form>
    </div>
</div>
@endsection

@push('scripts')
@include('partials.assessment-pin-toggle')
<script>
    document.getElementById('updatePinForm').addEventListener('submit', function() {
        var button = this.querySelector('button[type=submit]');
        button.disabled = true;
        button.textContent = 'Menyimpan…';
    });
</script>
@endpush
