<?php

use App\Http\Controllers\Admin\LamaranController;
use App\Http\Controllers\Admin\AssessmentLinkController;
use App\Http\Controllers\PublicAssessmentLinkController;
use App\Http\Middleware\EnsurePublicAssessmentAccess;
use App\Http\Controllers\Admin\AccountRecoveryRequestController;
use App\Http\Controllers\BiodataController;
use App\Http\Controllers\PkwtContractController;
use App\Http\Controllers\PendaftaranController;
use App\Http\Controllers\ResetPasswordController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SyaratKetentuanController;
use App\Http\Controllers\Admin\LowonganController;
use App\Http\Controllers\Admin\PenggunaController;
use App\Http\Controllers\Admin\SyaratKetentuanController as AdminSyaratKetentuanController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// User route
Route::prefix('/penilaian/{token}/dokumen')->middleware(EnsurePublicAssessmentAccess::class)->group(function () {
    Route::get('/', [App\Http\Controllers\AssessmentDocumentController::class, 'index'])->name('assessment-documents.index');
    Route::post('/', [App\Http\Controllers\AssessmentDocumentController::class, 'store'])->middleware('throttle:10,1')->name('assessment-documents.store');
    Route::post('/queue', [App\Http\Controllers\AssessmentDocumentController::class, 'queue'])->middleware('throttle:60,1')->name('assessment-documents.queue');
    Route::post('/folder', [App\Http\Controllers\AssessmentDocumentController::class, 'storeFolder'])->middleware('throttle:10,1')->name('assessment-documents.folders.store');
    Route::get('/{document}/download', [App\Http\Controllers\AssessmentDocumentController::class, 'download'])->name('assessment-documents.download');
    Route::delete('/{document}', [App\Http\Controllers\AssessmentDocumentController::class, 'destroy'])->middleware('throttle:30,1')->name('assessment-documents.destroy');
});
Route::get('/', [App\Http\Controllers\BerandaController::class, 'index'])->name('beranda');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

Route::get('/penilaian/{token}', [PublicAssessmentLinkController::class, 'show'])->name('assessment-links.public.show');
Route::post('/penilaian/{token}/unlock', [PublicAssessmentLinkController::class, 'unlock'])
    ->middleware('throttle:5,1')->name('assessment-links.public.unlock');
Route::post('/penilaian/{token}/kandidat/{candidate}/hasil', [PublicAssessmentLinkController::class, 'storeResult'])
    ->middleware(['throttle:30,1', EnsurePublicAssessmentAccess::class])->name('assessment-links.public.results.store');
Route::get('/penilaian/{token}/kandidat', [PublicAssessmentLinkController::class, 'candidates'])
    ->middleware(['throttle:30,1', EnsurePublicAssessmentAccess::class])->name('assessment-links.public.candidates');
Route::post('/penilaian/{token}/kandidat/{candidate}/autosave', [PublicAssessmentLinkController::class, 'autosave'])
    ->middleware(['throttle:30,1', EnsurePublicAssessmentAccess::class])->name('assessment-links.public.autosave');

Route::resource('lowongan-kerja', 'App\Http\Controllers\LowonganController')->only(['index', 'show']);
Route::prefix('/penilaian/{token}/tes-lapangan/{candidate}')->middleware(EnsurePublicAssessmentAccess::class)->name('field-tests.')->group(function () {
    Route::get('/', [App\Http\Controllers\FieldTestController::class, 'show'])->name('show');
    Route::post('/draf', [App\Http\Controllers\FieldTestController::class, 'save'])->middleware('throttle:60,1')->name('save');
    Route::post('/tanda-tangan', [App\Http\Controllers\FieldTestController::class, 'sign'])->middleware('throttle:30,1,field-test-sign')->name('sign');
    Route::post('/revisi', [App\Http\Controllers\FieldTestController::class, 'revise'])->middleware('throttle:10,1,field-test-revise')->name('revise');
    Route::get('/laporan', [App\Http\Controllers\FieldTestController::class, 'report'])->name('report');
});
Route::post('lowongan-kerja', [App\Http\Controllers\LowonganController::class, 'store'])
    ->middleware(['auth', 'verified.email', 'throttle:10,1'])->name('lowongan-kerja.store');
Route::resource('pengumuman', 'App\Http\Controllers\PengumumanController')->only(['index', 'show']);
Route::resource('bantuan', 'App\Http\Controllers\BantuanController');
Route::resource('pendaftaran', 'App\Http\Controllers\PendaftaranController');

Route::get('konfirmasi-email/{id}', [PendaftaranController::class, 'konfirmasiEmail']);
Route::get('konfirmasi-email-token/{token}', [PendaftaranController::class, 'konfirmasiEmailToken']);
Route::get('verifikasi-email', [PendaftaranController::class, 'verificationNotice'])->name('verification.notice.public');
Route::post('verifikasi-email/kirim-ulang', [PendaftaranController::class, 'resendVerificationEmail'])
    ->middleware('throttle:3,10')
    ->name('verification.resend.public');

Route::get('lupa-akun', [ResetPasswordController::class, 'index'])->name('lupa-akun.index');
Route::post('lupa-akun', [ResetPasswordController::class, 'store'])->middleware('throttle:3,10')->name('lupa-akun.store');
Route::post('lupa-akun/permintaan', [ResetPasswordController::class, 'submitRecoveryRequest'])
    ->middleware('throttle:3,10')
    ->name('lupa-akun.request');
Route::get('lupa-akun/token/{token}', [ResetPasswordController::class, 'resetPassword'])->name('lupa-akun.edit');
Route::patch('lupa-akun/{token}', [ResetPasswordController::class, 'update'])->name('lupa-akun.update');

Route::get('reset-password', [ResetPasswordController::class, 'index'])->name('reset-password.index');
Route::post('reset-password', [ResetPasswordController::class, 'store'])->middleware('throttle:3,10')->name('reset-password.store');
Route::patch('reset-password/{token}', [ResetPasswordController::class, 'update'])->name('reset-password.update');
Route::get('reset-password-token/{token}', [ResetPasswordController::class, 'resetPassword']);

// User harus login dan sudah verifikasi email untuk akses biodata dan profil
Route::middleware(['auth', 'verified.email'])->group(function () {

    Route::resource('lamaran', 'App\Http\Controllers\LamaranController')->only(['index', 'show']);
    Route::resource('profil', 'App\Http\Controllers\ProfilController')->only(['index', 'update']);
    Route::get('pas-foto-apd', [App\Http\Controllers\PasFotoApdController::class, 'index'])->name('pas-foto-apd.index');
    Route::post('pas-foto-apd', [App\Http\Controllers\PasFotoApdController::class, 'store'])
        ->middleware('throttle:10,1')->name('pas-foto-apd.store');
    Route::get('dokumen-pelamar/{noKtp}/{file}', [App\Http\Controllers\CandidateDocumentController::class, 'show'])
        ->where('noKtp', '[0-9]{16}')->name('candidate-documents.show');
    Route::get('kontrak-pkwt', [PkwtContractController::class, 'index'])->name('kontrak-pkwt.index');
    Route::get('kontrak-pkwt/{contract}', [PkwtContractController::class, 'show'])->name('kontrak-pkwt.show');
    Route::get('kontrak-pkwt/{contract}/download', [PkwtContractController::class, 'download'])->name('kontrak-pkwt.download');
    Route::post('kontrak-pkwt/{contract}/sign', [PkwtContractController::class, 'sign'])->name('kontrak-pkwt.sign');
    Route::get('syarat-ketentuan-disetujui', [SyaratKetentuanController::class, 'approved'])->name('syarat-ketentuan.approved');

    Route::resource('biodata', 'App\Http\Controllers\BiodataController');
    Route::post('/biodata/profile', [BiodataController::class, 'storeProfile'])->name('biodata.storeProfile');
    Route::post('/biodata/step-1-4', [BiodataController::class, 'storeStep1to4'])->name('biodata.storeStep1to4');
    Route::delete('/biodata/delete-file/{field}', [BiodataController::class, 'deleteFile'])->name('biodata.deleteFile');
    Route::post('/biodata/upload-document', [BiodataController::class, 'uploadDocument'])->name('biodata.upload.document');
});

Auth::routes();

// Admin route
Route::group(['prefix' => 'admin', 'middleware' => ['redirect.role']], function () {
    Route::get('/akses', [App\Http\Controllers\Admin\InternalAccountController::class, 'landing'])->name('internal-accounts.landing');
    Route::resource('/akun-internal', App\Http\Controllers\Admin\InternalAccountController::class)
        ->only(['index', 'create', 'store', 'edit', 'update'])->names('internal-accounts');
    Route::get('/assessment-links/{assessmentLink}/documents', [App\Http\Controllers\AssessmentDocumentController::class, 'adminIndex'])->withTrashed()->name('assessment-documents.admin.index');
    Route::get('/assessment-links/{assessmentLink}/documents/{document}/download', [App\Http\Controllers\AssessmentDocumentController::class, 'adminDownload'])->withTrashed()->name('assessment-documents.admin.download');
    Route::delete('/assessment-links/{assessmentLink}/documents/{document}', [App\Http\Controllers\AssessmentDocumentController::class, 'adminDestroy'])->name('assessment-documents.admin.destroy');

    Route::get('/', [App\Http\Controllers\Admin\DasborController::class, 'index']);
    Route::get('/dasbor', [App\Http\Controllers\Admin\DasborController::class, 'index'])->name('home');
    Route::get('/dasbor/lowongan-data', [App\Http\Controllers\Admin\DasborController::class, 'lowonganData']);
    Route::get('/dasbor/lowongan-chart', [App\Http\Controllers\Admin\DasborController::class, 'lowonganChart']);

    Route::resource('/pengguna', 'App\Http\Controllers\Admin\PenggunaController');
    Route::get('/pengguna/{pengguna}/syarat-ketentuan', [AdminSyaratKetentuanController::class, 'show'])
        ->name('pengguna.syarat-ketentuan.show');

    Route::resource('/lowongan', 'App\Http\Controllers\Admin\LowonganController');
    Route::resource('/peralihan', 'App\Http\Controllers\Admin\PeralihanPelamarController');
    Route::get('/lowongan/pendaftar/{loker_id}', [App\Http\Controllers\Admin\LowonganController::class, 'directToLamaran'])->name('directToLamaran');

    Route::resource('/lamarans', 'App\Http\Controllers\Admin\LamaranController');
    Route::get('/assessment-links', [AssessmentLinkController::class, 'index'])->name('assessment-links.index');
    Route::get('/assessment-links/{assessmentLink}/tes-lapangan/{candidate}/laporan', [AssessmentLinkController::class, 'fieldTestReport'])->withTrashed()->name('assessment-links.field-test-report');
    Route::get('/assessment-links/create', [AssessmentLinkController::class, 'create'])->name('assessment-links.create');
    Route::post('/assessment-links', [AssessmentLinkController::class, 'store'])->name('assessment-links.store');
    Route::get('/assessment-links/{assessmentLink}', [AssessmentLinkController::class, 'show'])->withTrashed()->name('assessment-links.show');
    Route::get('/assessment-links/{assessmentLink}/edit', [AssessmentLinkController::class, 'edit'])->name('assessment-links.edit');
    Route::delete('/assessment-links/{assessmentLink}', [AssessmentLinkController::class, 'destroy'])->name('assessment-links.destroy');
    Route::get('/assessment-links/{assessmentLink}/pin', [AssessmentLinkController::class, 'revealPin'])->middleware('throttle:10,1')->name('assessment-links.pin');
    Route::patch('/assessment-links/{assessmentLink}/pin', [AssessmentLinkController::class, 'updatePin'])->middleware('throttle:10,1')->name('assessment-links.pin.update');
    Route::post('/assessment-links/{assessmentLink}/candidates', [AssessmentLinkController::class, 'storeCandidates'])->name('assessment-links.candidates.store');
    Route::post('/assessment-links/{assessmentLink}/deactivate', [AssessmentLinkController::class, 'deactivate'])->name('assessment-links.deactivate');
    Route::patch('/assessment-links/{assessmentLink}/expiry', [AssessmentLinkController::class, 'updateExpiry'])->name('assessment-links.expiry');
    
    Route::post('/lamaran/update-status-massal', [LamaranController::class, 'updateStatusMassal'])->name('lamaran.updateStatusMassal');
    Route::post('/auto-update-field', [LamaranController::class, 'autoUpdate'])->name('data.autoUpdate');
    Route::post('/import-status-lamaran', [LamaranController::class, 'importStatusLamaran'])->name('import.status-lamaran');

    Route::resource('/pengumumans', 'App\Http\Controllers\Admin\PengumumanController')->except(['show']);

    Route::post('/refresh-data-pelamar', [LowonganController::class, 'refreshDataPelamar'])->name('refreshData');

    Route::resource('/personal-file', 'App\Http\Controllers\Admin\PersonalController');
    Route::resource('/permintaan-tenaga-kerja', 'App\Http\Controllers\Admin\PermintaanTenagaKerjaController');
    Route::post('/email-blast-log', [App\Http\Controllers\Admin\EmailBlastController::class, 'store'])->middleware('throttle:2,1')->name('email-blast-log.store');
    Route::post('/email-blast-log/retry', [App\Http\Controllers\Admin\EmailBlastController::class, 'retry'])->middleware('throttle:10,1')->name('email-blast-log.retry');
    Route::resource('/email-blast-log', 'App\Http\Controllers\Admin\EmailBlastController')->only(['index', 'create']);
    Route::resource('/kandidat-potensial', 'App\Http\Controllers\Admin\KandidatPotensialController');
    Route::get('/pkwt-contracts', [App\Http\Controllers\Admin\PkwtContractController::class, 'index'])->name('pkwt-contracts.index');
    Route::post('/pkwt-contracts/visibility/bulk', [App\Http\Controllers\Admin\PkwtContractController::class, 'bulkUpdateVisibility'])->name('pkwt-contracts.bulk-visibility');
    Route::patch('/pkwt-contracts/{contract}/visibility', [App\Http\Controllers\Admin\PkwtContractController::class, 'updateVisibility'])->name('pkwt-contracts.visibility');
    Route::post('/pkwt-contracts/{contract}/rematch', [App\Http\Controllers\Admin\PkwtContractController::class, 'rematch'])->name('pkwt-contracts.rematch');
    Route::post('/pkwt-contracts/{contract}/retry-signature-sync', [App\Http\Controllers\Admin\PkwtContractController::class, 'retrySignatureSync'])->name('pkwt-contracts.retry-signature-sync');
    Route::get('/pkwt-contracts/{contract}/download', [App\Http\Controllers\Admin\PkwtContractController::class, 'download'])->name('pkwt-contracts.download');
    Route::get('/pkwt-contract-settings', [App\Http\Controllers\Admin\PkwtContractSettingController::class, 'edit'])->name('pkwt-contract-settings.edit');
    Route::patch('/pkwt-contract-settings', [App\Http\Controllers\Admin\PkwtContractSettingController::class, 'update'])->name('pkwt-contract-settings.update');
    Route::get('/request-lupa-akun', [AccountRecoveryRequestController::class, 'index'])->name('account-recovery-requests.index');
    Route::post('/request-lupa-akun/bulk-action', [AccountRecoveryRequestController::class, 'bulkAction'])->name('account-recovery-requests.bulk-action');
    Route::post('/request-lupa-akun/{id}/approve', [AccountRecoveryRequestController::class, 'approve'])->name('account-recovery-requests.approve');
    Route::post('/request-lupa-akun/{id}/reject', [AccountRecoveryRequestController::class, 'reject'])->name('account-recovery-requests.reject');

    Route::post('/user/update-status-akun', [PenggunaController::class, 'updateStatusAkun'])->name('user.updateStatusAkun');

    Route::get('/pelamar/download/{id}', [App\Http\Controllers\Admin\PersonalController::class, 'downloadZip'])->name('pelamar.download');
});

// API route
Route::group(['prefix' => 'api'], function () {
    Route::get('kabupaten/{id}', [App\Http\Controllers\ApiController::class, 'fetchKabupaten']);
    Route::get('kecamatan/{id}', [App\Http\Controllers\ApiController::class, 'fetchKecamatan']);
    Route::get('kelurahan/{id}', [App\Http\Controllers\ApiController::class, 'fetchKelurahan']);

    Route::get('/get-divisi/{departemen_id}', [App\Http\Controllers\ApiController::class, 'getByDepartemen']);
    Route::get('/lowongan-by-ptk/{ptk_id?}', [App\Http\Controllers\ApiController::class, 'getLowongan']);

    Route::post('/biodata/ocr/sim-b2', [App\Http\Controllers\ApiController::class, 'ocrSimB2'])
        ->middleware(['auth', 'verified.email', 'throttle:8,1'])
        ->name('biodata.ocr.sim_b2');
    Route::post('/biodata/ocr/ktp', [App\Http\Controllers\ApiController::class, 'ocrSpaceKtp'])
        ->middleware(['auth', 'verified.email', 'throttle:6,1'])
        ->name('biodata.ocr.ktp');
});
