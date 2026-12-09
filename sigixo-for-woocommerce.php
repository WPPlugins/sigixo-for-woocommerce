<?php
/**
 * Plugin Name:          Sigixo for WooCommerce
 * Description:          Generates the document for each order with Sigixo, shows it on the order and attaches it to the customer emails.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 9.0
 * WC tested up to:      11.3
 * Author:               Sigixo
 * Author URI:           https://sigixo.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          sigixo-for-woocommerce
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

/** Plugin version, also sent in the User-Agent of API calls. */
const SIGIXO_WC_VERSION = '0.1.0';

/** Commercial name of the service, as in `AppBrand.Name`. */
const SIGIXO_WC_BRAND = 'Sigixo';

require_once __DIR__ . '/src/ApiException.php';
require_once __DIR__ . '/src/ApiClient.php';
require_once __DIR__ . '/src/OrderConverter.php';
require_once __DIR__ . '/src/StoreDetails.php';
require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/OrderSync.php';
require_once __DIR__ . '/src/OrderDocumentBox.php';
require_once __DIR__ . '/src/EmailAttachments.php';

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists(\WC_Integration::class)) {
        return;
    }

    require_once __DIR__ . '/src/Integration.php';
    add_filter('woocommerce_integrations', static fn (array $integrations): array => [...$integrations, \Sigixo\WooCommerce\Integration::class]);

    $sync = new \Sigixo\WooCommerce\OrderSync();
    $sync->register();
    (new \Sigixo\WooCommerce\EmailAttachments($sync))->register();
    if (is_admin()) {
        (new \Sigixo\WooCommerce\OrderDocumentBox($sync))->register();
    }
});
