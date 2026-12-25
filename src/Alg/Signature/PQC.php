<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Alg\Signature;

use SimpleSAML\XMLSecurity\Backend\SignatureBackend;
use SimpleSAML\XMLSecurity\Backend\SignaturePadding;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Key\AsymmetricKey;

use function array_keys;

/**
 * Class implementing ML-DSA and SLH-DSA signatures.
 *
 * @package simplesamlphp/xml-security
 */
final class PQC extends AbstractSigner implements SignatureAlgorithmInterface
{
    /**
     * PQC constructor.
     *
     * @param \SimpleSAML\XMLSecurity\Key\AsymmetricKey $key The asymmetric key to use.
     * @param string $algId The identifier of this algorithm.
     */
    public function __construct(
        #[\SensitiveParameter]
        AsymmetricKey $key,
        string $algId,
    ) {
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


    /**
     * @inheritDoc
     */
    public function getDigest(): string
    {
        return C::DIGEST_SHA256;
    }


    /**
     * @return string[]
     */
    public static function getSupportedAlgorithms(): array
    {
        return array_keys(C::$PQC_SIGNATURE_ALGORITHMS);
    }
}
