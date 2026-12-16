<?php

use App\Enums\Role;
use App\Models\ConsultationRequest;
use App\Models\Screening;
use App\Support\ErrorAlert;
use App\Support\PilotMetrics;
use App\Support\Staff\Attention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

require_once __DIR__.'/../../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

// PRD 11 E11: `php artisan pilot:metrics`, aggregate counts only.

beforeEach(function () {
    $this->alertsBackup = is_file(ErrorAlert::logPath()) ? file_get_contents(ErrorAlert::logPath()) : null;
    @unlink(ErrorAlert::logPath());

    $this->a = makeClinic('Klinik Sehat');
    $this->b = makeClinic('Klinik Bugar');

    // Klinik Sehat: 4 patients. Profile complete: 3. Screening finished: 3 (completed, stopped, and p3 stopped before).
    $this->p1 = makePatient(makeUser(Role::Patient, $this->a, ['name' => 'Sri Rahasia', 'email' => 'sri@contoh.id']));
    $this->p2 = makePatient(makeUser(Role::Patient, $this->a));
    $this->p3 = makePatient(makeUser(Role::Patient, $this->a));
    $this->p4 = makePatient(makeUser(Role::Patient, $this->a), complete: false);
    completedScreening($this->p1);
    lockPatient($this->p2);                                           // a stopped screening, still open
    makeScreening($this->p3);                                         // in progress: not finished

    // a stop 10 days ago that was unlocked: outside a 7-day period, not open
    $old = lockPatient($this->p3);
    $old->forceFill(['stopped_at' => now()->subDays(10), 'unlocked_at' => now()->subDays(9)])->save();

    // programs: one logged every day of the last week, one never logged
    programWithLogs($this->p1, 'self_management', 20, [1, 2, 3, 4, 5, 6, 7]);
    programWithLogs($this->p2, 'self_management', 20, []);

    // consultations: one new and handled, one new and open, one old and open
    $request = fn (array $a) => ConsultationRequest::forceCreate(array_merge(['clinic_id' => $this->a->id, 'patient_id' => $this->p1->id,
        'type' => 'referral', 'status' => 'open'], $a));
    $request(['status' => 'handled', 'handled_at' => now()]);
    $request(['type' => 'teleconsultation']);
    $request(['created_at' => now()->subDays(20)]);

    // Klinik Bugar: 1 patient, an open stop
    $this->q1 = makePatient(makeUser(Role::Patient, $this->b));
    lockPatient($this->q1);

    // an old patient: registered 30 days ago
    $this->p3->forceFill(['created_at' => now()->subDays(30)])->save();
});

afterEach(function () {
    $this->alertsBackup === null ? @unlink(ErrorAlert::logPath()) : file_put_contents(ErrorAlert::logPath(), $this->alertsBackup);
});

it('counts every figure for one clinic', function () {
    $m = PilotMetrics::collect(7, $this->a);
    $expectedAdherence = (int) round((
        Attention::adherence($this->p1->programs()->first(), $this->p1->exerciseLogs()->pluck('performed_at')->all())
        + Attention::adherence($this->p2->programs()->first(), [])
    ) / 2);

    expect($m)->toMatchArray([
        'clinic' => 'Klinik Sehat',
        'patients_total' => 4,
        'patients_new' => 3,
        'profile_completion_pct' => 75,
        'screening_completion_pct' => 75,
        'red_flag_stops' => 1,
        'red_flag_open' => 1,
        'adherence_7d_pct' => $expectedAdherence,
        'consultations_new' => 2,
        'consultations_new_handled' => 1,
        'consultations_open' => 2,
    ])->and($expectedAdherence)->toBeGreaterThan(0);
});

it('counts all clinics without a filter, and a longer period', function () {
    expect(PilotMetrics::collect(7))->toMatchArray(['clinic' => null, 'patients_total' => 5, 'red_flag_open' => 2])
        ->and(PilotMetrics::collect(30, $this->a))->toMatchArray(['patients_new' => 4, 'red_flag_stops' => 2, 'consultations_new' => 3]);
});

it('counts error alerts from alerts.log, per ISO week', function () {
    file_put_contents(ErrorAlert::logPath(), implode("\n", [
        now()->subDays(20)->utc()->format('Y-m-d\TH:i:s\Z').' sent aaaa RuntimeException',     // outside 7 days
        now()->subDays(3)->utc()->format('Y-m-d\TH:i:s\Z').' sent bbbb RuntimeException',
        now()->subDays(3)->utc()->format('Y-m-d\TH:i:s\Z').' suppressed bbbb RuntimeException',
        now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z').' failed cccc LogicException',
        'not a valid line',
    ])."\n");

    $m = PilotMetrics::collect(7);

    expect($m['alerts_sent'])->toBe(1)->and($m['alerts_suppressed'])->toBe(1)
        ->and($m['alerts_per_week'])->toBe([now()->subDays(3)->format('o-\WW') => 1]);
});

it('copes without alerts.log', function () {
    expect(PilotMetrics::collect(7))->toMatchArray(['alerts_sent' => 0, 'alerts_suppressed' => 0, 'alerts_per_week' => []]);
});

it('prints a table and JSON with the same numbers and no personal data', function () {
    expect(Artisan::call('pilot:metrics', ['--clinic' => $this->a->slug]))->toBe(0);
    $table = Artisan::output();
    expect(Artisan::call('pilot:metrics', ['--clinic' => $this->a->slug, '--json' => true]))->toBe(0);
    $json = json_decode(Artisan::output(), true);

    expect($table)->toContain('Klinik Sehat')->toContain('Pasien terdaftar (total)')->toContain('75 %')
        ->and($json['patients_total'])->toBe(4);

    foreach (['Sri', 'Rahasia', 'sri@contoh.id', '@'] as $secret) {
        expect(str_contains($table.json_encode($json), $secret))->toBeFalse("pilot:metrics shows '$secret'");
    }
});

it('refuses an unknown clinic and a bad period', function () {
    expect(Artisan::call('pilot:metrics', ['--clinic' => 'tidak-ada']))->toBe(1)
        ->and(Artisan::call('pilot:metrics', ['--days' => 0]))->toBe(1);
});

it('reads only: nothing changes in the database', function () {
    $before = [Screening::withoutGlobalScopes()->count(), ConsultationRequest::withoutGlobalScopes()->count()];

    Artisan::call('pilot:metrics', ['--json' => true]);

    expect([Screening::withoutGlobalScopes()->count(), ConsultationRequest::withoutGlobalScopes()->count()])->toBe($before);
});
