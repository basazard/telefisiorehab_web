# TeleFisioRehab: notes for Claude Code

## What this is
Laravel app for home-based physiotherapy: patients follow exercise programs, therapists monitor progress, clinics are B2B partners
and patients can subscribe. It is a migration of a React/TanStack UI (https://github.com/basazard/telefisiorehab, read-only reference;
design tokens live in its `src/styles.css`, already ported to `resources/css/app.css`).

## Stack and environment
- Windows + PowerShell, PHP 8.3.4: **do not use PHP 8.4+ syntax** (for example the `|>` pipe operator).
- Laravel + Breeze (Livewire 3, Volt), Tailwind 4, Alpine, Pest. Icons: `mallardduck/blade-lucide-icons` (`<x-lucide-name />`).
- Blade components converted from shadcn: `x-ui.*`, `x-panel`, `x-page-header`, `x-onboarding.*`, `x-body-map`.
- UI copy is Indonesian. Tests live in `tests/Unit` (SQLite in memory; helpers in `tests/Helpers.php`).
- Run tests with `php artisan test`. Run `php artisan view:clear` after changing Blade files.

## Roles and access
- `App\Enums\Role`: patient, therapist, clinic_admin, platform_admin. Middleware aliases: `role`, `profile.complete`, `redflag.clear`.
- `BelongsToClinic` scopes data by clinic. Patients skip the scope, so in patient pages always query through the relation
  (`$patient->screenings()`), never `Screening::all()`.
- Route names: `patient.*`, `therapist.*`, `clinic.*`, `staff.red-flags` (staff + platform admin).

## Product flows (PRDs as built: `prd/`; original PRDs: `../../Flow Sriyani/md/`)
1. Profile wizard (`livewire/pages/patient/profile-setup`): date of birth (age is calculated), gender male/female, height/weight/BMI,
   occupation, activity hours, special conditions (pregnancy only for female), up to 3 goals.
2. Initial Screening (`livewire/pages/patient/screening`): complaints, body map (35 regions), characteristics, red flags, special groups.
3. Red-flag hard stop: any "yes" or pain >= 9 stops the program on the SERVER. Only staff of the same clinic (or a platform admin)
   can unlock, with a written note. Stop page: `pages/patient/red-flag-stop`; staff page: `pages/therapist/red-flag-review`.
4. Clinical Assessment (PRD 4, `Flow Sriyani/md/4_prd_modul_clinical_assessment_telefisiorehab.md`): `pages/patient/domain`
   picks 1 of 7 domains (`ClinicalAssessment::pickDomain`, server side, stored on `assessments`), `pages/patient/assessment` runs
   the self-report instruments (`Support\Onboarding\Instruments`), `assessment-result` shows the Ya/Tidak branch.
   Clinician-only tests (BBS, MMT, MAS, 6MWT, GMFM, Denver II/KPSP, MMSE, FMS) are listed, not filled yet.
   The legacy `Assessment::pickDomain/score` and `Questionnaires::TIERS/LEFS_*` are unused.
5. Scoring & Risk Stratification (PRD 5): runs on the server when the assessment is finished (`AssessmentResult::stratify()`,
   bands in `Support\Onboarding\RiskStratification`). Overall `tier` = highest band; "Sedang" starts at the Clinical
   Assessment cut-offs, so no limitation = Risiko Rendah. Risiko Tinggi warns and continues (`needsSupervision()`).
   Emergencies (SpO2 < 90 %, wound infection) become a red-flag stop on the screening's `red_flag_checks` row.
   Page: `pages/patient/risk-classification`.
6. Exercise / Telefisioterapi Recommendation (PRD 6): `pages/patient/intervention` routes by `tier` (Rendah = self management,
   Sedang = terbimbing + monitored, Tinggi = consultation/referral). `Support\Onboarding\Programs::build()` generates the
   program from `ExerciseLibrary` (seeded by slug) and REFUSES Risiko Tinggi and pediatric (safety block on the server).
   `program` = log latihan, `history`, `dashboard` = in-app reminders. Consultation/referral requests: `consultation_requests`, staff page
   `staff.consultations`. A Risiko Tinggi reassessment ends the running program. No push/email reminders, no video call yet.
7. Monitoring & Reassessment (PRD 7): `pages/patient/evaluation` (route `patient.evaluation`) re-runs the baseline
   assessment's instruments (shared `x-instrument-fields`) + NRS, global change, new complaint, side effects, barriers.
   `Support\Onboarding\Monitoring` compares with the baseline (MCID per instrument) and decides: progress (level + 1 and
   a variation), modify (adherence first, else lighter dose), reassess (worse, or 4+ weeks without improvement: paused),
   referral (drastic, emergencies escalate to a red-flag stop), maintenance (goal: Risiko Rendah, NRS <= 2, nothing worse:
   program ends, `Programs::buildMaintenance()`). Photo/video uploads are skipped for now.

## Rules
- Livewire/Volt pages keep their PHP block (layout, logic) at the top and the markup below the closing `?>`.
  Never overwrite a page file with a markup-only template. Auth pages must keep `#[Layout('layouts.guest')]`.
- Safety decisions (red flags) are never taken from browser input.
- Ask before deleting files or editing a migration that has already run. Never run `migrate:fresh` against a non-test database.
- This is health data: keep access checks (policies, clinic scope) and tests when changing related code.

## Open items
- Hardening (`prd/08-hardening.md`): H1–H7 done (app timezone is now `Asia/Jakarta` via `APP_TIMEZONE`; CI in
  `.github/workflows/tests.yml`; email setup in README; `User` implements `MustVerifyEmail`, so every page behind the
  `verified` middleware needs a confirmed email; the factory creates verified users). H8 is a report only.
- `PageSmokeTest` "renders every converted UI component" fails (x-ui.dialog inline `x-slot:trigger` renders `@endslot` as
  text). It is skipped on CI (`CI` env set) and still fails locally until fixed.
- Red-flag gaps vs PRD 3 (`prd/03-red-flag-screening.md`): "gangguan penglihatan mendadak" is missing, sudden numbness only
  covers the saddle area, the PRD 3 disclaimer lines are not shown. Pregnancy has no screening or domain of its own.
- Clinical review (`prd/10-clinical-review-and-licences.md`): W1 to W6 done (tags `clinical-w1-done`, `clinical-signed`).
  All 163 parameters are `approved` (rule set `2026.1`, decisions in `prd/clinical/decisions.csv`), signed by ONE reviewer
  (Dokter Umum); PRD 10 asks for a physiotherapist, the owner decided this GP review also covers physiotherapy (2026-10-27). Every clinical value, rule and safety text is in `prd/clinical/parameters.json` with an
  `@clinical P-XXX` tag in the code; adding, moving or changing one means updating the register (tests check both ways).
  Never change a clinical value or text except as a signed decision (W4). After a change, re-run
  `php artisan clinical:review-sheet` and `clinical:vignettes` (a test fails if the files are out of date).
  `php artisan clinical:status [--strict]` shows what is unreviewed. Licences: `prd/legal/instrument-licences.md`.
  W5 done: `clinical:gate` (config `clinical.signoff_required`, production by default) runs in `deploy.sh` before
  maintenance mode; `ALLOW_UNREVIEWED=1` overrides and is logged; CI only warns until the repo variable
  `CLINICAL_STRICT=true`. New assessments and programs store `clinical_version` (`config('clinical.version')`).
  W6 switches: `config('clinical.instruments.{odi,spadi,borg}.enabled')` (env `CLINICAL_*_ENABLED`, default on);
  `Instruments::enabled/available/active/title()`. Show instrument names through `Instruments::title()`, never `TITLES[]`.
- Licences: ODI, SPADI and Borg CR10 recorded as `granted` on the owner's statement (2026-10-27); grant date, fee,
  attribution text and expiry are not recorded yet in `prd/legal/instrument-licences.md`. Still open from PRD 10 §8: the
  signed review sheet stored outside the repo and named in the register. Any change to an approved value makes
  `clinical:status --strict` fail until re-approved.
- Pilot (`prd/11-pilot-deployment.md`): order E1, E2, E3, E4, E7, E5, E6, E10, then E8, E9, E11; plan first, wait for OK.
  E1 done: app locale `id` (`lang/id`), Indonesian verification and reset mail (`AppServiceProvider`), branded layout in
  `resources/views/vendor/mail`. Send mail only through code that cannot break an action: `App\Support\SafeMail` logs
  `mail.failed` (error level, user id + exception class only). `MAIL_ALWAYS_TO` redirects every message (staging).
  `php artisan mail:test {address}` writes `storage/app/last-mail-test`. Nothing may be queued (no worker,
  `QUEUE_CONNECTION=sync`). No email may contain a patient name or clinical details.
  E2 done: `config/pilot.php` (PILOT_MODE, REGISTRATION_MODE, ALERT_EMAIL, HEALTH_TOKEN, SUPPORT_*, DRAFT throttles used via
  `App\Support\Throttle::hit()`). `SecurityHeaders` middleware is global (noindex when pilot mode or staging); `/robots.txt`
  is a route (no static file). An https APP_URL forces https URLs and a secure session cookie. Indonesian, self-contained
  error pages in `resources/views/errors` (no DB/session/Vite). Database errors are logged as `database.error` with the
  SQL placeholders only. Demo seeders call `DemoSeeder::guard()` (local, staging, testing only).
  E3 done: `clinics.join_code` (`Clinic::findByJoinCode/regenerateJoinCode/registerUrl`, team page shows and renews it).
  `App\Support\Registration::mode()`: clinic_code (default, code required), open (optional), closed (invitations only;
  register links hidden). Registration is throttled per IP. First accounts: `pilot:create-admin`, `pilot:create-clinic`
  (idempotent, `--resend`; `App\Support\FirstAccounts`, `SetPasswordNotification`); never print a password or the link.
  Setting a password through an emailed link marks the email verified.
  E4 done: `/privasi`, `/syarat` from `resources/legal/*-id.md` (temporary until the marker `TEKS SEMENTARA: belum ditinjau
  pengacara` is removed; `Legal::hasPlaceholder()`). Consent gate: `consent` middleware (also Livewire persistent) on every
  logged-in app route; `/persetujuan` stores an append-only `consents` row (version + ticked statement keys). Statements
  and `consent_version` live in `config/legal.php`: change the version when a text changes. Factory users consent by
  default; use `User::factory()->withoutConsent()` to test the gate. The profile page shows "Permintaan data saya" and no
  longer the self-delete form (the component file is kept).
  E7 done: `scripts/build-release.ps1` (writes `RELEASE_COMMIT` into release.tar.gz), `scripts/deploy.sh <production|staging>`
  (checks APP_ENV, that the archive commit equals origin/main, the clinical gate and, in production pilot mode,
  `pilot:check`, all before maintenance mode; merges exactly that commit; writes `storage/app/revision.txt`),
  `scripts/smoke.sh <url> [--noindex]`, `scripts/README.md` (Indonesian, staging setup). The root `deploy.sh` is a stub that
  points to `scripts/deploy.sh`.
  E5 done: `scripts/backup-db.sh` (cron; temp `--defaults-extra-file`, never a password on a command line; gzip + gpg
  AES256; `--set-gtid-purged=OFF` when supported; `<BACKUP_DIR>/db-YYYYmmdd-HHMM.sql.gz[.gpg]` in UTC + `.counts`; keeps
  14 daily and 8 weekly, DRAFT) and `scripts/restore-drill.sh` (scratch DB only, refuses the live DB or user, compares
  counts, drops the restored tables, writes `last-restore-drill`). Shared code in `scripts/lib/backup-common.sh`. The app
  only reads results: `App\Support\Backups` (config `pilot.backup_dir`).
  E6 done: `App\Support\ErrorAlert` (registered first in `bootstrap/app.php`): one email per signature (class + file +
  line) per 15 min (DRAFT) to `ALERT_EMAIL`; throttle in files (`storage/framework/error-alerts`, not the database cache);
  emails and 8+ digit runs masked, database errors as SQL placeholders, path tokens masked, no input or query string;
  `storage/logs/alerts.log`. `php artisan alert:test`. `/health` (`HealthController`, header `X-Health-Token`, else 404;
  503 on any fail). `App\Support\Revision` reads `storage/app/revision.txt` (staff footer, alerts, /health).
  `SafeMail` writes `storage/app/last-mail-failure`.
  E10 done: `php artisan pilot:check` (`App\Support\PilotCheck`; PASS/WARN/FAIL, exit 1 on FAIL; on staging the real-patient
  checks only WARN; limits DRAFT: mail:test 7 days, backup 26 h, drill 35 days; licences read from the table in
  `prd/legal/instrument-licences.md`). `deploy.sh` runs it whenever `PILOT_MODE=true` (copies `storage/app` state files into
  the check checkout); `ALLOW_PILOT_FAIL=1` staging only, refused in production. Owner decision (a): production keeps
  `PILOT_MODE=false` + `NOINDEX=true` (`config('pilot.noindex')`) until go-live day; the legal placeholder fails it now.
  E8 done: `App\Support\Staff\StaffAlerts` via `StaffAlertObserver` (`#[ObservedBy]` on `RedFlagCheck` and
  `ConsultationRequest`, after commit): a new stop (created locked, or `stopped_at` changed) or a new open request emails
  clinic admins + the assigned therapist (all therapists if unassigned; platform admins without a clinic), active only.
  `StaffReviewNotification`: count + login link only, no name, no item type. Sent with `defer()` through `SafeMail`;
  30 min per recipient (DRAFT, cache). Demo seeders call `StaffAlerts::mute()` (in `DemoSeeder::guard()`). Tests use
  `withoutDefer()`.
  E9 done: `<x-pilot-ribbon />` after `<body>` in every page shell (app, guest, onboarding, welcome, legal, help; not the
  self-contained error pages): red STAGING on staging, "Uji coba (pilot)" when `PILOT_MODE=true`. `/bantuan` (route
  `help`, public) and `App\Support\Help` (SUPPORT_EMAIL/WHATSAPP/HOURS, WhatsApp normalised to 62..., feedback mailto
  with `ErrorAlert::safePath()` + revision only).
  E11 done: `php artisan pilot:metrics [--days=7] [--clinic=slug] [--json]` (`App\Support\PilotMetrics`, counts only,
  reads only; alerts from `storage/logs/alerts.log`), `prd/pilot/pilot-runbook.md` and `smoke-checklist.md` (Indonesian,
  owner edits `[perlu diisi]`), `prd/pilot/final-report.md` (DRAFT numbers, go-live checklist). Tag `pilot-ready` only on
  the owner's word.
- User management (`prd/12-user-management.md`, U1 and U2 done): platform admin pages `admin.clinics` (create a clinic with
  its admin, add an admin, deactivate/reactivate a clinic) and `admin.users` (search, filters, lock/unlock, set-password link for
  staff, resend verification). Clinic admin page `clinic.patient-accounts`. All actions go through `App\Support\Accounts`
  (policies `UserPolicy`, `ClinicPolicy`; log line `account.<action>` with ids only). An inactive clinic (`clinics.status`)
  locks out every account of that clinic (`User::lockOutReason()`, used by `EnsureActive` and `LoginForm`). Moving a
  patient to another clinic is deferred (privacy decision).
- CI/CD: `.github/workflows/deploy.yml` (after green `tests` on main; repo variable `CD_ENABLED=true`): build
  (`scripts/build-release.sh`) → staging (auto) → production (environment `production`, owner approval), same archive,
  `smoke.sh` after each. `scripts/ci-deploy.sh` sends it over SSH (secrets `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`, `DEPLOY_HOST`,
  `DEPLOY_PORT`, `DEPLOY_USER`; pinned host key). On the server the deploy key is forced to `~/bin/ci-deploy-gate.sh`
  (only `deploy <staging|production> <40-hex>`, archive on stdin, checks `RELEASE_COMMIT`, folders from
  `~/.config/telefisiorehab-deploy.conf`), which runs `scripts/deploy.sh`. Hostinger SSH port 65002.
- Exercise videos: `exercises.video_url` is empty; the program page shows a video link once it is filled.
- Staff side (`prd/09-therapist-clinic-side.md`): S1 to S4 done (S4.4 clinic join code for patients deferred). `therapist.dashboard`, `therapist.patients` and
  `therapist.patients.show` exist (rules in `App\Support\Staff\Attention` and `Progress`, rows in `PatientOverview`,
  access in `PatientPolicy`; demo data: `DemoSeeder`). Every denied staff action is a 403, also for a patient of
  another clinic (owner's decision): load a patient id from the browser without the clinic scope and let the policy
  answer. Staff access is audited with `Audit::record()` (append-only
  `patient_access_logs`); staff notes are `Patient::staffNotes()` (`patients.notes` is an old, unused column with the
  same name, do not confuse them). Charts: Alpine `chart` component in `resources/js/app.js`.
  S3 done: the "Program" tab (`livewire/staff/program-panel`) approves, adjusts, resumes, ends, marks the goal achieved
  and creates programs through `App\Support\Staff\ProgramActions` (rules in `ProgramRules`, access in `ProgramPolicy`).
  Items are never deleted: `program_exercises.removed_at`, and `Program::items()` skips removed ones (`allItems()` keeps
  them). `programs.review_type` drives the patient badge; `programs.ended_by` = ended by staff (patient is asked to
  reassess). S4: `clinic.dashboard` (figures in `ClinicStats`) and `clinic.team` (access in `ClinicPolicy`,
  `UserPolicy`). Assigning goes through `App\Support\Staff\Assignment` (claim, assign, release; audited).
  Invitations: `Invitations` (only the SHA-256 of the token is stored, single use; with mail `log`/`array` the team
  page shows the link to copy), accepted at `/invitation/{token}`. `users.deactivated_at`: the `EnsureActive`
  middleware (web group) and `LoginForm` lock deactivated users out; deactivating moves or releases their patients.
  DRAFT: `Attention::NO_ACTIVITY_DAYS` (5), `ProgramRules::HARD_MAX` (sets 5, reps 20, hold 60 s, minutes 45),
  `CREATED_EVALUATION_WEEKS` (2) and `Invitations::EXPIRES_DAYS` (7).
