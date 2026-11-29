<?php

namespace App\Http\Controllers;

use App\Models\Biodata;
use App\Models\Lamaran;
use App\Models\Lowongan;
use App\Models\RiwayatProsesLamaran;
use App\Services\DocumentCheck\DocumentCheck;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RealRashid\SweetAlert\Facades\Alert;

class LowonganController extends Controller
{
    public function index()
    {
        $lowongans = Lowongan::openForPublicListing()
            ->orderBy('created_at', 'desc')
            ->get();

        return view('user.lowongan-kerja.index', compact('lowongans'));
    }

    public function show(Request $request, $id)
    {
        $lowongan = $this->findWithApplicationStatus($id, $request->query('akses'));
        $biodata = $request->user() ? Biodata::where('user_id', auth()->id())->first() : null;

        $documentCheck = new DocumentCheck();
        $fieldLabels = $documentCheck->getFieldLabels($lowongan->status_sim_b2, $lowongan->status_sio);

        $response = response()->view('user.lowongan-kerja.show', compact('lowongan', 'biodata', 'fieldLabels'));
        if ($lowongan->access_token !== null) {
            if ($lowongan->status_lowongan === 'Aktif') {
                if ($request->user() === null) {
                    $request->session()->put('url.intended', $lowongan->detailUrl());
                } elseif (blank($biodata?->status_pernyataan)) {
                    $request->session()->put('lowongan.after_biodata', $lowongan->detailUrl());
                }
            }

            $response->withHeaders([
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex',
            ]);
        }

        return $response;
    }

    public function store(Request $request)
    {
        $request->validate(['loker_id' => 'required|integer']);
        $lowongan = $this->findWithApplicationStatus($request->loker_id, $request->input('akses'));
        $biodata = Biodata::where('user_id', auth()->id())->firstOrFail();
        if ($lowongan->status_lowongan !== 'Aktif') {
            $message = 'Lowongan belum dibuka atau sudah berakhir.';
            abort_if($request->expectsJson(), 422, $message);

            Alert::warning('Peringatan', $message);
            return redirect()->to($lowongan->detailUrl());
        }

        if (auth()->user() && auth()->user()->hasActiveEmploymentStatusLock()) {
            Alert::warning('Peringatan', 'Akun yang tercatat aktif bekerja tidak dapat digunakan untuk memperbarui biodata atau mengirim lamaran baru.');
            return redirect()->to($lowongan->detailUrl());
        }

        $lamaran = Lamaran::where('biodata_id', $biodata->id)->latest()->first();

        if (Lamaran::where('biodata_id', $biodata->id)->where('loker_id', $lowongan->id)->exists()) {
            Alert::warning('Peringatan', 'Kamu telah melamar lowongan ini sebelumnya.');
            return redirect()->route('lamaran.index');
        }

        if ($lamaran) {

            if ($lamaran->loker_id == $request->loker_id) {
                Alert::warning('Peringatan', 'Kamu telah melamar lowongan ini sebelumnya.');
                return redirect()->route('lamaran.index');
            }

            if ($lamaran->status_lamaran == '1') {
                Alert::warning('Peringatan', 'Lamaran kamu sedang dalam proses, harap tunggu hingga proses selesai sebelum melamar lagi.');
                return redirect()->route('lamaran.index');
            }
        }

        $documentCheck = app(DocumentCheck::class);
        $cekBerkas = $documentCheck->checkDocument($request->loker_id);

        if ($cekBerkas) {
            return $cekBerkas; // Jika ada pesan verifikasi, kembalikan ke view verifikasi
        }

        try {
            DB::beginTransaction();

            \App\Models\User::whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            if (Lamaran::where('biodata_id', $biodata->id)->where(function ($query) use ($lowongan) {
                $query->where('status_lamaran', 1)->orWhere('loker_id', $lowongan->id);
            })->exists()) {
                DB::rollBack();
                Alert::warning('Peringatan', 'Lamaran sudah dikirim atau masih dalam proses.');
                return redirect()->route('lamaran.index');
            }

            $lamaran = Lamaran::create([
                'loker_id' => $request->loker_id,
                'biodata_id' => $biodata->id,
                'status_lamaran' => '1',
                'status_proses' => 'Lamaran Dikirim',
            ]);

            RiwayatProsesLamaran::create([
                'user_id' => auth()->id(),
                'lamaran_id' => $lamaran->id,
                'tanggal_proses' => Carbon::now(),
                'jam' => Carbon::now()->format('H:i:s'),
                'status_proses' => $lamaran->status_proses,
                'tempat' => 'Online (Website)',
                'pesan' => 'Lamaran telah dikirim pada ' . Carbon::now()->format('d-m-Y H:i:s'),
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            Alert::error('Gagal', 'Terjadi kesalahan saat mengirim lamaran. Silakan coba kembali.');
            return redirect()->back();
        }

        Alert::success('Lamaran Anda Sudah Kami Terima', 'Terima kasih telah melamar pekerjaan di perusahaan kami. Kami akan segera memproses lamaran Anda.');
        return $lowongan->access_token !== null ? redirect()->to($lowongan->detailUrl()) : redirect()->back();
    }

    private function findWithApplicationStatus($id, mixed $accessToken): Lowongan
    {
        $now = now()->toDateTimeString();

        $lowongan = Lowongan::selectRaw(
            "*, CASE
                WHEN tanggal_mulai <= ? AND tanggal_berakhir >= ? THEN 'Aktif'
                WHEN tanggal_mulai > ? THEN 'Belum Dibuka'
                ELSE 'Kadaluwarsa'
            END as status_lowongan",
            [$now, $now, $now]
        )->findOrFail($id);

        if ($lowongan->access_token !== null) {
            abort_unless(is_string($accessToken) && hash_equals($lowongan->access_token, $accessToken), 404);
        }

        return $lowongan;
    }
}
