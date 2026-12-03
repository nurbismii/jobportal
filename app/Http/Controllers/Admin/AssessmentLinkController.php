<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreAssessmentLinkRequest;
use App\Http\Requests\Admin\AddAssessmentLinkCandidatesRequest;
use App\Models\AssessmentLink;
use App\Models\Lamaran;
use App\Services\AssessmentLinkService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RealRashid\SweetAlert\Facades\Alert;

class AssessmentLinkController extends Controller
{
    public function index()
    {
        $links = AssessmentLink::query()
            ->with(['creator', 'candidates.lamaran.lowongan'])
            ->withCount('candidates')
            ->latest()
            ->paginate(15);

        return view('admin.assessment-links.index', compact('links'));
    }

    public function create()
    {
        $selectedIds = collect(old('selected_ids', []))->map(fn ($id) => (int) $id)->all();

        $eligibleLamarans = Lamaran::query()
            ->with(['biodata.user', 'lowongan'])
            ->whereIn('status_proses', ['Tes Kesehatan', 'Tes Lapangan'])
            ->get();

        $lowonganOptions = $eligibleLamarans
            ->map(fn (Lamaran $lamaran) => $lamaran->lowongan)
            ->filter()
            ->unique('id')
            ->sortBy('nama_lowongan')
            ->values();

        $fieldTemplates = app(\App\Services\FieldTestService::class)->templates();
        return view('admin.assessment-links.create', compact('eligibleLamarans', 'selectedIds', 'lowonganOptions', 'fieldTemplates'));
    }

    public function store(StoreAssessmentLinkRequest $request, AssessmentLinkService $assessmentLinkService)
    {
        try {
            $link = $assessmentLinkService->create(
                $request->safe()->only(['assessment_type', 'pin', 'fields', 'eligibility_field_id', 'expires_on', 'field_test']),
                $request->validated('selected_ids', []),
                $request->user()->id
            );
        } catch (ValidationException $exception) {
            Alert::error('Gagal', 'Data link asesmen tidak valid. Silakan periksa kembali isian Anda.');

            return back()->withErrors($exception->errors())->withInput($request->inputForRedisplay());
        } catch (InvalidArgumentException $exception) {
            Alert::error('Gagal', 'Link asesmen tidak dapat dibuat. Silakan periksa kembali isian Anda.');

            return back()->withInput($request->inputForRedisplay());
        }

        $publicUrl = route('assessment-links.public.show', $link->public_token);
        session()->flash('assessment_link_url', $publicUrl);
        Alert::success('Berhasil', 'Link asesmen berhasil dibuat. Salin URL publik yang ditampilkan di halaman daftar.');

        return redirect()->route('assessment-links.index');
    }

    public function show(AssessmentLink $assessmentLink, AssessmentLinkService $assessmentLinkService)
    {
        if ($assessmentLink->isDocumentOnly()) {
            $assessmentLink->load('creator');

            return view('admin.assessment-links.show', ['link' => $assessmentLink]);
        }
        $assessmentLink->load([
            'creator',
            'candidates.lamaran.biodata.user',
            'candidates.lamaran.lowongan',
            'candidates.audits',
        ]);

        $eligibility = trim((string) request('eligibility', 'all'));
        if (!in_array($eligibility, ['all', 'eligible', 'ineligible', 'pending'], true)) {
            $eligibility = 'all';
        }
        $assessmentLink->candidates->each(function ($candidate) use ($assessmentLink, $assessmentLinkService) {
            $candidate->setRelation('assessmentLink', $assessmentLink);
            $candidate->eligibility_status = $assessmentLinkService->eligibilityStatus($candidate);
        });
        if ($eligibility !== 'all') {
            $assessmentLink->setRelation('candidates', $assessmentLink->candidates
                ->filter(fn ($candidate) => $candidate->eligibility_status === $eligibility)
                ->values());
        }

        if ($assessmentLink->trashed()) {
            return view('admin.assessment-links.show', ['link' => $assessmentLink, 'eligibility' => $eligibility]);
        }

        $candidateSearch = trim((string) request('candidate_search'));
        $eligibleLamarans = Lamaran::query()
            ->with(['biodata.user', 'lowongan'])
            ->where('status_proses', $assessmentLinkService->requiredLamaranStatus($assessmentLink))
            ->whereNotIn('id', $assessmentLink->candidates->pluck('lamaran_id'))
            ->when($candidateSearch !== '', function ($query) use ($candidateSearch) {
                $query->whereHas('biodata', function ($biodataQuery) use ($candidateSearch) {
                    $biodataQuery->where('no_ktp', 'like', "%{$candidateSearch}%")
                        ->orWhereHas('user', fn ($userQuery) => $userQuery->where('name', 'like', "%{$candidateSearch}%"));
                });
            })
            ->latest()
            ->paginate(10, ['*'], 'eligible_page')
            ->withQueryString();

        return view('admin.assessment-links.show', compact('eligibleLamarans', 'candidateSearch', 'eligibility') + ['link' => $assessmentLink]);
    }

    public function edit(AssessmentLink $assessmentLink)
    {
        return view('admin.assessment-links.edit', ['link' => $assessmentLink]);
    }

    public function destroy(AssessmentLink $assessmentLink)
    {
        AssessmentLink::whereKey($assessmentLink->id)->update([
            'is_active' => false,
            'deleted_at' => now('Asia/Makassar'),
        ]);
        Alert::success('Berhasil', 'Link asesmen dihapus dan akses publik ditutup.');

        return redirect()->route('assessment-links.index');
    }

    public function storeCandidates(AddAssessmentLinkCandidatesRequest $request, AssessmentLink $assessmentLink, AssessmentLinkService $assessmentLinkService)
    {
        try {
            $assessmentLinkService->addCandidates($assessmentLink, $request->input('lamaran_ids'));
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        Alert::success('Berhasil', 'Kandidat berhasil ditambahkan ke link asesmen.');

        return redirect()->route('assessment-links.show', $assessmentLink);
    }

    public function fieldTestReport(AssessmentLink $assessmentLink, int $candidate)
    {
        abort_unless($assessmentLink->isFieldTest(), 404);
        $candidate = $assessmentLink->candidates()->with('lamaran.biodata.user')->findOrFail($candidate);
        return response()->view('field-tests.report', ['link' => $assessmentLink, 'candidate' => $candidate])
            ->header('Cache-Control', 'private, no-store');
    }

    public function deactivate(AssessmentLink $assessmentLink)
    {
        if ($assessmentLink->is_active) {
            $assessmentLink->update([
                'is_active' => false,
                'deactivated_at' => Carbon::now('Asia/Makassar'),
                'deactivated_by' => auth()->id(),
            ]);

            Alert::success('Berhasil', 'Link asesmen dinonaktifkan.');
        } else {
            Alert::warning('Tidak ada perubahan', 'Link asesmen sudah tidak aktif.');
        }

        return redirect()->route('assessment-links.show', $assessmentLink);
    }

    public function revealPin(AssessmentLink $assessmentLink)
    {
        $pin = $assessmentLink->pin_encrypted;
        return response()->json(
            $pin === null ? ['message' => 'PIN link lama tidak tersedia karena hanya disimpan sebagai hash.'] : ['pin' => $pin],
            $pin === null ? 404 : 200,
            ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']
        );
    }

    public function updatePin(\App\Http\Requests\Admin\UpdateAssessmentLinkPinRequest $request, AssessmentLink $assessmentLink)
    {
        DB::transaction(function () use ($request, $assessmentLink) {
            $link = AssessmentLink::whereKey($assessmentLink->id)->lockForUpdate()->firstOrFail();
            $link->update([
                'pin_hash' => \Illuminate\Support\Facades\Hash::make($request->validated('pin')),
                'pin_encrypted' => $request->validated('pin'),
                'pin_version' => (int) $link->pin_version + 1,
            ]);
        });
        Alert::success('Berhasil', 'PIN diperbarui. Klinik perlu membuka link dan memasukkan PIN baru.');

        return redirect()->route('assessment-links.show', $assessmentLink);
    }

    public function updateExpiry(Request $request, AssessmentLink $assessmentLink)
    {
        DB::transaction(function () use ($request, $assessmentLink) {
            $link = AssessmentLink::whereKey($assessmentLink->id)->lockForUpdate()->firstOrFail();
            abort_unless($link->is_active, 403);

            $data = $request->validate(
                ['expires_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']],
                [
                    'expires_on.required' => 'Pilih tanggal kedaluwarsa.',
                    'expires_on.date_format' => 'Masukkan tanggal yang valid.',
                    'expires_on.after_or_equal' => 'Tanggal kedaluwarsa harus hari ini atau setelahnya.',
                ]
            );
            $expiry = Carbon::createFromFormat('!Y-m-d', $data['expires_on'], 'Asia/Makassar')->endOfDay();

            if ($link->isDocumentOnly() && $link->expires_at && $expiry->lte($link->expires_at)) {
                throw ValidationException::withMessages(['expires_on' => 'Tanggal baru harus melewati masa berlaku sebelumnya.']);
            }

            $link->update(['expires_at' => $expiry]);
        });
        Alert::success('Berhasil', 'Tanggal kedaluwarsa link berhasil disimpan.');

        return redirect()->route('assessment-links.show', $assessmentLink);
    }
}
