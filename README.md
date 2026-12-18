# CoolPay untuk PrestaShop

Modul pembayaran resmi CoolPay untuk PrestaShop dari PT Hobicode Teknologi Indonesia. Pelanggan membayar pesanan dengan QRIS atau Virtual Account lewat jendela pembayaran (popup) CoolPay, tanpa meninggalkan toko Anda. Status pesanan diperbarui otomatis dari callback CoolPay yang tanda tangannya sudah diperiksa.

## Kebutuhan

- PrestaShop 9.0 (sudah diuji di 9.0.3). Modul juga dinyatakan cocok untuk PrestaShop 8.1 dan 8.2, tetapi belum diuji di versi itu.
- PHP 7.4 atau lebih baru (PrestaShop 9 butuh PHP 8.1 sampai 8.4).
- Ekstensi PHP `json`. Ekstensi `curl` disarankan; tanpa `curl`, modul memakai stream PHP (butuh `openssl` dan `allow_url_fopen`).
- Mata uang Rupiah (IDR) aktif di toko.
- Akun CoolPay. Kunci API dan rahasia callback ada di Dashboard CoolPay, menu Integrasi.

## Pemasangan

1. Unduh `coolpay-<versi>.zip` (sudah berisi library CoolPay PHP, tidak perlu Composer).
2. Di back office buka **Modul > Manajer Modul > Unggah modul**, lalu pilih file zip itu.
3. Tekan **Konfigurasi** pada modul CoolPay.

Cara lain lewat terminal: ekstrak zip ke folder `modules/` (hasilnya `modules/coolpay/`), lalu jalankan `php bin/console prestashop:module install coolpay` dari folder toko.

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Aktif di checkout | Matikan untuk menyembunyikan CoolPay di checkout. Callback, halaman status, dan cron tetap berjalan untuk pesanan yang sudah menunggu pembayaran. |
| Mode | **Mode uji (sandbox)** atau **Live**. Toko hanya menerima pembayaran di mode ini. |
| Kunci rahasia sandbox, Rahasia callback sandbox | `cp_test_sk_...` dan `cp_test_whsec_...` dari Dashboard CoolPay, menu Integrasi. |
| Kunci rahasia live, Rahasia callback live | `cp_live_sk_...` dan `cp_live_whsec_...`. Boleh dikosongkan sampai akun Anda live. |
| Kode merchant | Hanya dibaca, misalnya `MRC-1234567`. Tercatat dari callback sah yang pertama, dan dihapus lagi bila Anda menyimpan kunci baru. Bila callback berikutnya membawa kode lain, pembayaran tetap diproses (tanda tangannya sudah membuktikan callback itu milik toko ini) dan halaman pengaturan menampilkan peringatan. |
| Metode pembayaran | Terisi setelah Anda menekan **Tes koneksi**. Tanpa centang, semua metode yang aktif di akun Anda ditawarkan. |
| Batas waktu pembayaran | Detik, bawaan 86400 (24 jam), paling sedikit 3600 (1 jam). |
| Awalan nomor pesanan | Bawaan `PS-`. Nomor pesanan di CoolPay menjadi awalan + ID pesanan, misalnya `PS-12`. 1 sampai 20 karakter (huruf, angka, `-`, `_`), dan tidak boleh diakhiri angka: `PS-1` + `23` akan sama dengan `PS-` + `123`. |
| Log debug | Mencatat setiap langkah di **Parameter Lanjutan > Log**. Kunci dan rahasia selalu disembunyikan. Galat selalu dicatat walau log debug mati. |
| URL callback | Hanya dibaca. Salin ke Dashboard CoolPay, menu Integrasi, **URL callback**. |
| URL cek status (cron) | Hanya dibaca. **Wajib dipasang**, lihat bagian "Cron cek status". |

**Satu akun CoolPay untuk satu toko.** Toko kedua, atau salinan staging toko ini, perlu akun CoolPay sendiri, atau paling tidak awalan nomor pesanan sendiri. Tanpa itu kedua toko mengirim nomor pesanan yang sama (`PS-12`) ke satu akun, dan callback satu toko bisa sampai ke pesanan toko lain. Halaman pengaturan memberi peringatan bila toko berjalan di alamat lain dari alamat saat sesi pembayaran pertamanya dibuat (salinan staging atau kloning). Menyimpan pengaturan tidak menghapus peringatan itu. Setelah salinan itu memakai awalan nomor pesanan atau akun CoolPay sendiri, atau bila toko memang pindah ke alamat ini, tekan **Tandai sudah diperiksa** di peringatan itu; hanya tombol itu yang mencatat alamat ini.

**Jangan menonaktifkan atau mencopot modul untuk menyembunyikan CoolPay.** Modul yang nonaktif tidak menerima callback, halaman status, dan cron lagi (PrestaShop menjawab 404), jadi pesanan yang masih menunggu pembayaran tidak pernah diperbarui. Pakai **Aktif di checkout**.

Di PrestaShop multitoko, setiap toko memakai pengaturannya sendiri (kunci, mode, awalan). Cron memeriksa pesanan tiap toko dengan pengaturan toko itu.

Kunci yang tersimpan tidak pernah ditampilkan utuh (hanya awalan dan 4 karakter terakhir); kosongkan kolom untuk tetap memakai yang tersimpan. Mode tidak bisa dipindah ke Live sebelum pasangan kunci live diisi.

Kedua mode memakai **satu URL callback** yang sama di CoolPay, dan CoolPay mengirim callback secara berurutan. Karena itu modul menyimpan kedua rahasia callback: callback dari mode yang tidak aktif tetap dijawab (200) supaya antrean callback tidak tertahan, tetapi tidak pernah mengubah pesanan.

Tombol **Tes koneksi** memanggil daftar metode pembayaran CoolPay dengan kunci rahasia mode yang dipilih (yang diisi, atau yang tersimpan), lalu menampilkan mode dan jumlah metode aktif, atau pesan galat yang jelas.

Alamat API dan alamat skrip popup hanya bisa diubah oleh developer untuk pengujian, lewat konstanta atau variabel lingkungan `COOLPAY_API_BASE` dan `COOLPAY_JS_BASE` (bawaan `https://api.coolpay.id` dan `https://coolpay.id`). Alamat harus `https`; `http` hanya diterima untuk `localhost`, `127.0.0.1`, dan `[::1]`. Alamat lain diabaikan dan modul memakai alamat bawaan. Contoh di `config/defines_custom.inc.php`:

```php
define('COOLPAY_API_BASE', 'https://api-sandbox.contoh.id');
```

## Cara kerja

1. CoolPay ("Bayar dengan CoolPay", "QRIS dan Virtual Account") muncul di checkout bila mata uang keranjang IDR dan total Rp 10.000 sampai Rp 100.000.000.
2. Saat pelanggan menekan tombol pesan, modul membuat pesanan dengan status **Menunggu pembayaran CoolPay**, lalu membuat sesi checkout CoolPay: nomor pesanan `PS-<ID>`, nominal total pesanan dalam rupiah bulat, ongkos kirim, daftar barang (atau satu baris "Pesanan #<referensi>" bila ada voucher, pajak, atau biaya lain yang membuat baris tidak pas), dan nama, email, serta nomor HP pelanggan. Sesi disimpan di pesanan dan dipakai lagi selama sisa waktunya paling sedikit 20 menit (QRIS butuh 15 menit). Bila kurang, modul membuat sesi baru. Setiap permintaan membawa `Idempotency-Key` `<nomor pesanan CoolPay>-<nominal>-<percobaan>`, misalnya `PS-12-60000-1`: klik ganda mendapat sesi yang sama, dan sesi baru selalu memakai nomor percobaan berikutnya, karena CoolPay mengulang jawaban lama untuk kunci yang sama selama 24 jam.
3. Halaman pembayaran membuka popup CoolPay secara otomatis. Tombol **Bayar sekarang** membuka popup lagi bila pelanggan menutupnya.
4. Halaman konfirmasi pesanan menunggu status dari server: callback CoolPay atau cek status sesi ke CoolPay. Kejadian `onSuccess` di browser tidak pernah dianggap bukti bayar.

### Callback

URL callback menerima `POST` dari CoolPay:

- Tanda tangan `X-CoolPay-Signature` diperiksa pada body mentah dengan setiap rahasia callback yang diisi (sandbox dan live). Rahasia yang cocok menentukan mode callback. Tidak ada yang cocok: jawaban 401. Body bukan callback: 400.
- Callback dari mode yang tidak aktif, atau yang tanda `sandbox`-nya tidak sama dengan rahasia yang cocok, dijawab 200 "ignored", dicatat di log, dan tidak mengubah pesanan. Pesanan hanya dilunasi oleh callback dari mode aktif.
- Pembayaran live sah yang tidak diproses, apa pun alasannya (toko dalam mode uji, pesanan tidak pernah punya sesi live, pembayaran dari link pembayaran atau kode bayar), diberi satu catatan internal (referensi dan nominal, sekali per referensi) supaya staf melihatnya; status pesanan tidak berubah, dan pesanan itu tidak pernah dibatalkan otomatis. Callback sandbox yang tidak diproses hanya dicatat di log.
- Callback dari link pembayaran atau kode bayar terbuka di akun yang sama (ada `payment_link_id`, atau `payment_type` `open`) dijawab 200 "not_checkout" dan tidak pernah melunasi pesanan, apa pun `merchant_ref`-nya. Callback juga hanya diproses untuk pesanan yang pernah punya sesi checkout di mode callback itu.
- Pesanan dicari dari `merchant_ref`, persis sama termasuk huruf besar-kecil. Pesanan tidak dikenal, atau sudah dihapus: jawaban 200 dan dicatat di log.
- `merchant_code` tidak pernah membuat pembayaran diabaikan. Kode yang berbeda dari kode yang tercatat hanya dicatat di log dan ditampilkan sebagai peringatan di halaman pengaturan.
- Jawaban 5xx hanya untuk gangguan sementara yang bisa pulih (kunci pesanan sibuk lebih dari 3 detik, galat database), supaya CoolPay mengirim ulang. Galat database tidak pernah dijawab 200, juga saat pesanan dicari atau pembayaran dicatat. Callback dijawab dari data yang tersimpan, tanpa memanggil API CoolPay.
- Pesanan harus dalam rupiah dan nominal harus sama dengan total pesanan. Bila tidak, pesanan dipindah ke status galat pembayaran (di PrestaShop berbahasa Indonesia: **Pembayaran eror**) dan diberi catatan untuk diperiksa.
- Setiap pasangan (`reference`, `status`) hanya diproses sekali per pesanan. Callback yang dikirim ulang diabaikan.
- `payment.succeeded`: pesanan menjadi **Pembayaran diterima**; referensi CoolPay menjadi ID transaksi pembayaran. Pembayaran yang terlambat untuk pesanan yang sudah dibatalkan tetap dicatat lunas.
- `PAID` kedua dengan referensi lain untuk pesanan yang sudah lunas: catatan **Pembayaran ganda** di pesanan, status tidak berubah. Kembalikan dana kelebihan secara manual.
- `payment.failed` dan `payment.expired` berlaku untuk satu tagihan, bukan untuk pesanan: pelanggan masih bisa memilih metode lain di sesi yang sama. Pesanan hanya diberi catatan internal dan statusnya tidak berubah.
- Pesanan dibatalkan hanya bila semua sesi checkout-nya sudah berakhir tanpa pembayaran, atau bila pesanan itu tidak pernah punya sesi sama sekali dan sudah berumur 48 jam, dan itu diputuskan oleh cek status (lihat "Cron cek status"), tidak oleh callback. Sesi dianggap berakhir bila CoolPay menyatakannya kedaluwarsa atau belum dibayar dan waktu berakhir sesi itu sendiri (ditambah 2 menit) sudah lewat. Jawaban "kedaluwarsa" sebelum waktu itu dibaca lagi pada cek berikutnya, karena pembayaran yang terlambat masuk masih bisa melunasi sesi. Sesi live tidak pernah dianggap berakhir selama toko dalam mode uji (kunci uji tidak bisa membacanya, dan sesi itu bisa berisi uang sungguhan): pesanannya tidak dibatalkan, dan diselesaikan setelah toko kembali ke mode live. Sesi sandbox dari toko yang sudah live dianggap berakhir setelah waktunya lewat. Sesi ditandai selesai hanya setelah pembayarannya tercatat; sesi yang terbaca lunas tetapi pembayarannya gagal dicatat dibaca lagi pada cek berikutnya, dan pesanan tidak dibatalkan selama ada sesi seperti itu. Pesanan tanpa sesi (pelanggan pergi sebelum halaman pembayaran terbuka, atau sesi gagal dibuat, misalnya saat CoolPay tidak bisa dihubungi) dibatalkan tanpa membaca CoolPay, karena tanpa sesi tidak ada pembayaran yang bisa terjadi: token pembayaran baru diberikan setelah sesinya tersimpan. Pesanan itu tidak dibatalkan dengan aturan ini bila halaman pembayaran menyimpan sesi lebih dulu, bila ada sesi dalam mode apa pun, atau bila referensi pembayarannya sudah tercatat. Keranjang yang dipecah menjadi beberapa pesanan dibatalkan bersama, dan hanya bila tidak satu pun pesanannya punya sesi atau referensi pembayaran yang tercatat.
- Pembayaran dianggap tercatat hanya bila pesanan benar-benar berstatus lunas. Bila referensinya sudah tercatat tetapi perubahan status gagal (galat database, atau modul lain gagal di langkah itu), callback dijawab 5xx; callback ulang atau cek status berikutnya menyelesaikannya, dengan satu catatan pembayaran dan tanpa pembayaran kedua. Pesanan seperti itu tetap diperiksa cron dan tidak pernah dibatalkan otomatis. Ini juga berlaku untuk keranjang yang dipecah PrestaShop menjadi beberapa pesanan: callback ulang melunasi pesanan yang belum lunas saja.
- Dua callback yang datang bersamaan untuk satu pesanan diproses bergiliran (kunci database per pesanan) dan referensi pembayaran dicatat secara atomik, jadi satu pesanan tidak pernah dilunasi dua kali.
- Email ke pelanggan karena perubahan status (misalnya "Pembayaran diterima", dengan PDF faktur bila diaktifkan) tidak pernah dikirim selama kunci pesanan dipegang. Di callback, email dikirim setelah jawaban terkirim ke CoolPay (`fastcgi_finish_request()` di PHP-FPM, `litespeed_finish_request()` di LiteSpeed, selain itu jawaban lengkap dengan `Content-Length` dan `Connection: close`), jadi server email yang lambat tidak membuat callback melewati batas waktu 10 detik CoolPay. Di halaman pelanggan dan cron, email dikirim tepat setelah kunci dilepas.

Semua catatan CoolPay muncul di **Catatan internal** pesanan, dan panel **CoolPay** di halaman pesanan back office menampilkan sesi, referensi pembayaran, dan riwayat callback.

### Sesi checkout

Satu pesanan bisa punya beberapa sesi: sesi baru dibuat bila sisa waktu sesi lama kurang dari 20 menit, tetapi tagihan di sesi lama tetap bisa dibayar sampai sesi itu sendiri berakhir. Sesi baru dibuat di CoolPay tanpa kunci pesanan, lalu disimpan di bawah kunci pesanan dengan status pesanan yang dibaca ulang: bila pesanan sudah tidak menunggu pembayaran (misalnya dibatalkan cron saat itu), sesi tetap disimpan tetapi tidak dibuka untuk pelanggan, dan pelanggan melihat status pesanan yang sebenarnya. Modul menyimpan semua sesi pesanan. Sebelum mengganti sesi, modul membaca sesi yang masih terbuka; bila ternyata sudah dibayar, pembayaran itu dicatat dan pelanggan diarahkan ke halaman konfirmasi.

Bila `Idempotency-Key` ditolak karena sudah dipakai untuk permintaan lain, atau CoolPay mengulang jawaban lama berisi sesi yang sudah (hampir) berakhir, modul pindah ke nomor percobaan berikutnya, paling banyak 5 kunci per permintaan. Nomor percobaan tersimpan di pesanan dan tidak pernah mulai dari awal lagi.

### Cron cek status

**Pasang cron ini.** Panggil **URL cek status (cron)** tiap 5 menit, misalnya:

```
*/5 * * * * curl -fsS 'https://toko-anda.id/index.php?fc=module&module=coolpay&controller=status&cron=<token>' > /dev/null
```

URL ini memeriksa pesanan yang masih menunggu pembayaran lewat `GET /v1/checkout/sessions/{id}`, sampai 48 jam setelah sesi pembayaran terakhirnya berakhir (dihitung dari sesi, bukan dari hari pesanan dibuat, karena pelanggan bisa kembali ke halaman pembayaran kapan saja dan mendapat sesi baru), untuk setiap sesi pesanan yang belum diketahui akhirnya, paling sering sekali tiap 10 detik per pesanan. Ia mencatat pembayaran yang callback-nya tidak sampai (misalnya karena firewall), dan membatalkan pesanan yang semua sesinya sudah berakhir tanpa pembayaran (aturannya di atas). Setelah itu ia membatalkan, tanpa membaca CoolPay, pesanan yang pembayarannya tidak pernah dimulai (tanpa sesi sama sekali) dan sudah berumur 48 jam, paling banyak 20 pesanan per jalan (per toko di multitoko). Pesanan yang referensi pembayarannya sudah tercatat tetapi belum berstatus lunas tetap diperiksa sampai lunas, berapa pun umurnya. Tanpa cron, pesanan yang tidak dibayar tidak pernah dibatalkan. Halaman pengaturan menampilkan peringatan bila cron belum pernah berjalan atau terakhir berjalan lebih dari satu jam lalu. Token acak dibuat saat modul dipasang.

Halaman pembayaran dan konfirmasi juga memeriksa status selama pelanggan menunggu (tanpa pengulangan, dengan batas waktu pendek). Halaman pembayaran memeriksa tiap 10 detik selama 15 menit pertama, lalu tiap menit, dan berhenti setelah 2 jam.

## Yang belum ada di versi 1.0

- **Refund belum didukung.** CoolPay belum punya API refund. Kembalikan dana secara manual dan ubah status pesanan sendiri.
- Mode live sudah didukung modul, tetapi CoolPay masih menolak kunci live (403) sampai mode live dibuka untuk akun Anda.

## Menghapus modul

Copot modul dari Manajer Modul hanya bila tidak ada lagi pesanan yang menunggu pembayaran CoolPay. Pengaturan dan kunci dihapus, status **Menunggu pembayaran CoolPay** disembunyikan (pesanan lama tetap menampilkan riwayatnya). Tabel `coolpay_order`, `coolpay_session`, dan `coolpay_event` sengaja tidak dihapus agar callback pesanan lama tetap cocok bila modul dipasang lagi; hapus manual bila tidak diperlukan.

## Pengembangan

```bash
composer install                 # library CoolPay dari ../coolpay-php dan alat uji
composer test                    # PHPUnit: pembuatan sesi, idempotency, alur callback
composer compat                  # PHP_CodeSniffer: PSR-12 dan kompatibilitas PHP 7.4+
php bin/translations.php         # menulis translations/id.php dari teks sumber
COMPOSER_BIN=/path/composer.phar bin/build-zip.sh   # dist/coolpay-<versi>.zip
```

Zip membawa paket library CoolPay PHP persis dari commit yang tercatat di `coolpay-php.commit` (seluruh isi paket dibandingkan; file yang bertambah, hilang, atau berubah menghentikan build, begitu juga isi `vendor/` selain paket itu dan autoloader Composer), diambil dengan `git archive` dan bukan dari working tree, jadi build ulang tidak pernah membawa kode library yang berbeda tanpa sengaja. `../coolpay-php` boleh berada di commit yang lebih baru, tetapi harus memuat commit itu; bila tidak, build berhenti.

Uji ujung ke ujung (Playwright) ada di folder `e2e/`. Uji ini butuh toko PrestaShop 9 yang berjalan (bawaan `http://localhost:8082`), stack dev CoolPay lokal, dan merchant sandbox; berkas rahasia dibaca dari folder lab (`COOLPAY_LAB_DIR`). Jalankan berurutan:

```bash
cd e2e && npm ci && npx playwright test
```

Urutan uji: `00` memasang zip lewat back office dan mengisi pengaturan, `01` membayar dengan BCA Virtual Account, `02` voucher dan ongkos kirim dibayar dengan QRIS, `03` tagihan gagal hanya diberi catatan, cron mengikuti pesanan menurut sesinya (pesanan berumur 49 jam dengan sesi yang masih berjalan tetap diperiksa, pesanan yang sesi terakhirnya berakhir lebih dari 48 jam lalu tidak), lalu pesanan dibatalkan setelah semua sesi berakhir, `04` callback palsu, ulang, tidak dikenal, kode merchant lain, pesanan terhapus, pembayaran live di mode uji, link pembayaran, galat database, salinan toko, Aktif di checkout, dan perubahan status lunas yang gagal setelah pembayaran tercatat (juga untuk keranjang yang dipecah), `05` sesi dipakai lagi, diganti, dan dihitung semuanya, pembayaran pada pesanan berumur 49 jam ditemukan cron, dan pembayaran yang referensinya sudah tercatat tetapi gagal ditandai lunas diselesaikan cron walau sesinya berakhir lebih dari 48 jam lalu, `06` pesanan yang pembayarannya tidak pernah dimulai dibatalkan cron setelah berumur 48 jam tanpa membaca CoolPay (juga saat CoolPay menolak permintaan toko), tidak sebelum itu, tidak bila ada sesi mode apa pun atau referensi pembayaran yang tercatat, dan tidak bila halaman pembayaran menyimpan sesi saat cron menunggu kunci pesanan, dan keranjang yang dipecah dibatalkan bersama.

## Lisensi

MIT. Hak cipta PT Hobicode Teknologi Indonesia. Lihat [LICENSE](LICENSE).
