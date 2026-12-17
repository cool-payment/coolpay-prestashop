<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

/**
 * Sends the whole JSON answer before slower work (e-mails) runs: CoolPay drops a callback delivery after 10 seconds
 * and holds the merchant's later callbacks while it retries.
 */
final class EarlyResponse
{
    /**
     * @return bool true when the server confirmed that the client connection is finished
     */
    public static function send(int $status, string $body): bool
    {
        ignore_user_abort(true);
        while (ob_get_level() > 0 && @ob_end_clean()) {
            // Drop any output buffered so far: the answer below is the whole response.
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (function_exists('fastcgi_finish_request')) {
            echo $body;

            return fastcgi_finish_request();
        }
        if (function_exists('litespeed_finish_request')) {
            echo $body;
            litespeed_finish_request();

            return true;
        }
        // Other servers (Apache with mod_php, the PHP built-in server): a complete answer with its length and a
        // closed connection lets the client go now. A proxy that buffers until the script ends still waits, which is
        // the same as sending the e-mails before answering.
        if (!headers_sent() && !filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN)) {
            header('Content-Length: ' . strlen($body));
            header('Connection: close');
        }
        echo $body;
        flush();

        return false;
    }
}
