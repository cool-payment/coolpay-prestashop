# Changelog

Semua perubahan penting modul ini dicatat di sini. Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [1.0.1] - 2026-12-20

### Diubah

- Library CoolPay PHP bawaan naik ke 1.0.1 (`cool-payment/coolpay-php`). Kodenya sama, hanya nama paket dan versi di
  `User-Agent` yang berubah. Nama paket Composer modul ini sekarang mengikuti nama organisasi GitHub,
  `cool-payment`.

## [1.0.0] - 2026-12-19

### Ditambahkan

- Metode pembayaran "Bayar dengan CoolPay" (QRIS dan Virtual Account) untuk keranjang IDR Rp 10.000 sampai Rp 100.000.000.
- Status pesanan "Menunggu pembayaran CoolPay", dibuat saat pemasangan dan disembunyikan saat modul dicopot.
- Sesi checkout CoolPay per pesanan, disimpan di pesanan.
- Halaman pembayaran yang membuka popup CoolPay otomatis, dengan tombol "Bayar sekarang".
- Halaman konfirmasi yang menunggu status dari server (callback atau cek status sesi), tidak dari kejadian browser.
- Pengaturan mode (Mode uji atau Live) dengan pasangan kunci sandbox dan pasangan kunci live.
- Callback bertanda tangan, diperiksa dengan kedua rahasia callback: 401 bila tidak ada yang cocok, 400 untuk body rusak, 200 "ignored" untuk callback dari mode yang tidak aktif atau untuk pesanan tanpa sesi di mode itu (pesanan tidak berubah; pembayaran live sah yang tidak diproses diberi catatan internal, sekali per referensi, dan pesanannya tidak dibatalkan otomatis), 200 "not_checkout" untuk callback dari link pembayaran atau kode bayar terbuka, 200 untuk pesanan tidak dikenal (`merchant_ref` dicocokkan persis) atau sudah dihapus, 5xx untuk galat database, pemeriksaan mata uang dan nominal, proses sekali per (`reference`, `status`) per pesanan, catatan "Pembayaran ganda", dan kunci per pesanan (tunggu paling lama 3 detik) untuk callback bersamaan. Callback tidak memanggil API CoolPay.
- `payment.failed` dan `payment.expired` per tagihan hanya menambah catatan; pesanan dibatalkan oleh cek status setelah semua sesinya berakhir, tidak pernah selama ada sesi yang terbaca lunas tetapi pembayarannya belum tercatat. Jawaban "kedaluwarsa" baru dipakai setelah waktu berakhir sesi itu sendiri lewat, dan tanda kedaluwarsa tidak pernah menimpa sesi yang sudah lunas. Sesi live tidak pernah dianggap berakhir selama toko dalam mode uji.
- Pembayaran dianggap tercatat hanya bila pesanan benar-benar berstatus lunas; perubahan status yang gagal setelah referensi tercatat diselesaikan oleh callback ulang atau cek status berikutnya, juga untuk setiap pesanan dari keranjang yang dipecah, dan pesanan itu tidak pernah dibatalkan otomatis.
- Sesi baru disimpan di bawah kunci pesanan; bila pesanan berubah saat sesi dibuat, sesi dicatat tetapi tidak dibuka untuk pelanggan.
- Peringatan di pengaturan bila toko berjalan di alamat lain dari alamat saat sesi pertamanya dibuat (salinan toko). Hanya tombol "Tandai sudah diperiksa" (setelah salinan memakai awalan atau akun CoolPay sendiri, atau bila toko memang pindah ke alamat ini) yang mencatat alamat ini; menyimpan pengaturan tidak.
- Email perubahan status pesanan dikirim setelah kunci pesanan dilepas, dan di callback setelah jawaban terkirim.
- Kode merchant tercatat dari callback sah dan hanya dibaca; kode yang berbeda menjadi peringatan, pembayaran tetap diproses.
- Semua sesi checkout pesanan disimpan dan diperiksa. Sesi dipakai lagi selama sisa waktunya paling sedikit 20 menit; sesi baru memakai `Idempotency-Key` dengan nomor percobaan berikutnya, juga setelah kunci ditolak atau jawaban lama diulang (paling banyak 5 kunci per permintaan).
- Alamat API dan popup yang diubah developer harus https (http hanya untuk localhost).
- URL cek status untuk cron (wajib), per toko di multitoko, dengan waktu terakhir berjalan dan peringatan di pengaturan. Cron mengikuti pesanan sampai 48 jam setelah sesi pembayaran terakhirnya berakhir (bukan sejak pesanan dibuat), dan pesanan yang referensi pembayarannya sudah tercatat tetap diperiksa berapa pun umurnya. Pesanan yang pembayarannya tidak pernah dimulai (tanpa sesi sama sekali, misalnya karena CoolPay tidak bisa dihubungi saat checkout) dibatalkan cron setelah berumur 48 jam, tanpa membaca CoolPay.
- Pengaturan "Aktif di checkout" untuk menyembunyikan CoolPay tanpa menonaktifkan modul.
- Awalan nomor pesanan wajib diakhiri karakter bukan angka.
- Halaman pengaturan dengan Tes koneksi, daftar metode dari akun, log debug dengan rahasia disamarkan, dan URL callback.
- Build mengunci commit library CoolPay PHP (`coolpay-php.commit`) dan membandingkan seluruh paket library serta isi `vendor/` dengan commit itu.
- Panel CoolPay di halaman pesanan back office.
- Terjemahan bahasa Indonesia.
