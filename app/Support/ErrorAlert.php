<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Error alert email (PRD 11 E6). Every reported exception reaches report(); at most one email per exception signature
 * (class + file + line, never the message) per THROTTLE_MINUTES goes to ALERT_EMAIL.
 *
 * The alert carries no personal or health data: no request input, no query string, no name or email. Database errors
 * show the SQL with its placeholders; email addresses and long digit runs in a message are masked; tokens in the path
 * are masked. The throttle lives in files, not the cache (the cache is the database, which may be the thing that is
 * down). Nothing here may throw: a failed alert is logged by SafeMail as mail.failed and swallowed.
 */
class ErrorAlert
{
    public const THROTTLE_MINUTES = 15;   // DRAFT (PRD 11 D5)

    public const MESSAGE_LIMIT = 300;     // DRAFT: characters of the exception message in an alert

    public const MASK = '[disamarkan]';

    /** What the last report() did: sent, suppressed, failed, disabled (no ALERT_EMAIL) or null. For alert:test. */
    public static ?string $last = null;

    public static function report(Throwable $e): void
    {
        try {
            self::$last = null;
            $to = config('pilot.alert_email');
            if (! $to) {
                self::$last = 'disabled';

                return;
            }

            $signature = self::signature($e);
            if (! self::claim($signature)) {
                self::$last = 'suppressed';
                self::record('suppressed', $signature, $e);

                return;
            }

            $sent = SafeMail::send(fn () => Mail::raw(self::body($e, $signature), fn ($m) => $m->to($to)->subject(self::subject($e))));
            self::$last = $sent ? 'sent' : 'failed';
            self::record(self::$last, $signature, $e);
        } catch (Throwable) {
            // an alert must never make things worse
        }
    }

    /** The same bug gives the same signature, whatever ids or values its message contains. */
    public static function signature(Throwable $e): string
    {
        return substr(sha1($e::class.'|'.self::relative($e->getFile()).':'.$e->getLine()), 0, 16);
    }

    public static function subject(Throwable $e): string
    {
        return '['.config('app.name').' '.app()->environment().'] Error: '.class_basename($e);
    }

    public static function body(Throwable $e, ?string $signature = null): string
    {
        $now = now();

        return implode("\n", [
            'Ada error di aplikasi.',
            '',
            'Waktu: '.$now->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s').' WIB ('.$now->copy()->utc()->format('H:i').' UTC)',
            'Lingkungan: '.app()->environment(),
            'Revisi: v'.Revision::current(),
            'Permintaan: '.self::requestLine(),
            'User id: '.(self::userId() ?? '-'),
            'Error: '.$e::class,
            'Pesan: '.self::message($e),
            'Tempat: '.self::relative($e->getFile()).':'.$e->getLine(),
            'Signature: '.($signature ?? self::signature($e)),
            '',
            'Error yang sama tidak dikirim lagi selama '.self::THROTTLE_MINUTES.' menit. Detail ada di storage/logs.',
        ])."\n";
    }

    /** The exception message without personal data, on one line, truncated. */
    public static function message(Throwable $e): string
    {
        $message = $e instanceof QueryException ? 'SQL: '.$e->getSql() : $e->getMessage();
        $message = preg_replace('/[^\s@<>"\'(),;:]+@[^\s@<>"\'(),;:]+/', self::MASK, $message) ?? '';
        $message = preg_replace('/\d{8,}/', self::MASK, $message) ?? '';
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');

        return Str::limit($message, self::MESSAGE_LIMIT) ?: '-';
    }

    /** "GET /path" without the query string and with tokens masked, or "konsol (artisan)". */
    public static function requestLine(): string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return 'konsol (artisan)';
        }

        $request = request();

        return $request->method().' '.self::safePath($request->path());
    }

    /** A URL path that is safe to show or send: leading slash, long tokens (reset, invitation, verify links) masked. */
    public static function safePath(string $path): string
    {
        $path = '/'.ltrim($path, '/');

        return preg_replace('#/[A-Za-z0-9_\-.]{20,}#', '/[token]', $path) ?? '/';
    }

    /** The logged-in user's id without a database query (the database may be down). */
    public static function userId(): ?int
    {
        try {
            $guard = Auth::guard();
            if ($guard->hasUser()) {
                return (int) $guard->id();
            }
            $request = request();
            if (method_exists($guard, 'getName') && $request->hasSession()) {
                $id = $request->session()->get($guard->getName());

                return is_numeric($id) ? (int) $id : null;
            }
        } catch (Throwable) {
        }

        return null;
    }

    /** The folder with one file per recently alerted signature. */
    public static function dir(): string
    {
        return storage_path('framework/error-alerts');
    }

    /** storage/logs/alerts.log: one line per alert (time, outcome, signature, class), for the pilot metrics (E11). */
    public static function logPath(): string
    {
        return storage_path('logs/alerts.log');
    }

    /** True when this signature may alert now; marks it for THROTTLE_MINUTES. */
    private static function claim(string $signature): bool
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $file = $dir.'/'.$signature;
        $now = now()->getTimestamp();
        if (is_file($file)) {
            if ((int) @filemtime($file) > $now - self::THROTTLE_MINUTES * 60) {
                return false;
            }
            @unlink($file);
        }

        $handle = @fopen($file, 'x');     // atomic: of two requests failing together, only one gets the file
        if ($handle === false) {
            return false;
        }
        fclose($handle);
        @touch($file, $now);

        return true;
    }

    private static function record(string $outcome, string $signature, Throwable $e): void
    {
        @file_put_contents(self::logPath(), now()->utc()->format('Y-m-d\TH:i:s\Z')." $outcome $signature ".$e::class."\n", FILE_APPEND | LOCK_EX);
    }

    private static function relative(string $file): string
    {
        $base = str_replace('\\', '/', base_path()).'/';

        return Str::after(str_replace('\\', '/', $file), $base);
    }
}
