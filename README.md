# CoolPay untuk PrestaShop

Modul pembayaran resmi CoolPay untuk PrestaShop, dari PT Hobicode Teknologi Indonesia. Pelanggan membayar pesanan dengan QRIS atau Virtual Account lewat popup CoolPay, tanpa meninggalkan toko Anda. Status pesanan diperbarui otomatis dari callback CoolPay, setelah tanda tangannya diperiksa.

## Kebutuhan

- PrestaShop 9.0 (diuji di 9.0.3). Modul juga dinyatakan cocok untuk PrestaShop 8.1 dan 8.2, tetapi belum diuji di versi itu.
- PHP 7.4 atau lebih baru. PrestaShop 9 sendiri butuh PHP 8.1 sampai 8.4.
- Ekstensi PHP `json`.
- Ekstensi PHP `curl` (disarankan). Tanpa `curl`, modul memakai stream PHP, yang butuh `openssl` dan `allow_url_fopen`.
- Mata uang Rupiah (IDR) aktif di toko.
- Akun CoolPay. Kunci API dan callback secret ada di Dashboard CoolPay, menu **Integrasi**.

## Pemasangan

1. Unduh `coolpay-<versi>.zip`. File ini sudah berisi library CoolPay PHP, jadi tidak perlu Composer.
2. Di back office, buka **Modul > Manajer Modul > Unggah modul**, lalu pilih file zip itu.
3. Tekan **Konfigurasi** pada modul CoolPay.

Atau lewat terminal: ekstrak zip ke folder `modules/` (hasilnya `modules/coolpay/`), lalu jalankan `php bin/console prestashop:module install coolpay` dari folder toko.

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Aktif di checkout | Matikan untuk menyembunyikan CoolPay di checkout. Callback, halaman status, dan cron tetap berjalan untuk pesanan yang sudah menunggu pembayaran. |
| Mode | **Mode uji (sandbox)** atau **Live**. Toko hanya menerima pembayaran di mode yang dipilih. |
| Kunci rahasia sandbox, Rahasia callback sandbox | `cp_test_sk_...` dan `cp_test_whsec_...` dari Dashboard CoolPay, menu **Integrasi**. |
| Kunci rahasia live, Rahasia callback live | `cp_live_sk_...` dan `cp_live_whsec_...`. Boleh dikosongkan sampai akun Anda live. |
| Kode merchant | Hanya baca, misalnya `MRC-1234567`. Diisi dari callback sah yang pertama, dan dikosongkan lagi jika Anda menyimpan kunci baru. Jika callback berikutnya membawa kode lain, pembayaran tetap diproses dan halaman pengaturan menampilkan peringatan. Tanda tangan yang cocok sudah membuktikan callback itu milik toko ini. |
| Metode pembayaran | Terisi setelah Anda menekan **Tes koneksi**. Jika tidak ada yang dicentang, semua metode yang aktif di akun Anda ditawarkan. |
| Batas waktu pembayaran | Dalam detik. Bawaan 86400 (24 jam), paling sedikit 3600 (1 jam). |
| Awalan nomor pesanan | Bawaan `PS-`. Nomor pesanan di CoolPay adalah awalan + ID pesanan, misalnya `PS-12`. Panjangnya 1 sampai 20 karakter (huruf, angka, `-`, `_`). Tidak boleh diakhiri angka: `PS-1` + `23` akan sama dengan `PS-` + `123`. |
| Log debug | Mencatat setiap langkah di **Parameter Lanjutan > Log**. Kunci dan secret selalu disembunyikan. Error selalu dicatat, walau log debug mati. |
| URL callback | Hanya baca. Salin ke **URL callback** di Dashboard CoolPay, menu **Integrasi**. |
| URL cek status (cron) | Hanya baca. **Wajib dipasang**, lihat bagian "Cron cek status". |

**Satu akun CoolPay untuk satu toko.** Toko kedua, atau salinan staging toko ini, perlu akun CoolPay sendiri, atau paling tidak awalan nomor pesanan sendiri. Jika tidak, kedua toko mengirim nomor pesanan yang sama (`PS-12`) ke satu akun, dan callback satu toko bisa sampai ke pesanan toko lain.

Halaman pengaturan menampilkan peringatan jika toko berjalan di alamat lain dari alamat saat sesi pembayaran pertamanya dibuat (misalnya salinan staging atau kloning). Menyimpan pengaturan tidak menghapus peringatan itu. Tekan **Tandai sudah diperiksa** di peringatan itu setelah:

- salinan itu memakai awalan nomor pesanan atau akun CoolPay sendiri, atau
- toko memang pindah ke alamat ini.

Hanya tombol itu yang mencatat alamat ini.

**Jangan menonaktifkan atau mencopot modul untuk menyembunyikan CoolPay.** Modul yang nonaktif tidak lagi melayani callback, halaman status, dan cron (PrestaShop membalas 404), jadi pesanan yang menunggu pembayaran tidak pernah diperbarui. Pakai **Aktif di checkout**.

Di PrestaShop multitoko, setiap toko memakai pengaturannya sendiri (kunci, mode, awalan). Cron memeriksa pesanan tiap toko dengan pengaturan toko itu.

Kunci yang tersimpan tidak pernah ditampilkan utuh (hanya awalan dan 4 karakter terakhir). Kosongkan kolom untuk tetap memakai yang tersimpan. Mode tidak bisa dipindah ke Live sebelum pasangan kunci live diisi.

Kedua mode memakai **satu URL callback** yang sama di CoolPay, dan CoolPay mengirim callback secara berurutan. Karena itu modul menyimpan kedua callback secret, supaya callback dari mode yang tidak aktif tetap bisa dibalas 200 dan antrean tidak tertahan (lihat "Callback").

Tombol **Tes koneksi** memanggil daftar metode pembayaran CoolPay dengan kunci rahasia mode yang dipilih (yang diisi, atau yang tersimpan). Hasilnya: mode dan jumlah metode aktif, atau pesan error yang jelas.

Alamat API dan alamat skrip popup hanya bisa diubah developer untuk pengujian, lewat konstanta atau variabel lingkungan `COOLPAY_API_BASE` dan `COOLPAY_JS_BASE` (bawaan `https://api.coolpay.id` dan `https://coolpay.id`).

- Alamat harus `https`. `http` hanya diterima untuk `localhost`, `127.0.0.1`, dan `[::1]`.
- Alamat yang tidak sesuai aturan itu diabaikan, dan modul memakai alamat bawaan.

Contoh di `config/defines_custom.inc.php`:

```php
define('COOLPAY_API_BASE', 'https://api-sandbox.contoh.id');
```

## Cara kerja

1. CoolPay ("Bayar dengan CoolPay", "QRIS dan Virtual Account") muncul di checkout jika mata uang keranjang IDR dan total Rp 10.000 sampai Rp 100.000.000.
2. Saat pelanggan menekan tombol pesan, modul membuat pesanan dengan status **Menunggu pembayaran CoolPay**, lalu membuat sesi checkout CoolPay. Sesi itu berisi:
   - nomor pesanan `PS-<ID>`,
   - nominal total pesanan dalam rupiah bulat,
   - ongkos kirim,
   - daftar barang (atau satu baris "Pesanan #<referensi>" jika ada voucher, pajak, atau biaya lain yang membuat baris tidak pas),
   - nama, email, dan nomor HP pelanggan.

   Sesi disimpan di pesanan.
   - Sesi dipakai lagi selama sisa waktunya paling sedikit 20 menit (QRIS butuh 15 menit). Jika kurang, modul membuat sesi baru.
   - Setiap permintaan membawa `Idempotency-Key` `<nomor pesanan CoolPay>-<nominal>-<percobaan>`, misalnya `PS-12-60000-1`.
   - Klik ganda mendapat sesi yang sama. Sesi baru selalu memakai nomor percobaan berikutnya, karena untuk kunci yang sama CoolPay mengembalikan hasil yang sama selama 24 jam.
3. Halaman pembayaran membuka popup CoolPay secara otomatis. Tombol **Bayar sekarang** membuka popup lagi jika pelanggan menutupnya.
4. Halaman konfirmasi pesanan menunggu status dari server, yaitu dari callback CoolPay atau dari cek status sesi ke CoolPay. `onSuccess` di browser tidak pernah dianggap bukti bayar.

### Callback

URL callback menerima `POST` dari CoolPay:

- Tanda tangan `X-CoolPay-Signature` diperiksa pada body mentah, dengan setiap callback secret yang diisi (sandbox dan live). Secret yang cocok menentukan mode callback. Tidak ada yang cocok: balasan 401. Body bukan callback: 400.
- Callback dari mode yang tidak aktif dibalas 200 "ignored", dicatat di log, dan tidak mengubah pesanan. Hal yang sama berlaku jika tanda `sandbox` tidak sesuai dengan secret yang cocok. Pesanan hanya dilunasi oleh callback dari mode aktif.
- Pembayaran live yang sah tetapi tidak diproses diberi satu catatan internal, apa pun alasannya: toko dalam mode sandbox, pesanan tidak pernah punya sesi live, atau pembayaran berasal dari link pembayaran atau kode bayar terbuka. Catatan itu berisi referensi dan nominal (sekali per referensi) supaya staf melihatnya. Status pesanan tidak berubah dan pesanan tidak pernah dibatalkan otomatis. Callback sandbox yang tidak diproses hanya dicatat di log.
- Callback dari link pembayaran atau kode bayar terbuka di akun yang sama (ada `payment_link_id`, atau `payment_type` bernilai `open`) dibalas 200 "not_checkout". Callback ini tidak pernah melunasi pesanan, apa pun `merchant_ref`-nya. Callback juga hanya diproses untuk pesanan yang pernah punya sesi checkout di mode callback itu.
- Pesanan dicari dari `merchant_ref`, persis sama termasuk huruf besar-kecil. Pesanan tidak dikenal atau sudah dihapus: balas 200 dan catat di log.
- `merchant_code` tidak pernah membuat pembayaran diabaikan. Jika kodenya berbeda dari yang tercatat, modul hanya mencatatnya di log dan menampilkan peringatan di halaman pengaturan.
- Balasan 5xx hanya untuk gangguan sementara yang bisa pulih (pesanan masih dikunci proses lain lebih dari 3 detik, error database), supaya CoolPay mengirim ulang. Error database tidak pernah dibalas 200, juga saat pesanan dicari atau pembayaran dicatat. Callback dibalas dari data yang tersimpan, tanpa memanggil API CoolPay.
- Pesanan harus dalam rupiah dan nominalnya harus sama dengan total pesanan. Jika tidak, pesanan dipindah ke status error pembayaran (di PrestaShop berbahasa Indonesia: **Pembayaran eror**) dan diberi catatan untuk diperiksa.
- Setiap pasangan (`reference`, `status`) hanya diproses sekali per pesanan. Callback yang dikirim ulang diabaikan.
- `payment.succeeded`: pesanan menjadi **Pembayaran diterima**, dan referensi CoolPay menjadi ID transaksi pembayaran. Jika pembayaran baru masuk setelah pesanan dibatalkan, pesanan tetap dicatat lunas.
- `PAID` kedua dengan referensi lain untuk pesanan yang sudah lunas: pesanan diberi catatan **Pembayaran ganda**, dan statusnya tidak berubah. Kembalikan dana kelebihan secara manual.
- `payment.failed` dan `payment.expired` hanya berlaku untuk satu tagihan, bukan untuk seluruh pesanan. Pelanggan masih bisa memilih metode lain di sesi yang sama. Pesanan hanya diberi catatan internal, dan statusnya tidak berubah.
- Hanya cek status (lihat "Cron cek status") yang membatalkan pesanan, bukan callback. Pesanan dibatalkan jika:
  - semua sesi checkout-nya sudah berakhir tanpa pembayaran, atau
  - pesanan tidak pernah punya sesi sama sekali dan sudah berumur 48 jam.
- Aturan sesi berakhir:
  - Sesi berakhir jika CoolPay menyatakannya kedaluwarsa atau belum dibayar, dan waktu berakhir sesi itu (ditambah 2 menit) sudah lewat.
  - Jika CoolPay membalas "kedaluwarsa" sebelum waktu itu, sesi dibaca lagi pada cek berikutnya, karena pembayaran yang masuk terlambat masih bisa melunasi sesi.
  - Selama toko dalam mode sandbox, sesi live tidak pernah dianggap berakhir. Kunci sandbox tidak bisa membacanya, dan sesi itu bisa berisi uang sungguhan. Pesanannya tidak dibatalkan, dan diselesaikan setelah toko kembali ke mode live.
  - Sesi sandbox dari toko yang sudah live dianggap berakhir setelah waktunya lewat.
  - Sesi ditandai selesai hanya setelah pembayarannya tercatat. Jika sesi terbaca lunas tetapi pembayarannya gagal dicatat, sesi dibaca lagi pada cek berikutnya, dan pesanan tidak dibatalkan selama ada sesi seperti itu.
- Pesanan tanpa sesi (pelanggan pergi sebelum halaman pembayaran terbuka, atau sesi gagal dibuat, misalnya saat CoolPay tidak bisa dihubungi):
  - Pesanan itu dibatalkan tanpa membaca CoolPay, karena tanpa sesi tidak ada pembayaran yang bisa terjadi: token pembayaran baru diberikan setelah sesinya tersimpan.
  - Pesanan itu tidak dibatalkan dengan aturan ini jika halaman pembayaran sudah lebih dulu menyimpan sesi, jika ada sesi di mode apa pun, atau jika referensi pembayarannya sudah tercatat.
  - Keranjang yang dipecah menjadi beberapa pesanan dibatalkan bersama, dan hanya jika tidak satu pun pesanannya punya sesi atau referensi pembayaran yang tercatat.
- Pembayaran dianggap tercatat hanya jika pesanan benar-benar berstatus lunas. Jika referensinya sudah tercatat tetapi perubahan status gagal (error database, atau modul lain gagal di langkah itu), callback dibalas 5xx. Callback ulang atau cek status berikutnya menyelesaikannya, dengan satu catatan pembayaran dan tanpa pembayaran kedua. Pesanan seperti itu tetap diperiksa cron dan tidak pernah dibatalkan otomatis. Ini juga berlaku untuk keranjang yang dipecah PrestaShop menjadi beberapa pesanan: callback ulang hanya melunasi pesanan yang belum lunas.
- Dua callback yang datang bersamaan untuk satu pesanan diproses bergiliran (kunci database per pesanan), dan referensi pembayaran dicatat secara atomik. Jadi satu pesanan tidak pernah dilunasi dua kali.
- Email ke pelanggan karena perubahan status (misalnya "Pembayaran diterima", dengan PDF faktur jika diaktifkan) tidak pernah dikirim selama kunci pesanan dipegang.
  - Di callback, email dikirim setelah balasan terkirim ke CoolPay (`fastcgi_finish_request()` di PHP-FPM, `litespeed_finish_request()` di LiteSpeed, selain itu balasan lengkap dengan `Content-Length` dan `Connection: close`). Jadi server email yang lambat tidak membuat callback melewati batas waktu 10 detik dari CoolPay.
  - Di halaman pelanggan dan cron, email dikirim tepat setelah kunci dilepas.

Semua catatan CoolPay muncul di **Catatan internal** pesanan. Panel **CoolPay** di halaman pesanan back office menampilkan sesi, referensi pembayaran, dan riwayat callback.

### Sesi checkout

Satu pesanan bisa punya beberapa sesi. Modul menyimpan semuanya.

- Sesi baru dibuat jika sisa waktu sesi lama kurang dari 20 menit, tetapi tagihan di sesi lama tetap bisa dibayar sampai sesi itu berakhir.
- Sesi baru dibuat di CoolPay tanpa memegang kunci pesanan. Setelah itu sesi disimpan sambil memegang kunci pesanan, dan status pesanan dibaca ulang saat itu.
- Jika pesanan sudah tidak menunggu pembayaran (misalnya baru saja dibatalkan cron), sesi tetap disimpan tetapi tidak dibuka untuk pelanggan. Pelanggan melihat status pesanan yang sebenarnya.
- Sebelum mengganti sesi, modul membaca sesi yang masih terbuka. Jika ternyata sudah dibayar, pembayaran itu dicatat dan pelanggan diarahkan ke halaman konfirmasi.

Modul pindah ke nomor percobaan berikutnya jika:

- `Idempotency-Key` ditolak karena sudah dipakai untuk permintaan lain, atau
- CoolPay mengembalikan hasil lama berupa sesi yang sudah (hampir) berakhir.

Batasnya 5 kunci per permintaan. Nomor percobaan tersimpan di pesanan dan tidak pernah mulai dari awal lagi.

### Cron cek status

**Pasang cron ini.** Panggil **URL cek status (cron)** tiap 5 menit, misalnya:

```
*/5 * * * * curl -fsS 'https://toko-anda.id/index.php?fc=module&module=coolpay&controller=status&cron=<token>' > /dev/null
```

URL ini memeriksa pesanan yang masih menunggu pembayaran lewat `GET /v1/checkout/sessions/{id}`:

- Pesanan diperiksa sampai 48 jam setelah sesi pembayaran terakhirnya berakhir. Hitungannya dari sesi, bukan dari hari pesanan dibuat, karena pelanggan bisa kembali ke halaman pembayaran kapan saja dan mendapat sesi baru.
- Yang diperiksa adalah setiap sesi pesanan yang belum diketahui akhirnya, paling sering sekali tiap 10 detik per pesanan.
- Pembayaran yang callback-nya tidak sampai (misalnya karena firewall) dicatat.
- Pesanan yang semua sesinya sudah berakhir tanpa pembayaran dibatalkan (aturannya di atas).
- Setelah itu, pesanan tanpa sesi sama sekali yang sudah berumur 48 jam dibatalkan tanpa membaca CoolPay, paling banyak 20 pesanan per jalan (per toko di multitoko).
- Pesanan yang referensi pembayarannya sudah tercatat tetapi belum berstatus lunas tetap diperiksa sampai lunas, berapa pun umurnya.

Tanpa cron, pesanan yang tidak dibayar tidak pernah dibatalkan. Halaman pengaturan menampilkan peringatan jika cron belum pernah berjalan atau terakhir berjalan lebih dari satu jam lalu. Token acak dibuat saat modul dipasang.

Halaman pembayaran dan konfirmasi juga memeriksa status selama pelanggan menunggu, tanpa percobaan ulang dan dengan timeout pendek. Halaman pembayaran memeriksa tiap 10 detik selama 15 menit pertama, lalu tiap menit, dan berhenti setelah 2 jam.

## Yang belum ada di versi 1.0

- **Refund belum didukung.** CoolPay belum punya API refund. Kembalikan dana secara manual dan ubah status pesanan sendiri.
- Mode live sudah didukung modul, tetapi CoolPay masih menolak kunci live (403) sampai mode live dibuka untuk akun Anda.

## Menghapus modul

Copot modul dari Manajer Modul hanya jika tidak ada lagi pesanan yang menunggu pembayaran CoolPay. Saat modul dicopot:

- pengaturan dan kunci dihapus,
- status **Menunggu pembayaran CoolPay** disembunyikan (pesanan lama tetap menampilkan riwayatnya),
- tabel `coolpay_order`, `coolpay_session`, dan `coolpay_event` sengaja tidak dihapus, supaya callback pesanan lama tetap cocok jika modul dipasang lagi. Hapus manual jika tidak diperlukan.

## Pakai AI?

Modul ini dipasang tanpa coding. Kalau Anda mengubah toko dengan bantuan asisten AI coding seperti Claude Code, Codex, atau Cursor, pasang skill CoolPay di folder proyek Anda. Dengan skill ini, AI tahu cara kerja CoolPay dan tidak menulis ulang yang sudah dikerjakan modul ini.

```bash
npx skills add cool-payment/skills
```

Panduan lengkap: [coolpay.id/docs/ai-coding](https://coolpay.id/docs/ai-coding).

## Pengembangan

```bash
composer install                 # memasang library CoolPay dari ../coolpay-php dan alat uji
composer test                    # PHPUnit: pembuatan sesi, idempotency, alur callback
composer compat                  # PHP_CodeSniffer: PSR-12 dan kompatibilitas PHP 7.4+
php bin/translations.php         # menulis translations/id.php dari teks sumber
COMPOSER_BIN=/path/composer.phar bin/build-zip.sh   # menghasilkan dist/coolpay-<versi>.zip
```

Zip membawa library CoolPay PHP persis dari commit yang tercatat di `coolpay-php.commit`.

- Library diambil dengan `git archive`, bukan dari working tree. Jadi build ulang tidak pernah membawa kode library yang berbeda tanpa sengaja.
- Seluruh isi paket dibandingkan. Build berhenti jika ada file yang bertambah, hilang, atau berubah. Build juga berhenti jika `vendor/` berisi hal lain selain paket itu dan autoloader Composer.
- `../coolpay-php` boleh berada di commit yang lebih baru, tetapi harus memuat commit itu. Jika tidak, build berhenti.

Uji ujung ke ujung (Playwright) ada di folder `e2e/`. Uji ini butuh:

- toko PrestaShop 9 yang berjalan (bawaan `http://localhost:8082`),
- stack dev CoolPay lokal,
- merchant sandbox.

File rahasia dibaca dari folder lab (`COOLPAY_LAB_DIR`). Jalankan berurutan:

```bash
cd e2e && npm ci && npx playwright test
```

Urutan uji:

- `00`: memasang zip lewat back office dan mengisi pengaturan.
- `01`: membayar dengan BCA Virtual Account.
- `02`: voucher dan ongkos kirim, dibayar dengan QRIS.
- `03`:
  - tagihan gagal hanya diberi catatan,
  - cron mengikuti pesanan menurut sesinya: pesanan berumur 49 jam dengan sesi yang masih berjalan tetap diperiksa, pesanan yang sesi terakhirnya berakhir lebih dari 48 jam lalu tidak,
  - pesanan dibatalkan setelah semua sesi berakhir.
- `04`: callback palsu, callback yang dikirim ulang, pesanan tidak dikenal, kode merchant lain, pesanan terhapus, pembayaran live di mode sandbox, link pembayaran, error database, salinan toko, **Aktif di checkout**, dan perubahan status lunas yang gagal setelah pembayaran tercatat (juga untuk keranjang yang dipecah).
- `05`:
  - sesi dipakai lagi, diganti, dan semuanya dihitung,
  - pembayaran pada pesanan berumur 49 jam ditemukan cron,
  - pembayaran yang referensinya sudah tercatat tetapi gagal ditandai lunas diselesaikan cron, walau sesinya berakhir lebih dari 48 jam lalu.
- `06`:
  - pesanan yang pembayarannya tidak pernah dimulai dibatalkan cron setelah berumur 48 jam, tanpa membaca CoolPay (juga saat CoolPay menolak permintaan toko),
  - tidak dibatalkan sebelum itu, jika ada sesi di mode apa pun atau referensi pembayaran yang tercatat, atau jika halaman pembayaran menyimpan sesi saat cron menunggu kunci pesanan,
  - keranjang yang dipecah dibatalkan bersama.

## Lisensi

MIT. Hak cipta PT Hobicode Teknologi Indonesia. Lihat [LICENSE](LICENSE).
