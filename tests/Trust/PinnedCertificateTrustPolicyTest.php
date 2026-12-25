<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Test\Trust;

use Beste\Clock\FrozenClock;
use DateTimeImmutable;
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
        ], FrozenClock::at(new DateTimeImmutable('@' . ($details['validFrom_time_t'] + 1))));

        $this->assertTrue($policy->isTrusted($certificate));
    }


    public function testDoesNotTrustExpiredCertificateAtInjectedTime(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $details = $certificate->getCertificateDetails();
        $this->assertIsInt($details['validTo_time_t']);
        $policy = new PinnedCertificateTrustPolicy(
            [$certificate->getRawThumbprint(C::DIGEST_SHA256)],
            FrozenClock::at(new DateTimeImmutable('@' . ($details['validTo_time_t'] + 1))),
        );

        $this->assertFalse($policy->isTrusted($certificate));
    }


    public function testDoesNotTrustUnpinnedCertificate(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $policy = new PinnedCertificateTrustPolicy([
            str_repeat('0', 64),
        ], FrozenClock::fromUTC());

        $this->assertFalse($policy->isTrusted($certificate));
    }


    public function testFingerprintMatchingIsCaseInsensitive(): void
    {
        $certificate = PEMCertificatesMock::getCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE);
        $policy = new PinnedCertificateTrustPolicy([
            strtoupper($certificate->getRawThumbprint(C::DIGEST_SHA256)),
        ], FrozenClock::fromUTC());

        $this->assertTrue($policy->isTrusted($certificate));
    }


    public function testRejectsMalformedFingerprint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PinnedCertificateTrustPolicy(['not-a-fingerprint'], FrozenClock::fromUTC());
    }


    public function testRejectsNonStringFingerprint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PinnedCertificateTrustPolicy([123], FrozenClock::fromUTC());
    }


    public function testRejectsDuplicateFingerprintIgnoringCase(): void
    {
        $fingerprint = str_repeat('a', 64);

        $this->expectException(InvalidArgumentException::class);
        new PinnedCertificateTrustPolicy([
            $fingerprint,
            strtoupper($fingerprint),
        ], FrozenClock::fromUTC());
    }
}
