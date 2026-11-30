<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\XML;

use SimpleSAML\XMLSchema\Type\AnyURIValue;
use SimpleSAML\XMLSchema\Type\Base64BinaryValue;
use SimpleSAML\XMLSecurity\Alg\Encryption\EncryptionAlgorithmFactory;
use SimpleSAML\XMLSecurity\Alg\Encryption\EncryptionAlgorithmInterface;
use SimpleSAML\XMLSecurity\Backend\EncryptionBackend;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Key\SymmetricKey;
use SimpleSAML\XMLSecurity\XML\ds\DigestMethod;
use SimpleSAML\XMLSecurity\XML\ds\KeyInfo;
use SimpleSAML\XMLSecurity\XML\xenc\CipherData;
use SimpleSAML\XMLSecurity\XML\xenc\CipherValue;
use SimpleSAML\XMLSecurity\XML\xenc\EncryptedData;
use SimpleSAML\XMLSecurity\XML\xenc\EncryptedKey;
use SimpleSAML\XMLSecurity\XML\xenc\EncryptionMethod;

use function in_array;

/**
 * Trait aggregating functionality for elements that can be encrypted.
 *
 * @package simplesamlphp/xml-security
 *
 * @phpstan-ignore trait.unused
 */
trait EncryptableElementTrait
{
    /**
     * The identifier of the block cipher to use to encrypt this object.
     *
     * Override to change it if desired.
     */
    protected string $blockCipherAlgId = C::BLOCK_ENC_AES256_GCM;


    /**
     * Encryt this object.
     *
     * @param \SimpleSAML\XMLSecurity\Alg\Encryption\EncryptionAlgorithmInterface $encryptor The encryptor to use,
     * either to encrypt the object itself, or to encrypt a session key (if the encryptor implements a key transport
     * algorithm).
     * @param \SimpleSAML\XMLSchema\Type\AnyURIValue|null $type
     *
     * @return \SimpleSAML\XMLSecurity\XML\xenc\EncryptedData
     */
    public function encrypt(EncryptionAlgorithmInterface $encryptor, ?AnyURIValue $type = null): EncryptedData
    {
        $keyInfo = null;
        if (in_array($encryptor->getAlgorithmId(), C::$KEY_TRANSPORT_ALGORITHMS, true)) {
            // the encryptor uses a key transport algorithm, use that to generate a session key
            $sessionKeyLen = $this->getSessionKeyLengthForCipher($this->blockCipherAlgId);
            $sessionKey = SymmetricKey::generate($sessionKeyLen);

            $encryptedKey = EncryptedKey::fromKey(
                $sessionKey,
                $encryptor,
                new EncryptionMethod(
                    algorithm: AnyURIValue::fromString($encryptor->getAlgorithmId()),
                    children: [
                        new DigestMethod(AnyURIValue::fromString(C::DIGEST_SHA1)),
                    ],
                ),
            );

            $keyInfo = new KeyInfo([$encryptedKey]);

            $factory = new EncryptionAlgorithmFactory(
                $this->getBlacklistedAlgorithms() ?? EncryptionAlgorithmFactory::DEFAULT_BLACKLIST,
            );
            $encryptor = $factory->getAlgorithm($this->blockCipherAlgId, $sessionKey);
            $encryptor->setBackend($this->getEncryptionBackend());
        }

        $xmlRepresentation = $this->toXML();

        return new EncryptedData(
            new CipherData(
                new CipherValue(
                    Base64BinaryValue::fromString(
                        base64_encode($encryptor->encrypt(
                            $xmlRepresentation->ownerDocument->saveXML($xmlRepresentation),
                        )),
                    ),
                ),
            ),
            null,
            $type,
            null,
            null,
            new EncryptionMethod(
                AnyURIValue::fromString($encryptor->getAlgorithmId()),
            ),
            $keyInfo,
        );
    }


    /**
     * @return positive-int
     */
    protected function getSessionKeyLengthForCipher(string $algId): int
    {
        return match ($algId) {
            C::BLOCK_ENC_3DES => 24,
            C::BLOCK_ENC_AES128, C::BLOCK_ENC_AES128_GCM => 16,
            C::BLOCK_ENC_AES192, C::BLOCK_ENC_AES192_GCM => 24,
            C::BLOCK_ENC_AES256, C::BLOCK_ENC_AES256_GCM => 32,
            default => throw new InvalidArgumentException(
                'Unsupported block cipher for session key: ' . $algId,
            ),
        };
    }


    /**
     * Get the encryption backend to use for any encryption operation.
     *
     * @return \SimpleSAML\XMLSecurity\Backend\EncryptionBackend|null The encryption backend to use, or null if we
     * want to use the default.
     */
    abstract public function getEncryptionBackend(): ?EncryptionBackend;


    /**
     * Get the list of algorithms that are blacklisted for any encryption operation.
     *
     * @return string[]|null An array with all algorithm identifiers that are blacklisted, or null to use this
     * libraries default.
     */
    abstract public function getBlacklistedAlgorithms(): ?array;


    /**
     * Return a string representation of this object.
     */
    abstract public function __toString(): string;
}
