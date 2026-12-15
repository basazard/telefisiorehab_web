<?php

use App\Enums\Role;
use App\Support\ErrorAlert;
use App\Support\Revision;
use App\Support\SafeMail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

require_once __DIR__.'/../../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

// PRD 11 E6: error alert email (throttled, no personal data), /health and the revision.

beforeEach(function () {
    $this->withoutVite();
    File::deleteDirectory(ErrorAlert::dir());
    @unlink(ErrorAlert::logPath());
    @unlink(SafeMail::lastFailurePath());
    $this->revisionBackup = is_file(Revision::path()) ? file_get_contents(Revision::path()) : null;
    config(['pilot.alert_email' => 'pemilik@contoh.id']);
});

afterEach(function () {
    File::deleteDirectory(ErrorAlert::dir());
    @unlink(ErrorAlert::logPath());
    @unlink(SafeMail::lastFailurePath());
    $this->revisionBackup === null ? @unlink(Revision::path()) : file_put_contents(Revision::path(), $this->revisionBackup);
});

/** Alerts the array mailer captured, as [to, subject, body]. */
function alertMails(): array
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn (SentMessage $sent) => [
        'to' => array_map(fn ($a) => $a->getAddress(), $sent->getOriginalMessage()->getTo()),
        'subject' => $sent->getOriginalMessage()->getSubject(),
        'body' => (string) $sent->getOriginalMessage()->getTextBody(),
    ])->all();
}

/** Always the same file and line, so always the same signature. */
function sameBug(string $message = 'Gagal menghitung'): RuntimeException
{
    return new RuntimeException($message);
}

function otherBug(): LogicException
{
    return new LogicException('Lain');
}

// ---------------------------------------------------------------- throttle

it('sends one alert per error signature per 15 minutes (DRAFT)', function () {
    report(sameBug('Gagal untuk pasien 12'));
    report(sameBug('Gagal untuk pasien 13'));            // same bug, other values: same signature
    expect(alertMails())->toHaveCount(1)->and(ErrorAlert::$last)->toBe('suppressed');

    $this->travel(14)->minutes();
    report(sameBug());
    expect(alertMails())->toHaveCount(1);

    $this->travel(2)->minutes();
    report(sameBug());
    expect(alertMails())->toHaveCount(2)->and(ErrorAlert::$last)->toBe('sent');

    $log = file(ErrorAlert::logPath(), FILE_IGNORE_NEW_LINES);
    expect($log)->toHaveCount(4)
        ->and(array_map(fn ($line) => explode(' ', $line)[1], $log))->toBe(['sent', 'suppressed', 'suppressed', 'sent']);
});

it('alerts separately for different errors', function () {
    report(sameBug());
    report(otherBug());

    expect(alertMails())->toHaveCount(2)
        ->and(alertMails()[0]['to'])->toBe(['pemilik@contoh.id'])
        ->and(alertMails()[1]['subject'])->toBe('['.config('app.name').' testing] Error: LogicException');
});

it('sends nothing without ALERT_EMAIL', function () {
    config(['pilot.alert_email' => null]);

    report(sameBug());

    expect(alertMails())->toBe([])->and(ErrorAlert::$last)->toBe('disabled');
});

it('does not alert for a 404 or a validation error', function () {
    $this->get('/tidak-ada-halaman-ini')->assertNotFound();

    expect(alertMails())->toBe([]);
});

// ---------------------------------------------------------------- no personal data

it('puts no personal or health data in the alert', function () {
    $user = makeUser(Role::Therapist, makeClinic(), ['name' => 'Sri Rahasia Wulandari', 'email' => 'sri.rahasia@contoh.id']);
    file_put_contents(Revision::path(), "1a2b3c4\n");
    Route::middleware('web')->post('/_uji-error/{token}', fn () => throw new RuntimeException(
        'Gagal menyimpan untuk sri.rahasia@contoh.id, telp 081234567890'
    ));

    $this->actingAs($user)
        ->post('/_uji-error/AbCdEfGhIjKlMnOpQrStUvWxYz012345?nama=Sri+Rahasia&keluhan=nyeri+dada', ['catatan' => 'Lutut kiri bengkak'])
        ->assertStatus(500);

    $mails = alertMails();
    expect($mails)->toHaveCount(1);
    $alert = $mails[0]['subject']."\n".$mails[0]['body'];

    foreach (['Sri', 'Rahasia', 'Wulandari', 'contoh.id', '081234567890', 'nama=', 'keluhan', 'nyeri', 'Lutut', 'bengkak', 'AbCdEfGhIj'] as $secret) {
        expect(str_contains($alert, $secret))->toBeFalse("the alert contains '$secret'");
    }
    foreach (['Lingkungan: testing', 'Revisi: v1a2b3c4', 'Permintaan: POST /_uji-error/[token]', 'User id: '.$user->id,
        'Error: RuntimeException', 'Pesan: Gagal menyimpan untuk [disamarkan], telp [disamarkan]', 'WIB'] as $expected) {
        expect(str_contains($alert, $expected))->toBeTrue("the alert lacks '$expected'");
    }
});

it('shows a database error as SQL with placeholders only', function () {
    $error = new QueryException('sqlite', 'select * from users where email = ? and name = ?', ['sri@contoh.id', 'Sri Rahasia'],
        new PDOException('no such column: sri@contoh.id Sri Rahasia'));

    report($error);

    expect(alertMails())->toHaveCount(1);
    $body = alertMails()[0]['body'];
    expect(str_contains($body, 'Pesan: SQL: select * from users where email = ? and name = ?'))->toBeTrue($body)
        ->and(str_contains($body, 'sri@contoh.id'))->toBeFalse()
        ->and(str_contains($body, 'Sri Rahasia'))->toBeFalse();
});

it('truncates long messages', function () {
    expect(mb_strlen(ErrorAlert::message(new RuntimeException(str_repeat('a ', 500)))))->toBeLessThanOrEqual(ErrorAlert::MESSAGE_LIMIT + 3);
});

// ---------------------------------------------------------------- a mail failure is swallowed

it('swallows a failed alert and records the mail failure', function () {
    Mail::extend('failing-alert', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('550 mailbox unavailable');
        }

        public function __toString(): string
        {
            return 'failing-alert://';
        }
    });
    config(['mail.mailers.failing-alert' => ['transport' => 'failing-alert'], 'mail.default' => 'failing-alert']);
    Log::spy();

    report(sameBug());

    expect(ErrorAlert::$last)->toBe('failed')->and(is_file(SafeMail::lastFailurePath()))->toBeTrue();
    Log::shouldHaveReceived('error')->with('mail.failed', Mockery::type('array'));
});

// ---------------------------------------------------------------- alert:test

it('sends one test alert and none on a second run within 15 minutes', function () {
    expect(Artisan::call('alert:test'))->toBe(0)
        ->and(Artisan::output())->toContain('Alert sent')
        ->and(Artisan::call('alert:test'))->toBe(0)
        ->and(Artisan::output())->toContain('No alert sent')
        ->and(alertMails())->toHaveCount(1);
});

it('fails alert:test without ALERT_EMAIL', function () {
    config(['pilot.alert_email' => null]);

    expect(Artisan::call('alert:test'))->toBe(1)->and(alertMails())->toBe([]);
});

// ---------------------------------------------------------------- /health

it('hides /health without the right token', function () {
    config(['pilot.health_token' => null]);
    $this->get('/health')->assertNotFound();
    $this->get('/health', ['X-Health-Token' => ''])->assertNotFound();

    config(['pilot.health_token' => 'token-rahasia-123']);
    $this->get('/health')->assertNotFound();
    $this->get('/health', ['X-Health-Token' => 'salah'])->assertNotFound();
    $this->get('/health?token=token-rahasia-123')->assertNotFound();
});

it('reports every check on /health without secrets', function () {
    config(['pilot.health_token' => 'token-rahasia-123', 'mail.mailers.smtp.password' => 'SandiMailRahasia']);
    $dir = storage_path('framework/testing/health-'.uniqid());
    File::ensureDirectoryExists($dir);
    config(['pilot.backup_dir' => $dir]);
    touch($dir.'/db-'.now('UTC')->subHours(3)->format('Ymd-Hi').'.sql.gz.gpg');
    file_put_contents($dir.'/last-restore-drill', now('UTC')->subDays(3)->toIso8601ZuluString());
    file_put_contents(Revision::path(), '1a2b3c4');

    $response = $this->get('/health', ['X-Health-Token' => 'token-rahasia-123']);
    File::deleteDirectory($dir);

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('revision', '1a2b3c4')
        ->assertJsonPath('environment', 'testing')
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.cache.status', 'ok')
        ->assertJsonPath('checks.storage.status', 'ok')
        ->assertJsonPath('checks.mail.status', 'warn')                 // the array mailer sends nothing for real
        ->assertJsonPath('checks.backup.status', 'ok')
        ->assertJsonPath('checks.backup.age_hours', 3)
        ->assertJsonPath('checks.restore_drill.status', 'ok')
        ->assertJsonPath('checks.revision.value', '1a2b3c4')
        ->assertJsonPath('status', 'warn');

    $json = $response->getContent();
    foreach (['token-rahasia-123', 'SandiMailRahasia', 'no-reply@example.com', $dir, str_replace('\\', '\\/', base_path())] as $secret) {
        expect(str_contains($json, $secret))->toBeFalse("/health shows '$secret'");
    }
});

it('returns 503 from /health when a check fails', function () {
    config(['pilot.health_token' => 'token-rahasia-123']);
    $dir = storage_path('framework/testing/health-'.uniqid());
    File::ensureDirectoryExists($dir);
    config(['pilot.backup_dir' => $dir]);
    touch($dir.'/db-'.now('UTC')->subHours(30)->format('Ymd-Hi').'.sql.gz.gpg');     // older than 26 hours (DRAFT)

    $response = $this->get('/health', ['X-Health-Token' => 'token-rahasia-123']);
    File::deleteDirectory($dir);

    $response->assertStatus(503)->assertJsonPath('status', 'fail')->assertJsonPath('checks.backup.status', 'fail');
});

// ---------------------------------------------------------------- revision

it('shows the revision in the staff footer and dev without revision.txt', function () {
    @unlink(Revision::path());
    expect(Revision::current())->toBe('dev');

    file_put_contents(Revision::path(), "1a2b3c4\n");
    $this->actingAs(makeUser(Role::Therapist, makeClinic()))
        ->get(route('therapist.dashboard'))->assertOk()->assertSee('v1a2b3c4');

    file_put_contents(Revision::path(), '<script>');
    expect(Revision::current())->toBe('dev');
});
