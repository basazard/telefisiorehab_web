<?php

namespace App\Support;

use App\Console\Commands\MailTest;
use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Clinic;
use App\Models\User;
use App\Support\Onboarding\Instruments;
use Carbon\CarbonImmutable;
use App\Support\Clinical\Register;
use Throwable;

/**
 * The go-live gate (PRD 11 E10), run by `php artisan pilot:check` and by scripts/deploy.sh when PILOT_MODE=true.
 * Each check is PASS, WARN or FAIL; any FAIL blocks the go-live. On staging the checks that only make sense with real
 * patients (APP_ENV, demo accounts, MAIL_ALWAYS_TO, the legal placeholder, registration mode) are WARN instead, so a
 * staging run rehearses the rest. Details never contain a secret or personal data.
 */
class PilotCheck
{
    public const PASS = 'PASS';

    public const WARN = 'WARN';

    public const FAIL = 'FAIL';

    public const MAIL_TEST_MAX_DAYS = 7;     // DRAFT

    public const BACKUP_MAX_HOURS = 26;      // DRAFT: one daily backup plus two hours

    public const DRILL_MAX_DAYS = 35;        // DRAFT: a monthly drill plus a few days

    /** Licensed instruments (PRD 10 W6): config key => name in prd/legal/instrument-licences.md. */
    public const LICENSED = ['odi' => 'ODI', 'spadi' => 'SPADI', 'borg' => 'Borg CR10'];

    /** Accounts that must not exist on the pilot database: demo seeder and factory defaults. */
    public const DEMO_EMAIL_DOMAIN = '@demo.test';

    public const TEST_EMAILS = ['test@example.com'];

    /** Slugs of the demo seeder's clinics (database/seeders/ClinicSeeder.php). */
    public const DEMO_CLINIC_SLUGS = ['klinik-sehat-jakarta', 'klinik-bugar-bandung'];

    /** @return list<array{check: string, status: string, detail: string}> */
    public static function run(): array
    {
        $results = [];
        foreach ([
            'APP_ENV' => 'appEnv', 'APP_DEBUG' => 'debug', 'APP_URL https' => 'https', 'Timezone' => 'timezone',
            'Mail settings' => 'mailSettings', 'mail:test' => 'mailTest', 'MAIL_ALWAYS_TO' => 'mailAlwaysTo',
            'Backup' => 'backup', 'Restore drill' => 'restoreDrill', 'Clinical sign-off' => 'clinical',
            'Instrument licences' => 'licences', 'Legal texts' => 'legal', 'Demo accounts' => 'demoAccounts',
            'REGISTRATION_MODE' => 'registration', 'Admins' => 'admins', 'Revision' => 'revision',
            'HEALTH_TOKEN' => 'healthToken', 'ALERT_EMAIL' => 'alertEmail',
            'SUPPORT_EMAIL' => 'supportEmail', 'Queue' => 'queue', 'LOG_LEVEL' => 'logLevel', 'Consent version' => 'consentVersion',
        ] as $label => $method) {
            try {
                [$status, $detail] = self::$method();
            } catch (Throwable $e) {
                [$status, $detail] = [self::FAIL, 'the check itself failed ('.class_basename($e).')'];
            }
            $results[] = ['check' => $label, 'status' => $status, 'detail' => $detail];
        }

        return $results;
    }

    /** @param list<array{status: string}> $results */
    public static function passed(array $results): bool
    {
        return ! in_array(self::FAIL, array_column($results, 'status'), true);
    }

    // ---------------------------------------------------------------- app

    private static function appEnv(): array
    {
        $env = app()->environment();

        return $env === 'production' ? [self::PASS, 'production'] : self::real("APP_ENV is $env, not production");
    }

    private static function debug(): array
    {
        return config('app.debug') ? [self::FAIL, 'APP_DEBUG must be false'] : [self::PASS, 'false'];
    }

    private static function https(): array
    {
        return SecurityHeaders::https() ? [self::PASS, 'https'] : [self::FAIL, 'APP_URL must start with https://'];
    }

    private static function timezone(): array
    {
        $tz = (string) config('app.timezone');

        return $tz === 'Asia/Jakarta' ? [self::PASS, $tz] : [self::FAIL, "APP_TIMEZONE is $tz, expected Asia/Jakarta"];
    }

    // ---------------------------------------------------------------- mail

    private static function mailSettings(): array
    {
        $mailer = (string) config('mail.default');
        if (in_array($mailer, ['log', 'array'], true)) {
            return [self::FAIL, "MAIL_MAILER is $mailer: no email is really sent"];
        }
        if (! config('mail.from.address')) {
            return [self::FAIL, 'MAIL_FROM_ADDRESS is empty'];
        }
        if ($mailer === 'smtp' && (! config('mail.mailers.smtp.host') || ! config('mail.mailers.smtp.username'))) {
            return [self::FAIL, 'MAIL_HOST or MAIL_USERNAME is empty'];
        }

        return [self::PASS, "mailer $mailer"];
    }

    private static function mailTest(): array
    {
        $at = self::stamp(MailTest::path());
        if (! $at) {
            return [self::FAIL, 'run: php artisan mail:test <your address>'];
        }

        return $at->lt(now()->subDays(self::MAIL_TEST_MAX_DAYS))
            ? [self::FAIL, 'last success '.$at->toDateString().', older than '.self::MAIL_TEST_MAX_DAYS.' days: run mail:test again']
            : [self::PASS, 'last success '.$at->toDateString()];
    }

    private static function mailAlwaysTo(): array
    {
        $set = (bool) config('mail.always_to');

        if (app()->environment('staging')) {
            return $set ? [self::PASS, 'set (staging: every email goes to one address)'] : [self::WARN, 'empty: staging may email real people'];
        }

        return $set ? [self::FAIL, 'MAIL_ALWAYS_TO is set: real users would never get their email'] : [self::PASS, 'empty'];
    }

    // ---------------------------------------------------------------- backups

    private static function backup(): array
    {
        $hours = Backups::newestAgeHours();
        if ($hours === null) {
            return [self::FAIL, 'no backup found in BACKUP_DIR: set the cron job (scripts/backup-db.sh)'];
        }

        return $hours > self::BACKUP_MAX_HOURS
            ? [self::FAIL, "newest backup is $hours hours old (max ".self::BACKUP_MAX_HOURS.')']
            : [self::PASS, "newest backup $hours hours old"];
    }

    private static function restoreDrill(): array
    {
        $at = Backups::lastDrill();
        if (! $at) {
            return [self::FAIL, 'no restore drill yet: run bash scripts/restore-drill.sh'];
        }

        return $at->lt(now()->subDays(self::DRILL_MAX_DAYS))
            ? [self::FAIL, 'last drill '.$at->toDateString().', older than '.self::DRILL_MAX_DAYS.' days']
            : [self::PASS, 'last drill '.$at->toDateString()];
    }

    // ---------------------------------------------------------------- clinical and legal

    private static function clinical(): array
    {
        if (! config('clinical.signoff_required')) {
            return [self::FAIL, 'CLINICAL_SIGNOFF_REQUIRED is off: remove it from .env'];
        }

        // the same rule as clinical:status --strict, without running a command (its output would replace ours)
        $unreviewed = 0;
        $changed = 0;
        foreach (Register::entries() as $e) {
            if (in_array($e['status'], ['draft', 'changed'], true)) {
                $unreviewed++;
            }
            try {
                $hash = Register::hash($e['location']);
            } catch (Throwable) {
                $hash = null;
            }
            if ($hash === null || ($e['status'] === 'approved' && $e['approved_hash'] !== $hash)) {
                $changed++;
            }
        }

        return $unreviewed + $changed === 0
            ? [self::PASS, 'rule set '.config('clinical.version').' approved']
            : [self::FAIL, "$unreviewed unreviewed, $changed changed since approval: php artisan clinical:status"];
    }

    private static function licences(): array
    {
        $statuses = self::licenceStatuses();
        $problems = [];
        foreach (self::LICENSED as $key => $name) {
            if (! Instruments::enabled($key)) {
                continue;                       // switched off: nothing to licence
            }
            $status = $statuses[$name] ?? 'missing';
            if ($status !== 'granted') {
                $problems[] = "$name is '$status' (grant it or set CLINICAL_".strtoupper($key).'_ENABLED=false)';
            }
        }

        return $problems ? [self::FAIL, implode('; ', $problems)] : [self::PASS, 'ODI, SPADI, Borg CR10 granted or switched off'];
    }

    /** Status per instrument from the summary table of prd/legal/instrument-licences.md. @return array<string, string> */
    public static function licenceStatuses(): array
    {
        $file = config('pilot.licence_file') ?: base_path('prd/legal/instrument-licences.md');     // config only in tests
        $statuses = [];
        foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [] as $line) {
            $cells = array_map('trim', explode('|', trim($line)));
            if (count($cells) >= 5 && in_array($cells[1], self::LICENSED, true) && ! isset($statuses[$cells[1]])) {
                $statuses[$cells[1]] = strtolower($cells[3]);
            }
        }

        return $statuses;
    }

    private static function legal(): array
    {
        return Legal::hasPlaceholder()
            ? self::real('privacy or terms text still has the marker "'.config('legal.placeholder_marker').'" (lawyer review)')
            : [self::PASS, 'reviewed texts'];
    }

    // ---------------------------------------------------------------- accounts

    private static function demoAccounts(): array
    {
        $users = User::query()->where('email', 'like', '%'.self::DEMO_EMAIL_DOMAIN)->orWhereIn('email', self::TEST_EMAILS)->count();
        $clinics = Clinic::query()->whereIn('slug', self::DEMO_CLINIC_SLUGS)->count();

        return $users + $clinics === 0
            ? [self::PASS, 'none']
            : self::real("$users demo or test accounts and $clinics demo clinics exist: this database has demo data");
    }

    private static function registration(): array
    {
        $mode = Registration::mode();

        return $mode === Registration::OPEN ? self::real('REGISTRATION_MODE is open: anyone can register') : [self::PASS, $mode];
    }

    private static function admins(): array
    {
        $count = fn (Role $role) => User::query()->where('role', $role)->whereNull('deactivated_at')->count();
        $platform = $count(Role::PlatformAdmin);
        $clinic = $count(Role::ClinicAdmin);

        if ($platform === 0 || $clinic === 0) {
            return [self::FAIL, "active platform admins: $platform, clinic admins: $clinic (need at least 1 each: pilot:create-admin, pilot:create-clinic)"];
        }

        return [self::PASS, "platform admins: $platform, clinic admins: $clinic"];
    }

    // ---------------------------------------------------------------- operations

    private static function revision(): array
    {
        return is_file(Revision::path()) ? [self::PASS, 'v'.Revision::current()] : [self::FAIL, 'storage/app/revision.txt is missing: deploy with scripts/deploy.sh'];
    }

    private static function healthToken(): array
    {
        return config('pilot.health_token') ? [self::PASS, 'set'] : [self::FAIL, 'HEALTH_TOKEN is empty'];
    }

    private static function alertEmail(): array
    {
        return config('pilot.alert_email') ? [self::PASS, 'set'] : [self::FAIL, 'ALERT_EMAIL is empty: nobody hears about errors'];
    }

    private static function supportEmail(): array
    {
        return config('pilot.support_email') ? [self::PASS, 'set'] : [self::WARN, 'SUPPORT_EMAIL is empty (help page, E9)'];
    }

    private static function queue(): array
    {
        $queue = (string) config('queue.default');

        return $queue === 'sync' ? [self::PASS, 'sync'] : [self::WARN, "QUEUE_CONNECTION is $queue: there is no queue worker, use sync"];
    }

    private static function logLevel(): array
    {
        $level = (string) config('logging.channels.'.config('logging.default').'.level', config('logging.channels.daily.level'));

        return $level === 'debug' ? [self::WARN, 'LOG_LEVEL is debug: use warning'] : [self::PASS, $level ?: '-'];
    }

    private static function consentVersion(): array
    {
        $version = (string) config('legal.consent_version');

        return str_contains(strtolower($version), 'draft') ? [self::WARN, "consent version $version is still a draft"] : [self::PASS, $version];
    }

    // ---------------------------------------------------------------- helpers

    /** A check about real patients: FAIL, except a WARN on staging. */
    private static function real(string $detail): array
    {
        return app()->environment('staging') ? [self::WARN, $detail.' (staging)'] : [self::FAIL, $detail];
    }

    private static function stamp(string $file): ?CarbonImmutable
    {
        if (! is_file($file)) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim((string) file_get_contents($file)));
        } catch (Throwable) {
            return null;
        }
    }
}
