<?php

/*
 | Pilot deployment (PRD 11). Values come from the server's .env; .env.example lists the keys.
 */

return [

    // The real clinic trial runs with PILOT_MODE=true: noindex, the pilot banner (E9) and the go-live check (E10).
    'mode' => (bool) env('PILOT_MODE', false),

    // Keep the site out of search engines without pilot mode, e.g. production before go-live day (E10 decision (a)).
    'noindex' => (bool) env('NOINDEX', false),

    // Who may register (E3): open, clinic_code (a valid clinic code is required) or closed (invitations only).
    'registration_mode' => env('REGISTRATION_MODE', 'clinic_code'),

    // Error alerts (E6) and the /health check token (E6).
    'alert_email' => env('ALERT_EMAIL') ?: null,
    'health_token' => env('HEALTH_TOKEN') ?: null,

    // Backups (E5): the folder scripts/backup-db.sh writes to. Set it as an absolute path on servers: PHP running behind
    // the web server may not know HOME. Default: ~/backups/telefisiorehab/<APP_ENV>.
    'backup_dir' => env('BACKUP_DIR') ?: (($home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null))
        ? $home.'/backups/telefisiorehab/'.env('APP_ENV', 'production') : null),

    // Shown on the help page (E9).
    'support_email' => env('SUPPORT_EMAIL') ?: null,
    'support_whatsapp' => env('SUPPORT_WHATSAPP') ?: null,
    'support_hours' => env('SUPPORT_HOURS') ?: null,          // empty: App\Support\Help::DEFAULT_HOURS

    /*
     | Throttles (E2, DRAFT): [attempts, per seconds].
     */
    'throttle' => [
        'password_reset' => [5, 60],          // forgot-password requests per IP
        'verification_resend' => [3, 600],    // "kirim ulang email verifikasi" per user
        'consultation' => [5, 3600],          // consultation / referral requests per patient
        'registration' => [10, 3600],         // new accounts per IP (stops guessing clinic codes)
    ],

];
