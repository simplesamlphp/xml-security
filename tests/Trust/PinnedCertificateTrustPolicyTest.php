<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Test\Trust;

use PHPUnit\Framework\TestCase;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\TestUtils\PEMCertificatesMock;
use SimpleSAML\XMLSecurity\Trust\PinnedCertificateTrustPolicy;

/**
 * Tests for PinnedCertificateTrustPolicy.
 *
 * @package simplesamlphp/xml-security
 */
final class PinnedCertificateTrustPolicyTest extends TestCase
{
    public function testTrustsPinnedCurrentlyValidCertificate(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $details = $certificate->getCertificateDetails();
        $this->assertIsInt($details['validFrom_time_t']);
        $policy = new PinnedCertificateTrustPolicy([
            $certificate->getRawThumbprint(C::DIGEST_SHA256),
        ], static fn (): int => $details['validFrom_time_t'] + 1);

        $this->assertTrue($policy->isTrusted($certificate));
    }


    public function testDoesNotTrustExpiredCertificateAtInjectedTime(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $details = $certificate->getCertificateDetails();
        $this->assertIsInt($details['validTo_time_t']);
        $policy = new PinnedCertificateTrustPolicy(
            [$certificate->getRawThumbprint(C::DIGEST_SHA256)],
            static fn (): int => $details['validTo_time_t'] + 1,
        );

        $this->assertFalse($policy->isTrusted($certificate));
    }


    public function testDoesNotTrustUnpinnedCertificate(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $policy = new PinnedCertificateTrustPolicy([
            str_repeat('0', 64),
        ]);

        $this->assertFalse($policy->isTrusted($certificate));
    }


    public function testFingerprintMatchingIsCaseInsensitive(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $policy = new PinnedCertificateTrustPolicy([
            strtoupper($certificate->getRawThumbprint(C::DIGEST_SHA256)),
        ]);

        $this->assertTrue($policy->isTrusted($certificate));
    }


    public function testRejectsMalformedFingerprint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PinnedCertificateTrustPolicy(['not-a-fingerprint']);
    }


    public function testRejectsNonStringFingerprint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PinnedCertificateTrustPolicy([123]);
    }


    public function testRejectsDuplicateFingerprintIgnoringCase(): void
    {
        $fingerprint = str_repeat('a', 64);

        $this->expectException(InvalidArgumentException::class);
        new PinnedCertificateTrustPolicy([
            $fingerprint,
            strtoupper($fingerprint),
        ]);
    }
}
