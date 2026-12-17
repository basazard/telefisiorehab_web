<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Clinic;
use App\Models\User;

/** The clinic pages (PRD 09 S4) for a clinic admin of that clinic; the platform admin's clinic list (PRD 12). */
class ClinicPolicy
{
    /** Clinic dashboard, team list and patient accounts. */
    public function manage(User $user, Clinic $clinic): bool
    {
        return $user->role === Role::ClinicAdmin && (int) $user->clinic_id === (int) $clinic->id;
    }

    /** Make a new clinic code for patients; the old one stops working (PRD 11 E3). */
    public function regenerateCode(User $user, Clinic $clinic): bool
    {
        return $this->manage($user, $clinic);
    }

    /** Invite a new therapist to the clinic. */
    public function invite(User $user, Clinic $clinic): bool
    {
        return $this->manage($user, $clinic);
    }

    /** The platform admin's clinic list: create clinics. */
    public function create(User $user): bool
    {
        return $user->role === Role::PlatformAdmin;
    }

    /** Add a clinic admin, deactivate or reactivate a clinic. */
    public function administer(User $user, Clinic $clinic): bool
    {
        return $user->role === Role::PlatformAdmin;
    }
}
