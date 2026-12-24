<?php

declare(strict_types=1);

namespace SimpleSAML\XMLSecurity\Trust;

use SimpleSAML\XMLSecurity\Key\X509Certificate;

/**
 * Defines the trust decision for certificates embedded in XML signatures.
 *
 * @package SimpleSAML\XMLSecurity\Trust
 */
interface CertificateTrustPolicy
{
    /**
     * Determine whether an embedded certificate is trusted for signature verification.
     */
    public function isTrusted(X509Certificate $certificate): bool;
}
