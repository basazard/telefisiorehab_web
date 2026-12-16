<?php

use App\Enums\RiskTier;
use App\Enums\Role;
use App\Models\ConsultationRequest;
use App\Models\RedFlagCheck;
use App\Models\User;
use App\Notifications\StaffReviewNotification;
use App\Support\Onboarding\RedFlags;
use App\Support\Staff\StaffAlerts;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

require_once __DIR__.'/../../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

// PRD 11 E8: staff email alerts on a red-flag stop or a new consultation request. Who receives what, the 30-minute
// throttle (DRAFT), no patient name or clinical detail, and a mail failure never blocks the patient.

beforeEach(function () {
    $this->withoutVite();
    $this->withoutDefer();                  // run the after-response sending immediately

    $this->clinic = makeClinic('Klinik Pilot');
    $this->admin = makeUser(Role::ClinicAdmin, $this->clinic, ['email' => 'admin@klinik.id']);
    $this->ani = makeUser(Role::Therapist, $this->clinic, ['email' => 'ani@klinik.id']);
    $this->budi = makeUser(Role::Therapist, $this->clinic, ['email' => 'budi@klinik.id']);
    $this->platform = makeUser(Role::PlatformAdmin, attributes: ['email' => 'pemilik@contoh.id']);
    $this->other = makeUser(Role::ClinicAdmin, makeClinic('Klinik Lain'), ['email' => 'admin@klinik-lain.id']);

    $this->user = makeUser(Role::Patient, $this->clinic, ['name' => 'Sri Rahasia Wulandari', 'email' => 'sri@contoh.id']);
    $this->patient = makePatient($this->user, ['therapist_id' => $this->ani->id]);
});

/** Messages the array mailer captured: [to (one address), subject, text]. */
function staffMails(): array
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(function (SentMessage $sent) {
        $message = $sent->getOriginalMessage();

        return [
            'to' => $message->getTo()[0]->getAddress(),
            'subject' => $message->getSubject(),
            'body' => $message->getTextBody().' '.$message->getHtmlBody(),
        ];
    })->all();
}

function staffMailRecipients(): array
{
    $to = array_column(staffMails(), 'to');
    sort($to);

    return $to;
}

/** Walks the real screening page and answers "Ya" to $yes. */
function stopThroughScreening(array $yes = ['chest_pain'])
{
    $t = Volt::test('pages.patient.screening')->call('toggleComplaint', 'pain')->call('next')
        ->set('regions', ['Left Knee'])->call('next')
        ->call('setPain', 'Left Knee', 5)->call('setChoice', 'radiating', 'no')->call('setChoice', 'sleepDisturbance', 'no')
        ->set('char.onset', '2 minggu lalu')->call('setChoice', 'onsetType', 'gradual')->call('setChoice', 'dailyImpact', 'yes')
        ->call('next');
    foreach (RedFlags::keys() as $key) {
        $t->call('setRf', $key, in_array($key, $yes, true) ? 'yes' : 'no');
    }

    return $t->call('next');
}

// ---------------------------------------------------------------- who receives what

it('emails the clinic admin and the assigned therapist when a patient is stopped by a red flag', function () {
    $this->actingAs($this->user);

    stopThroughScreening()->assertRedirect(route('patient.red-flag.stop'));

    expect(staffMailRecipients())->toBe(['admin@klinik.id', 'ani@klinik.id']);
});

it('emails every therapist of the clinic when nobody is assigned', function () {
    $this->patient->forceFill(['therapist_id' => null])->save();

    lockPatient($this->patient);

    expect(staffMailRecipients())->toBe(['admin@klinik.id', 'ani@klinik.id', 'budi@klinik.id']);
});

it('emails the platform admins for a patient without a clinic', function () {
    $user = makeUser(Role::Patient);
    $patient = makePatient($user);

    lockPatient($patient);

    expect(staffMailRecipients())->toBe(['pemilik@contoh.id']);
});

it('never emails deactivated staff or staff of another clinic', function () {
    $this->ani->forceFill(['deactivated_at' => now()])->save();        // assigned but deactivated: all active therapists

    lockPatient($this->patient);

    expect(staffMailRecipients())->toBe(['admin@klinik.id', 'budi@klinik.id']);
});

it('emails each person once, also with two roles', function () {
    $this->patient->forceFill(['therapist_id' => $this->admin->id])->save();     // the clinic admin is the therapist

    lockPatient($this->patient);

    expect(staffMailRecipients())->toBe(['admin@klinik.id']);
});

// ---------------------------------------------------------------- the triggers

it('emails on an emergency escalation', function () {
    $assessment = stratified(RiskTier::Moderate);

    $assessment->escalate(['spo2_low']);

    expect(staffMails())->toHaveCount(2)
        ->and(RedFlagCheck::sole()->isLocked())->toBeTrue();
});

it('emails on a consultation request from the intervention page, not on a duplicate', function () {
    $this->actingAs($this->user);
    stratified(RiskTier::High);

    Volt::test('pages.patient.intervention')->call('requestConsultation', 'referral')->call('requestConsultation', 'referral');

    expect(ConsultationRequest::count())->toBe(1)
        ->and(staffMails())->toHaveCount(2);
});

it('does not email on a re-save, an unlock or a cleared screening', function () {
    $check = lockPatient($this->patient);
    expect(staffMails())->toHaveCount(2);
    $this->travel(31)->minutes();

    $check->update(['answers' => ['chest_pain' => 'yes', 'fainting' => 'no']]);
    $check->update(['unlocked_at' => now(), 'unlocked_by' => $this->ani->id, 'unlock_note' => 'Sudah diperiksa']);
    RedFlagCheck::forceCreate(['clinic_id' => $this->clinic->id, 'screening_id' => makeScreening($this->patient)->id,
        'patient_id' => $this->patient->id, 'answers' => [], 'flagged' => [], 'cleared' => true, 'stopped_at' => null]);
    ConsultationRequest::forceCreate(['clinic_id' => $this->clinic->id, 'patient_id' => $this->patient->id, 'type' => 'referral', 'status' => 'handled']);

    expect(staffMails())->toHaveCount(2);
});

// ---------------------------------------------------------------- throttle

it('sends at most one email per recipient per 30 minutes (DRAFT)', function () {
    lockPatient($this->patient);
    $this->patient->requestConsultation('teleconsultation', null);
    expect(staffMails())->toHaveCount(2);

    $this->travel(29)->minutes();
    $this->patient->requestConsultation('referral', null);
    expect(staffMails())->toHaveCount(2);

    $this->travel(2)->minutes();
    lockPatient($this->patient);
    expect(staffMails())->toHaveCount(4);
});

it('throttles each recipient separately', function () {
    $this->patient->forceFill(['therapist_id' => null])->save();
    $second = makePatient(makeUser(Role::Patient, $this->clinic), ['therapist_id' => $this->budi->id]);

    lockPatient($second);                                   // admin + budi
    lockPatient($this->patient);                            // admin and budi throttled, ani still gets one

    expect(staffMailRecipients())->toBe(['admin@klinik.id', 'ani@klinik.id', 'budi@klinik.id']);
});

// ---------------------------------------------------------------- content

it('puts no patient name or clinical detail in the email, only a count and a login link', function () {
    $this->actingAs($this->user);
    lockPatient(makePatient(makeUser(Role::Patient, $this->clinic)), ['fainting']);      // already pending, mail throttled below
    $this->travel(31)->minutes();
    makePatient(makeUser(Role::Patient, $this->clinic))->requestConsultation('referral', null, 'Nyeri lutut kiri');
    $this->travel(31)->minutes();

    stopThroughScreening(['chest_pain']);

    $mail = collect(staffMails())->last();
    $text = $mail['subject'].' '.$mail['body'];
    expect($mail['subject'])->toBe('Ada pasien yang perlu ditinjau')
        ->and(str_contains($text, 'Ada 3 hal yang menunggu ditinjau'))->toBeTrue($text)
        ->and(str_contains($text, route('dashboard')))->toBeTrue();

    foreach (['Sri', 'Rahasia', 'Wulandari', 'sri@contoh.id', 'Nyeri', 'nyeri dada', 'Lutut', 'lutut', 'red flag', 'Red flag',
        'rujukan', 'konsultasi', 'Risiko', 'Pingsan', 'Knee'] as $secret) {
        expect(str_contains($text, $secret))->toBeFalse("the staff email contains '$secret'");
    }
});

it('counts only the pending items of the recipient\'s own clinic', function () {
    lockPatient($this->patient);
    lockPatient(makePatient(makeUser(Role::Patient, $this->other->clinic)));
    ConsultationRequest::forceCreate(['clinic_id' => $this->clinic->id, 'patient_id' => $this->patient->id, 'type' => 'referral', 'status' => 'handled']);

    expect(StaffAlerts::pendingCount($this->admin))->toBe(1)
        ->and(StaffAlerts::pendingCount($this->other))->toBe(1)
        ->and(StaffAlerts::pendingCount($this->platform))->toBe(2);
});

// ---------------------------------------------------------------- failures and demo data

it('still stops the patient when the mail server fails', function () {
    Mail::extend('failing-staff', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('550 mailbox unavailable');
        }

        public function __toString(): string
        {
            return 'failing-staff://';
        }
    });
    config(['mail.mailers.failing-staff' => ['transport' => 'failing-staff'], 'mail.default' => 'failing-staff']);
    Log::spy();
    $this->actingAs($this->user);

    stopThroughScreening()->assertHasNoErrors()->assertRedirect(route('patient.red-flag.stop'));

    expect($this->patient->fresh()->isRedFlagLocked())->toBeTrue();
    Log::shouldHaveReceived('error')->twice()->with('mail.failed', Mockery::type('array'));
});

it('sends nothing while the demo data is seeded', function () {
    $this->seed(DemoSeeder::class);

    expect(RedFlagCheck::whereNotNull('stopped_at')->count())->toBeGreaterThan(0)
        ->and(ConsultationRequest::count())->toBeGreaterThan(0)
        ->and(staffMails())->toBe([]);
});

it('sends the notification only by mail, never queued', function () {
    $notification = new StaffReviewNotification(2);

    expect($notification->via(new User))->toBe(['mail'])
        ->and($notification)->not->toBeInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class);
});
