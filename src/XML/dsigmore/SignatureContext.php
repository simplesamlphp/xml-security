<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\XML\dsigmore;

use Dom;
use SimpleSAML\Assert\Assert;
use SimpleSAML\XML\SchemaValidatableElementInterface;
use SimpleSAML\XML\SchemaValidatableElementTrait;
use SimpleSAML\XMLSchema\Exception\InvalidDOMElementException;
use SimpleSAML\XMLSchema\Type\Base64BinaryValue;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;

use function base64_decode;
use function base64_encode;
use function strlen;
use function strval;

/**
 * dsig-more:SignatureContext element (draft-eastlake-rfc9231bis).
 *
 * Carries the optional context string (0–255 octets) for ML-DSA / SLH-DSA.
 */
final class SignatureContext extends AbstractDsigmoreElement implements SchemaValidatableElementInterface
{
    use SchemaValidatableElementTrait;


    public function __construct(
        protected Base64BinaryValue $context,
    ) {
        $raw = base64_decode(strval($context), true);
        if ($raw === false || strlen($raw) > 255) {
            throw new InvalidArgumentException('SignatureContext must be 0–255 octets after base64 decoding.');
        }
    }


    public function getContext(): Base64BinaryValue
    {
        return $this->context;
    }


    /** Convenience: raw binary context string. */
    public function getRawContext(): string
    {
        return base64_decode(strval($this->context), true) ?: '';
    }


    public static function fromRaw(string $raw): self
    {
        Assert::maxLength($raw, 255, 'SignatureContext too long', InvalidArgumentException::class);
        return new self(Base64BinaryValue::fromString(base64_encode($raw)));
    }


    public static function fromXML(Dom\Element $xml): static
    {
        Assert::same($xml->localName, 'SignatureContext', InvalidDOMElementException::class);
        Assert::same($xml->namespaceURI, self::NS, InvalidDOMElementException::class);

        return new static(Base64BinaryValue::fromString(trim($xml->textContent)));
    }


    public function toXML(?Dom\Element $parent = null): Dom\Element
    {
        $e = $this->instantiateParentElement($parent);
        $e->textContent = strval($this->context);
        return $e;
    }
}
