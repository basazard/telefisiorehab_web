<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Accounts (PRD 09 S4.3, D6; PRD 12).
 * A clinic admin manages therapists and patients of the own clinic, never another admin, never themselves.
 * A platform admin manages every account except their own.
 */
class UserPolicy
{
    public function deactivate(User $user, User $target): bool
    {
        return $this->manages($user, $target) && ! $target->isDeactivated();
    }

    public function reactivate(User $user, User $target): bool
    {
        return $this->manages($user, $target) && $target->isDeactivated();
    }

    /** A new set-password email: staff accounts only (patients use "lupa kata sandi"), platform admin only. */
    public function sendSetPasswordLink(User $user, User $target): bool
    {
        return $user->role === Role::PlatformAdmin
            && $user->id !== $target->id
            && $target->role !== Role::Patient
            && ! $target->isDeactivated();
    }

    /** Resend the verification email to an account that has not confirmed its address yet. */
    public function resendVerification(User $user, User $target): bool
    {
        return $this->manages($user, $target)
            && ! $target->hasVerifiedEmail()
            && ! $target->isDeactivated();
    }

    private function manages(User $user, User $target): bool
    {
        if ($user->id === $target->id) {
            return false;
        }

        if ($user->role === Role::PlatformAdmin) {
            return true;
        }

        return $user->role === Role::ClinicAdmin
            && $user->clinic_id !== null
            && in_array($target->role, [Role::Therapist, Role::Patient], true)
            && (int) $user->clinic_id === (int) $target->clinic_id;
    }
}
