<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Legal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::view('/', 'welcome');

// privacy and terms, readable without an account (PRD 11 E4)
foreach (['privasi' => 'legal.privacy', 'syarat' => 'legal.terms'] as $page => $name) {
    Route::get($page, fn () => view('legal.show', [
        'title' => Legal::PAGES[$page][0],
        'html' => Legal::html($page),
        'placeholder' => Legal::isPlaceholder($page),
    ]))->name($name);
}

// help and support contact, readable without an account (PRD 11 E9)
Route::view('bantuan', 'help')->name('help');

// consent to the current terms, privacy and data processing, before any other app page (PRD 11 E4)
Volt::route('persetujuan', 'pages.consent')->middleware(['auth', 'verified'])->name('consent');

// robots.txt depends on the environment: the pilot and staging are never indexed (PRD 11 E2)
Route::get('robots.txt', fn () => response(
    "User-agent: *\nDisallow:".(SecurityHeaders::noindex() ? ' /' : '')."\n",
    200,
    ['Content-Type' => 'text/plain; charset=UTF-8'],
))->name('robots');

// state of the database, cache, storage, mail, backups and the revision; needs the X-Health-Token header (PRD 11 E6)
Route::get('health', HealthController::class)->name('health');

Route::view('profile', 'profile')
    ->middleware(['auth', 'consent'])
    ->name('profile');

Route::middleware(['auth', 'verified', 'consent'])->group(function () {

    // Breeze redirects to route('dashboard') after login, so keep the name and redirect by role
    Route::get('/dashboard', fn() => redirect()->route(Auth::user()->role->home()))
        ->name('dashboard');

    Route::middleware('role:patient')->prefix('patient')->name('patient.')->group(function () {
        Volt::route('profile/setup', 'pages.patient.profile-setup')->name('profile.setup');

        Route::middleware('profile.complete')->group(function () {
            Volt::route('screening/stopped', 'pages.patient.red-flag-stop')->name('red-flag.stop');   // must stay reachable while locked

            Route::middleware('redflag.clear')->group(function () {                                   // everything else is blocked while locked
                Volt::route('screening', 'pages.patient.screening')->name('screening');
                Volt::route('domain', 'pages.patient.domain')->name('domain');
                Volt::route('assessment', 'pages.patient.assessment')->name('assessment');
                Volt::route('assessment/result', 'pages.patient.assessment-result')->name('assessment.result');
                Volt::route('risk-classification', 'pages.patient.risk-classification')->name('risk-classification');
                Volt::route('intervention', 'pages.patient.intervention')->name('intervention');
                Volt::route('evaluation', 'pages.patient.evaluation')->name('evaluation');
                Volt::route('dashboard', 'pages.patient.dashboard')->name('dashboard');
                Volt::route('program', 'pages.patient.program')->name('program');
                Volt::route('history', 'pages.patient.history')->name('history');
            });
        });
    });

    Route::middleware('role:therapist,clinic_admin')->prefix('therapist')->name('therapist.')->group(function () {
        Volt::route('dashboard', 'pages.therapist.dashboard')->name('dashboard');
        Volt::route('patients', 'pages.therapist.patients')->name('patients');
        Volt::route('patients/{patient}', 'pages.therapist.patient-detail')->name('patients.show');
    });

    Route::middleware('role:clinic_admin')->prefix('clinic')->name('clinic.')->group(function () {
        Volt::route('dashboard', 'pages.clinic.dashboard')->name('dashboard');
        Volt::route('team', 'pages.clinic.team')->name('team');
        Volt::route('patients', 'pages.clinic.patient-accounts')->name('patient-accounts');
    });

    // PRD 12: the platform admin manages clinics and accounts in the app
    Route::middleware('role:platform_admin')->prefix('admin')->name('admin.')->group(function () {
        Volt::route('clinics', 'pages.admin.clinics')->name('clinics');
        Volt::route('users', 'pages.admin.users')->name('users');
    });

    Route::middleware('role:therapist,clinic_admin,platform_admin')->group(function () {
        Volt::route('staff/red-flags', 'pages.therapist.red-flag-review')->name('staff.red-flags');
        Volt::route('staff/consultations', 'pages.therapist.consultation-requests')->name('staff.consultations');
    });
});

require __DIR__ . '/auth.php';
