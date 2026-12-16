<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Support\PilotMetrics;
use Illuminate\Console\Command;

/** PRD 11 E11: the weekly pilot figures. Aggregate counts only, no personal data; reads only. */
class PilotMetricsCommand extends Command
{
    protected $signature = 'pilot:metrics
        {--days=7 : The period in days}
        {--clinic= : Only this clinic (its slug)}
        {--json : Machine-readable output}';

    protected $description = 'Pilot figures: registrations, completion, red-flag stops, adherence, consultations, error alerts (counts only)';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        if ($days < 1 || $days > 366) {
            $this->error('--days must be between 1 and 366.');

            return self::FAILURE;
        }

        $clinic = null;
        if ($slug = $this->option('clinic')) {
            $clinic = Clinic::query()->where('slug', $slug)->first();
            if (! $clinic) {
                $this->error("No clinic with slug '$slug'.");

                return self::FAILURE;
            }
        }

        $m = PilotMetrics::collect($days, $clinic);

        if ($this->option('json')) {
            $this->line(json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $pct = fn (?int $v) => $v === null ? '-' : "$v %";
        $this->info('Metrik pilot, '.$days.' hari terakhir'.($clinic ? ', '.$clinic->name : ', semua klinik'));
        $this->table(['Metrik', 'Nilai'], [
            ['Pasien terdaftar (total)', $m['patients_total']],
            ['Pasien baru dalam periode', $m['patients_new']],
            ['Profil lengkap', $pct($m['profile_completion_pct'])],
            ['Skrining selesai diisi', $pct($m['screening_completion_pct'])],
            ['Program dihentikan red flag (periode)', $m['red_flag_stops']],
            ['Red flag masih terbuka', $m['red_flag_open']],
            ['Rata-rata kepatuhan 7 hari', $pct($m['adherence_7d_pct'])],
            ['Permintaan konsultasi/rujukan (periode)', $m['consultations_new']],
            ['  di antaranya sudah ditangani', $m['consultations_new_handled']],
            ['Permintaan masih terbuka', $m['consultations_open']],
            ['Alert error terkirim (periode, semua klinik)', $m['alerts_sent']],
            ['Alert error ditahan (sama dalam 15 menit)', $m['alerts_suppressed']],
        ]);

        if ($m['alerts_per_week']) {
            $this->table(['Minggu', 'Alert terkirim'], collect($m['alerts_per_week'])->map(fn ($n, $w) => [$w, $n])->values()->all());
        }

        return self::SUCCESS;
    }
}
