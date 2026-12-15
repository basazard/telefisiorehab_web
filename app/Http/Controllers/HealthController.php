<?php

namespace App\Http\Controllers;

use App\Console\Commands\MailTest;
use App\Support\Backups;
use App\Support\PilotCheck;
use App\Support\Revision;
use App\Support\SafeMail;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * GET /health (PRD 11 E6): the state of the parts the app needs, for the owner or a monitor that can send a header.
 * Needs the header X-Health-Token equal to HEALTH_TOKEN; anything else is a 404, as if the page did not exist.
 * Returns ok / warn / fail per check, 503 when any check fails. Never secrets, host names, paths or user data.
 * /up (Laravel's own) stays as the simple uptime check.
 */
class HealthController extends Controller
{
    // the same limits as the go-live check (E10), DRAFT
    public const BACKUP_MAX_HOURS = PilotCheck::BACKUP_MAX_HOURS;

    public const DRILL_MAX_DAYS = PilotCheck::DRILL_MAX_DAYS;

    public const MAIL_TEST_MAX_DAYS = PilotCheck::MAIL_TEST_MAX_DAYS;

    public function __invoke(Request $request): JsonResponse
    {
        $token = config('pilot.health_token');
        abort_unless($token && hash_equals((string) $token, (string) $request->header('X-Health-Token')), 404);

        $checks = [];
        foreach (['database', 'cache', 'storage', 'mail', 'mail_test', 'mail_failure', 'backup', 'restore_drill', 'revision'] as $name) {
            try {
                $checks[$name] = $this->{Str::camel($name)}();
            } catch (Throwable) {
                $checks[$name] = ['status' => 'fail', 'detail' => 'pemeriksaan gagal'];      // never the exception message
            }
        }

        $statuses = array_column($checks, 'status');
        $status = in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'warn' : 'ok');

        return response()->json([
            'status' => $status,
            'environment' => app()->environment(),
            'revision' => Revision::current(),
            'time' => now()->utc()->toIso8601ZuluString(),
            'checks' => $checks,
        ], $status === 'fail' ? 503 : 200, ['Cache-Control' => 'no-store']);
    }

    private function database(): array
    {
        DB::select('select 1');

        return ['status' => 'ok'];
    }

    private function cache(): array
    {
        $key = 'health:'.Str::random(12);
        Cache::put($key, 'ok', 60);
        $ok = Cache::get($key) === 'ok';
        Cache::forget($key);

        return ['status' => $ok ? 'ok' : 'fail'];
    }

    private function storage(): array
    {
        $file = storage_path('framework/health-'.Str::random(12));
        $ok = @file_put_contents($file, 'ok') === 2;
        @unlink($file);

        return ['status' => $ok ? 'ok' : 'fail'];
    }

    private function mail(): array
    {
        $mailer = (string) config('mail.default');
        $missing = ! config('mail.from.address')
            || ($mailer === 'smtp' && (! config('mail.mailers.smtp.host') || ! config('mail.mailers.smtp.username')));

        if ($missing) {
            return ['status' => 'fail', 'detail' => "mailer $mailer: pengaturan belum lengkap"];
        }
        if (in_array($mailer, ['log', 'array'], true)) {
            return ['status' => app()->environment('production') ? 'fail' : 'warn', 'detail' => "mailer $mailer: email tidak benar-benar dikirim"];
        }

        return ['status' => 'ok', 'detail' => "mailer $mailer"];
    }

    private function mailTest(): array
    {
        $at = $this->stamp(MailTest::path());
        if (! $at) {
            return ['status' => 'warn', 'detail' => 'mail:test belum pernah berhasil'];
        }

        return ['status' => $at->lt(now()->subDays(self::MAIL_TEST_MAX_DAYS)) ? 'warn' : 'ok', 'last' => $at->utc()->toIso8601ZuluString()];
    }

    private function mailFailure(): array
    {
        $at = $this->stamp(SafeMail::lastFailurePath());
        if (! $at) {
            return ['status' => 'ok'];
        }

        return ['status' => $at->gt(now()->subDay()) ? 'warn' : 'ok', 'last' => $at->utc()->toIso8601ZuluString()];
    }

    private function backup(): array
    {
        $hours = Backups::newestAgeHours();
        if ($hours === null) {
            return ['status' => app()->environment('production', 'staging') ? 'fail' : 'warn', 'detail' => 'belum ada backup'];
        }

        return ['status' => $hours > self::BACKUP_MAX_HOURS ? 'fail' : 'ok', 'age_hours' => $hours];
    }

    private function restoreDrill(): array
    {
        $at = Backups::lastDrill();
        if (! $at) {
            return ['status' => 'warn', 'detail' => 'belum ada uji pemulihan'];
        }

        return ['status' => $at->lt(now()->subDays(self::DRILL_MAX_DAYS)) ? 'warn' : 'ok', 'last' => $at->utc()->toIso8601ZuluString()];
    }

    private function revision(): array
    {
        $revision = Revision::current();

        return ['status' => $revision === 'dev' ? 'warn' : 'ok', 'value' => $revision];
    }

    private function stamp(string $file): ?CarbonImmutable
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
