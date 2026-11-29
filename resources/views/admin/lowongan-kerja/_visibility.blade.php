@php($visibility = (int) ($input['is_unlisted'] ?? $unlisted))
<div class="col-md-6 mb-3">
    <label for="visibilitas-lowongan">Visibilitas Lowongan</label>
    <select name="is_unlisted" id="visibilitas-lowongan" class="form-control @error('is_unlisted') is-invalid @enderror"
        aria-describedby="visibilitas-lowongan-help @error('is_unlisted') visibilitas-lowongan-error @enderror" required>
        <option value="0" @selected($visibility === 0)>Publik</option>
        <option value="1" @selected($visibility === 1)>Khusus tautan</option>
    </select>
    <small id="visibilitas-lowongan-help" class="form-text text-muted">
        Untuk lowongan khusus tautan, salin tautan dari daftar lowongan dan bagikan ke pelamar.
    </small>
    @error('is_unlisted')
    <div id="visibilitas-lowongan-error" class="invalid-feedback">{{ $message }}</div>
    @enderror
</div>
