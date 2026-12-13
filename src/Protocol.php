<?php

declare(strict_types=1);

namespace LaravelLsp;

final class Protocol
{
    /**
     * Reads one Content-Length framed JSON-RPC message.
     *
     * @param resource $in
     */
    public static function read($in): ?array
    {
        $length = null;
        while (($line = fgets($in)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                break;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'content-length') {
                $length = (int) trim($parts[1]);
            }
        }
        if ($length === null) {
            return null;
        }
        $body = '';
        while (strlen($body) < $length) {
            $chunk = fread($in, $length - strlen($body));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $body .= $chunk;
        }
        $message = json_decode($body, true);

        return is_array($message) ? $message : null;
    }

    /**
     * @param resource $out
     */
    public static function write($out, array $message): void
    {
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        fwrite($out, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($out);
    }
}
