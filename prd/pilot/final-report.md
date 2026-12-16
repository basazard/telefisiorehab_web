# PRD 11 final report: pilot deployment

> Engineering packages E1 to E11 are done (tags `pilot-e1-done` … `pilot-e11-done`). This report lists every DRAFT number
> introduced by PRD 11 and the state of the go-live checklist (PRD 11 §9). `pilot-ready` is tagged only when the owner
> has ticked the checklist.

## 1. DRAFT numbers (agree or change before go-live)

| Package | Value | Where |
| --- | --- | --- |
| E1 | mail-tester score target 8 or higher | owner check |
| E2 | throttles: password reset 5 per minute per IP; resend verification 3 per 10 minutes per user; consultation requests 5 per hour per patient; registrations 10 per hour per IP | `config/pilot.php` `throttle` |
| E2 / D4 | staff session idle time 60 minutes | `SESSION_LIFETIME` in `.env` |
| E5 / D6 | backups kept: 14 daily and 8 weekly | `scripts/lib/backup-common.sh` |
| E6 / D5 | one error alert per signature per 15 minutes; alert message cut at 300 characters | `App\Support\ErrorAlert` |
| E6 / E10 | newest backup under 26 hours; restore drill within 35 days; `mail:test` within 7 days | `App\Support\PilotCheck` (also `/health`) |
| E8 / D5 | one staff email per recipient per 30 minutes | `App\Support\Staff\StaffAlerts` |
| E9 / D9 | default support hours "Senin–Jumat, 09.00–17.00 WIB" | `App\Support\Help::DEFAULT_HOURS`, `SUPPORT_HOURS` |
| E11 | response times: red-flag problems within 2 working hours, login and mail the same working day, other within 2 working days; escalate an unhandled red flag after 1 working day; tell the clinic about an outage after 1 hour | `prd/pilot/pilot-runbook.md` |

Earlier DRAFT values that the pilot also relies on (PRD 09): staff invitation valid 7 days, no-activity alert after 5 days.

## 2. Go-live checklist (PRD 11 §9)

| Item | State |
| --- | --- |
| E1 to E7 and E10 done, tagged, tests and CI green | Done (all E packages tagged; CI green; 1 known local failure `PageSmokeTest`, skipped on CI) |
| Staging rehearsal of the exact release: `smoke.sh` and the manual checklist | Owner: deploy, then `prd/pilot/smoke-checklist.md` |
| `php artisan pilot:check` all PASS on the pilot site | Open: blocked by the legal placeholder until the lawyer review; server items (backup, drill, tokens, `mail:test`) to set up |
| A real verification and password reset email in the owner's inbox, in Indonesian | Owner: check on staging and on the pilot site |
| A backup exists and a restore drill passed on a scratch database | Owner: cron and `scripts/restore-drill.sh` (output not received yet) |
| Consent and privacy text approved (no placeholder marker); pilot agreement signed | Open: lawyer review postponed; agreement with the clinic |
| No demo accounts on the pilot database; the first admin set a strong password | Owner: `pilot:check` "Demo accounts" and "Admins" |
| A test error alert and a test uptime alert received | Owner: `php artisan alert:test`, the uptime monitor's test alert |

## 3. Only the owner can do

- Lawyer review of `resources/legal/*.md` and the consent statements (then remove the marker and change `consent_version`).
- Pilot agreement with the clinic, including the end-of-pilot data return or deletion.
- Server setup per environment: `.env` keys (`ALERT_EMAIL`, `HEALTH_TOKEN`, `SUPPORT_*`, `BACKUP_*`, `NOINDEX`), backup cron,
  restore drill, uptime monitor, `mail:test`.
- Production document root method for `scripts/README.md` (still `[perlu diisi]`).
- Licence details for ODI, SPADI and Borg CR10 and the signed clinical review sheet reference (PRD 10 §8).
- On go-live day: `PILOT_MODE=true`, `php artisan config:cache`, `php artisan pilot:check` without FAIL.
