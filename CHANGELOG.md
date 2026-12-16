# Changelog

Semua perubahan penting modul ini dicatat di sini. Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [1.0.0] - 2026-12-16

### Ditambahkan

- Metode pembayaran "Bayar dengan CoolPay" (QRIS dan Virtual Account) untuk keranjang IDR Rp 10.000 sampai Rp 100.000.000.
- Status pesanan "Menunggu pembayaran CoolPay", dibuat saat pemasangan dan disembunyikan saat modul dicopot.
- Sesi checkout CoolPay per pesanan, disimpan di pesanan.
- Halaman pembayaran yang membuka popup CoolPay otomatis, dengan tombol "Bayar sekarang".
- Halaman konfirmasi yang menunggu status dari server (callback atau cek status sesi), tidak dari kejadian browser.
- Pengaturan mode (Mode uji atau Live) dengan pasangan kunci sandbox dan pasangan kunci live.
- Callback bertanda tangan, diperiksa dengan kedua rahasia callback: 401 bila tidak ada yang cocok, 400 untuk body rusak, 200 "ignored" untuk callback dari mode yang tidak aktif (pesanan tidak berubah; pembayaran live di mode uji diberi catatan internal), 200 untuk pesanan tidak dikenal atau sudah dihapus, pemeriksaan mata uang dan nominal, proses sekali per (`reference`, `status`) per pesanan, catatan "Pembayaran ganda", dan kunci per pesanan (tunggu paling lama 3 detik) untuk callback bersamaan. Callback tidak memanggil API CoolPay.
- `payment.failed` dan `payment.expired` per tagihan hanya menambah catatan; pesanan dibatalkan oleh cek status setelah semua sesinya berakhir.
- Kode merchant tercatat dari callback sah dan hanya dibaca; kode yang berbeda menjadi peringatan, pembayaran tetap diproses.
- Semua sesi checkout pesanan disimpan dan diperiksa. Sesi dipakai lagi selama sisa waktunya paling sedikit 20 menit; sesi baru memakai `Idempotency-Key` dengan nomor percobaan berikutnya, juga setelah kunci ditolak atau jawaban lama diulang (paling banyak 5 kunci per permintaan).
- Alamat API dan popup yang diubah developer harus https (http hanya untuk localhost).
- URL cek status untuk cron (wajib), per toko di multitoko, dengan waktu terakhir berjalan dan peringatan di pengaturan.
- Pengaturan "Aktif di checkout" untuk menyembunyikan CoolPay tanpa menonaktifkan modul.
- Awalan nomor pesanan wajib diakhiri karakter bukan angka.
- Halaman pengaturan dengan Tes koneksi, daftar metode dari akun, log debug dengan rahasia disamarkan, dan URL callback.
- Build mengunci commit library CoolPay PHP (`coolpay-php.commit`).
- Panel CoolPay di halaman pesanan back office.
- Terjemahan bahasa Indonesia.
