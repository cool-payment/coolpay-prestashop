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
- Callback bertanda tangan, diperiksa dengan kedua rahasia callback: 401 bila tidak ada yang cocok, 400 untuk body rusak, 200 "ignored" untuk callback dari mode yang tidak aktif (pesanan tidak berubah), 200 untuk pesanan tidak dikenal atau kode merchant lain, pemeriksaan nominal, proses sekali per (`reference`, `status`) per pesanan, catatan "Pembayaran ganda", dan kunci per pesanan untuk callback bersamaan.
- Sesi checkout dipakai lagi selama sisa waktunya paling sedikit 20 menit; sesi baru memakai `Idempotency-Key` dengan nomor percobaan berikutnya.
- Alamat API dan popup yang diubah developer harus https (http hanya untuk localhost).
- URL cek status untuk cron bagi server yang tidak bisa menerima callback.
- Halaman pengaturan dengan Tes koneksi, daftar metode dari akun, log debug dengan rahasia disamarkan, dan URL callback.
- Panel CoolPay di halaman pesanan back office.
- Terjemahan bahasa Indonesia.
