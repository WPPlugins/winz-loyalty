<?php
/**
 * Plugin Name:       WINZ Loyalty for WooCommerce
 * Description:       Points, stamps and coupons from WINZ for your online store. Online orders earn on the same WINZ card customers use at your counter.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            WINZ
 * Author URI:        https://winzloyalty.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       winz-loyalty
 * WC requires at least: 8.9
 *
 * How it works (design approved 2026-12-03):
 * - An order is sent to WINZ as "pending" when it is placed, only when the customer ticked "Collect WINZ points" or
 *   used a WINZ coupon. The customer is known by the billing phone, like at the counter.
 * - Points are given when the order is Completed (delivered: the default, for cash on delivery) or Processing (paid).
 * - Cancelled or failed: nothing is earned and a coupon used for it goes back to the customer. Refunded: points come off.
 * - WINZ coupons are typed (or put by "Use on this order" on the card) in the normal coupon box.
 */

defined('ABSPATH') || exit;

define('WINZ_VERSION', '1.0.0');
define('WINZ_FILE', __FILE__);
define('WINZ_DIR', plugin_dir_path(__FILE__));
// Overridable in wp-config.php for testing against a local or staging WINZ.
if (!defined('WINZ_API_URL')) {
	define('WINZ_API_URL', 'https://api.winzloyalty.com');
}
if (!defined('WINZ_APP_URL')) {
	define('WINZ_APP_URL', 'https://go.winzloyalty.com');
}
if (!defined('WINZ_DASHBOARD_URL')) {
	define('WINZ_DASHBOARD_URL', 'https://app.winzloyalty.com');
}

require_once WINZ_DIR . 'includes/class-winz-api.php';
require_once WINZ_DIR . 'includes/class-winz-settings.php';
require_once WINZ_DIR . 'includes/class-winz-orders.php';
require_once WINZ_DIR . 'includes/class-winz-coupons.php';
require_once WINZ_DIR . 'includes/class-winz-storefront.php';

add_action('before_woocommerce_init', function () {
	if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', WINZ_FILE, true);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', WINZ_FILE, true);
	}
});

add_action('plugins_loaded', function () {
	if (!class_exists('WooCommerce')) {
		return;
	}
	Winz_Settings::init();
	Winz_Orders::init();
	Winz_Coupons::init();
	Winz_Storefront::init();
});

add_action('admin_init', function () {
	if (function_exists('wp_add_privacy_policy_content')) {
		wp_add_privacy_policy_content(
			'WINZ Loyalty',
			wpautop(__('When a customer chooses to collect loyalty points, or uses a loyalty coupon, this store sends the order to WINZ (winzloyalty.com): the billing phone number, the products, their prices and the order status. WINZ uses them to keep the customer\'s points, stamps and coupons for this store. Customers who do not tick the box are not sent.', 'winz-loyalty'))
		);
	}
});
