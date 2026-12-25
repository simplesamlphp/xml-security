<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Key;

use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Exception\OpenSSLException;

use function openssl_pkey_get_details;
use function openssl_pkey_get_private;
use function openssl_pkey_get_public;
use function strtolower;

/**
 * Extract a stable algorithm identifier from an asymmetric key.
 *
 * Used to enforce that a PQC (or other) signature URI matches the key material.
 */
final class KeyIdentifier
{
    /**
     * Map of OpenSSL-reported names / bits → XML Signature algorithm URIs.
     * Extend as OpenSSL PHP exposes more detail for ML-DSA / SLH-DSA.
     */
    private const array PQC_NAME_MAP = [
        // ML-DSA (Dilithium)
        'ml-dsa-44'   => C::SIG_ML_DSA_44,
        'mldsa44'     => C::SIG_ML_DSA_44,
        'dilithium2'  => C::SIG_ML_DSA_44,
        'ml-dsa-65'   => C::SIG_ML_DSA_65,
        'mldsa65'     => C::SIG_ML_DSA_65,
        'dilithium3'  => C::SIG_ML_DSA_65,
        'ml-dsa-87'   => C::SIG_ML_DSA_87,
        'mldsa87'     => C::SIG_ML_DSA_87,
        'dilithium5'  => C::SIG_ML_DSA_87,

        // SLH-DSA (SPHINCS+)
        'slh-dsa-sha2-128s'  => C::SIG_SLH_DSA_SHA2_128S,
        'slh-dsa-sha2-128f'  => C::SIG_SLH_DSA_SHA2_128F,
        'slh-dsa-sha2-192s'  => C::SIG_SLH_DSA_SHA2_192S,
        'slh-dsa-sha2-192f'  => C::SIG_SLH_DSA_SHA2_192F,
        'slh-dsa-sha2-256s'  => C::SIG_SLH_DSA_SHA2_256S,
        'slh-dsa-sha2-256f'  => C::SIG_SLH_DSA_SHA2_256F,
        'slh-dsa-shake-128s' => C::SIG_SLH_DSA_SHAKE_128S,
        'slh-dsa-shake-128f' => C::SIG_SLH_DSA_SHAKE_128F,
        'slh-dsa-shake-192s' => C::SIG_SLH_DSA_SHAKE_192S,
        'slh-dsa-shake-192f' => C::SIG_SLH_DSA_SHAKE_192F,
        'slh-dsa-shake-256s' => C::SIG_SLH_DSA_SHAKE_256S,
        'slh-dsa-shake-256f' => C::SIG_SLH_DSA_SHAKE_256F,
    ];


    /**
     * Return the XML Signature algorithm URI that matches this key, or null if unknown.
     */
    public static function identify(AsymmetricKey $key): ?string
    {
        $material = $key->getMaterial();
        $res = $key instanceof PrivateKey
            ? openssl_pkey_get_private($material)
            : openssl_pkey_get_public($material);

        if ($res === false) {
            throw new OpenSSLException('Unable to load key for identification');
        }

        $details = openssl_pkey_get_details($res);
        if ($details === false) {
            throw new OpenSSLException('Unable to retrieve key details');
        }

        // Prefer an explicit "name" / "algorithm" field when OpenSSL provides one
        foreach (['name', 'algorithm', 'type_name'] as $field) {
            if (!empty($details[$field]) && is_string($details[$field])) {
                $normalized = strtolower($details[$field]);
                if (isset(self::PQC_NAME_MAP[$normalized])) {
                    return self::PQC_NAME_MAP[$normalized];
                }
            }
        }

        // Fallback: look inside nested arrays OpenSSL sometimes returns
        foreach ($details as $value) {
            if (is_array($value) && isset($value['name']) && is_string($value['name'])) {
                $normalized = strtolower($value['name']);
                if (isset(self::PQC_NAME_MAP[$normalized])) {
                    return self::PQC_NAME_MAP[$normalized];
                }
            }
        }

        // Last-resort heuristic for early OpenSSL builds that only expose bits
        if (isset($details['bits'])) {
            $bits = (int) $details['bits'];
            // Rough mapping used by some early implementations; refine as details stabilize
            return match (true) {
                $bits <= 1500 => C::SIG_ML_DSA_44,
                $bits <= 2500 => C::SIG_ML_DSA_65,
                $bits <= 3500 => C::SIG_ML_DSA_87,
                default => null,
            };
        }

        return null;
    }


    /**
     * Assert that the key matches the expected algorithm URI.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\InvalidArgumentException
     */
    public static function assertMatches(AsymmetricKey $key, string $expectedAlgId): void
    {
        $actual = self::identify($key);

        if ($actual === null) {
            // Key type not recognized as any supported PQC algorithm
            throw new InvalidArgumentException(sprintf(
                'Key does not appear to be a supported ML-DSA/SLH-DSA key (expected %s).',
                $expectedAlgId,
            ));
        }

        if ($actual !== $expectedAlgId) {
            throw new InvalidArgumentException(sprintf(
                'Key algorithm/parameter set mismatch: key is %s but algorithm URI is %s.',
                $actual,
                $expectedAlgId,
            ));
        }
    }
}
