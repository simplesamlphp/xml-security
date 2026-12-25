<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\XML\dsigmore;

use SimpleSAML\XML\AbstractElement;
use SimpleSAML\XMLSecurity\Constants as C;

/**
 * Abstract class to be implemented by all the classes in this namespace
 *
 * @package simplesamlphp/xml-security
 */
abstract class AbstractDsigmoreElement extends AbstractElement
{
    public const string NS = C::NS_XDSIGMORE;

    public const string NS_PREFIX = 'dsig-more26';

    // TODO
    //public const string SCHEMA = 'resources/schemas/xmldsig-core-schema.xsd';
}
