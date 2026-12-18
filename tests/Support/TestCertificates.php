<?php

namespace Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A throw-away certificate authority for the socket tests of the adapter (milestone 30, P0-T18), generated at test
 * time with the openssl functions of PHP into a temporary directory; no private key is ever committed. The server
 * certificate is for mail.example.test, 127.0.0.1 and ::1, the second one for other.example.test.
 */
final class TestCertificates
{
    /**
     * Creates the authority and both server certificates in $dir.
     *
     * @return array{ca: string, mail: string, other: string} paths of the CA certificate and of both server PEM files
     *                                                        (certificate and key)
     */
    public static function create(string $dir): array
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $config = $dir.'/openssl.cnf';
        file_put_contents($config, implode("\n", [
            '[ req ]', 'distinguished_name = dn', '[ dn ]',
            '[ v3_ca ]', 'basicConstraints = critical,CA:TRUE', 'keyUsage = critical,keyCertSign,cRLSign', 'subjectKeyIdentifier = hash',
            '[ v3_mail ]', 'basicConstraints = CA:FALSE', 'keyUsage = critical,digitalSignature,keyEncipherment', 'extendedKeyUsage = serverAuth', 'subjectAltName = DNS:mail.example.test,IP:127.0.0.1,IP:::1',
            '[ v3_other ]', 'basicConstraints = CA:FALSE', 'keyUsage = critical,digitalSignature,keyEncipherment', 'extendedKeyUsage = serverAuth', 'subjectAltName = DNS:other.example.test',
            '',
        ]));

        $options = ['config' => $config, 'digest_alg' => 'sha256'];
        $caKey = self::key();
        $caRequest = openssl_csr_new(['commonName' => 'Contexico Test CA'], $caKey, $options);
        $ca = $caRequest === false || $caRequest === true ? false : openssl_csr_sign($caRequest, null, $caKey, 2, $options + ['x509_extensions' => 'v3_ca'], 1);
        if ($ca === false || ! openssl_x509_export_to_file($ca, $dir.'/ca.crt')) {
            throw new RuntimeException('The test CA could not be created.');
        }

        $paths = ['ca' => $dir.'/ca.crt'];
        foreach (['mail' => 2, 'other' => 3] as $name => $serial) {
            $key = self::key();
            $request = openssl_csr_new(['commonName' => $name.'.example.test'], $key, $options);
            $certificate = $request === false || $request === true ? false : openssl_csr_sign($request, $ca, $caKey, 2, $options + ['x509_extensions' => 'v3_'.$name], $serial);
            if ($certificate === false || ! openssl_x509_export($certificate, $pem) || ! openssl_pkey_export($key, $keyPem)) {
                throw new RuntimeException("The test certificate $name could not be created.");
            }
            file_put_contents($dir.'/'.$name.'.pem', $pem.$keyPem);
            $paths[$name] = $dir.'/'.$name.'.pem';
        }

        do {
            $message = openssl_error_string();
        } while ($message !== false);

        return $paths;
    }

    /**
     * A new EC key (P-256): quick to generate and accepted with TLS 1.1 at security level 0.
     */
    private static function key(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('A test key could not be created.');
        }

        return $key;
    }
}
