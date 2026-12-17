# Melati

Aplikasi penanganan konsultasi dan pengaduan untuk Badan Pusat Statistik
Provinsi Riau. Pelapor mengirim laporan secara publik, petugas
memprosesnya di dashboard, dan statusnya bisa dilacak dengan nomor tiket.
Dibangun dengan Laravel dan Inertia, memakai Reverb untuk pembaruan realtime.

DEMO : https://test.syahridho.my.id/

## Fitur

- Formulir publik untuk pengaduan, aspirasi, dan permintaan informasi.
- Nomor tiket otomatis dengan pemeriksaan status tanpa perlu login.
- Balasan pelapor dan balasan petugas pada halaman status tiket.
- Penutupan otomatis tiket yang sudah dijawab dan tidak dilanjutkan.
- Dashboard admin dan operator dengan data bulan berjalan.
- Laporan Masuk dan Laporan Selesai dengan pembaruan realtime.
- Input Data untuk petugas mengetikkan tiket secara langsung.
- Rekap bulanan, semesteran, dan tahunan dengan cetak PDF dan ekspor Excel.
- Pengelolaan operator dan pengaturan aplikasi.
- Kebijakan satu sesi aktif per akun.
- API JSON dengan autentikasi API key.

## Teknologi

| Komponen         | Versi               |
| ---------------- | ------------------- |
| PHP              | ^8.2                |
| Laravel          | ^12.0               |
| Inertia (server) | ^2.0                |
| Inertia (React)  | ^2.0                |
| React            | ^19.0               |
| TypeScript       | ^5.7                |
| Vite             | ^6.0                |
| Tailwind CSS     | ^4.0                |
| shadcn/ui        | berbasis Radix UI   |
| Reverb           | ^1.0                |
| Predis           | ^3.6                |
| MySQL            | 8.0 atau lebih baru |
| Sanctum          | ^4.0                |
| Pest             | ^3.8                |

## Peran pengguna

Admin dan operator memakai halaman yang sama dengan hak akses berbeda.
Tidak ada pendaftaran mandiri; akun dibuat oleh admin.

| Kemampuan                                                    | Admin | Operator |
| ------------------------------------------------------------ | ----- | -------- |
| Dashboard, Input Data, Laporan Masuk, Laporan Selesai, rekap | Ya    | Ya       |
| Balas tiket dan ubah status                                  | Ya    | Ya       |
| Kelola operator (tambah, ubah, hapus)                        | Ya    | Tidak    |
| Paksa logout akun lain                                       | Ya    | Tidak    |
| Ubah dan hapus tiket                                         | Ya    | Tidak    |
| Pengaturan aplikasi                                          | Ya    | Tidak    |
| Notifikasi push browser (perangkat sendiri)                  | Ya    | Ya       |
| Atur pembaruan realtime dashboard (global)                   | Ya    | Tidak    |

Otorisasi diterapkan pada route middleware `role:admin` dan
`role:operator`, pada Form Request, dan sebagian pada pemeriksaan langsung di
controller.

ERD : https://app.diagrams.net/#G17QzUwKRrGpAj-5Dah_GCwb4bYJeUbGIe#%7B%22pageId%22%3A%22q5GjW-WgMZuwhmJ2cc3M%22%7D
Figma : https://www.figma.com/design/40kOLZMeDyXIDFW3mLUveK/melati?node-id=0-1&p=f&t=hlIuS8TAgJN0hzb7-0

## Prasyarat

| Kebutuhan    | Versi atau catatan                                                                                         |
| ------------ | ---------------------------------------------------------------------------------------------------------- |
| PHP          | 8.2 atau lebih baru                                                                                        |
| Ekstensi PHP | ctype, curl, dom, fileinfo, filter, hash, mbstring, openssl, pcre, pdo, pdo_mysql, session, tokenizer, xml, zip |
| Composer     | 2.x                                                                                                        |
| Node.js      | 20 atau lebih baru                                                                                         |
| npm          | 10 atau lebih baru                                                                                         |
| MySQL        | 8.0 atau lebih baru                                                                                        |
| Redis        | 6 atau lebih baru                                                                                          |
| Git          | versi terbaru                                                                                              |

Tambahan untuk VPS:

| Kebutuhan  | Catatan                                      |
| ---------- | -------------------------------------------- |
| Nginx      | reverse proxy untuk HTTP dan WebSocket       |
| PHP-FPM    | versi sama dengan PHP yang dipakai lokal     |
| Supervisor | menjalankan worker antrean dan server Reverb |
| Certbot    | issued sertifikat TLS                        |

## Instalasi lokal (Windows dan Laragon)

1. Siapkan Laragon dengan Apache atau Nginx, PHP 8.2 atau lebih baru, MySQL,
   dan Redis. Aktifkan ekstensi PHP yang dipakai aplikasi dari menu
   `php.ini`.

2. Klon repositori ke direktori web Laragon.

    ```bash
    git clone <url_repositori> C:\laragon\www\melati
    cd C:\laragon\www\melati
    ```

3. Pasang dependensi PHP dan JavaScript.

    ```bash
    composer install
    npm install
    ```

4. Salin berkas contoh lalu ganti nilainya. Nilai bawaan `.env.example`
   memakai SQLite dan driver broadcast `log`, keduanya perlu diganti untuk
   instalasi sebenarnya.

    ```powershell
    Copy-Item .env.example .env
    ```

5. Buat application key.

    ```bash
    php artisan key:generate
    ```

6. Buat basis data melalui phpMyAdmin atau perintah MySQL.

    ```sql
    CREATE DATABASE melati_bps CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    ```

7. Isi bagian `DB_*`, `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION`, dan
   `BROADCAST_CONNECTION` pada `.env`. Rinciannya ada di bagian Konfigurasi
   `.env`.

8. Jalankan migrasi dan seeder. Seeder membuat kanal, pengaturan, serta satu
   akun admin dan satu akun operator. Nilai email dan sandi akun tersebut
   dibaca dari `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `OPERATOR_EMAIL`, dan
   `OPERATOR_PASSWORD`.

    ```bash
    php artisan migrate --seed
    ```

9. Buat symlink penyimpanan publik.

    ```bash
    php artisan storage:link
    ```

10. Atur Redis lokal agar melaporkan keyspace event, agar fitur realtime
    bekerja.

    ```redis
    notify-keyspace-events K$
    ```

11. Isi `REVERB_APP_KEY`, `REVERB_APP_SECRET`, dan `REVERB_APP_ID` pada `.env`.
    Server lokal memakai `REVERB_SCHEME=http` dan `REVERB_HOST=localhost`.

### Menjalankan aplikasi

Jalankan satu perintah untuk menyalakan web server, worker antrean, server
Reverb, dan Vite sekaligus.

```bash
composer dev
```

Jika dijalankan terpisah, buka empat terminal dan jalankan sesuai urutan
berikut: aplikasi harus siap menerima request HTTP, lalu worker dan Reverb
dinyalakan, lalu Vite.

```bash
php artisan serve
php artisan reverb:start
php artisan queue:listen --queue=broadcasts,default --tries=1
npm run dev
```

Scheduler dijalankan terpisah karena dipakai untuk penutupan otomatis tiket
dan pembersihan sesi.

```bash
php artisan schedule:work
```

Catatan: tanpa worker antrean dan tanpa server Reverb, fitur realtime tidak
berjalan. Notifikasi email dan pemangkasan log autentikasi juga dijalankan
worker.

## Instalasi di VPS (Ubuntu 22.04 atau 24.04)

1. Pasang paket sistem.

    ```bash
    sudo apt update
    sudo apt install -y git unzip curl redis-server supervisor nginx \
      php8.2-fpm php8.2-cli php8.2-mysql php8.2-mbstring php8.2-xml \
      php8.2-curl php8.2-zip php8.2-bcmath php8.2-intl
    ```

2. Buat grup dan pengguna khusus aplikasi, lalu beri izin folder.

    ```bash
    sudo addgroup --system app
    sudo adduser --system --group --home /var/www/melati app
    sudo chown -R app:app /var/www/melati
    ```

3. Klon repositori sebagai pengguna `app`.

    ```bash
    sudo -u app git clone <url_repositori> /var/www/melati
    cd /var/www/melati
    ```

4. Pasang dependensi produksi.

    ```bash
    sudo -u app composer install --no-dev --optimize-autoloader
    sudo -u app npm ci
    sudo -u app npm run build
    ```

5. Buat `.env` produksi. Salin dari `.env.example` lalu ganti nilainya.

    ```dotenv
    APP_NAME=Melati
    APP_ENV=production
    APP_KEY=<hasil_php_artisan_key_generate>
    APP_DEBUG=false
    APP_URL=https://melati.example.id
    API_KEY=<api_key_acak_panjang>

    DB_CONNECTION=mysql
    DB_HOST=127.0.0.1
    DB_PORT=3306
    DB_DATABASE=melati_bps
    DB_USERNAME=melati
    DB_PASSWORD=<db_password>

    CACHE_STORE=redis
    SESSION_DRIVER=redis
    QUEUE_CONNECTION=redis
    BROADCAST_CONNECTION=reverb
    REDIS_CLIENT=predis
    REDIS_HOST=127.0.0.1
    REDIS_PASSWORD=null
    REDIS_PORT=6379

    REVERB_APP_ID=<reverb_app_id>
    REVERB_APP_KEY=<reverb_app_key>
    REVERB_APP_SECRET=<reverb_app_secret>
    REVERB_HOST=melati.example.id
    REVERB_PORT=443
    REVERB_SCHEME=https
    REVERB_SERVER_HOST=127.0.0.1
    REVERB_SERVER_PORT=8080
    REVERB_SCALING_ENABLED=true

    VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
    VITE_REVERB_HOST="${REVERB_HOST}"
    VITE_REVERB_PORT="${REVERB_PORT}"
    VITE_REVERB_SCHEME="${REVERB_SCHEME}"

    # Web Push (VAPID) — dihasilkan oleh `php artisan webpush:vapid`.
    VAPID_SUBJECT="mailto:admin@example.com"
    VAPID_PUBLIC_KEY=<kunci_publik_vapid>
    VAPID_PRIVATE_KEY=<kunci_privat_vapid>
    VITE_VAPID_PUBLIC_KEY="${VAPID_PUBLIC_KEY}"

    MAIL_MAILER=smtp
    MAIL_HOST=<host_smtp>
    MAIL_PORT=587
    MAIL_USERNAME=<user_smtp>
    MAIL_PASSWORD=<password_smtp>
    MAIL_ENCRYPTION=tls
    MAIL_FROM_ADDRESS="contoh@gmail.com"
    MAIL_FROM_NAME="${APP_NAME}"
    ```

6. Buat application key, jalankan migrasi, dan buat symlink penyimpanan.

    ```bash
    sudo -u app php artisan key:generate --force
    sudo -u app php artisan migrate --force
    sudo -u app php artisan db:seed --force
    sudo -u app php artisan storage:link
    ```

7. Perbaiki izin folder yang ditulis runtime.

    ```bash
    sudo chown -R app:app /var/www/melati/storage /var/www/melati/bootstrap/cache
    sudo chmod -R 775 /var/www/melati/storage /var/www/melati/bootstrap/cache
    ```

8. Konfigurasi Redis agar melaporkan keyspace event.

    ```bash
    echo 'notify-keyspace-events K$' | sudo tee /etc/redis/redis.conf.d/melati.conf
    sudo systemctl restart redis-server
    ```

9. Buat blok server Nginx. Dua location untuk WebSocket diperlukan agar
   Reverb dapat dipakai melalui HTTPS.

    ```nginx
    server {
        listen 80;
        server_name melati.example.id;
        root /var/www/melati/public;
        index index.php;

        client_max_body_size 20M;

        location / {
            try_files $uri $uri/ /index.php?$query_string;
        }

        location ~ \.php$ {
            fastcgi_pass unix:/run/php/php8.2-fpm.sock;
            fastcgi_index index.php;
            fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
            fastcgi_param DOCUMENT_ROOT $realpath_root;

            # Header Inertia yang besar memicu "upstream sent too big header".
            fastcgi_buffer_size 32k;
            fastcgi_buffers 16 32k;
            fastcgi_busy_buffers_size 64k;

            include fastcgi_params;
        }

        # WebSocket Reverb: kanal privat dan presence.
        location /app {
            proxy_pass http://127.0.0.1:8080;
            proxy_http_version 1.1;
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection "Upgrade";
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_read_timeout 60s;
        }

        # Endpoint auth broadcast Reverb.
        location /apps {
            proxy_pass http://127.0.0.1:8080;
            proxy_http_version 1.1;
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection "Upgrade";
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
        }

        location ~ /\.(?!well-known).* {
            deny all;
        }
    }
    ```

    Aktifkan konfigurasi lalu muat ulang Nginx.

    ```bash
    sudo ln -s /etc/nginx/sites-available/melati /etc/nginx/sites-enabled/melati
    sudo nginx -t
    sudo systemctl reload nginx
    ```

    ### Konfigurasi Reverse Proxy & IP Asli Pengguna (`TRUSTED_PROXIES`)

    Jika aplikasi berada di belakang reverse proxy (Nginx, Caddy, Docker, atau Cloudflare),
    konfigurasikan `TRUSTED_PROXIES` pada `.env` agar `ClientIpResolver` membaca IP asli
    pengguna, bukan `127.0.0.1`:

    - **Nginx di server yang sama**:
      ```nginx
      proxy_set_header X-Real-IP $remote_addr;
      proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
      proxy_set_header X-Forwarded-Proto $scheme;
      proxy_set_header Host $host;
      ```
      Isi `.env`:
      ```env
      TRUSTED_PROXIES=127.0.0.1,::1
      ```
    - **Docker / Proxy di jaringan internal**: tambahkan CIDR jaringan proxy, misalnya
      `TRUSTED_PROXIES=127.0.0.1,::1,172.16.0.0/12`.
    - **Cloudflare di depan Nginx**: pastikan server hanya menerima trafik dari Nginx/Cloudflare,
      set `TRUSTED_PROXIES` ke IP Nginx lokal (atau daftar IP/CIDR proxy tepercaya).
      Header `CF-Connecting-IP` hanya akan dipercaya oleh aplikasi jika `REMOTE_ADDR` berasal
      dari proxy yang terdaftar di `TRUSTED_PROXIES` (mencegah pemalsuan header).
    - **Peringatan `*`**: jangan memakai `TRUSTED_PROXIES=*` kecuali port PHP/Nginx upstream
      benar-benar tertutup dari akses internet langsung.
    - Verifikasi dengan `php artisan ip:diagnose` setelah `php artisan config:clear` dan `php artisan queue:restart`.

10. Sesuaikan PHP-FPM agar lampiran pada tiket dapat diterima.

    ```ini
    memory_limit = 256M
    upload_max_filesize = 12M
    post_max_size = 20M
    ```

    Terapkan dengan menyunting berkas pool, lalu muat ulang PHP-FPM.

    ```bash
    sudo systemctl reload php8.2-fpm
    ```

11. Jalankan worker antrean dan server Reverb dengan Supervisor. Antrean
    `broadcasts` wajib ikut diproses; tanpa itu realtime tidak berjalan.

    ```ini
    [program:melati-worker]
    process_name=%(program_name)s_%(process_num)02d
    command=php /var/www/melati/artisan queue:work --queue=broadcasts,default --sleep=1 --tries=3 --backoff=5 --max-time=3600
    directory=/var/www/melati
    user=app
    numprocs=2
    autostart=true
    autorestart=true
    stopasgroup=true
    stopwaitsecs=3660
    redirect_stderr=true
    stdout_logfile=/var/www/melati/storage/logs/worker.log

    [program:melati-reverb]
    command=php /var/www/melati/artisan reverb:start
    directory=/var/www/melati
    user=app
    numprocs=1
    autostart=true
    autorestart=true
    stopasgroup=true
    stopwaitsecs=3660
    redirect_stderr=true
    stdout_logfile=/var/www/melati/storage/logs/reverb.log
    ```

    ```bash
    sudo supervisorctl reread
    sudo supervisorctl update
    sudo supervisorctl status
    ```

12. Pasang cron untuk scheduler. Scheduler dijalankan cron, bukan Supervisor.

    ```bash
    sudo crontab -u app -e
    ```

    ```cron
    * * * * * cd /var/www/melati && php artisan schedule:run >> /dev/null 2>&1
    ```

13. Tambahkan sertifikat TLS.

    ```bash
    sudo certbot --nginx -d melati.example.id
    sudo systemctl reload nginx
    ```

14. Bangun cache produksi. Jalankan ulang langkah ini setiap kali `.env`,
    controller, route, view, atau event berubah.

    ```bash
    sudo -u app php artisan config:cache
    sudo -u app php artisan route:cache
    sudo -u app php artisan view:cache
    sudo -u app php artisan event:cache
    ```

## Konfigurasi `.env`

| Variabel                           | Fungsi                                                      | Contoh                             |
| ---------------------------------- | ----------------------------------------------------------- | ---------------------------------- |
| `APP_NAME`                         | Nama aplikasi yang tampil                                   | `Melati`                           |
| `APP_ENV`                          | Mode lingkungan                                             | `production`                       |
| `APP_KEY`                          | Kunci enkripsi aplikasi                                     | `<hasil_php_artisan_key_generate>` |
| `APP_DEBUG`                        | Tampilkan detail exception                                  | `false` di produksi                |
| `APP_TIMEZONE`                     | Zona waktu aplikasi                                         | `Asia/Jakarta`                     |
| `APP_URL`                          | Alamat dasar aplikasi                                       | `https://melati.example.id`        |
| `API_KEY`                          | Kunci untuk endpoint `/api`                                 | `<api_key_acak_panjang>`           |
| `DB_CONNECTION`                    | Koneksi basis data                                          | `mysql`                            |
| `DB_DATABASE`                      | Nama basis data                                             | `melati_bps`                       |
| `DB_USERNAME`                      | Pengguna basis data                                         | `melati`                           |
| `DB_PASSWORD`                      | Sandi basis data                                            | `<db_password>`                    |
| `CACHE_STORE`                      | Penyimpan cache                                             | `redis`                            |
| `SESSION_DRIVER`                   | Penyimpan sesi                                              | `redis`                            |
| `SESSION_LIFETIME`                 | Umur sesi dalam menit                                       | `120`                              |
| `SESSION_SINGLE`                   | Satu sesi aktif per akun                                    | `true`                             |
| `SESSION_ACTIVE_THRESHOLD_MINUTES` | Ambang sesi dianggap aktif                                  | `5`                                |
| `SESSION_INACTIVITY_MINUTES`       | Batas inaktivasi, samakan dengan `SESSION_LIFETIME`         | `120`                              |
| `SESSION_ALLOW_TAKEOVER`           | Izinkan ambil alih sesi dengan sandi ulang                  | `true`                             |
| `QUEUE_CONNECTION`                 | Koneksi antrean                                             | `redis`                            |
| `BROADCAST_CONNECTION`             | Driver broadcast                                            | `reverb`                           |
| `REDIS_CLIENT`                     | Driver Redis                                                | `predis`                           |
| `REDIS_HOST`                       | Host Redis                                                  | `127.0.0.1`                        |
| `REVERB_APP_ID`                    | ID aplikasi Reverb                                          | `<reverb_app_id>`                  |
| `REVERB_APP_KEY`                   | Kunci aplikasi Reverb                                       | `<reverb_app_key>`                 |
| `REVERB_APP_SECRET`                | Rahasia aplikasi Reverb                                     | `<reverb_app_secret>`              |
| `REVERB_HOST`                      | Host yang dilihat peramban                                  | `melati.example.id`                |
| `REVERB_PORT`                      | Port WebSocket yang dilihat peramban                        | `443`                              |
| `REVERB_SCHEME`                    | Skema WebSocket                                             | `https` di produksi                |
| `REVERB_SERVER_HOST`               | Host tempat Reverb dijalankan                               | `127.0.0.1`                        |
| `REVERB_SERVER_PORT`               | Port tempat Reverb dijalankan                               | `8080`                             |
| `VITE_REVERB_APP_KEY`              | Harus sama dengan `REVERB_APP_KEY`                          | `${REVERB_APP_KEY}`                |
| `VITE_REVERB_HOST`                 | Harus sama dengan `REVERB_HOST`                             | `${REVERB_HOST}`                   |
| `VITE_REVERB_PORT`                 | Harus sama dengan `REVERB_PORT`                             | `${REVERB_PORT}`                   |
| `VITE_REVERB_SCHEME`               | Harus sama dengan `REVERB_SCHEME`                           | `${REVERB_SCHEME}`                 |
| `MAIL_MAILER`                      | Driver email                                                | `smtp`                             |
| `MAIL_FROM_ADDRESS`                | Alamat pengirim                                             | `contoh@gmail.com`                 |
| `ADMIN_EMAIL`                      | Email akun admin saat seeder                                | `<email_admin>`                    |
| `ADMIN_PASSWORD`                   | Sandi akun admin saat seeder                                | `<password_admin>`                 |
| `OPERATOR_EMAIL`                   | Email akun operator saat seeder                             | `<email_operator>`                 |
| `OPERATOR_PASSWORD`                | Sandi akun operator saat seeder                             | `<password_operator>`              |
| `VAPID_SUBJECT`                    | Subjek VAPID untuk Web Push (mailto atau URL)               | `mailto:admin@example.com`         |
| `VAPID_PUBLIC_KEY`                 | Kunci publik VAPID (dihasilkan `php artisan webpush:vapid`) | `<kunci_publik_vapid>`             |
| `VAPID_PRIVATE_KEY`                | Kunci privat VAPID (jangan dikomit)                         | `<kunci_privat_vapid>`             |
| `VITE_VAPID_PUBLIC_KEY`            | Harus sama dengan `VAPID_PUBLIC_KEY` (baked saat build)     | `${VAPID_PUBLIC_KEY}`              |

Nilai `VITE_REVERB_*` dibaca Vite saat build, bukan saat runtime. Bila
`REVERB_APP_KEY`, `REVERB_HOST`, `REVERB_PORT`, atau `REVERB_SCHEME` diubah,
jalankan `npm run build` ulang di server.

Demikian juga `VITE_VAPID_PUBLIC_KEY`: bila `VAPID_PUBLIC_KEY` diubah,
jalankan `npm run build` ulang agar nilai baru tersedia di frontend.

Catatan: `APP_TIMEZONE` harus konsisten pada satu instalasi. Nilai bawaan
`.env.example` adalah `Asia/Jakarta`; barcode waktu pada basis data ikut
memakai nilai ini.

## Pembaruan rilis

Jalankan dari direktori aplikasi sebagai pengguna `app`.

```bash
php artisan down
git pull origin <branch>
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
sudo supervisorctl restart melati-worker:*
sudo supervisorctl restart melati-reverb:*
php artisan up
```

Catatan: nama program Supervisor di atas adalah contoh. Nama aktual di server
bisa berbeda (mis. `bps-melati-queue`, `reverb`); sesuaikan dengan output
`sudo supervisorctl status`. Jangan restart program yang bukan milik aplikasi
ini (mis. `horizon` milik aplikasi lain).

Bila `package-lock.json` ikut berubah, gunakan `npm ci` agar versi terkunci
terpasang sesuai berkas tersebut.

## Struktur folder

| Folder                     | Isi                                                                        |
| -------------------------- | -------------------------------------------------------------------------- |
| `app/`                     | Controller, model, action, event, job, middleware, dan helper di `Support` |
| `routes/`                  | Definisi route web, API, console, dan kanal broadcast                      |
| `database/`                | Migrasi, seeder, dan factory                                               |
| `config/`                  | Konfigurasi framework dan aplikasi                                         |
| `resources/js/components/` | Komponen UI yang dipakai bersama                                           |
| `resources/js/hooks/`      | React hooks, termasuk hook realtime                                        |
| `resources/js/lib/`        | Konstanta dan fungsi utilitas                                              |
| `resources/js/types/`      | Deklarasi tipe TypeScript                                                  |
| `resources/js/layouts/`    | Layout aplikasi                                                            |
| `resources/js/pages/`      | Halaman Inertia                                                            |

Aturan: `resources/js/pages/` hanya berisi berkas halaman yang dirender Inertia.
Komponen, hook, dan utilitas diletakkan di foldernya masing-masing. Halaman
yang perlu dipecah memakai folder fitur di dalam `pages/`, dan berkas halaman
lama menjadi pembuka yang meng-export komponen di dalamnya.

## Perintah berguna

| Tujuan                      | Perintah                                             |
| --------------------------- | ---------------------------------------------------- |
| Format kode PHP             | `vendor/bin/pint`                                    |
| Format kode frontend        | `npm run format`                                     |
| Periksa format frontend     | `npm run format:check`                               |
| Lint frontend               | `npm run lint`                                       |
| Periksa tipe TypeScript     | `npx tsc --noEmit`                                   |
| Jalankan seluruh test       | `php artisan test`                                   |
| Jalankan satu berkas test   | `php artisan test tests/Feature/CheckTicketTest.php` |
| Lihat jadwal tugas          | `php artisan schedule:list`                          |
| Simulasi penutupan otomatis | `php artisan tickets:auto-close --dry-run`           |
| Bersihkan sesi basi         | `php artisan sessions:cleanup`                       |
| Pangkas log autentikasi     | `php artisan auth:prune-logs`                        |
| Status Supervisor           | `sudo supervisorctl status`                          |

Test memakai Pest dan memerlukan basis data MySQL terpisah dengan data awal
sudah tersedia. Jalankan `php artisan test` sebelum menentukan kode siap.

## Balasan otomatis ke media sosial

Tanggapan petugas pada laporan yang berasal dari komentar media sosial dapat
sekaligus dikirim sebagai balasan publik di platform asalnya. Fitur ini aktif
secara default untuk tiket dengan `source_app` berawalan `social_`
(`social_instagram`, `social_facebook`, `social_youtube`).

Cara kerja:

1. Saat petugas menekan **Balas**, centang **Kirim juga sebagai balasan di
   {platform}** (aktif secara default, hanya tampil untuk tiket media sosial).
   Sebelum dikirim, muncul pratinjau isi balasan dengan peringatan bahwa
   balasan akan tampil publik.
2. Tanggapan tetap tersimpan di Riwayat Tanggapan Melati, lalu sebuah catatan
   `social_reply_deliveries` berstatus `pending` dibuat dan
   `SendSocialReplyJob` diantrekan. Pengiriman tidak pernah dilakukan di dalam
   request HTTP, sehingga tanggapan tetap tersimpan bila platform gagal.
3. Status di Riwayat Tanggapan berubah menjadi **Menunggu** (baru masuk
   antrean), **Mengirim**, **Terkirim**, **Macet**, atau **Gagal**. Tanggapan
   berstatus `pending`/`sending` yang lebih lama dari
   `SOCIAL_REPLY_STUCK_AFTER_MINUTES` (default 2 menit) ditampilkan sebagai
   **Macet** tanpa mengubah data lama. Kegagalan permanen (komentar
   dihapus/tersembunyi, token tidak valid, izin kurang, komentar siaran
   langsung) tidak diulang otomatis; gunakan tombol **Kirim ulang**. Gangguan
   sementara (rate limit, 5xx, timeout) diulang dengan backoff.

### Thread, auto-tag, dan pengaman teks Instagram

Setiap komentar Instagram (top-level maupun balasan) diimpor menjadi satu tiket
atau **bubble** dengan `ig_comment_id`, `ig_parent_id`, dan `ig_username`.
Halaman detail menampilkan seluruh bubble dalam thread dan tombol **Balas** per
bubble. Server menentukan tujuan kirim dari bubble yang dipilih:

- top-level: kirim ke komentar itu sendiri, tag `@penulis`;
- balasan: kirim ke `ig_parent_id` (komentar induk), tag `@penulis bubble`;
- akun sendiri (dicocokkan dengan `META_IG_USERNAME`/`META_IG_USER_ID`) tidak
  pernah di-tag;
- maksimal 3 tag tambahan, hanya username yang ada di thread yang sama.

Username/ID tujuan dari klien selalu diabaikan. Teks publik divalidasi di server:
path/nomor tiket internal, markup prompt, code fence, tag HTML/XML, heading,
teks kosong, dan balasan lebih dari 1000 karakter (di luar tag) ditolak 422.
Batas total Instagram 2200 karakter, 30 hashtag, dan 4 URL. Komentar target yang
sudah dihapus ditandai **Gagal** dan tidak diulang otomatis.

Pengiriman memakai transisi atomik `menunggu -> mengirim` (0 baris berarti job
berhenti), menyimpan `ig_reply_id`, dan tidak mengirim ulang status `sent`.
Error 190 tidak di-retry, menandai integrasi Meta `needs_reauth`, dan memunculkan
banner admin. Status token diperiksa harian oleh `meta:check-token` dan dapat
diuji dari halaman **Pengaturan > Klasifikasi Komentar** (token hanya tampil 4
karakter terakhir).

Platform yang didukung:

- **Instagram** — `POST /{comment-id}/replies`. Token memerlukan
  `instagram_basic`, `instagram_manage_comments`, `pages_show_list`, dan
  `pages_read_engagement`/`pages_manage_engagement`.
- **Facebook** — `POST /{comment-id}/comments` dengan **Page Access Token**.
  Token memerlukan izin `pages_manage_engagement` (app Meta harus berstatus
  *Ready for testing* atau *Live*). ID komentar dipakai apa adanya, yaitu
  `{id-postingan}_{id-komentar}` dari `tickets.external_id`; jangan dipotong.
  Balasan yang tercatat di Facebook berasal dari `META_PAGE_ID`.
- **YouTube** — `POST /youtube/v3/comments?part=snippet` melalui OAuth 2.0
  dengan scope `youtube.force-ssl` (bukan API key). Lihat bagian OAuth YouTube
  di bawah untuk menghubungkan channel.

Instagram dan Facebook memakai `META_PAGE_TOKEN` yang sama, dan versi Graph API
(`META_GRAPH_VERSION`, default `v19.0`) dipakai bersama oleh importer dan
pengirim balasan. Gunakan **Page Access Token jangka panjang** agar balasan
tidak berhenti saat token sementara kedaluwarsa.

Batasan:

- Instagram hanya mendukung thread dua tingkat; balasan untuk sebuah reply
  ditempelkan ke komentar induknya dan bubble yang dibalas tetap di-tag.
  Komentar tersembunyi dan komentar pada siaran langsung tidak dapat dibalas.
- Facebook hanya bisa membalas komentar yang masih ada dan mengizinkan balasan
  dari Page. Komentar yang sudah dihapus atau dibatasi akan ditandai gagal
  permanen agar tidak diulang terus-menerus.
- Satu tanggapan hanya memiliki satu pengiriman per platform (unique index),
  job tidak pernah mengirim ulang status `sent`, dan tombol **Kirim ulang**
  ditolak untuk pengiriman yang sudah terkirim atau masih diproses.
- Komentar publik yang sudah terlanjur terkirim ke YouTube **tidak dihapus oleh
  aplikasi**; hapus manual lewat YouTube Studio (komentar > ikon tiga titik >
  Hapus). Melati hanya menghentikan pengiriman berikutnya.
- Meta tidak menyediakan idempotency key untuk komentar. Transisi status
  atomik dan penyimpanan `ig_reply_id` mencegah retry normal, tetapi worker
  yang mati tepat setelah Meta menerima balasan dan sebelum ID disimpan masih
  dapat menghasilkan duplikat. Pantau log dan komentar manual untuk kasus ini.

Variabel `.env` terkait: `SOCIAL_REPLY_ENABLED`, `SOCIAL_REPLY_TRIES`,
`SOCIAL_REPLY_TIMEOUT`, `SOCIAL_REPLY_CONNECT_TIMEOUT`, `SOCIAL_REPLY_JOB_TIMEOUT`,
`SOCIAL_REPLY_BACKOFF_1..3`, `SOCIAL_REPLY_STUCK_AFTER_MINUTES`,
`SOCIAL_REPLY_NOTIFY_STUCK`, `META_APP_ID`, `META_APP_SECRET`, `META_PAGE_ID`,
`META_PAGE_TOKEN`, `META_IG_USER_ID`, `META_IG_USERNAME`,
`META_GRAPH_VERSION`, dan `INSTAGRAM_USE_HUMAN_AGENT_TAG` (default `true`).
`META_APP_ID`/`META_APP_SECRET` dipakai untuk `debug_token`; bila kosong,
pemeriksaan memakai token itu sendiri.

Catatan **Human Agent tag (DM Instagram > 24 jam)**: jika
`INSTAGRAM_USE_HUMAN_AGENT_TAG=true`, balasan DM yang dikirim di luar jendela
24 jam otomatis memakai `messaging_type=MESSAGE_TAG` dan `tag=HUMAN_AGENT`
(maksimal 7 hari). Agar Meta menerima tag ini untuk pengguna umum (non-tester),
permission **Human Agent** harus disetujui melalui **App Review** dan aplikasi
Meta harus berstatus **Live**.

Catatan **Facebook DM (Messenger)**: impor memakai kredensial Meta yang sama
(`META_PAGE_ID`, `META_PAGE_TOKEN`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`,
`META_GRAPH_VERSION`). Syarat di sisi Meta:
- Permission `pages_messaging` dan `pages_read_engagement` (butuh **Advanced Access**
  lewat App Review untuk pengguna umum).
- Di mode **Development**, hanya akun yang memiliki role (Admin/Developer/Tester) di
  app Meta yang pesannya terbaca dan dapat dibalas.
- Subscribe event webhook `messages` pada Page (endpoint `/webhooks/facebook` atau
  `/webhooks/instagram` yang memverifikasi `X-Hub-Signature-256`).
- Jendela balas standar adalah 24 jam sejak DM masuk terakhir (atau 7 hari bila
  Human Agent tag disetujui & aktif). Variabel opsional:
  `FACEBOOK_NEW_TICKET_AFTER_HOURS` (default 24) dan
  `FACEBOOK_NEW_TICKET_AFTER_SUBSTANTIVE_REPLY` (default `true`).

Setelah migrasi, lengkapi metadata komentar lama satu kali:

```bash
php artisan migrate
php artisan social:backfill-instagram --limit=100 --dry-run  # cek dulu
php artisan social:backfill-instagram                       # simpan username/parent_id
php artisan config:clear
```

Jalankan `php artisan meta:check-token` sekali setelah mengganti token, lalu
pastikan scheduler aktif agar pemeriksaan harian dan notifikasi berjalan.

Penting:

- Queue worker wajib aktif dan memproses antrean `default,notifications,broadcasts`,
  misalnya `php artisan queue:work --queue=default,notifications,broadcasts --tries=3 --timeout=60`.
  Jangan memakai `queue:listen` tanpa `--timeout`: setiap job dijalankan sebagai
  proses anak dan dimatikan setelah 60 detik, sehingga job yang lambat tampak
  "Menunggu" selamanya.
- Scheduler (`php artisan schedule:work` atau cron `schedule:run`) menjalankan
  `social:mark-stuck-replies` tiap menit untuk menandai tanggapan macet dan
  memberi tahu admin sekali per tanggapan. `queue:heartbeat` menulis heartbeat
  worker; admin dapat memeriksa `/dashboard/admin/queue-health`.
- Banner **Pengiriman balasan tertunda** muncul di Laporan Masuk/Input Data
  bila worker tidak aktif atau ada tanggapan macet/gagal, dengan tautan filter.
- Jangan menaruh token di log atau Audit Log; token hanya dibaca dari `.env`.
- Balasan sendiri yang terambil lagi oleh `social:import` dilewati sebagai
  **akun sendiri** (`own_account`, `from.id` = `META_PAGE_ID`) atau **balasan
  sendiri** (`own_reply`, ID sama dengan `platform_reply_id` tersimpan),
  sehingga tidak menjadi laporan baru.

Setelah mengubah `.env`, jalankan `php artisan config:clear` (dan
`config:cache` di produksi) lalu mulai ulang queue worker.

## Pemecahan masalah

| Gejala                                                 | Penyebab                                                                                                    | Solusi                                                                                                                                                                                                       |
| ------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 502 dengan log `upstream sent too big header`          | Buffer FastCGI terlalu kecil untuk header Inertia                                                           | Naikkan `fastcgi_buffer_size` dan `fastcgi_buffers` pada blok PHP-FPM di Nginx, lalu `sudo nginx -t && sudo systemctl reload nginx`                                                                          |
| Realtime tidak berjalan, badge dan baris tidak berubah | Worker antrean tidak memproses `broadcasts`, atau Reverb mati, atau `VITE_REVERB_*` berbeda dari `REVERB_*` | Periksa `sudo supervisorctl status`, pastikan worker memakai `--queue=broadcasts,default`, pastikan URL WebSocket pada peramban sesuai `VITE_REVERB_*`, lalu `npm run build` ulang bila nilai Reverb berubah |
| 403 saat membuka lampiran                              | Symlink `public/storage` tidak ada                                                                          | Jalankan `php artisan storage:link`                                                                                                                                                                          |
| 419 Halaman kedaluwarsa                                | Token CSRF tidak lagi valid, sering setelah lama menganggur                                                 | Muat ulang halaman lalu ulangi aksi                                                                                                                                                                          |
| 500 tanpa detail                                       | `APP_DEBUG=false` menyembunyikan pesan exception                                                            | Isi log di `storage/logs/laravel.log`, atau aktifkan `APP_DEBUG=true` sementara di lingkungan lokal                                                                                                          |
| Kesalahan Redis keyspace notification                  | `notify-keyspace-events` belum diatur                                                                       | Tambahkan `notify-keyspace-events K$` ke konfigurasi Redis lalu muat ulang Redis                                                                                                                             |
| Port 8080 sudah dipakai                                | Port default Reverb bentrok dengan proses lain                                                              | Ubah `REVERB_SERVER_PORT` dan sesuaikan `proxy_pass` pada Nginx                                                                                                                                              |
| Perubahan `.env` tidak terbaca                         | Cache konfigurasi masih menyimpan nilai lama                                                                | Jalankan `php artisan config:clear` lalu `php artisan config:cache` di produksi                                                                                                                              |
| Toggle push menyala tapi tidak menyimpan subscription  | `VAPID_PUBLIC_KEY` / `VITE_VAPID_PUBLIC_KEY` kosong atau build belum dijalankan ulang                       | Jalankan `php artisan webpush:vapid`, isi `.env`, lalu `npm run build` dan `config:cache`                                                                                                                    |
| Toggle push kembali mati setelah refresh               | Server tidak menerima subscription (endpoint simpan gagal)                                                  | Periksa `laravel.log`, pastikan user login dan CSRF token valid                                                                                                                                              |

## Keamanan

- Jangan pernah melakukan commit berkas `.env`.
- Gunakan `APP_DEBUG=false` di produksi agar detail exception tidak tampil ke
  pengguna.
- Masuk ke server dengan kunci SSH, bukan sandi.
- Jangan membuka port MySQL dan Redis ke internet. Kedua layanan hanya perlu
  hanya perlu mendengarkan pada `127.0.0.1`.
- Bila `APP_KEY`, `API_KEY`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, atau
  sandi basis data pernah terekspos, ganti seluruhnya sekaligus.
- Cadangkan basis data secara berkala.
- Batasi ukuran unggahan pada Nginx dan PHP-FPM sesuai berkas di bagian
  Instalasi di VPS.

## Lisensi

Hak cipta dilindungi.

## Redis (cache, queue, session)

Aplikasi menggunakan Redis untuk cache, queue, dan session. Jalankan Redis di Laragon (default 127.0.0.1:6379) lalu pastikan proses berikut berjalan:

- `php artisan queue:work redis --queue=default,notifications,broadcasts --tries=3`
- `php artisan reverb:start`
- `npm run dev`

Atau gunakan `composer run dev` untuk menjalankan server, queue, reverb, dan vite sekaligus.

Health check koneksi Redis:

- `php artisan redis:health`

Migrasi dari driver database ke Redis tidak menghapus tabel lama (`cache`, `jobs`, `sessions`, dll.); tabel tersebut dibiarkan sebagai cadangan.

## Jadwal Operator

Menu **Jadwal Operator** (admin) berisi empat tab: Jadwal Mingguan, Pengajuan Cuti, Hari Libur, dan Log Login. Operator memiliki satu menu **Jadwal Saya** yang memuat kalender, pengajuan cuti, dan riwayat pengajuan.

### Aturan jam piket

Jam piket disimpan di `config/duty_schedule.php` (bukan di komponen frontend), dengan zona waktu `Asia/Jakarta`:

- Senin–Kamis: 07:30–16:00
- Jumat: 07:30–16:30
- Sabtu–Minggu: tidak ada jadwal (kolom nonaktif)

Satu tanggal hanya boleh punya satu operator. Aturan ini dijaga oleh unique index `duty_schedules.date`, validasi di backend, dan lock Redis per tanggal (`Cache::lock`) saat admin menetapkan/mengganti operator.

### Cuti/izin dan konflik

- Operator mengajukan cuti, sakit, izin, dinas luar, atau lainnya; admin menyetujui/menolak.
- Operator yang cutinya **disetujui** tidak bisa dijadwalkan pada tanggal tersebut. Pengajuan **pending** hanya memberi peringatan kuning dan tetap bisa dijadwalkan setelah konfirmasi.
- Bila cuti disetujui padahal operator sudah terjadwal, jadwal **tidak dihapus**. Statusnya menjadi `conflict` (merah, "perlu pengganti"), admin mendapat notifikasi, dan admin memilih pengganti.
- Penolakan pengajuan wajib menyertakan catatan alasan.

### Kalender operator dan pengajuan cuti

Halaman **Jadwal Saya** (`/dashboard/operator/duty-schedule`) menampilkan kalender bulanan dengan minggu dimulai Senin:

- hari piket milik operator yang login disorot dengan jam piket (Jumat 07:30–16:30, hari lain 07:30–16:00),
- hari libur berwarna merah beserta namanya, konflik jadwal ditandai "perlu pengganti",
- cuti/izin milik sendiri: hijau (disetujui), kuning (menunggu), abu-abu (ditolak/dibatalkan),
- nama operator lain yang bertugas ditampilkan tanpa detail cutinya. Sembunyikan namanya dengan `DUTY_CALENDAR_SHOW_OTHER_OPERATORS=false`.

Data satu bulan diambil dari endpoint JSON `GET /dashboard/operator/duty-calendar?month=YYYY-MM` dan di-cache per bulan (`duty:calendar:{YYYY-MM}`); halaman awal tetap dirender lewat Inertia. Klik sel membuka ringkasan hari, klik kanan (atau tombol ⋯ untuk layar sentuh) membuka menu "Ajukan cuti/izin pada tanggal ini" / "Lihat detail".

Tombol **Ajukan Cuti** di kanan atas halaman juga membuka modal yang sama. Modal memakai form dan validasi backend yang sama, menghitung hari kerja efektif (akhir pekan dan hari libur tidak dihitung), dan menampilkan pesan validasi dari server.

Panel **Riwayat Pengajuan** di bawah kalender menampilkan pengajuan milik operator yang login, terbaru di atas, dengan paginasi "Muat lebih banyak", filter status/jenis, lampiran, catatan admin, dan waktu diajukan/diputuskan. Klik item (atau chip cuti di kalender) membuka dialog detail; pengajuan `pending` dapat dibatalkan dari dialog itu. Daftar dan kalender ikut diperbarui lewat event realtime `duty.schedule.changed` saat admin menyetujui/menolak. Halaman lama `/dashboard/operator/leave-requests` diarahkan ke `/dashboard/operator/duty-schedule#riwayat-pengajuan`, sehingga tautan notifikasi atau bookmark lama tetap bekerja.

Aturan tanggal yang ditegakkan di backend (bukan hanya UI):

- tanggal mulai harus hari kerja dan bukan hari libur,
- tanggal lampau hanya untuk jenis **Sakit** (lapor susulan); jenis lain ditolak,
- rentang yang tumpang tindih dengan pengajuan aktif lain ditolak,
- pengajuan selalu tercatat atas nama operator yang login.

### Hari libur

Hari libur dikelola admin di tab **Hari Libur** (tabel `holidays`: tanggal, nama, jenis `nasional`/`cuti_bersama`/`kustom`). Tidak ada seed tanggal libur bawaan karena daftar resmi berubah tiap tahun: isi manual dari SKB 3 Menteri tentang Hari Libur Nasional dan Cuti Bersama (situs resmi Kementerian Ketenagakerjaan/Setkab) atau surat keputusan internal. Menandai tanggal sebagai libur akan menandai jadwal yang sudah ada sebagai konflik, bukan menghapusnya.

### Log login operator

Listener `App\Listeners\RecordOperatorLogin` memakai event `Login` bawaan Laravel dan mencatat login operator ke `operator_login_logs` (status `is_on_duty` dan `late_minutes` dihitung dari jadwal dan `DUTY_LATE_TOLERANCE_MINUTES`). Command `duty:notify-missing-logins` dijalankan setiap lima menit pada hari kerja 07:30–17:00 untuk memberi tahu admin bila operator piket belum login melewati toleransi.

### Hak kirim balasan ke pelapor & tanggapan internal

Keputusan apakah sebuah balasan dikirim ke pelapor atau hanya disimpan sebagai catatan internal ditentukan sepenuhnya di server oleh `App\Services\ReplyDeliveryPolicy`:

- **Admin**: selalu boleh mengirim balasan ke pelapor (kanal sosial media dan/atau email).
- **Operator bertugas hari ini** (baris `duty_schedules` tanggal hari ini `Asia/Jakarta` berstatus `active`): boleh mengirim balasan ke pelapor pada laporan siapa pun PIC-nya dan pada mode penugasan apa pun, termasuk mengirim catatan internal PIC lain ke pelapor. Hak ini mengalahkan aturan mode Claim ("operator lain tidak bisa membalas").
- **PIC laporan yang tidak bertugas hari ini** (termasuk bila jadwal hari ini berstatus `conflict`): jawaban tetap tersimpan di Riwayat Tanggapan sebagai **catatan internal** (`is_internal = true`), tidak memicu job pengiriman kanal sosial maupun email, dan tidak tampil di halaman pelapor (`/check`).
- **Operator lain (bukan PIC dan tidak bertugas hari ini)**: ditolak (`403`).

### Redis dan antrean

- Cache: jadwal mingguan (`duty:week:*`), hari libur per tahun (`duty:holidays:*`), cuti disetujui per bulan (`duty:leaves:*`), kalender operator per bulan (`duty:calendar:*`), dan data harian "bertugas hari ini" (`duty:today:*`) dengan TTL sampai akhir hari. Semua pembacaan jatuh kembali ke database bila cache kosong. Perubahan jadwal, cuti (termasuk pengajuan baru), dan hari libur otomatis menghapus cache terkait.
- Lock: `duty:lock:{tanggal}` mencegah dua admin menimpa jadwal yang sama.
- Notifikasi dikirim lewat antrean `notifications`; event papan jadwal lewat antrean `broadcasts`. Karena itu `queue:work redis --queue=default,notifications,broadcasts` dan `php artisan reverb:start` wajib aktif agar notifikasi dan papan jadwal ter-update realtime.
- Setelah mengubah jadwal/cuti/libur lewat aplikasi, cache diinvalidasi otomatis. Untuk membersihkan manual: `php artisan cache:clear`.

### Perintah terkait

```bash
php artisan migrate                 # membuat tabel jadwal, cuti, libur, log login
php artisan duty:notify-missing-logins
php artisan queue:work redis --queue=default,notifications,broadcasts --tries=3
php artisan reverb:start
```

### Mode penugasan laporan (Pengaturan > Penugasan)

Mode penugasan dicatat pada setiap laporan saat dibuat sebagai riwayat
(`tickets.assignment_mode`). Untuk **klaim**, tiket dapat diambil bila tiket tersebut dibuat pada mode
Claim **atau** mode aktif saat ini Claim. Dengan begitu laporan lama yang
masih terbuka dan belum ber-PIC dapat diambil setelah admin mengaktifkan mode
Ambil Tiket, dan tiket Claim yang belum diambil tetap dapat diklaim walau
mode global sementara diubah. Setelah berhasil diklaim, mode tiket tersebut diperbarui
menjadi `claim` (satu baris, bukan konversi massal).

- **Keroyokan (Free)**: semua operator boleh membalas; tidak ada PIC.
- **Ambil Tiket (Claim)**: laporan baru masuk tanpa PIC; operator mengambil
tiket sendiri dan menjadi PIC-nya. Operator lain tidak bisa membalas,
kecuali operator yang bertugas hari ini (jadwal `active`) yang tetap boleh
membalas dan mengirim catatan PIC lain ke pelapor. Tombol **Ambil Tiket**
tampil di daftar Laporan Masuk dan halaman detail selama laporan belum
diambil. Klaim bersifat atomik: dua operator yang menekan bersamaan hanya
menghasilkan satu PIC, yang lain mendapat pesan "Tiket sudah diambil oleh X".
- **Bergiliran Otomatis (Round Robin)**: laporan baru ditugaskan bergiliran
ke operator aktif dan tersedia.

Perubahan mode ("Terapkan sekarang" / "Jadwalkan") terbaca langsung dari
basis data dengan cache Redis yang diinvalidasi. Laporan lama tetap
menampilkan badge **"Dibuat saat: <mode>"** bila mode tercatatnya berbeda
dari mode aktif; badge header **Mode** mengikuti mode aktif yang berlaku.
Konversi mode/PIC massal tidak dilakukan otomatis dan memerlukan konfirmasi
admin.

Hak kirim balasan ke pelapor mengikuti `ReplyDeliveryPolicy`: admin selalu
boleh mengirim; operator bertugas hari ini boleh mengirim pada laporan siapa
pun PIC-nya (termasuk mode Claim); PIC yang tidak bertugas hanya menyimpan
catatan internal; operator lain ditolak (403). Operator yang tidak bertugas
pada mode Claim dan belum mengambil tiket tidak boleh mengirim ke pelapor.

## Integrasi Balasan Komentar YouTube (OAuth 2.0)

Impor komentar YouTube memakai `YOUTUBE_API_KEY` (hanya baca), sedangkan membalas komentar dari **Riwayat Tanggapan** mewajibkan OAuth 2.0 atas nama pemilik channel (`https://www.googleapis.com/auth/youtube.force-ssl`).

### 1. Penyiapan Google Cloud Console

1. Buka Google Cloud Console (proyek `melati-social`), pastikan **YouTube Data API v3** aktif.
2. Pada **OAuth consent screen**, tambahkan scope `https://www.googleapis.com/auth/youtube.force-ssl`. Bila status masih **Testing**, daftarkan akun pemilik channel pada daftar **Test users**.
3. Buat **OAuth 2.0 Client ID** bertipe **Web application** dan isi **Authorized redirect URIs** persis sama dengan `YOUTUBE_OAUTH_REDIRECT_URI` (perhatikan `127.0.0.1` vs `localhost` harus konsisten; jangan dicampur karena sesi `state` dan redirect Google wajib cocok persis):
   - Lokal: `http://127.0.0.1:8000/dashboard/admin/integrations/youtube/callback`

### 2. Variabel `.env`

```env
YOUTUBE_API_KEY=...
YOUTUBE_CHANNEL_ID=UC...
YOUTUBE_OAUTH_CLIENT_ID=...
YOUTUBE_OAUTH_CLIENT_SECRET=...
YOUTUBE_OAUTH_REDIRECT_URI=http://127.0.0.1:8000/dashboard/admin/integrations/youtube/callback
YOUTUBE_OAUTH_APP_TESTING=true
```

### 3. Menghubungkan & Mengoperasikan

1. Jalankan `php artisan migrate` untuk membuat tabel `social_connections` (token disimpan terenkripsi menggunakan `APP_KEY`).
2. Pastikan queue worker aktif: `php artisan queue:work redis --queue=default,notifications,broadcasts --tries=3`.
3. Login sebagai **Admin**, buka **Pengaturan > Klasifikasi Komentar**, lalu klik **Hubungkan YouTube** pada kartu **Koneksi YouTube (Balas Komentar)**.
4. Bila memakai akun **Brand Account**, pilih channel YouTube instansi yang sesuai dengan `YOUTUBE_CHANNEL_ID` saat layar pilihan akun Google muncul.
5. **Status Testing vs Produksi**: selama OAuth consent screen berstatus **Testing**, refresh token Google kedaluwarsa sekitar **7 hari** sehingga admin perlu mengklik **Hubungkan ulang**. Ubah status ke **In production** (dan verifikasi bila diperlukan) agar token bertahan jangka panjang.
6. **Kuota API**: setiap pengiriman balasan (`comments.insert`) memakan sekitar **50 unit** dari kuota harian Google Cloud Console (reset tengah malam waktu Pasifik). Jika kuota habis, balasan ditandai gagal sementara dengan pesan yang jelas dan dapat dikirim ulang lewat tombol **Kirim ulang**.
