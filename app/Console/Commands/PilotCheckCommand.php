<?php

namespace App\Console\Commands;

use App\Support\PilotCheck;
use Illuminate\Console\Command;

/**
 * PRD 11 E10: the go-live gate. Prints PASS, WARN or FAIL per check and exits with 1 on any FAIL. scripts/deploy.sh runs
 * it before maintenance mode whenever PILOT_MODE=true.
 */
class PilotCheckCommand extends Command
{
    protected $signature = 'pilot:check';

    protected $description = 'Go-live check for the pilot: PASS, WARN or FAIL per item, exit code 1 on any FAIL';

    public function handle(): int
    {
        $results = PilotCheck::run();

        $this->table(['Check', 'Result', 'Detail'], array_map(fn ($r) => [$r['check'], $r['status'], $r['detail']], $results));

        $count = array_count_values(array_column($results, 'status'));
        $summary = sprintf('%d PASS, %d WARN, %d FAIL (%s)', $count['PASS'] ?? 0, $count['WARN'] ?? 0, $count['FAIL'] ?? 0, app()->environment());

        if (! PilotCheck::passed($results)) {
            $this->error("NOT READY FOR GO-LIVE: $summary");

            return self::FAILURE;
        }

        $this->info("Ready: $summary");

        return self::SUCCESS;
    }
}
