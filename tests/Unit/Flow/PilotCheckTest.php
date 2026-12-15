<?php

use App\Console\Commands\MailTest;
use App\Enums\Role;
use App\Support\PilotCheck;
use App\Support\Revision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

require_once __DIR__.'/../../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

// PRD 11 E10: the go-live gate `php artisan pilot:check`, and its use in scripts/deploy.sh.

beforeEach(function () {
    $this->withoutVite();
    $this->dir = storage_path('framework/testing/pilot-check-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    $this->stateBackup = [];
    foreach ([Revision::path(), MailTest::path()] as $file) {
        $this->stateBackup[$file] = is_file($file) ? file_get_contents($file) : null;
    }

    // a site that is ready for go-live; each test breaks one thing
    app()->detectEnvironment(fn () => 'production');
    config([
        'app.debug' => false, 'app.url' => 'https://telefisiorehab.test', 'app.timezone' => 'Asia/Jakarta',
        'mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.hostinger.com', 'mail.mailers.smtp.username' => 'no-reply@contoh.id',
        'mail.mailers.smtp.password' => 'SandiMailRahasia', 'mail.from.address' => 'no-reply@contoh.id', 'mail.always_to' => null,
        'pilot.backup_dir' => $this->dir, 'pilot.registration_mode' => 'clinic_code',
        'pilot.health_token' => 'token-rahasia-123', 'pilot.alert_email' => 'pemilik@contoh.id', 'pilot.support_email' => 'bantuan@contoh.id',
        'clinical.signoff_required' => true,
        'legal.placeholder_marker' => 'PENANDA-YANG-TIDAK-ADA-DI-TEKS', 'legal.consent_version' => '2026.1',
        'queue.default' => 'sync', 'logging.default' => 'single', 'logging.channels.single.level' => 'warning',
    ]);
    touch($this->dir.'/db-'.now('UTC')->subHours(5)->format('Ymd-Hi').'.sql.gz.gpg');
    file_put_contents($this->dir.'/last-restore-drill', now('UTC')->subDays(10)->toIso8601ZuluString());
    file_put_contents(MailTest::path(), now()->subDays(2)->toIso8601String());
    file_put_contents(Revision::path(), '1a2b3c4');
    $clinic = makeClinic('Klinik Pilot');
    makeUser(Role::PlatformAdmin, attributes: ['email' => 'pemilik@contoh.id']);
    makeUser(Role::ClinicAdmin, $clinic, ['email' => 'admin@klinikpilot.id']);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
    foreach ($this->stateBackup as $file => $content) {
        $content === null ? @unlink($file) : file_put_contents($file, $content);
    }
});

/** status per check label */
function pilotStatuses(): array
{
    return array_column(PilotCheck::run(), 'status', 'check');
}

it('passes a site that is ready for go-live', function () {
    $failing = array_filter(PilotCheck::run(), fn ($r) => $r['status'] !== PilotCheck::PASS);

    expect($failing)->toBe([])
        ->and(Artisan::call('pilot:check'))->toBe(0)
        ->and(Artisan::output())->toContain('Ready: 22 PASS, 0 WARN, 0 FAIL (production)');
});

it('fails the go-live on each blocking problem', function (string $check, Closure $break) {
    $break->call($this);

    expect(pilotStatuses()[$check])->toBe(PilotCheck::FAIL)
        ->and(Artisan::call('pilot:check'))->toBe(1)
        ->and(Artisan::output())->toContain('NOT READY FOR GO-LIVE');
})->with([
    'not production' => ['APP_ENV', fn () => app()->detectEnvironment(fn () => 'local')],
    'debug on' => ['APP_DEBUG', fn () => config(['app.debug' => true])],
    'http' => ['APP_URL https', fn () => config(['app.url' => 'http://telefisiorehab.test'])],
    'timezone' => ['Timezone', fn () => config(['app.timezone' => 'UTC'])],
    'log mailer' => ['Mail settings', fn () => config(['mail.default' => 'log'])],
    'no from address' => ['Mail settings', fn () => config(['mail.from.address' => null])],
    'no smtp host' => ['Mail settings', fn () => config(['mail.mailers.smtp.host' => null])],
    'no mail:test' => ['mail:test', fn () => unlink(MailTest::path())],
    'old mail:test' => ['mail:test', fn () => file_put_contents(MailTest::path(), now()->subDays(8)->toIso8601String())],
    'MAIL_ALWAYS_TO in production' => ['MAIL_ALWAYS_TO', fn () => config(['mail.always_to' => 'pemilik@contoh.id'])],
    'no backup' => ['Backup', fn () => array_map('unlink', glob($this->dir.'/db-*'))],
    'old backup' => ['Backup', fn () => array_map('unlink', glob($this->dir.'/db-*'))
        && touch($this->dir.'/db-'.now('UTC')->subHours(27)->format('Ymd-Hi').'.sql.gz.gpg')],
    'no drill' => ['Restore drill', fn () => unlink($this->dir.'/last-restore-drill')],
    'old drill' => ['Restore drill', fn () => file_put_contents($this->dir.'/last-restore-drill', now('UTC')->subDays(36)->toIso8601ZuluString())],
    'sign-off off' => ['Clinical sign-off', fn () => config(['clinical.signoff_required' => false])],
    'legal placeholder' => ['Legal texts', fn () => config(['legal.placeholder_marker' => 'TEKS SEMENTARA: belum ditinjau pengacara'])],
    'demo account' => ['Demo accounts', fn () => makeUser(attributes: ['email' => 'pasien01.a@demo.test'])],
    'test account' => ['Demo accounts', fn () => makeUser(attributes: ['email' => 'test@example.com'])],
    'demo clinic' => ['Demo accounts', fn () => makeClinic('Klinik Sehat Jakarta')->forceFill(['slug' => 'klinik-sehat-jakarta'])->save()],
    'open registration' => ['REGISTRATION_MODE', fn () => config(['pilot.registration_mode' => 'open'])],
    'no platform admin' => ['Admins', fn () => \App\Models\User::where('role', Role::PlatformAdmin)->update(['deactivated_at' => now()])],
    'no clinic admin' => ['Admins', fn () => \App\Models\User::where('role', Role::ClinicAdmin)->delete()],
    'no revision' => ['Revision', fn () => unlink(Revision::path())],
    'no health token' => ['HEALTH_TOKEN', fn () => config(['pilot.health_token' => null])],
    'no alert email' => ['ALERT_EMAIL', fn () => config(['pilot.alert_email' => null])],
]);

it('only warns about the extras', function (string $check, Closure $break) {
    $break();

    expect(pilotStatuses()[$check])->toBe(PilotCheck::WARN)
        ->and(Artisan::call('pilot:check'))->toBe(0);
})->with([
    'no support email' => ['SUPPORT_EMAIL', fn () => config(['pilot.support_email' => null])],
    'queue' => ['Queue', fn () => config(['queue.default' => 'database'])],
    'debug log' => ['LOG_LEVEL', fn () => config(['logging.channels.single.level' => 'debug'])],
    'draft consent' => ['Consent version', fn () => config(['legal.consent_version' => '2026.1-draft'])],
]);

it('reads the licence table and accepts a switched-off instrument', function () {
    expect(PilotCheck::licenceStatuses())->toBe(['ODI' => 'granted', 'SPADI' => 'granted', 'Borg CR10' => 'granted']);

    $file = $this->dir.'/licences.md';
    file_put_contents($file, "| Instrumen | Dipakai untuk | Status | Pemegang |\n| --- | --- | --- | --- |\n"
        ."| ODI | Punggung | granted | x |\n| SPADI | Bahu | requested | x |\n| Borg CR10 | Sesak | refused | x |\n");
    config(['pilot.licence_file' => $file]);
    expect(pilotStatuses()['Instrument licences'])->toBe(PilotCheck::FAIL);

    config(['clinical.instruments.spadi.enabled' => false, 'clinical.instruments.borg.enabled' => false]);
    expect(pilotStatuses()['Instrument licences'])->toBe(PilotCheck::PASS);
});

it('rehearses on staging: checks about real patients only warn', function () {
    app()->detectEnvironment(fn () => 'staging');
    config(['legal.placeholder_marker' => 'TEKS SEMENTARA: belum ditinjau pengacara', 'pilot.registration_mode' => 'open', 'mail.always_to' => 'pemilik@contoh.id']);
    makeUser(attributes: ['email' => 'ani.a@demo.test']);

    $statuses = pilotStatuses();
    expect($statuses['APP_ENV'])->toBe(PilotCheck::WARN)
        ->and($statuses['Legal texts'])->toBe(PilotCheck::WARN)
        ->and($statuses['Demo accounts'])->toBe(PilotCheck::WARN)
        ->and($statuses['REGISTRATION_MODE'])->toBe(PilotCheck::WARN)
        ->and($statuses['MAIL_ALWAYS_TO'])->toBe(PilotCheck::PASS)                // staging must redirect
        ->and(Artisan::call('pilot:check'))->toBe(0);

    config(['mail.always_to' => null]);
    expect(pilotStatuses()['MAIL_ALWAYS_TO'])->toBe(PilotCheck::WARN);

    config(['app.debug' => true]);                                                  // everything else still fails
    expect(pilotStatuses()['APP_DEBUG'])->toBe(PilotCheck::FAIL);
});

it('prints no secrets or personal data', function () {
    config(['app.debug' => true, 'pilot.alert_email' => null]);

    Artisan::call('pilot:check');
    $output = Artisan::output();

    foreach (['token-rahasia-123', 'SandiMailRahasia', 'pemilik@contoh.id', 'admin@klinikpilot.id', 'no-reply@contoh.id', $this->dir] as $secret) {
        expect(str_contains($output, $secret))->toBeFalse("pilot:check prints '$secret'");
    }
});

it('reports a broken check as FAIL instead of crashing', function () {
    DB::statement('ALTER TABLE clinics RENAME TO clinics_weg');

    expect(pilotStatuses()['Demo accounts'])->toBe(PilotCheck::FAIL);
});

// ---------------------------------------------------------------- deploy.sh and NOINDEX

it('runs pilot:check in deploy.sh whenever PILOT_MODE=true, with the override for staging only', function () {
    $deploy = file_get_contents(base_path('scripts/deploy.sh'));

    expect($deploy)->toContain("if grep -q '^PILOT_MODE=true' .env; then")
        ->toContain('for state in revision.txt last-mail-test last-mail-failure; do')
        ->toContain('log_override "ALLOW_PILOT_FAIL"')
        ->toContain('[ "$ENVIRONMENT" = staging ] && [ "${ALLOW_PILOT_FAIL:-0}" = 1 ]')
        ->toContain('ALLOW_PILOT_FAIL is not allowed in production');

    // the production refusal comes before anything is checked or changed, the check before maintenance mode
    expect(strpos($deploy, 'ALLOW_PILOT_FAIL is not allowed in production'))->toBeLessThan(strpos($deploy, 'git fetch origin main'))
        ->and(strpos($deploy, 'php artisan pilot:check)'))->toBeLessThan(strpos($deploy, 'php artisan down'));
});

it('keeps production out of search engines with NOINDEX before go-live', function () {
    config(['pilot.mode' => false, 'pilot.noindex' => false]);
    $this->get('/')->assertHeaderMissing('X-Robots-Tag');

    config(['pilot.noindex' => true]);
    $this->get('/')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect($this->get('/robots.txt')->getContent())->toBe("User-agent: *\nDisallow: /\n");
});
