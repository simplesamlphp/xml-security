<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Test\XML;

use Beste\Clock\FrozenClock;
use DateTimeImmutable;
use Dom;
use PHPUnit\Framework\TestCase;
use SimpleSAML\XML\DOMDocumentFactory;
use SimpleSAML\XMLSchema\Type\Base64BinaryValue;
use SimpleSAML\XMLSecurity\Alg\Signature\SignatureAlgorithmFactory;
use SimpleSAML\XMLSecurity\Alg\Signature\SignatureAlgorithmInterface;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\CryptoEncoding\PEM;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Exception\RuntimeException;
use SimpleSAML\XMLSecurity\Exception\SignatureVerificationFailedException;
use SimpleSAML\XMLSecurity\Key\PublicKey;
use SimpleSAML\XMLSecurity\Key\X509Certificate;
use SimpleSAML\XMLSecurity\Test\XML\CustomSignable;
use SimpleSAML\XMLSecurity\TestUtils\PEMCertificatesMock;
use SimpleSAML\XMLSecurity\Trust\PinnedCertificateTrustPolicy;
use SimpleSAML\XMLSecurity\Utils\XPath;
use SimpleSAML\XMLSecurity\XML\ds\KeyInfo;
use SimpleSAML\XMLSecurity\XML\ds\Signature;
use SimpleSAML\XMLSecurity\XML\ds\SignedInfo;
use SimpleSAML\XMLSecurity\XML\ds\X509Certificate as X509;
use SimpleSAML\XMLSecurity\XML\ds\X509Data;

use function array_keys;
use function base64_encode;
use function chunk_split;
use function dirname;
use function in_array;
use function strval;
use function trim;

/**
 * Class \SimpleSAML\XMLSecurity\Test\XML\SignedElementTest
 *
 * @package simplesamlphp/xml-security
 */
final class SignedElementTest extends TestCase
{
    /** @var \SimpleSAML\XMLSecurity\CryptoEncoding\PEM */
    private PEM $certificate;

    /** @var \SimpleSAML\XMLSecurity\CryptoEncoding\PEM */
    private PEM $ecdsa_certificate;

    /** @var \SimpleSAML\XMLSecurity\CryptoEncoding\PEM */
    private PEM $wrong_certificate;

    private Dom\Element $signedDocumentWithComments;

    private Dom\Element $signedDocument;

    private Dom\Element $tamperedDocument;


    /**
     */
    public function setUp(): void
    {
        $this->signedDocumentWithComments = DOMDocumentFactory::fromFile(
            dirname(__FILE__, 2) . '/resources/xml/custom_CustomSignableSignedWithComments.xml',
        )->documentElement;

        $this->signedDocument = DOMDocumentFactory::fromFile(
            dirname(__FILE__, 2) . '/resources/xml/custom_CustomSignableSigned.xml',
        )->documentElement;

        $this->tamperedDocument = DOMDocumentFactory::fromFile(
            dirname(__FILE__, 2) . '/resources/xml/custom_CustomSignableSignedTampered.xml',
        )->documentElement;

        $this->certificate = PEM::fromString(
            PEMCertificatesMock::getPlainCertificate(PEMCertificatesMock::SELFSIGNED_CERTIFICATE),
        );

        $this->ecdsa_certificate = PEM::fromString(
            PEMCertificatesMock::getPlainCertificate(PEMCertificatesMock::ECDSA_CERTIFICATE),
        );

        $this->wrong_certificate = PEM::fromString(
            PEMCertificatesMock::getPlainCertificate(PEMCertificatesMock::OTHER_CERTIFICATE),
        );
    }


    /**
     * Test creating a signed object from its XML representation.
     */
    public function testUnmarshalling(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);

        $expectedXml = $this->signedDocument;
        $actualXml = $customSigned->toXML();

        $this->assertXmlStringEqualsXmlString(
            $expectedXml->C14N(),
            $actualXml->C14N(),
        );
    }


    /**
     * Test the verification of a signature with a given key.
     */
    public function testSuccessfulVerifyingWithGivenKey(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);

        $this->assertTrue($customSigned->isSigned());
        $signature = $customSigned->getSignature();
        $this->assertInstanceOf(Signature::class, $signature);
        $sigAlg = $signature->getSignedInfo()->getSignatureMethod()->getAlgorithm();
        $this->assertEquals(C::SIG_RSA_SHA256, $sigAlg);
        $factory = new SignatureAlgorithmFactory();
        $certificate = new X509Certificate($this->certificate);
        $verifier = $factory->getAlgorithm($sigAlg->getValue(), $certificate->getPublicKey());

        $verified = $customSigned->verify($verifier);
        $this->assertInstanceOf(CustomSignable::class, $verified);
        $this->assertFalse($verified->isSigned());
        $this->assertEquals(
            '<ssp:CustomSignable xmlns:ssp="urn:x-simplesamlphp:namespace"><ssp:Chunk>Some' .
            '</ssp:Chunk></ssp:CustomSignable>',
            strval($verified),
        );
        $this->assertEquals($certificate->getPublicKey(), $verified->getVerifyingKey());
    }


    /**
     * Test that an expired certificate supplied as the verifier key is rejected.
     */
    public function testVerifyingWithExpiredCertificateKeyFails(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);
        $now = new DateTimeImmutable('2025-01-01T00:00:00+00:00');
        $verifier = $this->createVerifierWithCertificateValidityOverrides([
            'validTo_time_t' => $now->getTimestamp() - 1,
        ]);

        $this->expectException(SignatureVerificationFailedException::class);
        $this->expectExceptionMessage('Certificate is not currently valid.');
        (void)$customSigned->verify($verifier, null, FrozenClock::at($now));
    }


    /**
     * Test that a certificate supplied as the verifier key is rejected before its validity period.
     */
    public function testVerifyingWithNotYetValidCertificateKeyFails(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);
        $now = new DateTimeImmutable('2025-01-01T00:00:00+00:00');
        $verifier = $this->createVerifierWithCertificateValidityOverrides([
            'validFrom_time_t' => $now->getTimestamp() + 60,
        ]);

        $this->expectException(SignatureVerificationFailedException::class);
        $this->expectExceptionMessage('Certificate is not currently valid.');
        (void)$customSigned->verify($verifier, null, FrozenClock::at($now));
    }


    /**
     * Test that a clock is required when the explicit verifier key is a certificate.
     */
    public function testVerifyingWithCertificateKeyRequiresClock(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);
        $verifier = $this->createVerifierWithCertificateValidityOverrides([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A clock must be supplied when verifying with an X.509 certificate key.');
        (void)$customSigned->verify($verifier);
    }


    public function testVerifyingWithValidCertificateKeyAndClock(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);
        $certificate = new X509Certificate($this->certificate);
        $publicKeyVerifier = (new SignatureAlgorithmFactory())->getAlgorithm(
            C::SIG_RSA_SHA256,
            $certificate->getPublicKey(),
        );
        $verifier = $this->createMock(SignatureAlgorithmInterface::class);
        $verifier->method('getAlgorithmId')->willReturn(C::SIG_RSA_SHA256);
        $verifier->method('getKey')->willReturn($certificate);
        $verifier->expects($this->once())->method('verify')->willReturnCallback($publicKeyVerifier->verify(...));

        $verified = $customSigned->verify(
            $verifier,
            null,
            FrozenClock::at(new DateTimeImmutable('2025-01-01T00:00:00+00:00')),
        );

        $this->assertInstanceOf(CustomSignable::class, $verified);
        $this->assertSame($certificate, $verified->getVerifyingKey());
    }


    /**
     * Test that valid signatures containing multiple references are verified.
     */
    public function testSuccessfulVerifyingMultipleReferences(): void
    {
        $customSigned = $this->createSignedElementWithMultipleReferences();
        $certificate = new X509Certificate($this->certificate);
        $verifier = (new SignatureAlgorithmFactory())->getAlgorithm(
            C::SIG_RSA_SHA256,
            $certificate->getPublicKey(),
        );

        $verified = $customSigned->verify($verifier);

        $this->assertInstanceOf(CustomSignable::class, $verified);
        $this->assertFalse($verified->isSigned());
    }


    /**
     * Test that every reference digest is checked, not only the final reference.
     */
    public function testVerifyingMultipleReferencesFailsIfAnyDigestIsInvalid(): void
    {
        $certificate = new X509Certificate($this->certificate);
        $verifier = (new SignatureAlgorithmFactory())->getAlgorithm(
            C::SIG_RSA_SHA256,
            $certificate->getPublicKey(),
        );

        foreach ([0, 1] as $invalidReferenceIndex) {
            $customSigned = $this->createSignedElementWithMultipleReferences($invalidReferenceIndex);

            try {
                (void)$customSigned->verify($verifier);
                $this->fail(
                    'Reference ' . $invalidReferenceIndex . ' had an invalid digest but verification succeeded.',
                );
            } catch (SignatureVerificationFailedException) {
                // Every reference digest must be validated.
            }
        }
    }


    /**
     * Test the verification of a signature with the wrong key first, and the right one second.
     * See Github issue #51
     */
    public function testSuccessfulVerifyingWithWrongKeyFirstRightOneSecond(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);

        $this->assertTrue($customSigned->isSigned());
        $signature = $customSigned->getSignature();
        $this->assertInstanceOf(Signature::class, $signature);
        $sigAlg = $signature->getSignedInfo()->getSignatureMethod()->getAlgorithm();
        $this->assertEquals(C::SIG_RSA_SHA256, $sigAlg);

        $verified = null;
        foreach ([$this->wrong_certificate, $this->certificate] as $i => $key) {
            $factory = new SignatureAlgorithmFactory();
            $certificate = new X509Certificate($key);
            $verifier = $factory->getAlgorithm($sigAlg->getValue(), $certificate->getPublicKey());

            try {
                $verified = $customSigned->verify($verifier);
                break 1;
            } catch (SignatureVerificationFailedException $e) {
                continue;
            }
        }

        $this->assertInstanceOf(CustomSignable::class, $verified);
        $this->assertFalse($verified->isSigned());
        $this->assertEquals(
            '<ssp:CustomSignable xmlns:ssp="urn:x-simplesamlphp:namespace"><ssp:Chunk>Some' .
            '</ssp:Chunk></ssp:CustomSignable>',
            strval($verified),
        );
        $this->assertEquals($certificate->getPublicKey(), $verified->getVerifyingKey());
    }


    /**
     * Test the verification of a signature without passing a key, just what's in KeyInfo
     */
    public function testSuccessfulVerifyingWithoutKey(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);

        $this->assertTrue($customSigned->isSigned());
        $signature = $customSigned->getSignature();
        $this->assertInstanceOf(Signature::class, $signature);
        $sigAlg = $signature->getSignedInfo()->getSignatureMethod()->getAlgorithm();
        $this->assertEquals(C::SIG_RSA_SHA256, $sigAlg);
        $certificate = new X509Certificate($this->certificate);

        $trustPolicy = new PinnedCertificateTrustPolicy([
            $certificate->getRawThumbprint(C::DIGEST_SHA256),
        ], FrozenClock::at(new DateTimeImmutable('2025-01-01T00:00:00+00:00')));
        $verified = $customSigned->verify(null, $trustPolicy);
        $this->assertInstanceOf(CustomSignable::class, $verified);
        $this->assertFalse($verified->isSigned());
        $this->assertEquals(
            '<ssp:CustomSignable xmlns:ssp="urn:x-simplesamlphp:namespace"><ssp:Chunk>Some' .
            '</ssp:Chunk></ssp:CustomSignable>',
            strval($verified),
        );
        $validatingKey = $verified->getVerifyingKey();
        $this->assertInstanceOf(PublicKey::class, $validatingKey);
        $this->assertEquals($certificate->getPublicKey(), $validatingKey);
    }


    /**
     * Test that embedded certificates are not accepted as trusted without a caller-provided policy.
     */
    public function testEmbeddedCertificateRequiresTrustPolicy(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Embedded certificate verification requires an explicit trust policy.');

        (void)$customSigned->verify();
    }


    /**
     * Test that a pinned but unrelated certificate does not trust the embedded certificate.
     */
    public function testVerifyingWithUntrustedEmbeddedCertificateFails(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocument);
        $untrustedCertificate = new X509Certificate($this->wrong_certificate);
        $trustPolicy = new PinnedCertificateTrustPolicy([
            $untrustedCertificate->getRawThumbprint(C::DIGEST_SHA256),
        ], FrozenClock::fromUTC());

        $this->expectException(SignatureVerificationFailedException::class);
        (void)$customSigned->verify(null, $trustPolicy);
    }


    /**
     * Test that verifying a tampered signature, without giving a key for verification, fails as expected.
     */
    public function testVerifyingTamperedSignatureWithoutKeyFails(): void
    {
        $customSigned = CustomSignable::fromXML($this->tamperedDocument);

        $this->assertTrue($customSigned->isSigned());
        $signature = $customSigned->getSignature();
        $this->assertInstanceOf(Signature::class, $signature);
        $sigAlg = $signature->getSignedInfo()->getSignatureMethod()->getAlgorithm();
        $this->assertEquals(C::SIG_RSA_SHA256, $sigAlg->getValue());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to verify signature.');

        // Value cannot be ignored due to NoDiscard-attribute
        $certificate = new X509Certificate($this->certificate);
        $trustPolicy = new PinnedCertificateTrustPolicy([
            $certificate->getRawThumbprint(C::DIGEST_SHA256),
        ], FrozenClock::fromUTC());
        $verified = $customSigned->verify(null, $trustPolicy);
    }


    /**
     * Test that verifying a tampered signature with a given key fails as expected.
     */
    public function testVerifyingTamperedSignatureWithKeyFails(): void
    {
        $customSigned = CustomSignable::fromXML($this->tamperedDocument);

        $this->assertTrue($customSigned->isSigned());
        $signature = $customSigned->getSignature();
        $this->assertInstanceOf(Signature::class, $signature);
        $sigAlg = $signature->getSignedInfo()->getSignatureMethod()->getAlgorithm()->getValue();
        $this->assertEquals(C::SIG_RSA_SHA256, $sigAlg);
        $factory = new SignatureAlgorithmFactory();
        $certificate = new X509Certificate($this->certificate);
        $verifier = $factory->getAlgorithm($sigAlg, $certificate->getPublicKey());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to verify signature.');

        // Value cannot be ignored due to NoDiscard-attribute
        $verified = $customSigned->verify($verifier);
    }


    /**
     * Test the verification of a signature with a given key, for an element that has comments in it.
     *
     * In this case, canonicalization must remove the comments, and the object resulting the verification must NOT
     * have them.
     */
    public function testSuccessfulVerifyingDocumentWithComments(): void
    {
        $customSigned = CustomSignable::fromXML($this->signedDocumentWithComments);

        $this->assertTrue($customSigned->isSigned());
        $signature = $customSigned->getSignature();
        $this->assertInstanceOf(Signature::class, $signature);
        $sigAlg = $signature->getSignedInfo()->getSignatureMethod()->getAlgorithm()->getValue();
        $this->assertEquals(C::SIG_RSA_SHA256, $sigAlg);
        $factory = new SignatureAlgorithmFactory();
        $certificate = new X509Certificate($this->certificate);
        $verifier = $factory->getAlgorithm($sigAlg, $certificate->getPublicKey());

        /** @var \Dom\XMLDocument $ownerDocument */
        $ownerDocument = $this->signedDocumentWithComments->ownerDocument;

        // verify first that our dumb object normally retains comments
        $representationRoot = $this->signedDocumentWithComments;

        /** @var \Dom\XMLDocument $ownerDocument */
        $ownerDocument = $this->signedDocumentWithComments->ownerDocument;
        $expectedXml = $ownerDocument->saveXml($representationRoot);
        $this->assertNotSame('', $expectedXml);
        /** @var non-empty-string $expectedXml */

        $actualXml = strval($customSigned);
        $this->assertNotSame('', $actualXml);
        /** @var non-empty-string $actualXml */

        $expectedDoc = DOMDocumentFactory::fromString($expectedXml);
        $actualDoc = DOMDocumentFactory::fromString($actualXml);

        $expectedRoot = $expectedDoc->documentElement;
        $this->assertInstanceOf(Dom\Element::class, $expectedRoot);

        $actualRoot = $actualDoc->documentElement;
        $this->assertInstanceOf(Dom\Element::class, $actualRoot);

        $this->assertSame(
            $expectedRoot->C14N(),
            $actualRoot->C14N(),
        );

        // Verify the signature
        $verified = $customSigned->verify($verifier);
        $this->assertInstanceOf(CustomSignable::class, $verified);
        $this->assertFalse($verified->isSigned());
        $this->assertEquals(
            '<ssp:CustomSignable xmlns:ssp="urn:x-simplesamlphp:namespace"><ssp:Chunk><!--comment-->Some' .
            '<!--comment--></ssp:Chunk></ssp:CustomSignable>',
            strval($verified),
        );
        $this->assertEquals($certificate->getPublicKey(), $verified->getVerifyingKey());
    }


    /**
     * Verify an RSA-PSS signature
     */
    public function testSuccessfulVerifyingRsaPssSignature(): void
    {
        // sign using RSAPSS_SHA256
        $customSignable = $this->sign(C::SIG_RSA_PSS_SHA256);
        // No-op to _actually_ sign the element and set the signature-property.
        $customSignable = CustomSignable::fromXML($customSignable->toXML());

        $signature = $customSignable->getSignature();

        $this->assertEquals(
            C::SIG_RSA_PSS_SHA256,
            $signature
                ->getSignedInfo()
                ->getSignatureMethod()
                ->getAlgorithm()
                ->getValue(),
        );

        $certificate = new X509Certificate($this->certificate);

        $factory = new SignatureAlgorithmFactory();
        $verifier = $factory->getAlgorithm(
            C::SIG_RSA_PSS_SHA256,
            $certificate->getPublicKey(),
        );

        $verified = $customSignable->verify($verifier);

        $this->assertInstanceOf(CustomSignable::class, $verified);
    }


    /**
     * Verify an ECDSA signature
     */
    public function testSuccessfulVerifyingEcdsaSignature(): void
    {
        // sign using ECDSA_SHA256
        $customSignable = $this->sign(C::SIG_ECDSA_SHA256);
        // No-op to _actually_ sign the element and set the signature-property.
        $customSignable = CustomSignable::fromXML($customSignable->toXML());

        $signature = $customSignable->getSignature();

        $this->assertEquals(
            C::SIG_ECDSA_SHA256,
            $signature
                ->getSignedInfo()
                ->getSignatureMethod()
                ->getAlgorithm()
                ->getValue(),
        );

        $certificate = new X509Certificate($this->ecdsa_certificate);

        $factory = new SignatureAlgorithmFactory();
        $verifier = $factory->getAlgorithm(
            C::SIG_ECDSA_SHA256,
            $certificate->getPublicKey(),
        );

        $verified = $customSignable->verify($verifier);

        $this->assertInstanceOf(CustomSignable::class, $verified);
    }


    /**
     * Negative: verify a RSA-PSS signature using PKCS#1 v1.5
     */
    public function testPssSignatureCannotBeVerifiedUsingPkcs1(): void
    {
        // sign using RSAPSS_SHA256
        $customSignable = $this->sign(C::SIG_RSA_PSS_SHA256);

        $certificate = new X509Certificate($this->certificate);

        $factory = new SignatureAlgorithmFactory();
        $verifier = $factory->getAlgorithm(
            C::SIG_RSA_SHA256,
            $certificate->getPublicKey(),
        );

        $this->expectException(SignatureVerificationFailedException::class);

        $verified = $customSignable->verify($verifier);
    }


    /**
     * Negative: verify a PKCS#1 v1.5 signature using RSA-PSS
     */
    public function testPkcs1SignatureCannotBeVerifiedUsingPss(): void
    {
        // sign using RSA_SHA256
        $customSignable = $this->sign(C::SIG_RSA_SHA256);
        $certificate = new X509Certificate($this->certificate);

        $factory = new SignatureAlgorithmFactory();
        $verifier = $factory->getAlgorithm(
            C::SIG_RSA_PSS_SHA256,
            $certificate->getPublicKey(),
        );

        $this->expectException(SignatureVerificationFailedException::class);
        $result = $customSignable->verify($verifier);
    }


    /**
     * Helper method to create a signed CustomSignable
     */
    private function sign(string $algorithm): CustomSignable
    {
        $xml = DOMDocumentFactory::fromString(
            '<ssp:CustomSignable xmlns:ssp="urn:x-simplesamlphp:namespace">'
            . '<ssp:Chunk>Some</ssp:Chunk></ssp:CustomSignable>',
        );

        $customSignable = CustomSignable::fromXML($xml->documentElement);

        if (in_array($algorithm, array_keys(C::$ECDSA_DIGESTS))) {
            $private = PEMCertificatesMock::getPrivateKey(
                PEMCertificatesMock::ECDSA_PRIVATE_KEY,
            );
        } else {
            $private = PEMCertificatesMock::getPrivateKey(
                PEMCertificatesMock::SELFSIGNED_PRIVATE_KEY,
            );
        }

        $factory = new SignatureAlgorithmFactory();
        $signer = $factory->getAlgorithm(
            $algorithm,
            $private,
        );

        $keyInfo = new KeyInfo([
            new X509Data([
                new X509(
                    Base64BinaryValue::fromString(
                        trim(chunk_split(base64_encode($this->certificate->data()), 64, "\n")),
                    ),
                ),
            ]),
        ]);

        $customSignable->sign(
            $signer,
            C::C14N_EXCLUSIVE_WITHOUT_COMMENTS,
            $keyInfo,
        );

        return $customSignable;
    }


    /**
     * Build a correctly signed document with two references and optionally corrupt one reference digest.
     */
    private function createSignedElementWithMultipleReferences(?int $invalidReferenceIndex = null): CustomSignable
    {
        $doc = DOMDocumentFactory::create();
        $root = $doc->importNode($this->signedDocument, true);
        $this->assertInstanceOf(Dom\Element::class, $root);
        $doc->appendChild($root);
        $xpath = XPath::getXPath($doc);
        $signedInfoNodes = XPath::xpQuery(
            $doc->documentElement,
            'child::ds:Signature/ds:SignedInfo',
            $xpath,
        );
        $this->assertCount(1, $signedInfoNodes);
        $this->assertInstanceOf(Dom\Element::class, $signedInfoNodes[0]);
        $signedInfoNode = $signedInfoNodes[0];

        $referenceNodes = XPath::xpQuery($signedInfoNode, 'child::ds:Reference', $xpath);
        $this->assertCount(1, $referenceNodes);
        $signedInfoNode->appendChild($referenceNodes[0]->cloneNode(true));
        $referenceNodes = XPath::xpQuery($signedInfoNode, 'child::ds:Reference', $xpath);
        $this->assertCount(2, $referenceNodes);

        if ($invalidReferenceIndex !== null) {
            $digestValueNodes = XPath::xpQuery(
                $referenceNodes[$invalidReferenceIndex],
                'child::ds:DigestValue',
                $xpath,
            );
            $this->assertCount(1, $digestValueNodes);
            $digestValueNodes[0]->textContent = base64_encode('invalid digest');
        }

        $signer = (new SignatureAlgorithmFactory())->getAlgorithm(
            C::SIG_RSA_SHA256,
            PEMCertificatesMock::getPrivateKey(PEMCertificatesMock::SELFSIGNED_PRIVATE_KEY),
        );
        $signedInfo = SignedInfo::fromXML($signedInfoNode);
        $canonicalSignedInfo = $signedInfo->canonicalize(C::C14N_EXCLUSIVE_WITHOUT_COMMENTS);

        $signatureValueNodes = XPath::xpQuery(
            $doc->documentElement,
            'child::ds:Signature/ds:SignatureValue',
            $xpath,
        );
        $this->assertCount(1, $signatureValueNodes);
        $signatureValueNodes[0]->textContent = base64_encode($signer->sign($canonicalSignedInfo));

        return CustomSignable::fromXML($doc->documentElement);
    }


    /**
     * Create a verifier that retains an X.509 certificate key with overridden validity timestamps.
     *
     * @param array{validFrom_time_t?: int, validTo_time_t?: int} $validityOverrides
     */
    private function createVerifierWithCertificateValidityOverrides(
        array $validityOverrides,
    ): SignatureAlgorithmInterface {
        $certificate = new class ($this->certificate) extends X509Certificate {
            /** @var array{validFrom_time_t?: int, validTo_time_t?: int} */
            public array $validityOverrides = [];


            public function getCertificateDetails(): array
            {
                return array_replace(parent::getCertificateDetails(), $this->validityOverrides);
            }
        };
        $certificate->validityOverrides = $validityOverrides;

        $verifier = $this->createMock(SignatureAlgorithmInterface::class);
        $verifier->method('getAlgorithmId')->willReturn(C::SIG_RSA_SHA256);
        $verifier->method('getKey')->willReturn($certificate);
        $verifier->expects($this->never())->method('verify');

        return $verifier;
    }
}
