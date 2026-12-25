<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\XML\ds;

use Dom;
use SimpleSAML\Assert\Assert;
use SimpleSAML\XML\ExtendableElementTrait;
use SimpleSAML\XML\SchemaValidatableElementInterface;
use SimpleSAML\XML\SchemaValidatableElementTrait;
use SimpleSAML\XMLSchema\Exception\InvalidDOMElementException;
use SimpleSAML\XMLSchema\Exception\TooManyElementsException;
use SimpleSAML\XMLSchema\Type\AnyURIValue;
use SimpleSAML\XMLSchema\XML\Constants\NS;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\XML\dsigmore\SignatureContext;

use function array_keys;
use function array_last;
use function array_merge;
use function strval;

/**
 * Class representing a ds:SignatureMethod element.
 *
 * @package simplesamlphp/xml-security
 */
final class SignatureMethod extends AbstractDsElement implements SchemaValidatableElementInterface
{
    use ExtendableElementTrait;
    use SchemaValidatableElementTrait;


    /** The namespace-attribute for the xs:any element */
    public const string XS_ANY_ELT_NAMESPACE = NS::OTHER;

    public const array XS_ANY_ELT_EXCLUSIONS = [
        [SignatureContext::NS, 'SignatureContext'],
    ];


    /**
     * Initialize a SignatureMethod element.
     *
     * @param \SimpleSAML\XMLSchema\Type\AnyURIValue $Algorithm
     * @param \SimpleSAML\XMLSecurity\XML\ds\HMACOutputLength|null $hmacOutputLength
     * @param array<\SimpleSAML\XML\SerializableElementInterface> $children
     * @param \SimpleSAML\XMLSecurity\XML\dsigmore\SignatureContext|null $signatureContext
     */
    public function __construct(
        protected AnyURIValue $Algorithm,
        protected ?HMACOutputLength $hmacOutputLength = null,
        array $children = [],
        protected ?SignatureContext $signatureContext = null,
    ) {
        $alg = $Algorithm->getValue();
        Assert::oneOf(
            $alg,
            array_merge(
                array_keys(C::$ECDSA_DIGESTS),
                array_keys(C::$PQC_SIGNATURE_ALGORITHMS),
                array_keys(C::$RSA_DIGESTS),
                array_keys(C::$HMAC_DIGESTS),
            ),
            'Invalid signature method: %s',
            InvalidArgumentException::class,
        );

        if ($hmacOutputLength !== null) {
            Assert::oneOf(
                $alg,
                array_keys(C::$HMAC_DIGESTS),
                'HMACOutputLength is not permitted with algorithm %s',
                InvalidArgumentException::class,
            );
        }

        if ($signatureContext !== null) {
            Assert::oneOf(
                $alg,
                array_keys(
                    C::$PQC_SIGNATURE_ALGORITHMS,
                    // add the EdDSA-with-context URIs when introduced, e.g.:
                    // [C::SIG_EDDSA_ED25519CTX, C::SIG_EDDSA_ED448CTX, …]
                ),
                'SignatureContext is not permitted with algorithm %s',
                InvalidArgumentException::class,
            );
            if ($signatureContext->getRawContext() !== '') {
                throw new InvalidArgumentException('Non-empty signature contexts are not supported.');
            }
        }

        $this->setElements($children);
    }


    /**
     * Collect the value of the Algorithm-property
     *
     * @return \SimpleSAML\XMLSchema\Type\AnyURIValue
     */
    public function getAlgorithm(): AnyURIValue
    {
        return $this->Algorithm;
    }


    /**
     * Collect the value of the hmacOutputLength-property
     *
     * @return \SimpleSAML\XMLSecurity\XML\ds\HMACOutputLength|null
     */
    public function getHMACOutputLength(): ?HMACOutputLength
    {
        return $this->hmacOutputLength;
    }


    /**
     * Collect the value of the signatureContext-property
     *
     * @return \SimpleSAML\XMLSecurity\XML\dsigmore\SignatureContext|null
     */
    public function getSignatureContext(): ?SignatureContext
    {
        return $this->signatureContext;
    }


    /**
     * Convert XML into a SignatureMethod
     *
     * @param \Dom\Element $xml The XML element we should load
     *
     * @throws \SimpleSAML\XMLSchema\Exception\InvalidDOMElementException
     *   If the qualified name of the supplied element is wrong
     */
    public static function fromXML(Dom\Element $xml): static
    {
        Assert::same($xml->localName, 'SignatureMethod', InvalidDOMElementException::class);
        Assert::same($xml->namespaceURI, SignatureMethod::NS, InvalidDOMElementException::class);

        $Algorithm = self::getAttribute($xml, 'Algorithm', AnyURIValue::class);

        $hmacOutputLength = HMACOutputLength::getChildrenOfClass($xml);
        Assert::maxCount($hmacOutputLength, 1, TooManyElementsException::class);

        $signatureContext = SignatureContext::getChildrenOfClass($xml);
        Assert::maxCount($signatureContext, 1, TooManyElementsException::class);

        $children = self::getChildElementsFromXML($xml);
        return new static($Algorithm, array_last($hmacOutputLength), $children, array_last($signatureContext));
    }


    /**
     * Convert this SignatureMethod element to XML.
     *
     * @param \Dom\Element|null $parent The element we should append this SignatureMethod element to.
     */
    public function toXML(?Dom\Element $parent = null): Dom\Element
    {
        $e = $this->instantiateParentElement($parent);
        $e->setAttribute('Algorithm', strval($this->getAlgorithm()));

        $this->getHMACOutputLength()?->toXML($e);

        foreach ($this->getElements() as $elt) {
            $elt->toXML($e);
        }

        $this->getSignatureContext()?->toXML($e);

        return $e;
    }
}
