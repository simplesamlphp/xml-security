<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Trust;

use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Key\X509Certificate;

use function preg_match;
use function strtolower;
use function time;

/**
 * Trust certificates by SHA-256 fingerprint, subject to their validity period.
 *
 * @package SimpleSAML\XMLSecurity\Trust
 */
final class PinnedCertificateTrustPolicy implements CertificateTrustPolicy
{
    /** @var array<string, true> */
    private readonly array $trustedFingerprints;

    /** @var \Closure(): int */
    private readonly \Closure $clock;


    /**
     * @param array<array-key, mixed> $sha256Fingerprints Trusted SHA-256 fingerprints, encoded as 64 hex characters.
     * @param \Closure(): int|null $clock Returns the current time as a Unix timestamp.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\InvalidArgumentException If a fingerprint is malformed or duplicated.
     */
    public function __construct(array $sha256Fingerprints, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();

        $trustedFingerprints = [];
        foreach ($sha256Fingerprints as $fingerprint) {
            if (!is_string($fingerprint) || preg_match('/^[0-9a-fA-F]{64}$/', $fingerprint) !== 1) {
                throw new InvalidArgumentException('Expected a SHA-256 certificate fingerprint as 64 hex characters.');
            }

            $fingerprint = strtolower($fingerprint);
            if (isset($trustedFingerprints[$fingerprint])) {
                throw new InvalidArgumentException('Duplicate SHA-256 certificate fingerprint.');
            }

            $trustedFingerprints[$fingerprint] = true;
        }

        $this->trustedFingerprints = $trustedFingerprints;
    }


    public function isTrusted(X509Certificate $certificate): bool
    {
        if (!$certificate->isValidAt(($this->clock)())) {
            return false;
        }

        $fingerprint = strtolower($certificate->getRawThumbprint(C::DIGEST_SHA256));
        return isset($this->trustedFingerprints[$fingerprint]);
    }
}
