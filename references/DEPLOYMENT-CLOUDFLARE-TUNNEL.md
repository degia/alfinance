# Rencana Production Alfinance dengan Cloudflare Tunnel

> Status: **perubahan kode §3 sudah diterapkan** (belum di-commit); setup Cloudflare dan server belum.
> Disusun: 14 Desember 2026

## 1. Gambaran arsitektur

```
Pengguna ──HTTPS──▶ Cloudflare Edge (TLS, WAF, DDoS, Access)
                          │  koneksi keluar (outbound) dari server, tanpa port terbuka
                          ▼
┌──────────────────────── Server production (Docker) ────────────────────────┐
│  cloudflared ──http──▶ app (nginx + php-fpm :80)                            │
│                         queue (horizon)   scheduler (schedule:work)         │
│                         redis             (DB & SMTP: konfigurasi lama)     │
└─────────────────────────────────────────────────────────────────────────────┘
```

Kenapa memakai Tunnel:
- Server **tidak perlu IP publik atau port 80/443 terbuka**. `cloudflared` membuat koneksi keluar ke Cloudflare.
- TLS/sertifikat diurus Cloudflare, jadi tidak perlu certbot di server.
- Dapat WAF, rate limiting, dan **Cloudflare Access** (login SSO/OTP) untuk mengunci `/horizon` dan `/telescope`.

## 2. Kondisi sebelum perubahan (hasil audit repo)

| Area | Kondisi sekarang | Dampak di belakang Tunnel |
|---|---|---|
| `docker-compose.yml` | `app` mem-publish `${APP_PORT:-8087}:80` ke semua interface | Port terbuka melewati Cloudflare; **harus ditutup** |
| `bootstrap/app.php` | Belum ada `trustProxies` | Laravel mengira request `http://`: URL/redirect jadi `http`, risiko *mixed content*, IP klien selalu IP container cloudflared (throttle login kena semua user) |
| `.env.example` | `APP_ENV=local`, `APP_DEBUG=true`, `TELESCOPE_ENABLED=true`, `LOG_LEVEL=debug` | Harus diubah untuk production |
| Session | `SESSION_SECURE_COOKIE` tidak di-set | Cookie sesi bisa terkirim tanpa flag `Secure` |
| `nginx/conf.d/app.conf` | Tanpa `client_max_body_size` (default 1 MB) | Upload/restore backup JSON > 1 MB gagal (413) |
| Database & SMTP | Sudah dikonfigurasi di `.env` server | **Tidak diubah**: tetap memakai `DB_*` dan `MAIL_*` yang ada |
| Horizon/Telescope | Gate sudah `isAdmin()` | Sudah aman di level aplikasi; Cloudflare Access jadi lapisan kedua |
| Deploy | `scripts/deploy-prod.sh` / `deploy.sh` (cron polling) | Tetap bisa dipakai, cukup tambahkan service `cloudflared` |

## 3. Perubahan kode (sudah diterapkan)

| File | Perubahan |
|---|---|
| `bootstrap/app.php` | `trustProxies(at: '*')` untuk header `X-Forwarded-Proto/Host/Port`, jadi Laravel tahu request aslinya HTTPS. **`X-Forwarded-For` sengaja tidak dipercaya**: Cloudflare menambahkan IP ke nilai kiriman klien, sehingga entri paling kiri bisa dipalsukan untuk melewati throttle login. |
| `nginx/conf.d/app.conf` | `client_max_body_size 20M`; modul realip membaca `CF-Connecting-IP` (selalu ditimpa Cloudflare) dari jaringan privat Docker. Hasilnya `REMOTE_ADDR` di PHP = IP pengunjung asli. |
| `docker-compose.prod.yml` (baru) | `app` tanpa port publik (`ports: !reset []`), service `cloudflared` (versi di-pin `2026.12.0`, token dari `.env`). Tidak menambah service database; DB & SMTP tetap dari `.env` yang ada. |
| `.env.production.example` (baru) | Daftar nilai yang ditambah/diubah di `.env` server: `COMPOSE_FILE`, token tunnel, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` https, `SESSION_SECURE_COOKIE=true`, `TELESCOPE_ENABLED=false`. Bagian `DB_*`, `MAIL_*`, dan `APP_KEY` sengaja dibiarkan. |
| `scripts/deploy-prod.sh`, `scripts/deploy.sh` | `docker compose up -d` tanpa daftar service agar `cloudflared` ikut menyala; `deploy-prod.sh` memberi peringatan bila `COMPOSE_FILE` belum memuat `docker-compose.prod.yml`. |

Syarat keamanan: `trustProxies('*')` dan `set_real_ip_from` jaringan privat **hanya aman bila port app tidak bisa dijangkau dari luar**. Karena itu `docker-compose.prod.yml` wajib dipakai di production, ditambah firewall yang menolak inbound.

Cara pakai di server: tambahkan/ubah nilai dari `.env.production.example` ke `.env` yang sudah ada (tanpa menyentuh `DB_*`, `MAIL_*`, `APP_KEY`), lalu jalankan `docker compose up -d --build`. Compose membaca `COMPOSE_FILE` dari `.env`. Butuh Docker Compose v2.24 atau lebih baru.

## 4. Setup di Cloudflare (langkah demi langkah)

1. **Domain `alpaca.my.id`**: tambahkan ke Cloudflare (Add a domain → plan Free), lalu ganti nameserver di registrar/panel domain `.my.id` ke 2 nameserver yang diberikan Cloudflare. Tunggu status zone **Active** (biasanya beberapa menit sampai 24 jam). Hapus record DNS lama untuk `alfinance` bila ada: tunnel membuat record CNAME-nya sendiri.
2. **Buat tunnel**: Zero Trust → Networks → Tunnels → *Create a tunnel* → tipe **Cloudflared** → nama `alfinance-prod`. Salin **token** ke `.env` sebagai `CLOUDFLARE_TUNNEL_TOKEN`.
3. **Public hostname**: di tunnel tersebut tambahkan:
   - Hostname: `alfinance.alpaca.my.id`
   - Service: `HTTP` → `app:80` (nama service Docker, satu network dengan cloudflared)
   - Additional settings → HTTP Host Header: `alfinance.alpaca.my.id` (opsional)
4. **SSL/TLS**: mode **Full** sudah cukup (traffic tunnel sudah terenkripsi). Aktifkan *Always Use HTTPS* dan *Automatic HTTPS Rewrites*; HSTS diaktifkan setelah semuanya stabil.
5. **Cloudflare Access** (lapisan kedua untuk area admin): Zero Trust → Access → Applications → *Self-hosted*:
   - `alfinance.alpaca.my.id/horizon*` dan `alfinance.alpaca.my.id/telescope*`
   - Policy: *Allow* untuk email admin (One-time PIN atau Google Workspace/Microsoft).
6. **Keamanan tambahan**:
   - WAF managed rules (jika plan mendukung) + rate limiting rule untuk `POST /login`, `/forgot-password`, `/two-factor-challenge`.
   - Bot Fight Mode: hati-hati, uji dulu agar tidak memblokir request Inertia/XHR.
7. **Cache**: biarkan default. Aset `/build/*` (Vite, ber-hash) aman di-cache lama; jangan buat rule *Cache Everything* untuk halaman HTML/Inertia.

## 5. Persiapan server

- OS: Linux (Ubuntu 24.04 LTS disarankan). Skrip deploy memakai `bash`, `flock`, dan `crontab`, jadi tidak jalan langsung di Windows.
- Docker Engine + Compose v2.24 atau lebih baru.
- Firewall (ufw): **tolak semua inbound** kecuali SSH (lebih baik SSH juga lewat Cloudflare Access/WARP). Port 80/443 tidak perlu dibuka.
- User deploy non-root di grup `docker`, deploy key GitHub read-only.
- Sinkronisasi waktu (chrony) karena aplikasi memakai 2FA (TOTP) dan scheduler.

## 6. Urutan go-live

| # | Langkah | Verifikasi |
|---|---|---|
| 1 | Merge perubahan kode §3 ke `main` (lewat PR, CI hijau) | `composer ci:check` lulus |
| 2 | Siapkan server (§5), clone repo, tambahkan nilai dari `.env.production.example` ke `.env` (DB/SMTP tetap) | `docker compose config` tanpa error |
| 3 | Buat tunnel + public hostname (§4.2–4.3) | Status tunnel di dashboard "Healthy" |
| 4 | `docker compose up -d --build` (memakai `COMPOSE_FILE` dari `.env`) | `docker compose ps`: semua `running` |
| 5 | `docker exec alfinance_app php artisan migrate --force` lalu seeder admin bila DB baru | Tabel ada, admin bisa login |
| 6 | Uji: `https://alfinance.alpaca.my.id/up` → 200 | Health check OK |
| 7 | Uji fungsional: login, *remember me*, 2FA, dashboard, upload, email, export | URL di halaman semuanya `https://`, tidak ada mixed content |
| 8 | Pastikan IP klien benar: login gagal 5x dari satu perangkat tidak memblokir user lain | Throttle per-IP berjalan |
| 9 | Aktifkan Access untuk `/horizon` & `/telescope` (§4.5) | Diminta login Access sebelum halaman Laravel |
| 10 | Pasang backup (§8) dan monitoring (§9), jalankan `scripts/setup-deploy.sh` bila ingin auto-deploy | Backup pertama berhasil di-restore di tempat lain |

## 7. Keputusan yang perlu diambil

1. **Database & SMTP**: sudah diputuskan, **tetap memakai konfigurasi yang ada** (tidak diubah). Pastikan saja `DB_HOST` bisa dijangkau dari dalam container (bukan `127.0.0.1` kecuali DB memang di container yang sama).
2. **Lokasi server**: VPS (Linux) atau server on-premise. Tunnel cocok untuk keduanya, terutama on-premise yang tidak punya IP publik.
3. **Domain**: sudah diputuskan, `alfinance.alpaca.my.id` (zone `alpaca.my.id` di Cloudflare).
4. **Auto-deploy**: tetap memakai cron polling `scripts/deploy.sh`, atau deploy manual dengan `scripts/deploy-prod.sh` (lebih terkendali untuk production).
5. **Akses SSH**: langsung (port 22) atau lewat Cloudflare Access (`cloudflared access ssh`), sehingga tidak ada port terbuka sama sekali.

## 8. Backup & pemulihan

- **Database**: ada di TiDB Cloud. Pastikan backup otomatis aktif di console TiDB Cloud. Server ini tidak membackup database.
- **File upload** (volume `alfinance_storage_app`: lampiran transaksi, file publik, `storage/app/backups`): pakai `scripts/backup-uploads.ps1`, lihat §8.1.
- **`.env` + `APP_KEY`**: simpan di password manager. Tanpa `APP_KEY` yang sama, data terenkripsi dan sesi tidak bisa dibaca.
- **Uji restore** minimal sebulan sekali (lihat §8.2).

### 8.1 Backup file upload

Jalankan manual dari folder repo:

```powershell
.\scripts\backup-uploads.ps1
```

Hasilnya `D:\Backups\alfinance\uploads\storage-app-YYYYMMDD-HHmmss.tar.gz`. Setiap arsip langsung diuji setelah dibuat, arsip yang lebih tua dari 30 hari dihapus, dan semua langkah dicatat di `backup.log` di folder yang sama. Parameter yang bisa diubah:

| Parameter | Default | Fungsi |
|---|---|---|
| `-Destination` | `D:\Backups\alfinance\uploads` | Folder arsip |
| `-KeepDays` | `30` | Retensi dalam hari (`0` = arsip tidak pernah dihapus) |
| `-CopyTo` | kosong | Salinan kedua, misalnya `\\nas01\backup\alfinance`. **Disarankan.** Kalau disk atau server rusak, backup yang hanya ada di server ini ikut hilang. |

**Jadwal harian (Task Scheduler).** Jalankan sekali di PowerShell *as Administrator*, dari folder repo. Contoh ini menjadwalkan backup setiap pukul 02.00:

```powershell
$repo = (Get-Location).Path
$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$repo\scripts\backup-uploads.ps1`"" -WorkingDirectory $repo
$trigger = New-ScheduledTaskTrigger -Daily -At 2am
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 1)
Register-ScheduledTask -TaskName 'alfinance-backup-uploads' -Action $action -Trigger $trigger -Settings $settings -User $env:USERNAME -RunLevel Highest
```

Task ini berjalan sebagai user yang login, karena Docker Desktop juga hanya aktif selama user itu login (lihat risiko di §10). `-StartWhenAvailable` membuat backup yang terlewat (misalnya saat server mati) langsung dijalankan begitu server hidup lagi. Untuk mengecek task-nya:

```powershell
Get-ScheduledTaskInfo alfinance-backup-uploads | Select-Object LastRunTime, LastTaskResult, NextRunTime
```

`LastTaskResult` bernilai `0` berarti sukses, dan `1` berarti gagal. Kalau gagal, lihat detailnya di `backup.log`.

### 8.2 Restore file upload

```powershell
.\scripts\restore-uploads.ps1 -Archive D:\Backups\alfinance\uploads\storage-app-YYYYMMDD-HHmmss.tar.gz
```

Restore **mengganti seluruh isi** volume dengan isi arsip, dan akan meminta konfirmasi lebih dulu. Selama restore berjalan:

- Container app, queue dan scheduler dihentikan, jadi situs down sebentar.
- Isi volume saat ini disimpan dulu sebagai `pre-restore-*.tar.gz` di folder yang sama dengan arsip, untuk berjaga-jaga.

Tambahkan `-WhatIf` untuk melihat apa yang akan dilakukan tanpa mengubah apa pun.

## 9. Monitoring & operasional

- Health check: Cloudflare Health Checks atau UptimeRobot ke `https://alfinance.alpaca.my.id/up`.
- Status tunnel: notifikasi Cloudflare (*Tunnel health alert*) ke email/Teams.
- Log: `docker logs` + rotasi log Docker (`/etc/docker/daemon.json`: `max-size: 10m`, `max-file: 5`); `storage/logs` via volume `storage_logs`.
- Horizon: pantau antrean gagal di `/horizon` (di balik Access).
- Update rutin: image `cloudflared` (pin versi, naikkan berkala), `redis`, base image PHP.

## 10. Risiko & mitigasi

| Risiko | Mitigasi |
|---|---|
| Tunnel/Cloudflare down, aplikasi tidak bisa diakses | `restart: always`; bisa jalankan 2 replika cloudflared dengan token yang sama untuk HA |
| Token tunnel bocor | Simpan hanya di `.env` server; rotasi lewat dashboard bila bocor |
| Port app tidak sengaja terbuka, header proxy dipalsukan | `ports: !reset []` + firewall deny inbound + peringatan di `deploy-prod.sh`; cek dengan `ss -tlnp` |
| Timeout 100 detik Cloudflare untuk request panjang (export/import besar) | Pindahkan proses berat ke queue (Horizon) dan beri notifikasi setelah selesai |
| Limit upload 100 MB (Free) | `client_max_body_size 20M` + validasi di aplikasi |
| Kehilangan data | Backup offsite harian + uji restore (§8) |
| Server reboot tanpa ada user yang login: Docker Desktop tidak jalan, sehingga situs dan backup terjadwal ikut mati | Auto-logon dan "Start Docker Desktop when you sign in", atau pindah ke Docker Engine sebagai service. Uji dengan reboot. |
