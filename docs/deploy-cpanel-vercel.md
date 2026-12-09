# Panduan Deploy Hybrid: cPanel (Backend + MariaDB) + Vercel (Frontend)

Panduan ini disusun khusus untuk kondisi server cPanel yang ada saat ini (**Rumahweb**, tanpa `Setup Node.js App`, tanpa `Terminal/SSH`, kuota disk **1 GB**, RAM **1 GB**, MariaDB **10.11**, PHP **8.3/8.4**, Cron Jobs **1 menit**, dan *Document Root* subdomain terkunci di dalam `/public_html/`), dipasangkan dengan **Vercel** untuk frontend Next.js.

```
pengunjung ──> https://pusatpelatihan.id ──────> Vercel (Next.js App Router)
                                                     │  HTTPS (/api/v1)
pengunjung ──> https://api.pusatpelatihan.id ──> cPanel (~/public_html/api/index.php)
               (panel admin /admin, API)             │
                                                     ├── ~/ppti/backend/current (kode Laravel + .env di luar public_html)
                                                     ├── MariaDB 10.11 (localhost)
                                                     └── Cron Jobs 1 menit (schedule:run + queue:work)
```

> [!WARNING]
> **Tiga konsekuensi arsitektur ini (wajib diketahui sebelum go-live):**
> 1. **Batas upload Vercel 4,5 MB**: Vercel membatasi payload request Server Action/Serverless Function maksimal **4,5 MB**. Unggahan tugas LMS (> 4,5 MB) atau pendaftaran dengan banyak berkas sekaligus (> 4,5 MB total) akan ditolak Vercel (`413`) sebelum mencapai cPanel, kecuali nanti alur upload diubah agar dikirim langsung ke API Laravel.
> 2. **Kuota disk cPanel hanya 1 GB (~890 MB tersisa)**: Simpan maksimal **1 rilis** (`KEEP_RELEASES=1`), hapus `.tar.gz` setelah ekstrak (`CLEAN_INCOMING=1`), matikan `BACKUP_INCLUDE_PRIVATE_FILES=false`, dan gunakan object storage (mis. Cloudflare R2 via `FILESYSTEM_DISK=s3` / `FILESYSTEM_PRIVATE_DISK=s3`) bila berkas unggahan mulai menumpuk.
> 3. **Vercel Hobby (Gratis) untuk non-komersial**: Secara ketentuan Vercel, penggunaan komersial resmi disarankan memakai Vercel Pro atau VPS.

---

## 1. Persiapan di cPanel (Checklist Pra-Deploy)

Masuk ke cPanel (`haruman.iixcp.rumahweb.net:2083`) dan selesaikan 5 langkah berikut:

### 1.1 PHP & Ekstensi (`Select PHP Version`)
1. Buka **Select PHP Version**.
2. Pastikan versi PHP diset ke **8.3** (atau **8.4** jika seluruh ekstensi berikut tersedia; pipeline build GitHub Actions memakai PHP 8.3).
3. Pastikan ekstensi berikut **tercentang**:
   - `pdo_mysql`, `mbstring`, `intl`, `gd` (pastikan dukungan WebP aktif), `zip`, `exif`, `bcmath`, `fileinfo`, `openssl`, `curl`, `tokenizer`, `xml`, `ctype`, `json`, `sodium`.
4. Buka tab **Options** di kanan atas, atur:
   - `memory_limit` = `256M` (atau `512M` jika tersedia)
   - `upload_max_filesize` = `32M`
   - `post_max_size` = `32M`
   - `max_execution_time` = `60`

### 1.2 Database MariaDB (`MySQL Databases`)
1. Buka **MySQL Databases**.
2. **Create New Database**: isi `ppti` (nama lengkap akan menjadi mis. `pusw6663_ppti`). Catat.
3. **MySQL Users > Add New User**: buat user `pusw6663_ppti` dengan sandi kuat (min. 20 karakter, pakai Password Generator). Catat.
4. **Add User To Database**: pasangkan user & database tersebut, centang **ALL PRIVILEGES**, klik **Make Changes**.

### 1.3 Subdomain API (`Domains`)
1. Buka **Domains > Create A New Domain**.
2. Isi Domain: `api.pusatpelatihan.id`.
3. **Hapus centang** *Share document root with "pusatpelatihan.id"*.
4. Di kolom **Document Root**, isi `api` (sehingga lokasi lengkapnya `/home/pusw6663/public_html/api`).
5. Klik **Submit**.

### 1.4 Akun Email (`Email Accounts`) - opsional
Jika email transaksional memakai SMTP cPanel:
1. Buka **Email Accounts > Create**.
2. Buat `noreply@pusatpelatihan.id` dan catat sandinya (host SMTP: `mail.pusatpelatihan.id`, port `465`, `MAIL_SCHEME=smtps`).

### 1.5 SSL Subdomain (`SSL/TLS Status`)
Agar `https://api.pusatpelatihan.id` memiliki sertifikat SSL valid (tidak *Self-signed* / tidak *Not Secure*):

#### Langkah A: Cek di mana DNS domain `pusatpelatihan.id` dikelola
Jika di **SSL/TLS Status** muncul galat merah bertuliskan:
`"... is unmanaged. Verify registration and authoritative nameserver configuration for this domain"`,
artinya **server cPanel belum melihat DNS `api.pusatpelatihan.id` mengarah ke server cPanel ini** (paling sering karena *Nameserver* domain `pusatpelatihan.id` masih dikelola di luar cPanel, misalnya Cloudflare atau DNS Registrar, atau record DNS baru saja dibuat dan belum selesai propagasi).

1. Cek *Nameserver* aktif domain dari terminal komputer Anda:
   ```bash
   nslookup -type=NS pusatpelatihan.id
   ```
   (atau cek di Clientzone Rumahweb / panel tempat domain dibeli pada menu *Nameservers*).
2. Catat IP server cPanel Anda: buka halaman utama **Tools** cPanel -> panel kanan **General Information** -> lihat baris **Shared IP Address**.
3. Sesuaikan A record `api` berdasarkan lokasi Nameserver pada langkah 1:
   - **Bila Nameserver mengarah ke cPanel/Rumahweb** (mis. `ns*.rumahweb.com` / `iix*`):
     Buka cPanel -> **Zone Editor** -> klik **Manage** pada `pusatpelatihan.id` -> cari record `api.pusatpelatihan.id.`. Jika belum ada atau IP-nya berbeda, tambahkan/ubah **A record** `api.pusatpelatihan.id.` mengarah ke **Shared IP Address** cPanel.
   - **Bila Nameserver mengarah ke luar cPanel** (mis. **Cloudflare**, DNS Registrar, atau hosting lain):
     Perubahan di Zone Editor cPanel **tidak akan terbaca internet**. Login ke panel DNS eksternal tersebut -> buat **A record**:
     - **Name / Host**: `api`
     - **Type**: `A`
     - **Value / Target**: `<Shared IP Address cPanel>`
     - *(Khusus Cloudflare)*: set proxy ke **DNS Only (awan abu-abu)** terlebih dahulu agar AutoSSL cPanel bisa memverifikasi server secara langsung. Setelah sertifikat cPanel hijau, awan oranye boleh dinyalakan kembali dengan mode SSL Cloudflare = **Full (Strict)**.

#### Langkah B: Terbitkan Sertifikat AutoSSL di cPanel
1. Tunggu propagasi DNS (cek dari komputer Anda dengan `nslookup api.pusatpelatihan.id`; hasilnya harus sudah mengembalikan **Shared IP Address** cPanel).
2. Buka cPanel -> **SSL/TLS Status**.
3. Centang baris **`api.pusatpelatihan.id`**, lalu klik **Run AutoSSL** di bagian atas halaman dan tunggu beberapa menit hingga ikon gembok berubah menjadi **hijau** (*AutoSSL Domain Validated*).
4. Untuk baris **`www.api.pusatpelatihan.id`**: alamat ini tidak dipakai oleh aplikasi. Anda bisa mengabaikannya atau klik **Exclude "www.api.pusatpelatihan.id" from AutoSSL** agar AutoSSL tidak gagal saat mengecek `www.api`.
5. Setelah `api.pusatpelatihan.id` hijau, buka menu **Domains** -> aktifkan saklar **Force HTTPS Redirect** pada baris `api.pusatpelatihan.id`.

---

## 2. Siapkan Variabel & Artefak Backend di GitHub

1. Buka repositori GitHub -> **Settings > Secrets and variables > Actions > Variables**, tambahkan:
   - `CPANEL_PHP_VERSION` = `8.3` (samakan dengan versi PHP di cPanel)
   - `NEXT_PUBLIC_SITE_URL` = `https://pusatpelatihan.id`
   - `NEXT_PUBLIC_API_URL` = `https://api.pusatpelatihan.id/api/v1`
2. Jalankan workflow **Actions > Rilis (artefak cPanel) > Run workflow** (isi versi, mis. `v1.0.0`).
3. Setelah selesai, unduh artefak **`ppti-backend-v1.0.0`** (ekstrak `.zip` pembungkus dari GitHub sekali di komputer Anda untuk mendapatkan `ppti-backend-v1.0.0.tar.gz`). *(Artefak `ppti-frontend-*` tidak perlu dipakai karena frontend akan dideploy langsung ke Vercel).*

---

## 3. Deploy Backend di cPanel Tanpa Terminal/SSH

Karena cPanel tidak menyediakan **Terminal/SSH**, seluruh perintah shell dijalankan melalui **Cron Jobs** sekali jalan dan hasilnya dibaca melalui **File Manager**.

### 3.1 Buat Rahasia & `APP_KEY` di Komputer Lokal
Jalankan di terminal komputer Anda (atau PHP lokal) untuk menghasilkan kunci unik:
* `APP_KEY`: `php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"`
* `REVALIDATE_SECRET`: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`
* `API_PROXY_SECRET`: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`

Simpan ketiganya karena `REVALIDATE_SECRET` dan `API_PROXY_SECRET` harus **sama persis** di cPanel dan Vercel.

### 3.2 Unggah Berkas via `File Manager`
1. Di halaman utama cPanel, buka **File Manager** (bisa dicari lewat kotak *Search Tools (/)*).
2. **Pastikan Anda berada di `/home/pusw6663` (di luar `public_html`)**:
   - Lihat kolom path di atas panel kiri File Manager atau klik tombol **Home** (ikon rumah) di toolbar atas hingga alamatnya bertuliskan `/home/pusw6663`.
   - Di dalam daftar kanan akan terlihat folder `public_html`, `mail`, `tmp`, dll. Folder `ppti` dibuat **sejajar** dengan `public_html` (`/home/pusw6663/ppti`), **bukan** di dalam `public_html`.
3. **Tampilkan file tersembunyi (wajib agar `.env` terlihat)**:
   - Klik tombol **Settings** di pojok kanan atas File Manager -> centang **Show Hidden Files (dotfiles)** -> klik **Save**.
4. Buat struktur folder dengan tombol **`+ Folder`** di toolbar kiri atas:
   - Di `/home/pusw6663`, klik `+ Folder` -> isi `ppti`.
   - Buka folder `ppti`, buat folder `incoming`, `scripts`, dan `backend`.
   - Buka `scripts`, buat folder `deploy` -> sehingga menjadi `/home/pusw6663/ppti/scripts/deploy`.
   - Buka `backend`, buat folder `shared` -> sehingga menjadi `/home/pusw6663/ppti/backend/shared`.
5. Unggah berkas memakai tombol **Upload** di toolbar atas:
   - Masuk ke `/home/pusw6663/ppti/scripts/deploy` -> klik **Upload** -> pilih `lib.sh` dan `release-backend.sh` dari komputer Anda (`scripts/deploy/`).
   - Masuk ke `/home/pusw6663/ppti/incoming` -> klik **Upload** -> pilih `ppti-backend-v1.0.0.tar.gz`.
6. Masuk ke `/home/pusw6663/ppti/backend/shared` -> klik **`+ File`** -> beri nama `.env` -> **Create New File**.
   - Klik kanan `.env` -> **Change Permissions** -> sisakan centang **User: Read & Write** saja (pastikan angkanya **`600`**) -> **Change Permissions**.
   - Klik kanan `.env` -> **Edit**, lalu salin isi `backend/.env.production.example` dan sesuaikan baris pentingnya:

```dotenv
APP_NAME="PPTI VMES ITMS"
APP_ENV=production
APP_KEY=base64:ISI_DARI_LANGKAH_3_1
APP_DEBUG=false
APP_URL=https://api.pusatpelatihan.id

FRONTEND_URL=https://pusatpelatihan.id,https://www.pusatpelatihan.id
SANCTUM_STATEFUL_DOMAINS=pusatpelatihan.id,www.pusatpelatihan.id
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=

REVALIDATE_SECRET=ISI_SAMA_DENGAN_VERCEL
API_PROXY_SECRET=ISI_SAMA_DENGAN_VERCEL

ADMIN_EMAIL=admin@pusatpelatihan.id
ADMIN_PASSWORD=ISI_SANDI_KUAT_MIN_12_KARAKTER

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=pusw6663_ppti
DB_USERNAME=pusw6663_ppti
DB_PASSWORD=SANDI_DB_ANDA

QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database

FILESYSTEM_DISK=public
FILESYSTEM_PRIVATE_DISK=local

MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=mail.pusatpelatihan.id
MAIL_PORT=465
MAIL_USERNAME=noreply@pusatpelatihan.id
MAIL_PASSWORD=SANDI_EMAIL_ANDA
MAIL_FROM_ADDRESS="noreply@pusatpelatihan.id"

WHATSAPP_ENABLED=false
CHATBOT_ENABLED=false
AI_ENABLED=false

BACKUP_ENABLED=true
BACKUP_KEEP_DAILY=3
BACKUP_KEEP_WEEKLY=2
BACKUP_INCLUDE_PRIVATE_FILES=false
```

### 3.3 Cek Binary PHP CLI via Cron Job Diagnostik (1x saja)
Buka **Cron Jobs** -> **Add New Cron Job** -> Common Settings **Once Per Minute (`* * * * *`)**, isi Command:

```bash
{ which php; php -v; ls -1 /usr/local/bin/ea-php* /opt/alt/php*/usr/bin/php 2>/dev/null; which mysqldump; which flock; } > $HOME/ppti/diag.log 2>&1
```

Tunggu 1 menit, buka `/home/pusw6663/ppti/diag.log` lewat **File Manager**, lalu **hapus cron diagnostik ini**.
Catat path PHP 8.3/8.4 yang muncul (misalnya `/usr/local/bin/ea-php83` atau `/opt/alt/php83/usr/bin/php`). Kita sebut `<PHP_BIN>` di langkah berikutnya.

### 3.4 Jalankan Rilis Backend & Seeder Awal via Cron Job (1x saja)
Buat 1 Cron Job sementara (`* * * * *`) dengan command berikut (ganti `<PHP_BIN>` sesuai hasil langkah 3.3, mis. `/usr/local/bin/ea-php83`):

```bash
PHP_BIN=<PHP_BIN> KEEP_RELEASES=1 CLEAN_INCOMING=1 PUBLIC_API_DIR=$HOME/public_html/api bash $HOME/ppti/scripts/deploy/release-backend.sh $HOME/ppti/incoming/ppti-backend-v1.0.0.tar.gz > $HOME/ppti/deploy.log 2>&1
```

Tunggu 1-2 menit sampai muncul `/home/pusw6663/ppti/deploy.log` yang diakhiri pesan `backend v1.0.0 aktif`, lalu **hapus Cron Job tersebut**.

Selanjutnya pasang Cron Job sementara satu kali lagi untuk seeder awal & VAPID key:

```bash
{ cd $HOME/ppti/backend/current && <PHP_BIN> artisan config:clear && <PHP_BIN> artisan db:seed --class=RolesSeeder --force && <PHP_BIN> artisan db:seed --class=AdminUserSeeder --force && <PHP_BIN> artisan db:seed --class=CmsSeeder --force && <PHP_BIN> artisan db:seed --class=CompetencySeeder --force && <PHP_BIN> artisan identity:backfill && <PHP_BIN> artisan webpush:vapid && <PHP_BIN> artisan config:cache; } > $HOME/ppti/seed.log 2>&1
```

Tunggu 1-2 menit, baca `/home/pusw6663/ppti/seed.log` lewat **File Manager**, lalu **hapus Cron Job tersebut**:
* Salin `VAPID_PUBLIC_KEY` dan `VAPID_PRIVATE_KEY` dari `seed.log` ke `~/ppti/backend/shared/.env`.
* Kosongkan `ADMIN_PASSWORD=` di `~/ppti/backend/shared/.env`.
* Hapus `seed.log` & `deploy.log` setelah selesai.
* Uji API di browser: `https://api.pusatpelatihan.id/api/v1/health/ready` (harus `200` atau `503` hanya untuk `scheduler` sebelum cron permanen dipasang) dan `https://api.pusatpelatihan.id/admin` (login dengan `ADMIN_EMAIL`, lalu segera ganti sandi di panel).

> [!NOTE]
> Jika cPanel memblokir symlink (`/public_html/api/storage` tidak terbaca dan gambar CMS 404), jalankan ulang langkah deploy dengan menambah `PPTI_NO_SYMLINK=1`, atau hubungi support Rumahweb untuk mengaktifkan `SymLinksIfOwnerMatch` / menambah Apache `Alias /storage`.

### 3.5 Pasang 2 Cron Job Permanen (`* * * * *`)
Buka **Cron Jobs** dan pasang kedua cron permanen berikut dengan interval **Once Per Minute (`* * * * *`)** (ganti `pusw6663` & `<PHP_BIN>` sesuai hasil langkah 3.3):

```cron
* * * * * cd /home/pusw6663/ppti/backend/current && <PHP_BIN> artisan schedule:run >> /dev/null 2>&1
```

```cron
* * * * * cd /home/pusw6663/ppti/backend/current && /usr/bin/flock -n /home/pusw6663/ppti/queue.lock <PHP_BIN> artisan queue:work --stop-when-empty --max-time=50 --tries=3 >> /dev/null 2>&1
```

*(Jika `which flock` pada langkah 3.3 tidak ditemukan, hapus bagian `/usr/bin/flock -n ...`).*
Setelah 2 menit, cek `https://api.pusatpelatihan.id/api/v1/health/ready` -> `"database":"ok"`, `"storage":"ok"`, `"scheduler":"ok"`, `"queue":"ok"`.

---

## 4. Deploy Frontend ke Vercel

### 4.1 Import Proyek di Vercel
1. Login ke [vercel.com](https://vercel.com) -> **Add New > Project** -> pilih repositori GitHub ini.
2. Pada pengaturan **Configure Project**:
   - **Framework Preset**: `Next.js`
   - **Root Directory**: klik **Edit** -> pilih **`frontend`**
3. Buka bagian **Environment Variables** dan tambahkan semua variabel berikut untuk environment **Production**:
   - `NEXT_PUBLIC_SITE_URL` = `https://pusatpelatihan.id`
   - `NEXT_PUBLIC_API_URL` = `https://api.pusatpelatihan.id/api/v1`
   - `API_URL_INTERNAL` = `https://api.pusatpelatihan.id/api/v1`
   - `REVALIDATE_SECRET` = *(sama persis dengan backend)*
   - `API_PROXY_SECRET` = *(sama persis dengan backend)*
   - `NODE_ENV` = `production`
   - `NEXT_TELEMETRY_DISABLED` = `1`
4. Klik **Deploy** dan tunggu hingga build selesai. Uji preview URL `*.vercel.app` terlebih dahulu.

### 4.2 Hubungkan Custom Domain (`pusatpelatihan.id`)
1. Di dashboard Vercel proyek Anda: **Settings > Domains** -> tambahkan `pusatpelatihan.id` dan `www.pusatpelatihan.id`.
2. Vercel akan menampilkan record DNS yang perlu dipasang (biasanya **A record** `@` ke `76.76.21.21` atau IP khusus dari dashboard Vercel, dan **CNAME** `www` ke `cname.vercel-dns.com` atau target CNAME yang ditampilkan Vercel).
3. Buka panel DNS aktif tempat Nameserver `pusatpelatihan.id` dikelola (cPanel **Zone Editor** bila memakai Nameserver Rumahweb, atau dashboard Cloudflare/Registrar bila memakai Nameserver eksternal):
   - Ubah **A record** `pusatpelatihan.id.` (atau `@`) ke IP yang diberikan Vercel.
   - Ubah **CNAME** `www.pusatpelatihan.id.` (atau `www`) ke target dari Vercel.
   - **JANGAN ubah** A record `api.pusatpelatihan.id.` (harus tetap mengarah ke IP server cPanel Rumahweb!).
   - **JANGAN hapus** record **MX**, `mail`, `webmail`, SPF/DKIM/DMARC agar email `@pusatpelatihan.id` tetap berfungsi di cPanel.
4. Tunggu propagasi DNS lalu pastikan status domain di Vercel menjadi **Valid Configuration** (HTTPS aktif otomatis).

---

## 5. Deploy Pembaruan Berikutnya

1. **Frontend**: cukup push ke branch utama GitHub -> Vercel otomatis build dan deploy ulang.
   *(Jika mengubah nilai `NEXT_PUBLIC_*` atau `REVALIDATE_SECRET` di Vercel, lakukan **Redeploy**).*
2. **Backend**:
   - Jalankan workflow GitHub Actions **Rilis**, unduh `ppti-backend-<versi>.tar.gz`, unggah ke `~/ppti/incoming/`.
   - Jalankan 1x Cron Job sementara dengan `release-backend.sh`:
     ```bash
     PHP_BIN=<PHP_BIN> KEEP_RELEASES=1 CLEAN_INCOMING=1 PUBLIC_API_DIR=$HOME/public_html/api bash $HOME/ppti/scripts/deploy/release-backend.sh $HOME/ppti/incoming/ppti-backend-<versi>.tar.gz > $HOME/ppti/deploy.log 2>&1
     ```
   - Cek `deploy.log`, lalu hapus Cron Job sementara tersebut.
   - Jika ada perubahan izin baru, jalankan `db:seed --class=RolesSeeder --force` via Cron sementara.
   - Pastikan setelah menyimpan perubahan di panel admin (`https://api.pusatpelatihan.id/admin`), halaman publik di `https://pusatpelatihan.id` ikut ter-update (menandakan webhook `POST /api/revalidate` berhasil).
