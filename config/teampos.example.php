<?php
/**
 * Copy to config/teampos.php on the server (not in Git).
 *
 * TeamPOS workspace that receives HGAY storefront sales.
 * Secret must match the value from: php artisan tenants:seed-hgay
 */
define('TEAMPOS_HGAY_URL', 'https://hgay.teampos.app/api/integrations/hgay/orders');
define('TEAMPOS_HGAY_SECRET', 'replace-with-inbound-secret');
define('TEAMPOS_HGAY_TIMEOUT', 8);
define('TEAMPOS_HGAY_ENABLED', true);
