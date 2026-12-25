<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Alg\Signature;

use SimpleSAML\XMLSecurity\Assert\Assert;
use SimpleSAML\XMLSecurity\Backend\SignatureBackend;
use SimpleSAML\XMLSecurity\Backend\SignaturePadding;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Key\AsymmetricKey;
use SimpleSAML\XMLSecurity\Key\KeyIdentifier;

use function array_keys;

/**
 * Class implementing ML-DSA and SLH-DSA signatures.
 *
 * @package simplesamlphp/xml-security
 */
final class PQC extends AbstractSigner implements SignatureAlgorithmInterface
{
    /**
     * @param \SimpleSAML\XMLSecurity\Key\AsymmetricKey $key
     * @param string $algId  One of the SIG_ML_DSA_* / SIG_SLH_DSA_* constants
     * @param string|null $referenceDigest  Digest used for XML References (default SHA-256).
     *                                      Must be a key of C::$DIGEST_ALGORITHMS.
     */
    public function __construct(
        #[\SensitiveParameter]
        AsymmetricKey $key,
        string $algId,
        private ?string $referenceDigest = C::DIGEST_SHA256,
        private string $context = '',
    ) {
        Assert::maxLength($context, 255, 'Context too long', InvalidArgumentException::class);
        if ($context !== '') {
            throw new InvalidArgumentException('Non-empty signature contexts are not supported.');
        }

        // Enforce key ↔ algorithm match
        KeyIdentifier::assertMatches($key, $algId);

        if (!isset(C::$DIGEST_ALGORITHMS[$this->referenceDigest])) {
            throw new InvalidArgumentException(
                'Invalid reference digest algorithm: ' . $this->referenceDigest,
            );
        }

        // Backend still uses DIGEST_NONE (digestless)
        parent::__construct($key, $algId, C::$PQC_SIGNATURE_ALGORITHMS[$algId]);
    }


    /**
     * @inheritDoc
     */
    public function setBackend(?SignatureBackend $backend): void
    {
        parent::setBackend($backend);
        if ($backend instanceof SignaturePadding) {
            $backend->setSignaturePadding($this->algId);
        }
    }


    public function getContext(): string
    {
        return $this->context;
    }


    /**
     * @inheritDoc
     */
    public function getDigest(): string
    {
        return $this->referenceDigest;
    }


    /**
     * @return string[]
     */
    public static function getSupportedAlgorithms(): array
    {
        return array_keys(C::$PQC_SIGNATURE_ALGORITHMS);
    }
}
