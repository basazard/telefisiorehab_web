# Skrip rilis dan deploy (PRD 11 E7)

| Skrip | Dijalankan di | Gunanya |
| --- | --- | --- |
| `build-release.ps1` | PC Anda (PowerShell) | Membuat `release.tar.gz` (vendor, aset, dan commit yang dibangun) dari `main` terbaru di GitHub |
| `deploy.sh` | Server (SSH), di folder aplikasi | Memeriksa rilis, lalu memasangnya di staging atau production |
| `smoke.sh` | PC (Git Bash) atau server | Memeriksa situs yang sudah terpasang: halaman publik dan header keamanan |
| `backup-db.sh` | Server, lewat cron harian | Backup database terenkripsi, menyimpan 14 harian dan 8 mingguan (DRAFT) |
| `restore-drill.sh` | Server (SSH), sebelum go-live lalu bulanan | Memulihkan backup terbaru ke database percobaan dan memeriksa isinya |

## Alur setiap rilis

1. Pastikan semua perubahan sudah di-push ke `main` dan CI hijau.
2. Di PC: `.\scripts\build-release.ps1` membuat `release.tar.gz` di Desktop dan mencetak commit-nya.
3. Unggah `release.tar.gz` ke folder aplikasi **staging** di server, lalu lewat SSH:
   `bash scripts/deploy.sh staging release.tar.gz`
4. Dari PC: `bash scripts/smoke.sh https://staging.telefisiorehab.com --noindex`, lalu jalankan daftar uji manual
   (`prd/pilot/smoke-checklist.md`, E11).
5. Bila staging lolos, unggah **arsip yang sama** ke folder aplikasi production dan jalankan
   `bash scripts/deploy.sh production release.tar.gz`, lalu `bash scripts/smoke.sh https://telefisiorehab.com --noindex`.

Jangan push ke `main` di antara langkah 2 dan 5: `deploy.sh` menolak arsip yang tidak dibangun dari commit `origin/main`
saat itu. Bila `main` sudah berubah, bangun ulang arsipnya.

## Apa yang diperiksa `deploy.sh` sebelum situs masuk mode pemeliharaan

Bila salah satu gagal, deploy berhenti dan situs yang sedang berjalan tidak berubah.

- Nama lingkungan (`staging` atau `production`) sama dengan `APP_ENV` di `.env` folder itu.
- Arsip dibangun dari commit yang sekarang ada di `origin/main` (file `RELEASE_COMMIT` di dalam arsip).
- Aturan klinis sudah disetujui (`php artisan clinical:gate`, PRD 10). Pengecualian `ALLOW_UNREVIEWED=1` dicatat di
  `storage/logs/deploy-overrides.log` dan tidak boleh dipakai bila ada pasien sungguhan.
- `PILOT_MODE=true`: pemeriksaan go-live `php artisan pilot:check` (lihat bagian di bawah). Di production harus lolos,
  tanpa pengecualian. Di staging ini latihan: bila gagal, `ALLOW_PILOT_FAIL=1` boleh dipakai (dicatat), di production ditolak.

`DEPLOY_CHECK_ONLY=1 bash scripts/deploy.sh <lingkungan> release.tar.gz` hanya menjalankan pemeriksaan.
Setelah deploy, commit yang berjalan tertulis di `storage/app/revision.txt`.

## Menyiapkan staging (sekali)

1. **hPanel:** tambahkan subdomain `staging.telefisiorehab.com`, aktifkan SSL, buat database MySQL dan user **terpisah**
   dari production.
2. **Document root:** arahkan subdomain ke folder `public/` aplikasi staging, dengan cara yang sama seperti production
   **[perlu diisi: cara yang dipakai production, mis. symlink `public_html` atau document root di hPanel]**.
3. **SSH:** `git clone https://github.com/basazard/telefisiorehab_web.git <folder staging>`, lalu di folder itu
   `cp .env.example .env` dan `php artisan key:generate`.
4. **`.env` staging** (isi nilai Anda sendiri; jangan pernah di-commit):

   ```
   APP_ENV=staging
   APP_DEBUG=false
   APP_URL=https://staging.telefisiorehab.com
   DB_DATABASE=<database staging>
   DB_USERNAME=<user staging>
   DB_PASSWORD=<kata sandi>
   MAIL_MAILER=smtp
   MAIL_HOST=smtp.hostinger.com
   MAIL_PORT=465
   MAIL_USERNAME=<mailbox>
   MAIL_PASSWORD=<kata sandi mailbox>
   MAIL_FROM_ADDRESS=<mailbox>
   MAIL_ALWAYS_TO=<alamat Anda>      # wajib di staging: semua email hanya ke Anda
   PILOT_MODE=true
   REGISTRATION_MODE=clinic_code
   SUPPORT_EMAIL=<email dukungan>
   SESSION_LIFETIME=60
   SESSION_SAME_SITE=lax
   LOG_CHANNEL=daily
   LOG_DAILY_DAYS=14
   LOG_LEVEL=warning
   ```

5. **Rilis pertama:** bangun dan unggah `release.tar.gz`, jalankan `bash scripts/deploy.sh staging release.tar.gz`, lalu
   `php artisan db:seed --class=DemoSeeder` (data demo hanya boleh di staging dan local).
6. **Periksa:** `bash scripts/smoke.sh https://staging.telefisiorehab.com --noindex` harus hijau, dan email dari staging
   (daftar akun, lupa kata sandi) hanya sampai ke alamat `MAIL_ALWAYS_TO`.

## Backup dan uji pemulihan (E5)

Backup berjalan dari cron, tidak pernah dari aplikasi. Kata sandi database tidak pernah muncul di baris perintah.

1. **Passphrase enkripsi** (sekali per server), di luar folder aplikasi:

   ```
   mkdir -p ~/.secrets && chmod 700 ~/.secrets
   openssl rand -base64 48 > ~/.secrets/backup-passphrase && chmod 600 ~/.secrets/backup-passphrase
   cat ~/.secrets/backup-passphrase
   ```

   Simpan isi passphrase itu di password manager Anda. **Tanpa passphrase, backup tidak bisa dibuka.**
2. **`.env` setiap lingkungan** (path absolut):

   ```
   BACKUP_DIR=/home/<user>/backups/telefisiorehab/<production atau staging>
   BACKUP_PASSPHRASE_FILE=/home/<user>/.secrets/backup-passphrase
   BACKUP_DRILL_DB_DATABASE=<database percobaan yang KOSONG>
   BACKUP_DRILL_DB_USERNAME=<user database percobaan>
   BACKUP_DRILL_DB_PASSWORD=<kata sandinya>
   ```

   Buat database percobaan dan user-nya di hPanel. Jangan pernah memakai database atau user yang sedang dipakai
   aplikasi: skrip uji pemulihan menolaknya.
3. **Cron di hPanel**, satu per lingkungan. Jam server memakai UTC, jadi 19:00 UTC = 02:00 WIB:

   ```
   0 19 * * *   cd /home/<user>/<folder aplikasi> && bash scripts/backup-db.sh
   ```

   Hasilnya: `db-YYYYmmdd-HHMM.sql.gz.gpg` (waktu UTC) dan `.counts` di `BACKUP_DIR`, satu baris per backup di
   `backup.log`. Bila gagal, `backup.log` mencatat langkah yang gagal.
4. **Uji pemulihan:** `cd <folder aplikasi> && bash scripts/restore-drill.sh` sebelum go-live, lalu setiap bulan. Hasil
   harus `OK` untuk setiap tabel. Database percobaan dikosongkan lagi setelahnya.
5. **Salinan di luar server:** setiap minggu unduh file `.gpg` terbaru (hPanel File Manager atau SFTP) ke tempat yang
   aman di luar server. Tanpa passphrase file itu tidak bisa dibaca.
6. **Backup bawaan Hostinger:** catat apa yang dicakup paket Anda. Kita tidak mengandalkannya.

## Pemantauan dan alert error (E6)

1. **`.env` setiap lingkungan:**

   ```
   ALERT_EMAIL=<alamat Anda>
   HEALTH_TOKEN=<hasil: openssl rand -hex 32>
   ```

   Lalu `php artisan config:cache` (atau deploy ulang).
2. **Uji alert:** `php artisan alert:test` mengirim satu email alert. Menjalankannya lagi dalam 15 menit tidak mengirim
   apa pun (satu email per jenis error per 15 menit, DRAFT). Isi alert: waktu, lingkungan, revisi, alamat halaman tanpa
   query string, user id, jenis error dan pesan singkat. Tidak pernah nama, email, isian formulir atau data kesehatan.
   Setiap alert dicatat satu baris di `storage/logs/alerts.log`.
3. **Cek kesehatan:** dari PC

   ```
   curl.exe -H "X-Health-Token: <token>" https://staging.telefisiorehab.com/health
   ```

   Hasilnya JSON: `ok`, `warn` atau `fail` untuk database, cache, penyimpanan, pengaturan email, `mail:test` terakhir,
   kegagalan email terakhir, umur backup terbaru (gagal bila lebih dari 26 jam, DRAFT), uji pemulihan terakhir dan
   revisi. Kode 503 bila ada yang `fail`. Tanpa token yang benar halaman ini 404.
4. **Monitor uptime dari luar** (misalnya UptimeRobot, gratis): pantau `https://telefisiorehab.com/up` setiap 5 menit
   dengan alert ke email Anda. Paket gratis tidak bisa mengirim header, jadi `/health` dicek manual.
5. Revisi yang berjalan tampil di bagian bawah halaman staf: "Aturan klinis 2026.1 · v<commit>".

## Pemeriksaan go-live: `php artisan pilot:check` (E10)

Menampilkan tabel PASS, WARN dan FAIL. Satu FAIL saja berarti belum siap go-live (kode keluar 1). Jalankan kapan saja
lewat SSH di folder aplikasi; `deploy.sh` menjalankannya sendiri bila `PILOT_MODE=true`.

**Sebelum hari go-live** production memakai `PILOT_MODE=false` dan `NOINDEX=true` (situs tetap tidak masuk mesin
pencari). Pada hari go-live: ubah ke `PILOT_MODE=true`, `php artisan config:cache`, lalu `php artisan pilot:check` harus
tanpa FAIL.

| Pemeriksaan | Bila FAIL |
| --- | --- |
| APP_ENV, APP_DEBUG, APP_URL https, Timezone | `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `APP_TIMEZONE=Asia/Jakarta` |
| Mail settings | `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_FROM_ADDRESS` |
| mail:test | `php artisan mail:test <alamat Anda>` (harus berhasil dalam 7 hari terakhir) |
| MAIL_ALWAYS_TO | Kosongkan di production (di staging justru wajib diisi) |
| Backup, Restore drill | Cron `backup-db.sh` (backup terbaru < 26 jam) dan `restore-drill.sh` (dalam 35 hari) |
| Clinical sign-off | `php artisan clinical:status`; hapus `CLINICAL_SIGNOFF_REQUIRED` dari `.env` |
| Instrument licences | Status `granted` di `prd/legal/instrument-licences.md`, atau matikan instrumennya |
| Legal texts | Teks privasi dan syarat sudah ditinjau pengacara (penanda `TEKS SEMENTARA` dihapus) |
| Demo accounts | Database ini berisi data demo (`@demo.test`): jangan pernah seed database pilot |
| REGISTRATION_MODE | `clinic_code` atau `closed`, bukan `open` |
| Admins | `php artisan pilot:create-admin` dan `pilot:create-clinic` |
| Revision | Deploy dengan `scripts/deploy.sh` |
| HEALTH_TOKEN, ALERT_EMAIL | Lihat bagian E6 |

WARN tidak menghalangi go-live, tetapi sebaiknya dibereskan: `SUPPORT_EMAIL` kosong, `QUEUE_CONNECTION` bukan `sync`,
`LOG_LEVEL=debug`, versi persetujuan masih `draft`. Di staging, pemeriksaan yang hanya berlaku untuk pasien sungguhan
(APP_ENV, akun demo, MAIL_ALWAYS_TO, teks hukum, REGISTRATION_MODE) hanya WARN.

## Email untuk staf (E8)

Bila pasien dihentikan karena tanda bahaya, atau meminta konsultasi atau rujukan, staf klinik mendapat email
"Ada pasien yang perlu ditinjau". Penerimanya: admin klinik dan terapis pasien itu (semua terapis klinik bila pasien belum
punya terapis); untuk pasien tanpa klinik, admin platform. Email hanya berisi jumlah hal yang menunggu dan tombol masuk:
tanpa nama pasien dan tanpa detail apa pun. Paling banyak satu email per orang setiap 30 menit (DRAFT). Bila server email
gagal, pasien tetap berjalan normal (dicatat sebagai `mail.failed`).

Tidak ada pengaturan baru. Di staging semua email ini sampai ke alamat `MAIL_ALWAYS_TO`. Seeder demo tidak mengirim email.

## Pita pilot, bantuan dan masukan (E9)

- Staging menampilkan pita merah "STAGING" di setiap halaman. Situs dengan `PILOT_MODE=true` menampilkan pita
  "Uji coba (pilot)" dengan tautan "Bantuan" dan "Kirim masukan". Selain itu tidak ada pita.
- `/bantuan` (tanpa login): nomor darurat 112/119, email dan WhatsApp dukungan, jam layanan.
- "Kirim masukan" membuka email ke `SUPPORT_EMAIL` berisi alamat halaman (tanpa query string) dan versi aplikasi saja.
- `.env` setiap lingkungan:

  ```
  SUPPORT_EMAIL=<email dukungan>
  SUPPORT_WHATSAPP=<nomor, mis. 0812...>
  SUPPORT_HOURS="Senin–Jumat, 09.00–17.00 WIB"
  ```