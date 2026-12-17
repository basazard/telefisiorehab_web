<?php

use App\Enums\Role;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Support\Accounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

require_once __DIR__.'/../../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

// PRD 12: platform admin screens (clinics, users) and the clinic admin's patient accounts.

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();

    $this->owner = makeUser(Role::PlatformAdmin, attributes: ['name' => 'Owner']);
    $this->clinic = makeClinic('Klinik Sehat');
    $this->other = makeClinic('Klinik Lain');
    $this->admin = makeUser(Role::ClinicAdmin, $this->clinic, ['name' => 'Admin Sehat']);
    $this->ani = makeUser(Role::Therapist, $this->clinic, ['name' => 'Ani Terapis']);
    $this->p1 = staffPatient('Pasien Satu', $this->clinic, $this->ani);
    $this->stranger = staffPatient('Pasien Asing', $this->other);
});

// ---------------------------------------------------------------- access

it('opens the admin pages for the platform admin only', function (Role $role, int $status) {
    $user = $role === Role::PlatformAdmin ? $this->owner : makeUser($role, $this->clinic);

    $this->actingAs($user)->get(route('admin.clinics'))->assertStatus($status);
    $this->actingAs($user)->get(route('admin.users'))->assertStatus($status);
})->with([
    'platform admin' => [Role::PlatformAdmin, 200],
    'clinic admin' => [Role::ClinicAdmin, 403],
    'therapist' => [Role::Therapist, 403],
    'patient' => [Role::Patient, 403],
]);

it('opens the patient accounts page for the clinic admin only', function () {
    $this->actingAs($this->admin)->get(route('clinic.patient-accounts'))->assertOk()->assertSee('Pasien Satu')->assertDontSee('Pasien Asing');
    $this->actingAs($this->ani)->get(route('clinic.patient-accounts'))->assertForbidden();
    $this->actingAs($this->owner)->get(route('clinic.patient-accounts'))->assertForbidden();
});

it('shows the new menu items', function () {
    $this->actingAs($this->owner)->get(route('admin.users'))->assertSee('Klinik')->assertSee('Pengguna');
    $this->actingAs($this->admin)->get(route('clinic.team'))->assertSee('Akun pasien');
});

// ---------------------------------------------------------------- clinics (U1)

it('creates a clinic with its admin and emails a set-password link that is never shown', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.clinics')
        ->set('clinicName', 'Klinik Baru')->set('adminName', 'Admin Baru')->set('adminEmail', 'Admin@Baru.id')
        ->call('createClinic')->assertHasNoErrors()
        ->assertSee('Klinik Baru')->assertSee('admin@baru.id')->assertDontSee('reset-password');

    $clinic = Clinic::where('name', 'Klinik Baru')->firstOrFail();
    $admin = User::where('email', 'admin@baru.id')->firstOrFail();

    expect($clinic->isActive())->toBeTrue()->and($clinic->join_code)->not->toBeEmpty()
        ->and($admin->role)->toBe(Role::ClinicAdmin)->and($admin->clinic_id)->toBe($clinic->id);
    Notification::assertSentTo($admin, SetPasswordNotification::class);
});

it('refuses an existing clinic name and an email already in use', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.clinics')
        ->set('clinicName', 'Klinik Sehat')->set('adminName', 'X')->set('adminEmail', 'x@baru.id')
        ->call('createClinic')->assertHasErrors('clinicName');

    Volt::test('pages.admin.clinics')
        ->set('clinicName', 'Klinik Ketiga')->set('adminName', 'X')->set('adminEmail', $this->ani->email)
        ->call('createClinic')->assertHasErrors('adminEmail');

    expect(Clinic::where('name', 'Klinik Ketiga')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('adds a clinic admin to an existing clinic', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.clinics')->call('startAdding', $this->clinic->id)
        ->set('adminName', 'Admin Dua')->set('adminEmail', 'dua@sehat.id')->call('addAdmin')->assertHasNoErrors();

    $admin = User::where('email', 'dua@sehat.id')->firstOrFail();
    expect($admin->role)->toBe(Role::ClinicAdmin)->and($admin->clinic_id)->toBe($this->clinic->id);
    Notification::assertSentTo($admin, SetPasswordNotification::class);
});

it('locks every account of a deactivated clinic out, and lets them back in after reactivation', function () {
    $this->actingAs($this->p1->user)->get(route('patient.dashboard'))->assertOk();

    Accounts::setClinicActive($this->owner, $this->clinic, false);
    $this->p1->user->unsetRelation('clinic');      // a real request loads the session user (and its clinic) again

    $this->get(route('patient.dashboard'))->assertRedirect(route('login'))
        ->assertSessionHas('status', fn ($s) => str_contains($s, 'Klinik Anda tidak aktif'));
    expect($this->ani->fresh()->isLockedOut())->toBeTrue()
        ->and($this->admin->fresh()->isLockedOut())->toBeTrue()
        ->and(Clinic::findByJoinCode($this->clinic->join_code))->toBeNull()
        ->and($this->stranger->user->fresh()->isLockedOut())->toBeFalse();

    Accounts::setClinicActive($this->owner, $this->clinic->fresh(), true);

    expect($this->ani->fresh()->isLockedOut())->toBeFalse();
    $this->actingAs($this->ani->fresh())->get(route('therapist.dashboard'))->assertOk();
});

it('refuses login for an account of a deactivated clinic', function () {
    $this->clinic->forceFill(['status' => Clinic::INACTIVE])->save();

    Volt::test('pages.auth.login')->set('form.email', $this->ani->email)->set('form.password', 'password')
        ->call('login')->assertHasErrors('form.email');

    $this->assertGuest();
});

it('only lets the platform admin change a clinic', function () {
    Accounts::setClinicActive($this->admin, $this->clinic, false);
})->throws(AuthorizationException::class);

// ---------------------------------------------------------------- users (U1)

it('searches and filters every account', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.users')->assertSee('Pasien Satu')->assertSee('Pasien Asing')
        ->set('search', 'asing')->assertSee('Pasien Asing')->assertDontSee('Pasien Satu')
        ->set('search', '')->set('role', 'therapist')->assertSee('Ani Terapis')->assertDontSee('Pasien Satu')
        ->set('role', '')->set('clinic', (string) $this->other->id)->assertSee('Pasien Asing')->assertDontSee('Ani Terapis');
});

it('finds accounts that never finished registering', function () {
    $this->actingAs($this->owner);
    $unverified = makeUser(Role::Patient, $this->clinic, ['name' => 'Belum Verifikasi', 'email_verified_at' => null]);
    makePatient($unverified, complete: false);
    makePatient(makeUser(Role::Patient, $this->clinic, ['name' => 'Belum Profil']), complete: false);

    Volt::test('pages.admin.users')->set('status', 'unfinished')
        ->assertSee('Belum Verifikasi')->assertSee('Belum Profil')->assertDontSee('Pasien Satu');
});

it('deactivates a therapist from the users page, releasing their patients', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.users')->call('deactivate', $this->ani->id)->assertHasNoErrors();

    expect($this->ani->fresh()->isDeactivated())->toBeTrue()->and($this->p1->fresh()->therapist_id)->toBeNull();

    Volt::test('pages.admin.users')->call('reactivate', $this->ani->id);
    expect($this->ani->fresh()->isDeactivated())->toBeFalse();
});

it('never lets the platform admin deactivate their own account', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.users')->call('deactivate', $this->owner->id)->assertForbidden();
});

it('sends a set-password link to staff, never to patients', function () {
    $this->actingAs($this->owner);

    Volt::test('pages.admin.users')->call('sendLink', $this->ani->id);
    Notification::assertSentTo($this->ani, SetPasswordNotification::class);

    Volt::test('pages.admin.users')->call('sendLink', $this->p1->user_id)->assertForbidden();
});

it('resends the verification email, throttled per account', function () {
    $user = makeUser(Role::Patient, $this->clinic, ['email_verified_at' => null]);
    makePatient($user, complete: false);

    foreach (range(1, 3) as $i) {
        expect(Accounts::resendVerification($this->owner, $user))->toBeNull();
    }
    expect(Accounts::resendVerification($this->owner, $user))->toContain('Terlalu banyak');

    Notification::assertSentToTimes($user, VerifyEmail::class, 3);
});

it('refuses to resend verification to a confirmed address', function () {
    Accounts::resendVerification($this->owner, $this->ani);
})->throws(AuthorizationException::class);

it('logs account actions with ids only', function () {
    Log::spy();

    Accounts::deactivate($this->owner, $this->ani);

    Log::shouldHaveReceived('info')->with('account.deactivated', ['by' => $this->owner->id, 'user_id' => $this->ani->id]);
});

// ---------------------------------------------------------------- patient accounts (U2)

it('lets the clinic admin deactivate and reactivate a patient of the own clinic', function () {
    $this->actingAs($this->admin);

    Volt::test('pages.clinic.patient-accounts')->call('deactivate', $this->p1->user_id)->assertHasNoErrors()->assertSee('Nonaktif');
    expect($this->p1->user->fresh()->isDeactivated())->toBeTrue()
        ->and($this->p1->fresh()->therapist_id)->toBe($this->ani->id);       // the patient keeps their therapist

    Volt::test('pages.clinic.patient-accounts')->call('reactivate', $this->p1->user_id);
    expect($this->p1->user->fresh()->isDeactivated())->toBeFalse();
});

it('answers 403 for a patient of another clinic', function () {
    $this->actingAs($this->admin);

    Volt::test('pages.clinic.patient-accounts')->call('deactivate', $this->stranger->user_id)->assertForbidden();
    expect($this->stranger->user->fresh()->isDeactivated())->toBeFalse();
});

it('still never lets a clinic admin deactivate another admin or a therapist of another clinic', function () {
    $admin2 = makeUser(Role::ClinicAdmin, $this->clinic);
    $foreign = makeUser(Role::Therapist, $this->other);

    expect($this->admin->can('deactivate', $admin2))->toBeFalse()
        ->and($this->admin->can('deactivate', $foreign))->toBeFalse()
        ->and($this->admin->can('deactivate', $this->admin))->toBeFalse()
        ->and($this->ani->can('deactivate', $this->p1->user))->toBeFalse();
});

it('shows unfinished registrations to the clinic admin and resends verification', function () {
    $this->actingAs($this->admin);
    $user = makeUser(Role::Patient, $this->clinic, ['name' => 'Baru Daftar', 'email_verified_at' => null]);
    makePatient($user, complete: false);

    Volt::test('pages.clinic.patient-accounts')->assertSee('1 pasien belum selesai mendaftar')
        ->set('status', 'unfinished')->assertSee('Baru Daftar')->assertDontSee('Pasien Satu')
        ->call('resendVerification', $user->id);

    Notification::assertSentTo($user, VerifyEmail::class);
});

it('refuses validation errors from the actions class too', function () {
    Accounts::createClinic($this->owner, 'Klinik Sehat', 'X', 'x@x.id');
})->throws(ValidationException::class);
