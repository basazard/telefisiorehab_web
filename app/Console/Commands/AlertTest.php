<?php

namespace App\Console\Commands;

use App\Support\ErrorAlert;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * PRD 11 E6: raises a test error through the normal error handler, so the owner can see an alert arrive. A second run
 * within the throttle window sends nothing (the acceptance test for E6).
 */
class AlertTest extends Command
{
    protected $signature = 'alert:test';

    protected $description = 'Report a test error through the error handler and say whether an alert email went out';

    public function handle(): int
    {
        if (! config('pilot.alert_email')) {
            $this->error('ALERT_EMAIL is not set: no alert can be sent.');

            return self::FAILURE;
        }

        report(new RuntimeException('Uji alert dari php artisan alert:test (bukan error sungguhan).'));

        return match (ErrorAlert::$last) {
            'sent' => $this->done('Alert sent to ALERT_EMAIL. A second run within '.ErrorAlert::THROTTLE_MINUTES.' minutes sends none.'),
            'suppressed' => $this->done('No alert sent: the same error already alerted in the last '.ErrorAlert::THROTTLE_MINUTES.' minutes (expected on a second run).'),
            'failed' => $this->failed('Sending failed: see mail.failed in storage/logs and run php artisan mail:test.'),
            default => $this->failed('No alert was attempted.'),
        };
    }

    private function done(string $message): int
    {
        $this->info($message);

        return self::SUCCESS;
    }

    /** Not Command::fail(): that throws, and the exception would be reported (and alert) again. */
    private function failed(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
