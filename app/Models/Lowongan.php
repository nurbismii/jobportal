<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Lowongan extends Model
{
    use HasFactory;

    protected $table = 'lowongan';

    protected $guarded = [];

    protected $hidden = ['access_token'];

    public function scopePubliclyListed(Builder $query): Builder
    {
        return $query->whereNull('access_token');
    }

    public function scopeOpenForPublicListing(Builder $query): Builder
    {
        $now = now();

        return $query->publiclyListed()
            ->where('tanggal_mulai', '<=', $now)
            ->where('tanggal_berakhir', '>=', $now)
            ->selectRaw("*, 'Aktif' as status_lowongan");
    }

    public function detailUrl(): string
    {
        return route('lowongan-kerja.show', [
            'lowongan_kerja' => $this->id,
            'akses' => $this->access_token,
        ]);
    }

    public function lamarans()
    {
        return $this->hasMany(Lamaran::class, 'loker_id');
    }

    // Relasi ke PermintaanTenagaKerja
    public function permintaanTenagaKerja()
    {
        return $this->belongsTo(PermintaanTenagaKerja::class, 'permintaan_tenaga_kerja_id', 'id');
    }

    // Relasi ke Lamaran
    public function lamaran()
    {
        return $this->hasMany(Lamaran::class, 'loker_id', 'id');
    }
}
