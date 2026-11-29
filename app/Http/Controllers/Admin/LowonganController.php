<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Hris\Employee;
use App\Models\Lamaran;
use App\Models\Lowongan;
use App\Models\PermintaanTenagaKerja;
use App\Services\AssessmentLinkService;
use App\Services\EmploymentStatusRefreshService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RealRashid\SweetAlert\Facades\Alert;

class LowonganController extends Controller
{
    protected $employmentStatusRefreshService;

    public function __construct(EmploymentStatusRefreshService $employmentStatusRefreshService)
    {
        $this->employmentStatusRefreshService = $employmentStatusRefreshService;
    }

    public function index(Request $request)
    {
        $today = Carbon::now()->toDateTimeString();

        $query = Lowongan::selectRaw("*, CASE WHEN tanggal_berakhir < ? THEN 'Kadaluwarsa' ELSE 'Aktif' END as status_lowongan", [$today])
            ->withCount('lamarans')
            ->orderByRaw('CASE WHEN tanggal_berakhir < ? THEN 1 ELSE 0 END', [$today]);

        $title = 'Hapus Lowongan!';
        $text = "Kamu yakin ingin menghapus lowongan ini?";
        confirmDelete($title, $text);

        if ($request->has('search') && $request->search != '') {
            $query->where('nama_lowongan', 'like', '%' . $request->search . '%');
        }

        $lowongans = $query->orderBy('created_at', 'desc')->paginate(6);

        return view('admin.lowongan-kerja.index', compact('lowongans'));
    }

    public function create()
    {
        $permintaanTenagaKerjas = PermintaanTenagaKerja::with(['departemen', 'divisi'])->where('status_ptk', '!=', 'Selesai')
            ->orderBy('created_at', 'desc')
            ->get();

        return view('admin.lowongan-kerja.create', compact('permintaanTenagaKerjas'));
    }

    public function store(Request $request)
    {
        $this->validateLowongan($request, true);
        Lowongan::create([
            'permintaan_tenaga_kerja_id' => $request->ptk_id,
            'nama_lowongan' => $request->nama_lowongan,
            'kualifikasi' => \App\Mail\HrBlastEmail::sanitizeMessage((string) $request->kualifikasi),
            'status_sim_b2' => $request->status_sim_b2,
            'status_sio' => $request->status_sio,
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_berakhir' => $request->tanggal_berakhir,
            'access_token' => $request->boolean('is_unlisted') ? Str::random(48) : null,
        ]);

        Alert::success('Berhasil', 'Lowongan kerja berhasil ditambahkan!');
        return redirect()->back();
    }

    public function edit($id)
    {
        $lowongan = Lowongan::findOrFail($id);

        return view('admin.lowongan-kerja.edit', compact('lowongan'));
    }

    public function update(Request $request, $id)
    {
        $this->validateLowongan($request, false);
        $attributes = [
            'nama_lowongan' => $request->nama_lowongan,
            'kualifikasi' => \App\Mail\HrBlastEmail::sanitizeMessage((string) $request->kualifikasi),
            'status_sim_b2' => $request->status_sim_b2,
            'status_sio' => $request->status_sio,
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_berakhir' => $request->tanggal_berakhir,
        ];

        DB::transaction(function () use ($request, $id, $attributes) {
            $lowongan = Lowongan::lockForUpdate()->findOrFail($id);
            $lowongan->fill($attributes);
            if ($request->has('is_unlisted')) {
                $lowongan->access_token = $request->boolean('is_unlisted')
                    ? ($lowongan->access_token ?? Str::random(48))
                    : null;
            }
            $lowongan->save();
        });

        Alert::success('Berhasil', 'Lowongan kerja berhasil diperbarui!');
        return redirect()->route('lowongan.index');
    }

    private function validateLowongan(Request $request, bool $creating): void
    {
        $request->validate([
            'ptk_id' => $creating ? 'required|integer|exists:permintaan_tenaga_kerja,id' : 'nullable',
            'nama_lowongan' => 'required|string|max:255',
            'kualifikasi' => 'required|string|max:50000',
            'status_sim_b2' => 'required|boolean',
            'status_sio' => 'required|boolean',
            'tanggal_mulai' => 'required|date',
            'tanggal_berakhir' => 'required|date|after_or_equal:tanggal_mulai',
            'is_unlisted' => 'sometimes|boolean',
        ]);
    }

    public function destroy($id)
    {
        $lowongan = Lowongan::findOrFail($id);

        Lamaran::where('loker_id', $lowongan->id)->delete();
        $lowongan->delete();

        Alert::success('Berhasil', 'Lowongan kerja berhasil dihapus!');
        return redirect()->back();
    }

    public function directToLamaran(Request $request, $loker_id)
    {
        $lowongan = Lowongan::select('id', 'nama_lowongan', 'status_sim_b2', 'status_sio', 'tanggal_mulai', 'tanggal_berakhir')
            ->where('id', $loker_id)
            ->first();

        $userId = $request->user_id;

        $query = Lamaran::with([
            'lowongan',
            'biodata.user',
            'biodata.getRiwayatInHris',
            'biodata.getProvinsi',
            'biodata.getKabupaten',
            'biodata.getKecamatan',
            'biodata.getKelurahan',
            'biodata.pengalamanKerja',
            'biodata.minatBakat',
            'biodata.daftarPrestasi',
            'biodata.user.suratPeringatan',
            'assessmentLinkCandidates.assessmentLink',
        ])
            ->where('loker_id', $loker_id)
            ->whereHas('biodata.user');

        if ($userId) {
            $query->whereHas('biodata.user', function ($q) use ($userId) {
                $q->where('id', $userId);
            });
        }

        if ($request->filled('status')) {
            $statusArray = is_array($request->status) ? $request->status : [$request->status];
            $query->whereIn('status_proses', $statusArray);
        }

        if ($request->filled('pendidikan')) {
            $pendidikanArray = is_array($request->pendidikan)
                ? $request->pendidikan
                : explode(',', $request->pendidikan);

            $query->whereHas('biodata', function ($q) use ($pendidikanArray) {
                $q->whereIn('pendidikan_terakhir', $pendidikanArray);
            });
        }

        if ($request->filled('jenis_kelamin')) {
            $query->whereHas('biodata', function ($q) use ($request) {
                $q->where('jenis_kelamin', $request->jenis_kelamin);
            });
        }

        if ($request->filled('umur_min') || $request->filled('umur_max')) {
            $query->whereHas('biodata', function ($q) use ($request) {
                if ($request->filled('umur_min')) {
                    $q->whereRaw('TIMESTAMPDIFF(YEAR, tanggal_lahir, CURDATE()) >= ?', [$request->umur_min]);
                }

                if ($request->filled('umur_max')) {
                    $q->whereRaw('TIMESTAMPDIFF(YEAR, tanggal_lahir, CURDATE()) <= ?', [$request->umur_max]);
                }
            });
        }

        if ($request->filled('status_resign')) {
            $statusResignArray = is_array($request->status_resign)
                ? $request->status_resign
                : [$request->status_resign];

            $containsPendaftar = in_array('PENDAFTAR BERSIH', $statusResignArray);
            $otherStatuses = array_filter($statusResignArray, function ($status) {
                return $status !== 'PENDAFTAR BERSIH';
            });

            $noKtpList = [];
            if (count($otherStatuses) > 0) {
                $noKtpList = Employee::whereIn('status_resign', $otherStatuses)
                    ->pluck('no_ktp')
                    ->toArray();
            }

            if ($containsPendaftar && count($noKtpList) > 0) {
                $query->where(function ($q) use ($noKtpList) {
                    $q->whereHas('biodata.user', function ($q2) {
                        $q2->whereNull('status_pelamar');
                    })->orWhereHas('biodata', function ($q3) use ($noKtpList) {
                        $q3->whereIn('no_ktp', $noKtpList);
                    });
                });
            } elseif ($containsPendaftar) {
                $query->whereHas('biodata.user', function ($q) {
                    $q->whereNull('status_pelamar');
                });
            } elseif (count($noKtpList) > 0) {
                $query->whereHas('biodata', function ($q) use ($noKtpList) {
                    $q->whereIn('no_ktp', $noKtpList);
                });
            } else {
                $query->whereRaw('0 = 1');
            }
        }

        $assessmentLinkService = app(AssessmentLinkService::class);
        $lamarans = $query->get();

        $lamarans->each(function (Lamaran $lamaran) use ($assessmentLinkService) {
            $candidate = $lamaran->assessmentLinkCandidates->first();
            if ($candidate === null || $candidate->assessmentLink === null) {
                $lamaran->setAttribute('assessment_eligibility_status', null);
                $lamaran->setAttribute('assessment_type', null);
                $lamaran->setAttribute('assessment_link_id', null);

                return;
            }

            $lamaran->setAttribute('assessment_eligibility_status', $assessmentLinkService->eligibilityStatus($candidate));
            $lamaran->setAttribute('assessment_type', $candidate->assessmentLink->assessment_type);
            $lamaran->setAttribute('assessment_link_id', $candidate->assessmentLink->id);
        });

        $assessmentEligibility = $request->input('assessment_eligibility');
        if (in_array($assessmentEligibility, ['eligible', 'ineligible', 'pending'], true)) {
            $lamarans = $lamarans
                ->filter(fn (Lamaran $lamaran) => $lamaran->assessment_eligibility_status === $assessmentEligibility)
                ->values();
        }

        return view('admin.lamaran.index', compact('lamarans', 'lowongan', 'userId', 'assessmentEligibility'))->with('no');
    }

    public function refreshDataPelamar(Request $request)
    {
        $noKtpArray = array_filter((array) $request->input('no_ktp', []));

        if (empty($noKtpArray)) {
            Alert::warning('Peringatan', 'Tidak ada NIK yang diproses.');
            return back();
        }

        $summary = $this->employmentStatusRefreshService->refreshUsersByNoKtp($noKtpArray);

        Alert::success(
            'Berhasil',
            "Status pelamar berhasil di-refresh. Diproses {$summary['processed']} akun, diupdate {$summary['updated']}, direset {$summary['reset']}."
        );

        return back();
    }
}
