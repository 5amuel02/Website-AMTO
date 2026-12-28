# Catatan Perubahan AMTO

Catatan ini untuk divisi lain yang menarik perubahan dari GitHub. Isinya menjelaskan apa yang berubah, apa yang tidak berubah, dan langkah yang perlu dijalankan setelah pull.

Tanggal catatan: 28 Desember 2026.

## Yang perlu dilakukan setelah pull

1. LMS lokal sekarang memakai port **8081**, bukan 8080.
   - LMS: `http://localhost:8081`
   - Portal TATC: `http://localhost:5173`
   - API portal: `http://localhost:3001`
   - MariaDB: `3307`
2. Salin `tatcwebreact/.env.example` bila file `.env` lokal masih menunjuk ke `http://localhost:8080`. Nilai yang benar: `VITE_LMS_URL=http://localhost:8081`.
3. Apache harus mendengarkan port 8081. Mengganti teks di repo saja tidak memindahkan port Apache.
4. Terapkan gaya navbar LMS yang tersimpan di database tema:

```powershell
C:\moodle\server\php\php.exe C:\moodle\server\moodle\scripts\apply_tatc_lms_theme.php
```

Script itu membaca `public/amto/theme/tatc-boost.scss`, menyimpannya ke tema Boost, lalu membersihkan cache. Tanpa langkah ini, file navbar sudah baru tetapi warna, hover, dan pill tab bisa masih memakai gaya lama.

5. Buka ulang LMS dan lakukan refresh keras (`Ctrl+F5`).
6. Kolom database baru ditambahkan otomatis saat halaman AMTO dibuka lewat `amto_ensure_tables()`. Tidak perlu impor SQL manual untuk perubahan ini.

## Ringkasan perubahan

### 1. Port LMS menjadi 8081

Beberapa file masih menulis 8080. Fallback `wwwroot`, contoh env portal, CORS API, skrip nyalakan server, dan tautan prototipe sekarang memakai 8081. Port 8080 tetap diizinkan di CORS supaya mesin lama tidak langsung putus.

### 2. Menu admin LMS

Menu admin tidak lagi membaca menu kustom yang tersimpan. Susunan yang tampil:

- Dashboard
- Registrasi & Peserta
- Program & Jadwal
- Kelas
- Ujian & Sertifikat
- More, berisi Sistem & Keamanan serta Security & Audit Trail

Tab **Kelas** membuka `/amto/repository.php`. Menu peserta dan instruktur tidak diubah. Pengaturan situs tetap ada di More, Sistem & Keamanan, Pengaturan Sistem.

Di dashboard admin, tombol yang sebelumnya bertuliskan LMS Repository sekarang bertuliskan **Kelas**. Tujuannya tetap `/amto/repository.php`.

### 3. Hapus kelas dari kartu

Pada daftar kelas, admin dan training manager melihat menu titik tiga di pojok kanan atas kartu. Bentuk kartu tidak diubah.

- Aksi **Hapus kelas** meminta konfirmasi.
- Data tidak dihapus permanen. Status jadwal menjadi `Voided`, lalu hilang dari daftar kelas aktif.
- Instruktur, asesor, dan peserta tidak mendapat menu ini.

### 4. Tugas dan quiz setelah deadline

Saat membuat atau mengubah tugas/quiz, pengajar atau admin memilih salah satu:

- **Tidak bisa dikerjakan atau dikumpulkan lagi.** Setelah waktu habis, peserta tidak bisa mengirim.
- **Masih bisa dikerjakan, dan statusnya menjadi Terlambat.** Pengiriman setelah deadline tetap diterima dan ditandai Terlambat.

Aturan tambahan:

- Form baru default-nya menutup pengerjaan setelah waktu habis.
- Data lama yang sudah ada tetap boleh dikerjakan terlambat sampai tugas atau quiz itu diedit dan disimpan ulang.
- Deadline quiz sekarang memakai tanggal dan jam, sama seperti tugas.
- Quiz lama yang hanya punya tanggal tetap ditutup pukul 23.59 WIB.
- Penolakan dicek di server, bukan hanya disembunyikan di tombol.

Kolom baru:

- `amto_assignments.allow_late`
- `amto_exams.allow_late`
- `amto_exam_results.is_late`

### 5. Video materi kelas

Materi kelas bisa berupa unggahan video atau tautan video. Batas unggah video 2 GB. Pemutaran video mendukung loncatan waktu, jadi file besar tidak diunduh ulang seluruhnya setiap kali digeser.

### 6. Tampilan LMS diselaraskan dengan portal TATC

Perubahan ini hanya tampilan. Alur, menu, dan hak akses tidak diubah oleh bagian ini.

- Logo navbar LMS memakai logo TEL-UATC yang sama dengan portal.
- Tab yang sedang dibuka memakai pill merah muda, teks merah, dan garis tepi tipis.
- Saat kursor diarahkan ke tab, warnanya menjadi merah muda tipis.
- Tombol Portal Web TATC memakai tombol merah seperti tombol utama portal.
- Hover tombol, panel, dan kartu kelas mengikuti bayangan dan garis tepi merah portal TATC.
- Bentuk kartu kelas tetap seperti sebelumnya. Yang berubah hanya efek hover dan menu titik tiga.

### 7. Pendaftaran dipisah per program

Akun LMS dan pendaftaran program sekarang terpisah.

- Satu peserta bisa punya beberapa baris pendaftaran, satu baris untuk satu program.
- Pendaftaran baru wajib memilih program. Program yang sudah diajukan atau sudah disetujui tidak bisa diajukan ulang.
- Satu program yang disetujui cukup untuk membuka akun LMS.
- Program lain tetap menunggu verifikasi admin. Masuk LMS tidak berarti semua program sudah disetujui.
- Password LMS boleh dikosongkan jika peserta sudah punya pendaftaran yang disetujui.
- Form portal tetap tersedia setelah akun LMS aktif, supaya peserta bisa daftar program lain.
- Tombol **Daftar Program Ini** di jadwal membuka form portal dengan program itu sudah terpilih.

### 8. Akses kelas mengikuti program yang disetujui

- Peserta hanya melihat kelas yang pendaftarannya sudah disetujui.
- Membuka kelas yang belum disetujui menampilkan pesan bahwa kelas belum terbuka.
- Membuka kelas tidak lagi mendaftarkan peserta secara otomatis.
- Jumlah peserta di Program & Jadwal hanya menghitung pendaftaran yang disetujui.
- Quiz dan tugas peserta juga dibatasi ke program yang sudah disetujui.
- Peserta Moodle yang belum punya satu pun pendaftaran disetujui tidak bisa masuk lewat SSO.

### 9. Daftar verifikasi admin

- Ringkasan atas berlabel **Semua Program**. Jika dibuka dari tombol Pendaftar, ada bagian terpisah **Khusus Program Ini**.
- Daftar menampilkan paling banyak 10 baris. Baris ke-11 dan seterusnya ada di halaman berikutnya.
- Filter yang tersedia: status, program, dan pencarian nama, username, atau nomor registrasi.
- Kotak daftar verifikasi dilebarkan sampai 1280px supaya kolom muat tanpa scroll samping di layar biasa.

### 10. Status jadwal dan lebar tabel Program & Jadwal

- Admin dan training manager bisa mengubah status batch menjadi Open Registration, Ongoing, atau Completed.
- Perubahan status LMS ikut diselaraskan ke status batch di portal jika database portal tersedia.
- Kotak tabel Program & Jadwal dilebarkan sampai 1200px supaya kolom muat tanpa scroll samping di layar biasa.

## Yang tidak berubah

- Menu peserta dan instruktur.
- Cara membuka kelas yang sudah disetujui: kartu kelas dan tabel jadwal tetap masuk ke halaman silabus kelas yang sama.
- Penghapusan kelas dari halaman jadwal tetap memakai status void seperti sebelumnya.
- Admin, instruktur, dan peran staf lain tetap bisa masuk LMS seperti sebelumnya.

## File utama

- `public/amto/lib.php` — kolom baru, aturan deadline, akses kelas yang disetujui, dan gaya bersama
- `public/amto/registrasi.php` — pendaftaran per program, filter, pagination, dan lebar daftar verifikasi
- `public/amto/jadwal.php` — hitungan peserta yang disetujui, ubah status batch, dan lebar tabel
- `public/amto/repository.php` — kartu kelas, hapus kelas, tugas, quiz, video, dan batas kelas peserta
- `public/amto/ujian_logbook.php` — deadline quiz, tugas terlambat, status Terlambat, dan batas program peserta
- `public/amto/download.php` — pemutaran video per bagian
- `tatcwebreact/src/pages/portal/ParticipantRegistration.jsx` — form daftar program lain
- `tatcwebreact/backend/app/api/[...path]/route.js` — simpan pendaftaran per program
- `public/lib/classes/navigation/output/primary.php` — menu admin
- `public/theme/boost/templates/navbar.mustache` — logo dan tombol portal
- `public/amto/theme/tatc-boost.scss` — gaya navbar yang harus diterapkan ke database tema
- `scripts/apply_tatc_lms_theme.php` — pemasang gaya tema setelah pull
