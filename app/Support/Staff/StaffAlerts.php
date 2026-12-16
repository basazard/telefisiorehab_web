<?php

namespace App\Support\Staff;

use App\Enums\Role;
use App\Models\ConsultationRequest;
use App\Models\Patient;
use App\Models\RedFlagCheck;
use App\Models\User;
use App\Notifications\StaffReviewNotification;
use App\Support\SafeMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Staff email alerts (PRD 11 E8): when a patient is stopped by a red flag or asks for a consultation or referral, the
 * clinic's staff get "Ada pasien yang perlu ditinjau" with only a count of pending items: no patient name, no clinical
 * detail, not even the kind of item.
 *
 * Recipients: the clinic's active admins plus the assigned therapist, or every active therapist of the clinic when
 * nobody is assigned; the platform admins for a patient without a clinic. At most one email per recipient per
 * THROTTLE_MINUTES. Sent after the response (defer), through SafeMail: a mail failure never blocks the patient.
 */
class StaffAlerts
{
    public const THROTTLE_MINUTES = 30;   // DRAFT (PRD 11 D5)

    /** Container key that turns the emails off for the rest of this request or command (demo seeding). */
    public const MUTED = 'staff-alerts.muted';

    /** Called by the observers once the save is committed. */
    public static function patientNeedsReview(?int $patientId): void
    {
        if (! $patientId || self::muted()) {
            return;
        }

        defer(fn () => self::send($patientId));
    }

    /** Turns the emails off for the rest of this process (the demo seeders call it). */
    public static function mute(): void
    {
        app()->instance(self::MUTED, true);
    }

    public static function muted(): bool
    {
        return app()->bound(self::MUTED) && app(self::MUTED) === true;
    }

    /** @return array<int, string> user id => outcome (sent, throttled, failed), for tests */
    public static function send(int $patientId): array
    {
        $patient = Patient::withoutGlobalScopes()->find($patientId);
        if (! $patient) {
            return [];
        }

        $outcomes = [];
        foreach (self::recipients($patient) as $user) {
            if (! Cache::add('staff-alert:'.$user->id, true, now()->addMinutes(self::THROTTLE_MINUTES))) {
                $outcomes[$user->id] = 'throttled';

                continue;
            }

            $count = self::pendingCount($user);
            $outcomes[$user->id] = SafeMail::send(fn () => $user->notify(new StaffReviewNotification($count)), $user->id) ? 'sent' : 'failed';
        }

        return $outcomes;
    }

    /** @return Collection<int, User> */
    public static function recipients(Patient $patient): Collection
    {
        $active = fn () => User::query()->whereNull('deactivated_at');

        if (! $patient->clinic_id) {
            return $active()->where('role', Role::PlatformAdmin)->get();
        }

        $staff = $active()->where('clinic_id', $patient->clinic_id);
        $admins = (clone $staff)->where('role', Role::ClinicAdmin)->get();
        $assigned = $patient->therapist_id
            ? (clone $staff)->whereKey($patient->therapist_id)->whereIn('role', [Role::Therapist, Role::ClinicAdmin])->get()
            : collect();
        $therapists = $assigned->isNotEmpty() ? $assigned : (clone $staff)->where('role', Role::Therapist)->get();

        return $admins->concat($therapists)->unique('id')->values();
    }

    /** Open red-flag stops plus open consultation requests this user can see. */
    public static function pendingCount(User $user): int
    {
        $locks = RedFlagCheck::withoutGlobalScopes()->whereNotNull('stopped_at')->whereNull('unlocked_at');
        $requests = ConsultationRequest::withoutGlobalScopes()->where('status', 'open');

        if ($user->role !== Role::PlatformAdmin) {
            $locks->where('clinic_id', $user->clinic_id);
            $requests->where('clinic_id', $user->clinic_id);
        }

        return $locks->count() + $requests->count();
    }
}
