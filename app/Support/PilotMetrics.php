<?php

namespace App\Support;

use App\Models\Clinic;
use App\Models\ConsultationRequest;
use App\Models\Patient;
use App\Models\RedFlagCheck;
use App\Models\Screening;
use App\Support\Staff\Attention;
use Carbon\CarbonImmutable;

/**
 * Pilot metrics (PRD 11 E11), for `php artisan pilot:metrics`: aggregate counts only, never a name, email or id.
 * Small numbers are shown as they are (a pilot has 10 to 20 patients; the output goes to the owner and the clinic).
 * Queries run without a logged-in user, with an explicit clinic filter when one is asked for.
 */
class PilotMetrics
{
    /** @return array<string, mixed> */
    public static function collect(int $days = 7, ?Clinic $clinic = null): array
    {
        $since = now()->subDays($days);
        $scope = fn ($query) => $clinic ? $query->where('clinic_id', $clinic->id) : $query;

        $patients = $scope(Patient::withoutGlobalScopes());
        $total = (clone $patients)->count();
        $profiles = (clone $patients)->whereNotNull('profile_completed_at')->count();
        $screened = $scope(Screening::withoutGlobalScopes())->whereIn('status', ['completed', 'stopped'])->distinct()->count('patient_id');

        $stops = $scope(RedFlagCheck::withoutGlobalScopes())->whereNotNull('stopped_at');
        $requests = $scope(ConsultationRequest::withoutGlobalScopes());
        $newRequests = (clone $requests)->where('created_at', '>=', $since);

        return [
            'period_days' => $days,
            'clinic' => $clinic?->name,
            'patients_total' => $total,
            'patients_new' => (clone $patients)->where('created_at', '>=', $since)->count(),
            'profile_completion_pct' => self::pct($profiles, $total),
            'screening_completion_pct' => self::pct($screened, $total),
            'red_flag_stops' => (clone $stops)->where('stopped_at', '>=', $since)->count(),
            'red_flag_open' => (clone $stops)->whereNull('unlocked_at')->count(),
            'adherence_7d_pct' => self::adherence($clinic),
            'consultations_new' => (clone $newRequests)->count(),
            'consultations_new_handled' => (clone $newRequests)->where('status', 'handled')->count(),
            'consultations_open' => (clone $requests)->where('status', 'open')->count(),
            ...self::alerts($since),
        ];
    }

    /** Average 7-day adherence of the patients with a current program (the clinic dashboard rule), or null. */
    public static function adherence(?Clinic $clinic = null): ?int
    {
        $values = Patient::withoutGlobalScopes()
            ->when($clinic, fn ($q) => $q->where('clinic_id', $clinic->id))
            ->whereHas('programs', fn ($q) => $q->withoutGlobalScopes()->current())
            ->with([
                'programs' => fn ($q) => $q->withoutGlobalScopes()->current()->latest('id'),
                'exerciseLogs' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'patient_id', 'performed_at')
                    ->where('performed_at', '>=', today()->subDays(Attention::ADHERENCE_DAYS + 1)),
            ])
            ->get()
            ->map(fn (Patient $p) => Attention::adherence($p->programs->first(), $p->exerciseLogs->pluck('performed_at')->all()))
            ->filter(fn ($v) => $v !== null);

        return $values->isEmpty() ? null : (int) round($values->avg());
    }

    /**
     * Error alerts from storage/logs/alerts.log (E6) since $since, and the alerts sent per ISO week. App-wide, never
     * per clinic. @return array{alerts_sent: int, alerts_suppressed: int, alerts_per_week: array<string, int>}
     */
    public static function alerts(\DateTimeInterface $since): array
    {
        $sent = 0;
        $suppressed = 0;
        $weeks = [];
        $file = ErrorAlert::logPath();

        foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $parts = explode(' ', $line);
            try {
                $at = CarbonImmutable::parse($parts[0]);
            } catch (\Throwable) {
                continue;
            }
            if ($at->lt($since)) {
                continue;
            }
            if (($parts[1] ?? '') === 'sent') {
                $sent++;
                $week = $at->format('o-\WW');
                $weeks[$week] = ($weeks[$week] ?? 0) + 1;
            } elseif (($parts[1] ?? '') === 'suppressed') {
                $suppressed++;
            }
        }
        ksort($weeks);

        return ['alerts_sent' => $sent, 'alerts_suppressed' => $suppressed, 'alerts_per_week' => $weeks];
    }

    private static function pct(int $part, int $whole): ?int
    {
        return $whole === 0 ? null : (int) round($part * 100 / $whole);
    }
}
