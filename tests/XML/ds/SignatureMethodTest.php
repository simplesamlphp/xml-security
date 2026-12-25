<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Test\XML\ds;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SimpleSAML\XML\Chunk;
use SimpleSAML\XML\DOMDocumentFactory;
use SimpleSAML\XML\TestUtils\SchemaValidationTestTrait;
use SimpleSAML\XML\TestUtils\SerializableElementTestTrait;
use SimpleSAML\XMLSchema\Type\AnyURIValue;
use SimpleSAML\XMLSecurity\Constants as C;
use SimpleSAML\XMLSecurity\Exception\InvalidArgumentException;
use SimpleSAML\XMLSecurity\Utils\XPath;
use SimpleSAML\XMLSecurity\XML\ds\AbstractDsElement;
use SimpleSAML\XMLSecurity\XML\ds\HMACOutputLength;
use SimpleSAML\XMLSecurity\XML\ds\SignatureMethod;
use SimpleSAML\XMLSecurity\XML\dsigmore\SignatureContext;

use function dirname;
use function strval;

/**
 * Class \SimpleSAML\XMLSecurity\Test\XML\ds\SignatureMethodTest
 *
 * @package simplesamlphp/xml-security
 */
#[Group('ds')]
#[CoversClass(AbstractDsElement::class)]
#[CoversClass(SignatureMethod::class)]
final class SignatureMethodTest extends TestCase
{
    use SchemaValidationTestTrait;
    use SerializableElementTestTrait;


    /**
     */
    public static function setUpBeforeClass(): void
    {
        self::$testedClass = SignatureMethod::class;

        self::$schemaFile = dirname(__FILE__, 3) . '/resources/schemas/simplesamlphp.xsd';

        self::$xmlRepresentation = DOMDocumentFactory::fromFile(
            dirname(__FILE__, 3) . '/resources/xml/ds_SignatureMethod.xml',
        );
    }


    /**
     */
    public function testMarshalling(): void
    {
        $hmacOutputLength = HMACOutputLength::fromString('128');

        $chunk = new Chunk(DOMDocumentFactory::fromString(
            '<ssp:Chunk xmlns:ssp="urn:x-simplesamlphp:namespace">Some</ssp:Chunk>',
        )->documentElement);

        $signatureMethod = new SignatureMethod(
            AnyURIValue::fromString(C::SIG_HMAC_SHA256),
            $hmacOutputLength,
            [$chunk],
        );

        $expectedXml = self::$xmlRepresentation->saveXml(self::$xmlRepresentation->documentElement);
        $this->assertNotFalse($expectedXml);
        $actualXml = strval($signatureMethod);

        $this->assertXmlStringEqualsXmlString($expectedXml, $actualXml);
    }


    /**
     */
    public function testMarshallingElementOrder(): void
    {
        $hmacOutputLength = HMACOutputLength::fromString('128');

        $chunk = new Chunk(DOMDocumentFactory::fromString(
            '<ssp:Chunk xmlns:ssp="urn:x-simplesamlphp:namespace">Some</ssp:Chunk>',
        )->documentElement);

        $signatureMethod = new SignatureMethod(
            AnyURIValue::fromString(C::SIG_HMAC_SHA256),
            $hmacOutputLength,
            [$chunk],
        );

        $signatureMethodElement = $signatureMethod->toXML();

        $xpCache = XPath::getXPath($signatureMethodElement);

        $hmacOutputLength = XPath::xpQuery($signatureMethodElement, './ds:HMACOutputLength', $xpCache);
        $this->assertCount(1, $hmacOutputLength);

        /** @var \Dom\Element[] $signatureMethodElements */
        $signatureMethodElements = XPath::xpQuery(
            $signatureMethodElement,
            './ds:HMACOutputLength/following-sibling::*',
            $xpCache,
        );

        // Test ordering of SignatureMethod contents
        $this->assertCount(1, $signatureMethodElements);
        $this->assertEquals('ssp:Chunk', $signatureMethodElements[0]->tagName);
    }


    public function testAcceptsPQCAlgorithm(): void
    {
        $signatureMethod = new SignatureMethod(AnyURIValue::fromString(C::SIG_ML_DSA_65));

        $this->assertSame(C::SIG_ML_DSA_65, $signatureMethod->getAlgorithm()->getValue());
    }


    public function testChildrenRemainThirdConstructorArgument(): void
    {
        $chunk = new Chunk(DOMDocumentFactory::fromString(
            '<ssp:Chunk xmlns:ssp="urn:x-simplesamlphp:namespace">Some</ssp:Chunk>',
        )->documentElement);
        $signatureMethod = new SignatureMethod(AnyURIValue::fromString(C::SIG_RSA_SHA256), null, [$chunk]);

        $this->assertCount(1, $signatureMethod->getElements());
        $this->assertSame($chunk, $signatureMethod->getElements()[0]);
    }


    public function testSignatureContextIsNotDuplicated(): void
    {
        $xml = DOMDocumentFactory::fromString(
            '<ds:SignatureMethod xmlns:ds="http://www.w3.org/2000/09/xmldsig#"'
            . ' xmlns:other="' . SignatureContext::NS . '" Algorithm="' . C::SIG_ML_DSA_44 . '">'
            . '<other:SignatureContext/></ds:SignatureMethod>',
        );
        $method = SignatureMethod::fromXML($xml->documentElement);
        $this->assertCount(0, $method->getElements());
        $this->assertNotNull($method->getSignatureContext());
        $this->assertCount(1, $method->toXML()->getElementsByTagNameNS(SignatureContext::NS, 'SignatureContext'));
    }


    public function testRejectsNonEmptySignatureContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SignatureMethod(AnyURIValue::fromString(C::SIG_ML_DSA_44), null, [], SignatureContext::fromRaw('0'));
    }


    public function testRejectsNonEmptySignatureContextFromXml(): void
    {
        $xml = DOMDocumentFactory::fromString(
            '<ds:SignatureMethod xmlns:ds="http://www.w3.org/2000/09/xmldsig#"'
            . ' xmlns:other="' . SignatureContext::NS . '" Algorithm="' . C::SIG_ML_DSA_44 . '">'
            . '<other:SignatureContext>MA==</other:SignatureContext></ds:SignatureMethod>',
        );
        $this->expectException(InvalidArgumentException::class);
        SignatureMethod::fromXML($xml->documentElement);
    }


    public function testSignatureContextPreservesDigitZero(): void
    {
        $this->assertSame('0', SignatureContext::fromRaw('0')->getRawContext());
        $this->assertSame("\0", SignatureContext::fromRaw("\0")->getRawContext());
        $this->assertSame('', SignatureContext::fromRaw('')->getRawContext());
    }
}
