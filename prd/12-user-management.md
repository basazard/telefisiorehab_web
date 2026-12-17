# PRD 12: User management (platform admin screens and patient accounts), TeleFisioRehab

> **Status:** U1 and U2 built (2026-12-17) · **Branch:** `main` · **Tag:** `users-u1-u2-done`
> **Read first:** `CLAUDE.md`, `prd/09` (staff side, S4 team page), `prd/11` (E3 first accounts, E8 staff alerts).

## 1. Goal

During the pilot, the owner (platform admin) and the clinic admin can handle every account problem in the app, without SSH
and `php artisan`: create a clinic with its admin, find any account, lock or unlock it, resend a set-password or
verification email, and see patients who registered but never finished.

## 2. What already existed

- Clinic admin, `clinic.team`: invite therapists, cancel invitations, deactivate or reactivate therapists (patients moved
  or released), show and renew the join code.
- `pilot:create-admin`, `pilot:create-clinic` (CLI only), `users.deactivated_at` with `EnsureActive` and `LoginForm`.
- `clinics.status` (`active`) and `Clinic::findByJoinCode()` (active clinics only), never switchable.

## 3. Work packages

### U1. Platform admin screens

- `admin.clinics` (`/admin/clinics`): every clinic with join code, status, number of active staff and patients, and its
  clinic admins. Actions:
  - **Create a clinic with its first clinic admin** (clinic name, admin name, admin email). Refuses a clinic name that
    exists (a typo must not silently reuse a clinic) and an email that is already used. Sends the set-password email
    (`FirstAccounts`), never shows the link.
  - **Add a clinic admin** to an existing clinic (same checks, same email).
  - **Deactivate / reactivate a clinic.** An inactive clinic: its join code stops working, and **every account of that
    clinic (staff and patients) is locked out** at login and at the next request, with its own message. Nothing is
    deleted; reactivating restores access.
- `admin.users` (`/admin/users`): all accounts, search by name or email, filter by role, clinic and status, 25 per page.
  Shows role, clinic, email confirmed, patient setup finished, status. Actions:
  - deactivate / reactivate any account except their own (a therapist's patients are released, as on the team page);
  - send a new set-password link (staff accounts only; patients use "lupa kata sandi");
  - resend the verification email (unconfirmed accounts).
- Navigation for the platform admin: Klinik, Pengguna, Red flags, Konsultasi. Home stays the red-flag page (safety first).

### U2. Patient accounts for the clinic admin

- `clinic.patient-accounts` (`/clinic/patients`): the clinic's patient accounts (clinic scope), search, filter "Belum
  selesai" (email not confirmed or profile not finished) and "Nonaktif". Shows registered date, email confirmed,
  profile finished, therapist, status.
- Actions: deactivate / reactivate a patient account of the own clinic, resend the verification email.
- Therapists do not get this page (account actions are for the clinic admin, as for staff).

### Rules for both

- All actions go through `App\Support\Accounts` and are authorised by `UserPolicy` / `ClinicPolicy`. Ids come from the
  browser without the clinic scope; the policy answers (403 for another clinic).
- A clinic admin manages therapists and patients of the own clinic only, never another admin, never themselves.
  A platform admin manages every account except their own.
- Every action writes one log line `account.<action>` with ids only (who, target user or clinic). No names, no emails.
- Mail goes through `SafeMail`; a failure shows a message and never breaks the action. Resending verification uses the
  existing throttle `verification_resend` per target user.

## 4. Deferred (owner decision needed)

- **Moving a patient to another clinic.** Their data sits in about 8 clinic-scoped tables, including append-only staff
  notes written by the old clinic. Needs a privacy decision (does the new clinic see the old clinic's notes?).
- Changing a staff member's role, handling "Permintaan data saya", an account-history page (the log lines above are the
  record for now).

## 5. Location

`app/Support/Accounts.php`, `app/Policies/UserPolicy.php`, `app/Policies/ClinicPolicy.php`, `User::isLockedOut()`,
`Clinic::isActive()`, `resources/views/livewire/pages/admin/{clinics,users}.blade.php`,
`resources/views/livewire/pages/clinic/patient-accounts.blade.php`, tests `tests/Unit/Flow/UserManagementTest.php`.
