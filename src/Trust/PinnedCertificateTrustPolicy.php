<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Trust;

use Psr\Clock\ClockInterface;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Key\X509Certificate;

use function preg_match;
use function strtolower;

/**
 * Trust certificates by SHA-256 fingerprint, subject to their validity period.
 *
 * @package SimpleSAML\XMLSecurity\Trust
 */
final class PinnedCertificateTrustPolicy implements CertificateTrustPolicy
{
    /** @var array<string, true> */
    private readonly array $trustedFingerprints;

    private readonly ClockInterface $clock;


    /**
     * @param array<array-key, mixed> $sha256Fingerprints Trusted SHA-256 fingerprints, encoded as 64 hex characters.
     * @param \Psr\Clock\ClockInterface $clock Clock used to check certificate validity.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\InvalidArgumentException If a fingerprint is malformed or duplicated.
     */
    public function __construct(
        array $sha256Fingerprints,
        ClockInterface $clock,
    ) {
        $this->clock = $clock;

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
        $now = $this->clock->now()->getTimestamp();
        if (!$certificate->isValidAt($now)) {
            return false;
        }

        $fingerprint = strtolower($certificate->getRawThumbprint(C::DIGEST_SHA256));
        return isset($this->trustedFingerprints[$fingerprint]);
    }
}
