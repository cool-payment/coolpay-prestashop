<?php

/**
 * Writes translations/id.php (PrestaShop classic module translations) from the English source strings
 * found in the module and the Indonesian dictionary below. Run after changing any l() string:
 *
 *     php bin/translations.php
 *
 * Fails when a source string has no Indonesian translation.
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$id = [
    // Module and checkout.
    'Accept QRIS and Virtual Account payments through the CoolPay payment popup.' => 'Terima pembayaran QRIS dan Virtual Account lewat jendela pembayaran CoolPay.',
    'Uninstall CoolPay? Orders still awaiting payment will no longer be updated. Disabling the module has the same effect. To hide CoolPay at checkout, turn off Active at checkout in the CoolPay settings instead.' => 'Copot CoolPay? Pesanan yang masih menunggu pembayaran tidak akan diperbarui lagi. Menonaktifkan modul berakibat sama. Untuk menyembunyikan CoolPay di checkout, matikan Aktif di checkout di pengaturan CoolPay.',
    'The CoolPay library is missing from the module folder. Install the module from the official zip file.' => 'Library CoolPay tidak ada di folder modul. Pasang modul dari file zip resmi.',
    'Pay with CoolPay' => 'Bayar dengan CoolPay',
    'QRIS and Virtual Account' => 'QRIS dan Virtual Account',
    'Payment received. Thank you!' => 'Pembayaran diterima. Terima kasih!',
    'Waiting for payment confirmation from CoolPay.' => 'Menunggu konfirmasi pembayaran dari CoolPay.',
    'This order was cancelled because the payment was not completed.' => 'Pesanan ini dibatalkan karena pembayaran tidak selesai.',
    'Your payment is being checked. The store will contact you.' => 'Pembayaran Anda sedang diperiksa. Toko akan menghubungi Anda.',
    'Your order is being processed by the store.' => 'Pesanan Anda sedang diproses oleh toko.',
    'CoolPay is not available for this cart. Choose another payment method.' => 'CoolPay tidak tersedia untuk keranjang ini. Pilih metode pembayaran lain.',
    'The order could not be created. Please try again.' => 'Pesanan belum bisa dibuat. Silakan coba lagi.',
    'Payment is not available right now. Please contact the store.' => 'Pembayaran belum tersedia saat ini. Silakan hubungi toko.',
    'The payment could not be opened. Please try again in a moment.' => 'Pembayaran belum bisa dibuka. Silakan coba lagi sebentar lagi.',
    'This order cannot be paid with CoolPay. Please contact the store.' => 'Pesanan ini tidak bisa dibayar dengan CoolPay. Silakan hubungi toko.',
    'Payment' => 'Pembayaran',

    // Payment page and confirmation.
    'Opening the payment window...' => 'Membuka jendela pembayaran...',
    'The payment window is closed. Press Pay now to continue paying.' => 'Jendela pembayaran ditutup. Tekan Bayar sekarang untuk melanjutkan pembayaran.',
    'Payment received. Taking you to your order...' => 'Pembayaran diterima. Membuka pesanan Anda...',
    'The payment window could not be opened. Press Pay now to try again.' => 'Jendela pembayaran belum bisa dibuka. Tekan Bayar sekarang untuk mencoba lagi.',
    'The payment time has run out. Reloading...' => 'Waktu pembayaran habis. Memuat ulang...',
    'Order' => 'Pesanan',
    'Total to pay' => 'Total yang dibayar',
    'Choose QRIS or a Virtual Account in the CoolPay window, then follow the instructions. This page updates by itself after you pay.' => 'Pilih QRIS atau Virtual Account di jendela CoolPay, lalu ikuti petunjuknya. Halaman ini diperbarui sendiri setelah Anda membayar.',
    'Pay now' => 'Bayar sekarang',
    'Try again' => 'Coba lagi',
    'Payments are processed by CoolPay.' => 'Pembayaran diproses oleh CoolPay.',
    'CoolPay payment' => 'Pembayaran CoolPay',
    'Payment reference' => 'Referensi pembayaran',
    'Still waiting for the payment confirmation. If you have paid, this page updates by itself; you can also come back later from your order history.' => 'Konfirmasi pembayaran belum diterima. Bila Anda sudah membayar, halaman ini diperbarui sendiri. Anda juga bisa kembali nanti dari riwayat pesanan.',

    // Back-office order panel.
    'Merchant ref' => 'Nomor pesanan di CoolPay',
    'Amount' => 'Nominal',
    'Held payment' => 'Pembayaran ditahan',
    'Checkout session' => 'Sesi checkout',
    'until' => 'berlaku sampai',
    'Time' => 'Waktu',
    'Reference' => 'Referensi',
    'Status' => 'Status',
    'Source' => 'Sumber',
    'Result' => 'Hasil',

    // Settings page.
    'CoolPay settings' => 'Pengaturan CoolPay',
    'Live' => 'Live',
    'The payment time limit must be %d to %d seconds.' => 'Batas waktu pembayaran harus %d sampai %d detik.',
    'The order number prefix must be 1 to 20 letters, digits, "-" or "_", and must not end with a digit (for example PS-).' => 'Awalan nomor pesanan harus 1 sampai 20 karakter berupa huruf, angka, tanda - atau _, dan tidak boleh diakhiri angka (misalnya PS-).',
    'Settings saved.' => 'Pengaturan disimpan.',
    'Active mode: %s. Callbacks of the other mode are answered but never change an order.' => 'Mode aktif: %s. Callback dari mode lain tetap dijawab, tetapi tidak pernah mengubah pesanan.',
    'Enter the secret key and the callback secret of the active mode (%s) from the CoolPay Dashboard, Integration menu, to show CoolPay at checkout.' => 'Isi kunci rahasia dan rahasia callback untuk mode aktif (%s) dari Dashboard CoolPay, menu Integrasi, agar CoolPay muncul di checkout.',
    'Test mode (sandbox)' => 'Mode uji (sandbox)',
    'A callback secret (cp_..._whsec_) was entered in a secret key field. Enter it in the callback secret field.' => 'Rahasia callback (cp_..._whsec_) diisi di kolom kunci rahasia. Isi di kolom rahasia callback.',
    'A secret key (cp_..._sk_) was entered in a callback secret field. Enter it in the secret key field.' => 'Kunci rahasia (cp_..._sk_) diisi di kolom rahasia callback. Isi di kolom kunci rahasia.',
    'The sandbox callback secret must start with cp_test_whsec_.' => 'Rahasia callback sandbox harus diawali cp_test_whsec_.',
    'The sandbox secret key must start with cp_test_sk_.' => 'Kunci rahasia sandbox harus diawali cp_test_sk_.',
    'The live callback secret must start with cp_live_whsec_.' => 'Rahasia callback live harus diawali cp_live_whsec_.',
    'The live secret key must start with cp_live_sk_.' => 'Kunci rahasia live harus diawali cp_live_sk_.',
    'Enter the secret key and the callback secret of %s before you switch to it.' => 'Isi kunci rahasia dan rahasia callback untuk %s sebelum memilih mode itu.',
    'Enter a valid secret key of %s first.' => 'Isi kunci rahasia yang benar untuk %s dulu.',
    'Mode' => 'Mode',
    'The shop takes payments in this mode only. Both modes use the same callback URL; callbacks of the other mode are answered and ignored.' => 'Toko hanya menerima pembayaran di mode ini. Kedua mode memakai URL callback yang sama, dan callback dari mode lain dijawab lalu diabaikan.',
    'Sandbox secret key' => 'Kunci rahasia sandbox',
    'Sandbox callback secret' => 'Rahasia callback sandbox',
    'Live secret key' => 'Kunci rahasia live',
    'Live callback secret' => 'Rahasia callback live',
    'From the CoolPay Dashboard, Integration menu, Sandbox. Keep it secret.' => 'Kunci API sandbox dari Dashboard CoolPay, menu Integrasi. Jangan dibagikan.',
    'From the CoolPay Dashboard, Integration menu, Live. Can stay empty until your account is live.' => 'Kunci API live dari Dashboard CoolPay, menu Integrasi. Boleh dikosongkan sampai akun Anda live.',
    'Connected to CoolPay. Mode: %s. Active payment methods: %d.' => 'Terhubung ke CoolPay. Mode: %s. Metode pembayaran aktif: %d.',
    'CoolPay refused the secret key. Check the key in the CoolPay Dashboard, Integration menu.' => 'CoolPay menolak kunci rahasia. Periksa kunci di Dashboard CoolPay, menu Integrasi.',
    'Live mode is not open for your account yet. Use the sandbox key (cp_test_sk_) for now.' => 'Mode live belum dibuka untuk akun Anda. Untuk sementara gunakan kunci sandbox (cp_test_sk_).',
    'CoolPay refused the request. If you use an IP allowlist, add this server IP in the CoolPay Dashboard, Security settings.' => 'CoolPay menolak permintaan. Bila Anda memakai daftar IP yang diizinkan, tambahkan IP server ini di Dashboard CoolPay, pengaturan Keamanan.',
    'Too many requests to CoolPay. Wait a moment and try again.' => 'Terlalu banyak permintaan ke CoolPay. Tunggu sebentar lalu coba lagi.',
    'This server cannot reach CoolPay. Check the internet connection or firewall of the server.' => 'Server ini tidak bisa menghubungi CoolPay. Periksa koneksi internet atau firewall server.',
    'CoolPay answered with an error (%s). Try again, or contact CoolPay support with request ID %s.' => 'CoolPay menjawab dengan galat (%s). Coba lagi, atau hubungi dukungan CoolPay dengan ID permintaan %s.',
    'Unexpected answer from CoolPay. Try again in a moment.' => 'Jawaban CoolPay tidak terduga. Coba lagi sebentar lagi.',
    'not active in your account' => 'tidak aktif di akun Anda',
    'Saved: %s. Leave empty to keep it.' => 'Tersimpan: %s. Kosongkan untuk tetap memakai yang tersimpan.',
    'Used to check that payment callbacks really come from CoolPay.' => 'Dipakai untuk memastikan callback pembayaran benar dari CoolPay.',
    'Merchant code' => 'Kode merchant',
    'Learnt from the first valid callback, for example MRC-1234567; empty until then. Shown to check that the keys belong to the right CoolPay account.' => 'Tercatat dari callback sah yang pertama, misalnya MRC-1234567, dan kosong sampai saat itu. Ditampilkan agar Anda bisa memastikan kunci berasal dari akun CoolPay yang benar.',
    'Active at checkout' => 'Aktif di checkout',
    'Turn this off to hide CoolPay at checkout. Do not disable or uninstall the module for that while orders still await payment: a disabled module no longer receives callbacks, so those orders are never updated.' => 'Matikan untuk menyembunyikan CoolPay di checkout. Jangan nonaktifkan atau copot modul untuk itu selama masih ada pesanan yang menunggu pembayaran: modul yang nonaktif tidak menerima callback lagi, jadi pesanan itu tidak pernah diperbarui.',
    'CoolPay is hidden at checkout. Callbacks, payment status, and the cron keep working for orders that already await payment.' => 'CoolPay disembunyikan di checkout. Callback, status pembayaran, dan cron tetap berjalan untuk pesanan yang sudah menunggu pembayaran.',
    'This shop now runs at %s, but its first CoolPay checkout session was made at %s. If this is a copy of the shop (staging, test, or a clone), it shares the order number prefix and the keys of the original shop, so its order numbers can collide with those of the original in the same CoolPay account: give this copy its own order number prefix or its own CoolPay account. Saving the settings does not remove this warning.' => 'Toko ini sekarang berjalan di %s, tetapi sesi pembayaran CoolPay pertamanya dibuat di %s. Bila ini salinan toko (staging, uji coba, atau kloning), salinan ini memakai awalan nomor pesanan dan kunci yang sama dengan toko asli, sehingga nomor pesanannya bisa bentrok dengan nomor pesanan toko asli di akun CoolPay yang sama. Beri salinan ini awalan nomor pesanan sendiri atau akun CoolPay sendiri. Menyimpan pengaturan tidak menghapus peringatan ini.',
    'Press this once this copy uses its own order number prefix or CoolPay account, or when the shop really moved to this address.' => 'Tekan setelah salinan ini memakai awalan atau akun CoolPay sendiri, atau bila toko memang pindah ke alamat ini.',
    'Mark as checked' => 'Tandai sudah diperiksa',
    'The shop address changed while the page was open. Check the warning again.' => 'Alamat toko berubah selama halaman ini terbuka. Periksa peringatannya lagi.',
    'The shop address %s is recorded as the address of this shop.' => 'Alamat %s dicatat sebagai alamat toko ini.',
    'The status check cron has not run yet. Set it up (see "Status check URL (cron)" below): without it, orders whose callback did not arrive stay unpaid, and unpaid orders are never cancelled.' => 'Cron cek status belum pernah berjalan. Pasang cron (lihat URL cek status (cron) di bawah). Tanpa cron, pesanan yang callback-nya tidak sampai tetap belum lunas, dan pesanan yang tidak dibayar tidak pernah dibatalkan.',
    'The status check cron last ran at %s, more than an hour ago. Check the cron job of your server.' => 'Cron cek status terakhir berjalan pada %s, lebih dari satu jam lalu. Periksa cron di server Anda.',
    'Callback %s at %s carried merchant code %s, but this shop learnt merchant code %s. The payment was still applied, because the signature was valid. Check that this shop and the CoolPay account in the keys belong together; if you changed account, save the new keys again.' => 'Callback %s pada %s membawa kode merchant %s, padahal toko ini mencatat kode merchant %s. Pembayaran tetap diproses karena tanda tangannya sah. Pastikan toko ini dan akun CoolPay pemilik kunci memang sama. Bila Anda pindah akun, simpan ulang kunci yang baru.',
    'The payment for this order could not be prepared. Please contact the store.' => 'Pembayaran untuk pesanan ini belum bisa disiapkan. Silakan hubungi toko.',
    'Payment methods' => 'Metode pembayaran',
    'Press "Test connection" to load the methods of your account. Without a choice, every active method is offered.' => 'Tekan Tes koneksi untuk memuat metode di akun Anda. Tanpa pilihan, semua metode yang aktif ditawarkan.',
    'Leave all unticked to offer every method that is active in your account.' => 'Biarkan semua tidak dicentang untuk menawarkan semua metode yang aktif di akun Anda.',
    'Payment time limit (seconds)' => 'Batas waktu pembayaran (detik)',
    'How long the customer can pay. Default %d (24 hours), minimum %d (1 hour).' => 'Lama waktu pelanggan untuk membayar. Bawaan %d (24 jam), paling sedikit %d (1 jam).',
    'Order number prefix' => 'Awalan nomor pesanan',
    'Sent to CoolPay before the order ID, for example PS-12. Must not end with a digit. One CoolPay account serves one shop: a second shop or a staging copy of this shop needs its own CoolPay account, or at least its own prefix.' => 'Dikirim ke CoolPay di depan ID pesanan, misalnya PS-12. Tidak boleh diakhiri angka. Satu akun CoolPay untuk satu toko: toko kedua atau salinan staging toko ini perlu akun CoolPay sendiri, atau paling tidak awalan sendiri.',
    'Debug log' => 'Log debug',
    'Yes' => 'Ya',
    'No' => 'Tidak',
    'Writes every CoolPay step to Advanced Parameters > Logs. Keys and secrets are always hidden.' => 'Mencatat setiap langkah CoolPay di Parameter Lanjutan > Log. Kunci dan rahasia selalu disembunyikan.',
    'Callback URL' => 'URL callback',
    'Enter this URL in the CoolPay Dashboard, Integration menu, Callback URL. CoolPay sends payment results there.' => 'Isi URL ini di Dashboard CoolPay, menu Integrasi, URL callback. CoolPay mengirim hasil pembayaran ke sana.',
    'Status check URL (cron)' => 'URL cek status (cron)',
    'Required. Call this URL every 5 minutes from a cron job of your server. It checks orders that still await payment until 48 hours after their last payment session ended: it applies payments whose callback did not arrive, and cancels orders whose payment time has ended. Orders whose payment never started are cancelled once they are 48 hours old.' => 'Wajib. Panggil URL ini tiap 5 menit dari cron di server Anda. URL ini memeriksa pesanan yang masih menunggu pembayaran sampai 48 jam setelah sesi pembayaran terakhirnya berakhir: mencatat pembayaran yang callback-nya tidak sampai, dan membatalkan pesanan yang waktu pembayarannya sudah habis. Pesanan yang pembayarannya tidak pernah dimulai dibatalkan setelah berumur 48 jam.',
    'Save' => 'Simpan',
    'Test connection' => 'Tes koneksi',
];

$files = array_merge(
    [$root . '/coolpay.php'],
    glob($root . '/controllers/front/*.php') ?: [],
    glob($root . '/views/templates/*/*.tpl') ?: []
);

$entries = [];
$missing = [];
foreach ($files as $file) {
    if (basename($file) === 'index.php') {
        continue;
    }
    $source = (string) file_get_contents($file);
    $base = basename($file, substr($file, -4) === '.tpl' ? '.tpl' : '.php');
    $found = [];
    if (substr($file, -4) === '.tpl') {
        preg_match_all("/\\{l s='((?:[^'\\\\]|\\\\.)*)' mod='coolpay'/", $source, $m);
        foreach ($m[1] as $string) {
            $found[] = [stripslashes($string), $base];
        }
    } else {
        preg_match_all("/->l\\('((?:[^'\\\\]|\\\\.)*)'(?:,\\s*'([a-z_]+)')?\\)/", $source, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $found[] = [stripslashes($match[1]), isset($match[2]) && $match[2] !== '' ? $match[2] : 'coolpay'];
        }
    }
    foreach ($found as [$string, $specific]) {
        if (!isset($id[$string])) {
            $missing[$string] = true;
            continue;
        }
        $key = '<{coolpay}prestashop>' . strtolower($specific) . '_' . md5($string);
        $entries[$key] = $id[$string];
    }
}

if ($missing !== []) {
    fwrite(STDERR, "Missing Indonesian translations:\n - " . implode("\n - ", array_keys($missing)) . "\n");
    exit(1);
}

ksort($entries);
$out = "<?php\n/**\n * CoolPay for PrestaShop: Indonesian translations. Generated by bin/translations.php.\n *\n"
    . " * @author    PT Hobicode Teknologi Indonesia\n * @copyright 2026 PT Hobicode Teknologi Indonesia\n * @license   MIT\n */\n\n"
    . "global \$_MODULE;\n\$_MODULE = [];\n";
foreach ($entries as $key => $value) {
    $out .= '$_MODULE[' . var_export($key, true) . '] = ' . var_export($value, true) . ";\n";
}
file_put_contents($root . '/translations/id.php', $out);
printf("translations/id.php: %d strings\n", count($entries));
