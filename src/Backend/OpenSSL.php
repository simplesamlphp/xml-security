<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Backend;

use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Exception\OpenSSLException;
use SimpleSAML\XMLSecurity\Exception\RuntimeException;
use SimpleSAML\XMLSecurity\Exception\UnsupportedAlgorithmException;
use SimpleSAML\XMLSecurity\Key\AsymmetricKey;
use SimpleSAML\XMLSecurity\Key\KeyInterface;
use SimpleSAML\XMLSecurity\Key\PrivateKey;
use SimpleSAML\XMLSecurity\Utils\Random;

use function chr;
use function openssl_cipher_iv_length;
use function openssl_cipher_key_length;
use function openssl_decrypt;
use function openssl_encrypt;
use function openssl_sign;
use function openssl_verify;
use function ord;
use function sprintf;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Backend for encryption and digital signatures based on the native openssl library.
 *
 * @package SimpleSAML\XMLSecurity\Backend
 */
final class OpenSSL implements EncryptionBackend, OAEPParametersAware, SignatureBackend, SignaturePadding
{
    public const int AUTH_TAG_LEN = 16;

    private const array ECDSA_SIGNATURE_ALGORITHMS = [
        C::SIG_ECDSA_SHA1,
        C::SIG_ECDSA_SHA224,
        C::SIG_ECDSA_SHA256,
        C::SIG_ECDSA_SHA384,
        C::SIG_ECDSA_SHA512,
    ];


    // digital signature options
    protected int|string $digest;

    // signature padding method
    protected int $sig_padding = OPENSSL_PKCS1_PADDING;

    // asymmetric encryption options
    protected int $enc_padding = OPENSSL_PKCS1_OAEP_PADDING;

    // symmetric encryption options
    protected string $cipher;

    protected int $blocksize;

    protected int $keysize;

    protected bool $useAuthTag = false;

    /** Tracks whether a cipher has been set (required before setOAEPParams()). */
    private bool $cipherConfigured = false;


    /**
     * Build a new OpenSSL backend.
     */
    public function __construct()
    {
        $this->setDigestAlg(C::DIGEST_SHA256);
        $this->setCipher(C::BLOCK_ENC_AES128_GCM);
    }


    /**
     * Encrypt a given plaintext with this cipher and a given key.
     *
     * @param \SimpleSAML\XMLSecurity\Key\KeyInterface $key The key to use to encrypt.
     * @param string $plaintext The original text to encrypt.
     *
     * @return string The encrypted plaintext (ciphertext).
     * @throws \SimpleSAML\XMLSecurity\Exception\OpenSSLException If there is an error while encrypting the plaintext.
     */
    public function encrypt(
        #[\SensitiveParameter]
        KeyInterface $key,
        string $plaintext,
    ): string {
        if ($key instanceof AsymmetricKey) {
            // asymmetric encryption
            $fn = 'openssl_public_encrypt';
            if ($key instanceof PrivateKey) {
                $fn = 'openssl_private_encrypt';
            }

            $ciphertext = '';
            if (!$fn($plaintext, $ciphertext, $key->getMaterial(), $this->enc_padding)) {
                throw new OpenSSLException('Cannot encrypt data');
            }
            return $ciphertext;
        }

        /** @var \SimpleSAML\XMLSecurity\Key\SymmetricKey $key */
        if ($key->getLength() < $this->keysize) {
            throw new InvalidArgumentException(
                sprintf('Symmetric key too short for cipher (need %d bytes).', $this->keysize),
            );
        }

        // symmetric encryption
        $ivlen = openssl_cipher_iv_length($this->cipher);
        $iv = Random::generateRandomBytes($ivlen);
        $data = $this->pad($plaintext);
        $authTag = null;
        $options = OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING;
        if ($this->useAuthTag) { // configure GCM mode
            $authTag = Random::generateRandomBytes(self::AUTH_TAG_LEN);
            $options = OPENSSL_RAW_DATA;
            $data = $plaintext;
        }
        $ciphertext = openssl_encrypt(
            $data,
            $this->cipher,
            $key->getMaterial(),
            $options,
            $iv,
            $authTag,
        );

        if (!$ciphertext) {
            throw new OpenSSLException('Cannot encrypt data');
        }
        return $iv . $ciphertext . $authTag;
    }


    /**
     * Decrypt a given ciphertext with this cipher and a given key.
     *
     * @param \SimpleSAML\XMLSecurity\Key\KeyInterface $key The key to use to decrypt.
     * @param string $ciphertext The encrypted text to decrypt.
     *
     * @return string The decrypted ciphertext (plaintext).
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\OpenSSLException If there is an error while decrypting the ciphertext.
     */
    public function decrypt(
        #[\SensitiveParameter]
        KeyInterface $key,
        string $ciphertext,
    ): string {
        if ($key instanceof AsymmetricKey) {
            // asymmetric encryption
            $fn = 'openssl_public_decrypt';
            if ($key instanceof PrivateKey) {
                $fn = 'openssl_private_decrypt';
            }

            $plaintext = '';
            if (!$fn($ciphertext, $plaintext, $key->getMaterial(), $this->enc_padding)) {
                throw new OpenSSLException('Cannot decrypt data');
            }
            return $plaintext;
        }

        /** @var \SimpleSAML\XMLSecurity\Key\SymmetricKey $key */
        if ($key->getLength() < $this->keysize) {
            throw new OpenSSLException('Cannot decrypt data');
        }

        // symmetric encryption
        $ivlen = openssl_cipher_iv_length($this->cipher);
        $iv = substr($ciphertext, 0, $ivlen);
        $ciphertext = substr($ciphertext, $ivlen);

        $authTag = null;
        $options = OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING;
        if ($this->useAuthTag) { // configure GCM mode
            $authTag = substr($ciphertext, - self::AUTH_TAG_LEN);
            if (strlen($authTag) !== self::AUTH_TAG_LEN) {
                throw new RuntimeException('Cannot decrypt data');
            }
            $ciphertext = substr($ciphertext, 0, - self::AUTH_TAG_LEN);
            $options = OPENSSL_RAW_DATA;
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            $this->cipher,
            $key->getMaterial(),
            $options,
            $iv,
            $authTag,
        );

        if ($plaintext === false) {
            throw new OpenSSLException('Cannot decrypt data');
        }

        return $this->useAuthTag ? $plaintext : $this->unpad($plaintext);
    }


    /**
     * Sign a given plaintext with this cipher and a given key.
     *
     * @param \SimpleSAML\XMLSecurity\Key\KeyInterface $key The key to use to sign.
     * @param string $plaintext The original text to sign.
     *
     * @return string The (binary) signature corresponding to the given plaintext.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\OpenSSLException If there is an error while signing the plaintext.
     */
    public function sign(
        #[\SensitiveParameter]
        KeyInterface $key,
        string $plaintext,
    ): string {
        if (!openssl_sign($plaintext, $signature, $key->getMaterial(), $this->digest, $this->sig_padding)) {
            throw new OpenSSLException('Cannot sign data');
        }

        return $signature;
    }


    /**
     * Verify a signature with this cipher and a given key.
     *
     * @param \SimpleSAML\XMLSecurity\Key\KeyInterface $key The key to use to verify.
     * @param string $plaintext The original signed text.
     * @param string $signature The (binary) signature to verify.
     *
     * @return boolean True if the signature can be verified, false otherwise.
     */
    public function verify(
        #[\SensitiveParameter]
        KeyInterface $key,
        string $plaintext,
        string $signature,
    ): bool {
        return openssl_verify($plaintext, $signature, $key->getMaterial(), $this->digest, $this->sig_padding) === 1;
    }


    /**
     * Set the cipher to be used by the backend.
     *
     * @param string $cipher The identifier of the cipher.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\InvalidArgumentException If the cipher is unknown or not supported.
     */
    public function setCipher(string $cipher): void
    {
        if (!isset(C::$BLOCK_CIPHER_ALGORITHMS[$cipher]) && !in_array($cipher, C::$KEY_TRANSPORT_ALGORITHMS)) {
            throw new InvalidArgumentException('Invalid or unknown cipher');
        }

        // configure the backend depending on the actual algorithm to use
        $this->useAuthTag = false;
        $this->cipher = $cipher;
        $this->cipherConfigured = true;
        switch ($cipher) {
            case C::KEY_TRANSPORT_RSA_1_5:
                $this->enc_padding = OPENSSL_PKCS1_PADDING;
                break;
            case C::KEY_TRANSPORT_OAEP:
            case C::KEY_TRANSPORT_OAEP_MGF1P:
                $this->enc_padding = OPENSSL_PKCS1_OAEP_PADDING;
                break;
            case C::BLOCK_ENC_AES128_GCM:
            case C::BLOCK_ENC_AES192_GCM:
            case C::BLOCK_ENC_AES256_GCM:
                $this->useAuthTag = true;
                // Intentional fall-thru
            default:
                $this->cipher = C::$BLOCK_CIPHER_ALGORITHMS[$cipher];
                $this->blocksize = C::$BLOCK_SIZES[$cipher];
                $this->keysize = openssl_cipher_key_length(C::$BLOCK_CIPHER_ALGORITHMS[$cipher]);
        }
    }


    /**
     * Configure OAEP digest and MGF parameters.
     *
     * Only SHA-1 digest and MGF1-SHA-1 are supported locally. Any other value throws
     * UnsupportedAlgorithmException on all PHP versions, use the PrivateKeyAgent backend
     * for other OAEP digest/MGF combinations.
     *
     * @param string|null $digestAlg Digest algorithm URI. Null or xmldsig#sha1 accepted.
     * @param string|null $mgf MGF URI. Null or xmlenc11#mgf1sha1 accepted.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\UnsupportedAlgorithmException For any non-SHA-1 value.
     * @throws \SimpleSAML\XMLSecurity\Exception\RuntimeException If called before setCipher().
     */
    public function setOAEPParams(?string $digestAlg = null, ?string $mgf = null): void
    {
        if (!$this->cipherConfigured) {
            throw new RuntimeException('setOAEPParams() must be called after setCipher().');
        }

        $mgf1Sha1 = 'http://www.w3.org/2009/xmlenc11#mgf1sha1';

        if ($digestAlg !== null && $digestAlg !== C::DIGEST_SHA1) {
            throw new UnsupportedAlgorithmException(
                'OpenSSL backend only supports SHA-1 OAEP; use the PrivateKeyAgent backend for other digests.',
            );
        }

        if ($mgf !== null && $mgf !== $mgf1Sha1) {
            throw new UnsupportedAlgorithmException(
                'OpenSSL backend only supports MGF1-SHA-1; use the PrivateKeyAgent backend for other MGF values.',
            );
        }
    }


    /**
     * Set the padding method to be used by this backend.
     *
     * @param string $algId The identifier of the signature algorithm.
     */
    public function setSignaturePadding(string $algId): void
    {
        if (isset(C::$PQC_SIGNATURE_ALGORITHMS[$algId]) || in_array($algId, self::ECDSA_SIGNATURE_ALGORITHMS, true)) {
            $padding = 0;
        } else {
            $padding = match ($algId) {
                C::SIG_RSA_PSS_SHA1 => OPENSSL_PKCS1_PSS_PADDING,
                C::SIG_RSA_PSS_SHA224 => OPENSSL_PKCS1_PSS_PADDING,
                C::SIG_RSA_PSS_SHA256 => OPENSSL_PKCS1_PSS_PADDING,
                C::SIG_RSA_PSS_SHA384 => OPENSSL_PKCS1_PSS_PADDING,
                C::SIG_RSA_PSS_SHA512 => OPENSSL_PKCS1_PSS_PADDING,

                default => OPENSSL_PKCS1_PADDING,
            };
        }

        $this->sig_padding = $padding;
    }


    /**
     * Set the digest algorithm to be used by this backend.
     *
     * @param string $digest The identifier of the digest algorithm.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\InvalidArgumentException If the given digest is not valid.
     */
    public function setDigestAlg(string $digest): void
    {
        if ($digest === C::DIGEST_NONE) {
            $this->digest = 0;
            return;
        }

        if (!isset(C::$DIGEST_ALGORITHMS[$digest])) {
            throw new InvalidArgumentException('Unknown digest or non-cryptographic hash function.');
        }
        $this->digest = C::$DIGEST_ALGORITHMS[$digest];
    }


    /**
     * Pad a plaintext using ISO 10126 padding.
     *
     * @param string $plaintext The plaintext to pad.
     * @return string The padded plaintext.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\RuntimeException in case padding failed
     */
    public function pad(string $plaintext): string
    {
        if ($this->blocksize > 256) {
            throw new RuntimeException('Block size higher than 256 not allowed');
        }

        $padchr = $this->blocksize - (strlen($plaintext) % $this->blocksize);
        $pattern = chr($padchr);
        return $plaintext . str_repeat($pattern, $padchr);
    }


    /**
     * Remove an existing ISO 10126 padding from a given plaintext.
     *
     * @param string $plaintext The padded plaintext.
     * @return string The plaintext without the padding.
     *
     * @throws \SimpleSAML\XMLSecurity\Exception\OpenSSLException in case unpadding failed
     */
    public function unpad(string $plaintext): string
    {
        $len = strlen($plaintext);
        if ($len === 0) {
            /*
             * Use a single, generic error for every decryption failure. Do not
             * reveal whether the padding (as opposed to the ciphertext) was the
             * cause: distinguishable padding errors turn unauthenticated CBC
             * decryption into a padding oracle (plaintext recovery).
             */
            throw new OpenSSLException('Cannot decrypt data');
        }

        $padLen = ord($plaintext[$len - 1]);
        $blocksize = $this->blocksize ?? 16;
        if ($padLen < 1 || $padLen > $blocksize || $padLen > $len) {
            throw new OpenSSLException('Cannot decrypt data');
        }

        return substr($plaintext, 0, -$padLen);
    }
}
