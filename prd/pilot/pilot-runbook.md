# Runbook pilot TeleFisioRehab

> Dokumen kerja pemilik (PRD 11 E11). Bagian bertanda **[perlu diisi]** hanya Anda yang tahu. Perintah server dijalankan
> lewat SSH di folder aplikasi production, kecuali disebut lain. Angka bertanda DRAFT belum disepakati dengan klinik.

## 1. Peran dan kontak

| Peran | Nama | Kontak | Tugas |
| --- | --- | --- | --- |
| Pemilik (dukungan dan teknis) | [perlu diisi] | [perlu diisi] | Menjawab dukungan, deploy, backup, insiden |
| Admin klinik | [perlu diisi] | [perlu diisi] | Tim, kode klinik, membagi pasien ke terapis |
| Terapis | [perlu diisi] | [perlu diisi] | Meninjau red flag dan permintaan konsultasi, program pasien |
| Penasihat hukum | [perlu diisi] | [perlu diisi] | Insiden data, teks privasi dan syarat |

Keadaan darurat medis: **112** atau **119**. Aplikasi dan tim dukungan bukan layanan darurat (tertulis juga di `/bantuan`).

## 2. Onboarding klinik

1. Buat klinik dan admin-nya (email "atur kata sandi" terkirim ke admin):

   ```
   php artisan pilot:create-clinic "Nama Klinik" --admin-name="Nama Admin" --admin-email=admin@klinik.id
   ```

   Email tidak sampai? Ulangi dengan `--resend`.
2. Admin klinik masuk, membuka **Tim**, lalu mengundang setiap terapis (email undangan, berlaku 7 hari, DRAFT).
3. Admin klinik menyalin **kode klinik** dari halaman Tim. Tautan pendaftaran pasien: `https://telefisiorehab.com/register?clinic=KODE`.
   Kode bisa diganti ("Buat kode baru") bila tersebar ke orang yang salah; kode lama langsung tidak berlaku.
4. Berikan pasien lembar berikut (cetak atau kirim lewat klinik):

   > **Mulai TeleFisioRehab**
   > 1. Buka tautan pendaftaran dari klinik Anda (kode klinik sudah terisi).
   > 2. Isi nama, email dan kata sandi, lalu buka email verifikasi dari TeleFisioRehab (periksa folder spam).
   > 3. Baca dan setujui syarat serta kebijakan privasi.
   > 4. Lengkapi profil, lalu isi skrining dengan jujur. Bila aplikasi meminta Anda berhenti, hubungi klinik Anda.
   > 5. Ikuti program latihan dan catat setiap sesi. Nyeri bertambah berat? Berhenti dan hubungi klinik.
   >
   > Bukan untuk keadaan darurat: hubungi 112 atau 119. Bantuan: menu "Bantuan" di aplikasi.

## 3. Pelatihan staf (45 menit)

| Menit | Materi | Akun latihan (staging) |
| --- | --- | --- |
| 0–10 | Alur pasien: daftar dengan kode, persetujuan, profil, skrining, red flag, asesmen, program, catat latihan | `pasien01.a@demo.test` |
| 10–25 | Halaman terapis: dashboard (siapa perlu perhatian), daftar dan detail pasien, membuka red flag dengan catatan, permintaan konsultasi, tab Program (setujui, ubah, akhiri) | `ani.a@demo.test` |
| 25–35 | Admin klinik: dashboard klinik, tim, undangan, menonaktifkan staf, membagi pasien, kode klinik | `admin.a@demo.test` |
| 35–45 | Email "Ada pasien yang perlu ditinjau", siapa menjawab apa dan kapan, tanya jawab | — |

Semua akun demo memakai kata sandi `password`, **hanya di staging**.

## 4. Dukungan

- Jam layanan: sesuai `SUPPORT_HOURS` di `.env` (bawaan "Senin–Jumat, 09.00–17.00 WIB", DRAFT).
- Saluran: email `SUPPORT_EMAIL` dan WhatsApp `SUPPORT_WHATSAPP` (tampil di `/bantuan`).
- Waktu tanggap (DRAFT, sepakati dengan klinik):
  - masalah red flag atau pasien yang tidak bisa dibuka: **dalam 2 jam** pada jam layanan;
  - tidak bisa masuk, email tidak sampai: hari kerja yang sama;
  - lainnya dan masukan: dalam 2 hari kerja.
- Jangan pernah meminta pasien mengirim keluhan atau data kesehatan lewat email atau WhatsApp.

## 5. Insiden

### 5.1 Pasien red flag belum ditangani

Red flag berarti pasien diminta berhenti dan menemui tenaga kesehatan; staf klinik harus meninjau dan membukanya.

1. Lihat jumlahnya: `php artisan pilot:metrics` (baris "Red flag masih terbuka"), atau masuk sebagai admin platform ke
   halaman Red flag.
2. Lebih dari 1 hari kerja (DRAFT) tanpa tindakan: hubungi admin klinik lewat telepon.
3. Admin klinik tidak bisa dihubungi: [perlu diisi: siapa di klinik yang dihubungi berikutnya].
4. Jangan pernah membuka red flag atas nama klinik. Hanya staf klinik yang boleh, dengan catatan tertulis.

### 5.2 Insiden data (data terbuka untuk orang yang salah, akun dibobol, laptop hilang)

1. Hentikan dulu: nonaktifkan akun yang terlibat (halaman Tim, atau minta admin klinik), ganti kata sandi Anda, dan bila
   perlu `php artisan down`.
2. Simpan bukti: jangan hapus apa pun. Salin `storage/logs/`, tabel `patient_access_logs` (audit) dan backup terbaru ke
   tempat aman.
3. Catat: kapan diketahui, apa yang terjadi, data siapa (jumlah, bukan nama, di catatan ini), apa yang sudah dilakukan.
4. Hubungi penasihat hukum **pada hari yang sama**. Kewajiban memberi tahu pasien, klinik dan pihak berwenang, serta
   tenggat waktunya: [perlu diisi bersama penasihat hukum].
5. Beri tahu klinik sesuai perjanjian pilot.

### 5.3 Situs mati atau error

1. Tanda: alert dari monitor uptime (`/up`), alert error ke `ALERT_EMAIL`, atau laporan pengguna.
2. Periksa dari PC: `curl.exe -H "X-Health-Token: <token>" https://telefisiorehab.com/health`. Bagian `fail` menunjukkan
   penyebabnya (database, cache, penyimpanan, email, backup).
3. Di server: `tail -n 50 storage/logs/laravel-$(date +%F).log` dan `tail storage/logs/alerts.log`.
4. Situs tertinggal dalam mode pemeliharaan setelah deploy gagal: perbaiki kesalahannya, lalu `php artisan up`.
5. Hostinger sendiri bermasalah: cek status di hPanel, hubungi dukungan Hostinger.
6. Beri tahu admin klinik bila lebih dari 1 jam (DRAFT).

## 6. Rollback (membatalkan rilis)

1. Di PC: `git revert <commit>` (commit yang bermasalah), push ke `main`, tunggu CI hijau.
2. Bangun ulang: `.\scripts\build-release.ps1`, uji di staging (`bash scripts/deploy.sh staging release.tar.gz`), lalu
   production.
3. **Jangan pernah** `git reset` pada `main` atau force-push, dan jangan mengedit file langsung di server.
4. Migrasi database yang sudah berjalan tidak ikut dibatalkan oleh revert. Bila rilis berisi migrasi, tanyakan dulu
   sebelum rollback.
5. Memulihkan backup ke database live adalah upaya terakhir (data sejak backup hilang). Latih dulu dengan
   `scripts/restore-drill.sh` dan putuskan bersama klinik.

## 7. Pemeriksaan mingguan (setiap [perlu diisi: hari])

- [ ] `php artisan pilot:metrics` (simpan hasilnya untuk laporan ke klinik).
- [ ] Red flag dan permintaan konsultasi yang masih terbuka: semuanya sudah ada yang menangani?
- [ ] `storage/logs/alerts.log`: alert baru? Sudah ditindaklanjuti?
- [ ] `backup.log`: setiap malam `OK`. Unduh backup `.gpg` terbaru ke tempat di luar server.
- [ ] `php artisan pilot:check`: tidak ada FAIL.
- [ ] Bulanan: `bash scripts/restore-drill.sh` lulus.
- [ ] Masukan dari klinik dan pasien (email "Kirim masukan"): dicatat dan dijawab.

## 8. Akhir pilot

- [ ] Wawancara masukan dengan admin klinik dan terapis; ringkasan `pilot:metrics --days=<lama pilot>`.
- [ ] Data: dikembalikan dan/atau dihapus sesuai perjanjian pilot [perlu diisi: cara dan tenggat yang disepakati].
- [ ] Backup terakhir dibuat dan disimpan atau dimusnahkan sesuai perjanjian.
- [ ] Akun staf dan pasien dinonaktifkan bila pilot tidak dilanjutkan.
- [ ] `PILOT_MODE` dan pita pilot disesuaikan dengan keputusan berikutnya.
