# Daftar uji manual di staging (setiap rilis)

> PRD 11 E11. Jalankan setelah `bash scripts/deploy.sh staging release.tar.gz` dan
> `bash scripts/smoke.sh https://staging.telefisiorehab.com --noindex` hijau, **sebelum** rilis yang sama dipasang di
> production. Semua email staging sampai ke alamat `MAIL_ALWAYS_TO`. Akun demo memakai kata sandi `password`.

Rilis (commit): ________  Tanggal: ________  Penguji: ________

| # | Langkah | Akun | Hasil yang diharapkan | OK | Catatan |
| --- | --- | --- | --- | --- | --- |
| 1 | Daftar akun baru lewat `/register?clinic=KODE` (kode dari halaman Tim `admin.a@demo.test`) | akun baru | Kode terisi, akun dibuat, pasien masuk ke Klinik Sehat Jakarta | [ ] | |
| 2 | Verifikasi email | akun baru | Email berbahasa Indonesia sampai ke `MAIL_ALWAYS_TO`; tautan berfungsi | [ ] | |
| 3 | Persetujuan | akun baru | Halaman persetujuan muncul sekali, semua pernyataan wajib dicentang | [ ] | |
| 4 | Profil | akun baru | Usia dan IMT terhitung, kehamilan hanya untuk perempuan, maks. 3 tujuan | [ ] | |
| 5 | Skrining dengan red flag: jawab "Ya" pada satu tanda bahaya | akun baru | Program dihentikan, halaman berhenti tampil, halaman lain tertutup | [ ] | |
| 6 | Email staf | — | "Ada pasien yang perlu ditinjau" sampai (untuk admin dan terapis), tanpa nama dan detail | [ ] | |
| 7 | Buka red flag dengan catatan | `ani.a@demo.test` | Pasien terbuka lagi; catatan dan nama staf tersimpan | [ ] | |
| 8 | Asesmen klinis | akun baru | Domain terpilih, kuesioner bisa diisi, hasil dan kategori risiko tampil | [ ] | |
| 9 | Program latihan | akun baru | Rekomendasi sesuai risiko; program dibuat (Rendah/Sedang) | [ ] | |
| 10 | Catat latihan | akun baru | Log tersimpan, muncul di riwayat | [ ] | |
| 11 | Terapis melihat perkembangan | `ani.a@demo.test` | Pasien ada di daftar; grafik dan log terbaru tampil | [ ] | |
| 12 | Lupa kata sandi | akun baru | Email reset berbahasa Indonesia; kata sandi baru berfungsi | [ ] | |
| 13 | Keluar | semua | Kembali ke halaman awal; halaman aplikasi meminta login | [ ] | |
| 14 | `/bantuan` dan pita | — | Pita merah STAGING; 112/119, email, WhatsApp, jam layanan tampil | [ ] | |
| 15 | Backup semalam | SSH | Baris terakhir `backup.log` = `OK` dengan tanggal hari ini (UTC) | [ ] | |
| 16 | Revisi | `ani.a@demo.test` | Footer staf menunjukkan `v<commit rilis ini>` | [ ] | |

Hasil: [ ] lolos, boleh dipasang di production  [ ] tidak lolos (catat dan perbaiki dulu)
