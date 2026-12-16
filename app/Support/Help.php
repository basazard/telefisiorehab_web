<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Support contact for the pilot (PRD 11 E9): the help page /bantuan, the ribbon and the "Kirim masukan" link.
 * Values come from .env (SUPPORT_EMAIL, SUPPORT_WHATSAPP, SUPPORT_HOURS). Nothing here reads the database.
 */
class Help
{
    public const DEFAULT_HOURS = 'Senin–Jumat, 09.00–17.00 WIB';    // DRAFT (PRD 11 D9: the owner, working hours)

    /** Which ribbon a page shows: staging (red, always first), pilot, or null. */
    public static function ribbon(): ?string
    {
        if (app()->environment('staging')) {
            return 'staging';
        }

        return config('pilot.mode') ? 'pilot' : null;
    }

    public static function email(): ?string
    {
        $email = config('pilot.support_email');

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** The WhatsApp number in international form without "+" (0812... becomes 62812...), or null. */
    public static function whatsapp(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) config('pilot.support_whatsapp'));
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return strlen($digits) >= 9 ? $digits : null;
    }

    public static function whatsappUrl(): ?string
    {
        return self::whatsapp() ? 'https://wa.me/'.self::whatsapp() : null;
    }

    public static function hours(): string
    {
        return config('pilot.support_hours') ?: self::DEFAULT_HOURS;
    }

    /**
     * mailto link for "Kirim masukan": the page path (no query string, tokens masked) and the app revision only.
     * Never the user's name, email or id.
     */
    public static function feedbackUrl(?Request $request = null): ?string
    {
        if (! self::email()) {
            return null;
        }

        $request ??= request();
        $body = "Halaman: ".ErrorAlert::safePath($request->path())."\nVersi: v".Revision::current()."\n\nMasukan:\n";

        return 'mailto:'.self::email().'?subject='.rawurlencode('Masukan '.config('app.name')).'&body='.rawurlencode($body);
    }
}
