<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Clinic;
use App\Models\User;
use App\Support\Staff\TeamActions;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Account management for the platform admin and the clinic admin (PRD 12). Every action is authorised through
 * UserPolicy / ClinicPolicy and writes one log line `account.<action>` with ids only (no names, no emails).
 */
class Accounts
{
    /**
     * A new clinic with its first clinic admin, who gets a set-password email (never shown).
     *
     * @return array{clinic: Clinic, admin: User, mailed: bool}
     */
    public static function createClinic(User $by, string $clinicName, string $adminName, string $adminEmail): array
    {
        Gate::forUser($by)->authorize('create', Clinic::class);

        $clinicName = trim($clinicName);
        if (Clinic::query()->where('name', $clinicName)->exists()) {
            throw ValidationException::withMessages(['clinicName' => 'Klinik dengan nama ini sudah ada. Tambahkan admin dari daftar klinik.']);
        }
        self::ensureEmailFree($adminEmail, 'adminEmail');

        [$clinic, $admin] = DB::transaction(function () use ($clinicName, $adminName, $adminEmail) {
            $clinic = FirstAccounts::clinic($clinicName)['clinic'];

            return [$clinic, self::newAccount($adminName, $adminEmail, Role::ClinicAdmin, $clinic, 'adminEmail')];
        });

        self::log('clinic_created', $by, clinic: $clinic);
        $mailed = FirstAccounts::sendSetPasswordLink($admin, $clinic);

        return ['clinic' => $clinic, 'admin' => $admin, 'mailed' => $mailed];
    }

    /** @return array{admin: User, mailed: bool} */
    public static function addClinicAdmin(User $by, Clinic $clinic, string $name, string $email): array
    {
        Gate::forUser($by)->authorize('administer', $clinic);
        self::ensureEmailFree($email, 'adminEmail');

        $admin = self::newAccount($name, $email, Role::ClinicAdmin, $clinic, 'adminEmail');

        self::log('clinic_admin_added', $by, $admin, $clinic);

        return ['admin' => $admin, 'mailed' => FirstAccounts::sendSetPasswordLink($admin, $clinic)];
    }

    /** Inactive: the join code stops working and every account of the clinic is locked out (User::lockOutReason). */
    public static function setClinicActive(User $by, Clinic $clinic, bool $active): void
    {
        Gate::forUser($by)->authorize('administer', $clinic);

        $clinic->forceFill(['status' => $active ? Clinic::ACTIVE : Clinic::INACTIVE])->save();
        self::log($active ? 'clinic_reactivated' : 'clinic_deactivated', $by, clinic: $clinic);
    }

    /** Locks the account out. A therapist's (or admin's) patients are released first. Returns how many. */
    public static function deactivate(User $by, User $target): int
    {
        $released = TeamActions::deactivate($by, $target, null);     // authorises 'deactivate'
        self::log('deactivated', $by, $target);

        return $released;
    }

    public static function reactivate(User $by, User $target): void
    {
        TeamActions::reactivate($by, $target);                       // authorises 'reactivate'
        self::log('reactivated', $by, $target);
    }

    /** A new set-password email for a staff account. False when the mail failed (logged as mail.failed). */
    public static function sendSetPasswordLink(User $by, User $target): bool
    {
        Gate::forUser($by)->authorize('sendSetPasswordLink', $target);
        self::log('set_password_sent', $by, $target);

        return FirstAccounts::sendSetPasswordLink($target, $target->clinic);
    }

    /**
     * Resends the verification email. Returns null when sent, otherwise the Indonesian message to show
     * (throttled per target user, or the mail failed).
     */
    public static function resendVerification(User $by, User $target): ?string
    {
        Gate::forUser($by)->authorize('resendVerification', $target);

        if ($message = Throttle::hit('verification_resend', $target->id)) {
            return $message;
        }

        self::log('verification_resent', $by, $target);

        return SafeMail::send(fn () => $target->notify(new VerifyEmail), $target->id)
            ? null
            : 'Email gagal dikirim. Periksa pengaturan email server, lalu coba lagi.';
    }

    private static function ensureEmailFree(string $email, string $field): void
    {
        if (User::query()->where('email', Str::lower(trim($email)))->exists()) {
            throw ValidationException::withMessages([$field => 'Email ini sudah dipakai akun lain.']);
        }
    }

    private static function newAccount(string $name, string $email, Role $role, Clinic $clinic, string $field): User
    {
        if (trim($name) === '') {
            throw ValidationException::withMessages(['adminName' => 'Isi nama admin klinik.']);
        }

        try {
            return FirstAccounts::account($name, $email, $role, $clinic)['user'];
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    private static function log(string $action, User $by, ?User $target = null, ?Clinic $clinic = null): void
    {
        Log::info('account.'.$action, array_filter([
            'by' => $by->id,
            'user_id' => $target?->id,
            'clinic_id' => $clinic?->id,
        ], fn ($v) => $v !== null));
    }
}
