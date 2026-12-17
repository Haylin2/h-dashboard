<?php

namespace App\Support\Ops;

use OpenSSLCertificate;
use RuntimeException;

/**
 * Reads the TLS certificate served by the configured host and returns the
 * number of days until it expires (issue #2333).
 *
 * Only called when `monitoring.certificate.enabled` is true (false by default,
 * so offline deployments make no outbound connection). Verification failures
 * and connection errors are reported as alerts by `ops:check`, never thrown
 * past the command.
 */
class CertificateProbe
{
    /**
     * @throws RuntimeException when the certificate cannot be fetched or parsed
     */
    public function daysRemaining(string $host, int $port): float
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            sprintf('ssl://%s:%d', $host, $port),
            $errno,
            $errstr,
            5,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            throw new RuntimeException($errstr !== '' ? $errstr : sprintf('certificate probe failed (errno %d)', $errno));
        }

        try {
            $params = stream_context_get_params($socket);
            $certificate = $params['options']['ssl']['peer_certificate'] ?? null;

            if (! $certificate instanceof OpenSSLCertificate && ! is_string($certificate)) {
                throw new RuntimeException('peer certificate not captured');
            }

            $parsed = openssl_x509_parse($certificate);
            $expiresAt = is_array($parsed) ? ($parsed['validTo_time_t'] ?? null) : null;

            if (! is_numeric($expiresAt)) {
                throw new RuntimeException('certificate expiry could not be parsed');
            }

            return ((int) $expiresAt - now()->timestamp) / 86400;
        } finally {
            fclose($socket);
        }
    }
}
