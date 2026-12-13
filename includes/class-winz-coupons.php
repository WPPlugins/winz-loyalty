<?php
/**
 * WINZ coupons in WooCommerce's own coupon box (design: Checkout.dc.html, 2026-12-03). A code that is not one of the
 * store's coupons is asked of WINZ (POST /v1/partner/coupons/validate) and becomes a one-off fixed-cart discount of
 * the amount WINZ works out for this basket.
 *
 * The coupon is held in WINZ (POST /v1/partner/coupons/reserve) while the order is being placed, before payment: if
 * WINZ says no, or cannot be reached, the order is not placed, so a discount is never given without WINZ holding the
 * coupon for it. Winz_Orders then confirms the hold; a hold that is never confirmed (an abandoned or unpaid order)
 * lapses after 15 minutes and the coupon is the customer's again.
 */

defined('ABSPATH') || exit;

class Winz_Coupons {
	private static $cache = array();

	public static function init() {
		if (Winz_Settings::get('accept_coupons') !== 'yes') {
			return;
		}
		add_filter('woocommerce_get_shop_coupon_data', array(__CLASS__, 'coupon_data'), 10, 3);
		add_filter('woocommerce_coupon_is_valid', array(__CLASS__, 'is_valid'), 10, 2);
		add_action('woocommerce_after_checkout_validation', array(__CLASS__, 'check_classic'), 10, 2);
		add_action('woocommerce_store_api_checkout_update_order_from_request', array(__CLASS__, 'check_block'), 10, 2);
		add_action('woocommerce_checkout_order_created', array(__CLASS__, 'hold_classic'), 10, 1);
	}

	/** WINZ codes: letters and digits (dashes and case do not matter), 4 to 40 characters. */
	public static function looks_like_winz($code) {
		$n = strtoupper(preg_replace('/[\s-]/', '', (string) $code));
		return strlen($n) >= 4 && strlen($n) <= 40 && preg_match('/^[A-Z0-9]+$/', $n) === 1;
	}

	public static function coupon_data($data, $code, $coupon = null) {
		if ($data !== false || !Winz_Settings::get('api_key') || !self::looks_like_winz($code) || !function_exists('WC') || !WC()->cart) {
			return $data;
		}
		// The store's own coupon with this code wins.
		if (wc_get_coupon_id_by_code($code)) {
			return $data;
		}
		$v = self::validate($code, self::known_phone());
		if (!$v || empty($v['coupon'])) {
			return $data; // unknown to WINZ too: "Coupon does not exist"
		}
		return array(
			'discount_type'  => 'fixed_cart',
			'amount'         => Winz_Api::from_minor((int) $v['discountMinor'], get_woocommerce_currency()),
			'description'    => 'WINZ: ' . $v['coupon']['name'],
			'individual_use' => false,
			'virtual'        => true,
		);
	}

	public static function is_valid($valid, $coupon) {
		$code = $coupon->get_code();
		if (!$valid || $coupon->get_id() || !self::looks_like_winz($code) || wc_get_coupon_id_by_code($code)) {
			return $valid;
		}
		$v = self::validate($code, self::known_phone());
		if (!$v) {
			throw new Exception(esc_html__('Could not check this WINZ coupon right now. Try again in a minute.', 'winz-loyalty'));
		}
		$failures = self::failures($v, self::known_phone() === '');
		if ($failures) {
			throw new Exception(esc_html(self::message($failures[0])));
		}
		return true;
	}

	/** Classic checkout: now the phone is known, check each WINZ coupon against this customer. */
	public static function check_classic($data, $errors) {
		$phone = isset($data['billing_phone']) ? (string) $data['billing_phone'] : '';
		foreach (self::applied_winz_codes() as $code) {
			$err = self::check_for($code, $phone);
			if ($err) {
				$errors->add('winz_coupon', $err);
			}
		}
	}

	/** Checkout block: same check, then the hold; an exception stops the order with the message. */
	public static function check_block($order, $request = null) {
		$err = null;
		foreach (self::applied_winz_codes() as $code) {
			$err = self::check_for($code, (string) $order->get_billing_phone());
			if ($err) {
				break;
			}
		}
		if (!$err) {
			$err = self::hold($order);
		}
		if ($err) {
			if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('winz_coupon_invalid', esc_html($err), 400);
			}
			throw new Exception(esc_html($err));
		}
	}

	/** Classic checkout: the order exists (not yet paid); WooCommerce shows the message and does not place it. */
	public static function hold_classic($order) {
		$err = self::hold($order);
		if ($err) {
			throw new Exception(esc_html($err));
		}
	}

	/**
	 * Holds every WINZ coupon in the order for it (idempotent per order: placing it again reuses the hold).
	 *
	 * @return string|null Why the order cannot be placed, or null when all are held (or there are none).
	 */
	public static function hold($order) {
		if (!$order instanceof WC_Order) {
			return null;
		}
		$codes = Winz_Orders::winz_codes($order);
		if (!$codes) {
			$order->delete_meta_data('_winz_holds');
			return null;
		}
		$phone = trim((string) $order->get_billing_phone());
		if ($phone === '') {
			return __('A WINZ coupon needs your phone number: it is how your card is found.', 'winz-loyalty');
		}
		$held = array();
		foreach ($codes as $code) {
			$res = self::reserve($code, $phone, $order);
			if (Winz_Api::ok($res) && !empty($res['body']['id'])) {
				$held[$res['body']['id']] = $code;
				continue;
			}
			// One coupon could not be held: let go of the others, so nothing stays held for an order not placed.
			foreach (array_keys($held) as $id) {
				Winz_Api::request('POST', '/v1/partner/coupon-redemptions/' . rawurlencode($id) . '/release', array());
			}
			$order->delete_meta_data('_winz_holds');
			$order->save();
			if (Winz_Api::retryable($res)) {
				return __('Could not check this WINZ coupon right now. Try again in a minute.', 'winz-loyalty');
			}
			return self::message(isset($res['body']['code']) ? (string) $res['body']['code'] : '');
		}
		$order->update_meta_data('_winz_holds', $held);
		$order->save();
		return null;
	}

	/**
	 * POST /v1/partner/coupons/reserve for this order. A phone WINZ has not seen yet (a new customer, registered by
	 * the purchase) is held without a customer: a shared code (e.g. RAMADAN25) is fine, a member's coupon is refused.
	 */
	public static function reserve($code, $phone, $order) {
		$basket = self::basket($order);
		$body   = array(
			'code'            => $code,
			'channel'         => 'ecommerce',
			'billAmountMinor' => $basket['bill'],
			'lines'           => $basket['lines'],
			'customer'        => array('phone' => $phone),
			'externalRef'     => 'woo-' . $order->get_id(),
		);
		$res = Winz_Api::request('POST', '/v1/partner/coupons/reserve', $body);
		if (!is_wp_error($res) && $res['status'] === 404 && isset($res['body']['code']) && $res['body']['code'] === 'NOT_FOUND') {
			unset($body['customer']);
			$res = Winz_Api::request('POST', '/v1/partner/coupons/reserve', $body);
		}
		return $res;
	}

	private static function check_for($code, $phone) {
		if (trim($phone) === '') {
			return __('A WINZ coupon needs your phone number: it is how your card is found.', 'winz-loyalty');
		}
		$v = self::validate($code, $phone);
		if (!$v) {
			return __('Could not check this WINZ coupon right now. Try again in a minute.', 'winz-loyalty');
		}
		$f = self::failures($v, false);
		return $f ? self::message($f[0]) : null;
	}

	private static function applied_winz_codes() {
		if (!function_exists('WC') || !WC()->cart) {
			return array();
		}
		$out = array();
		foreach (WC()->cart->get_applied_coupons() as $code) {
			if (!wc_get_coupon_id_by_code($code) && self::looks_like_winz($code)) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/** Until the phone is known (cart page), "whose coupon is it" waits for checkout. */
	private static function failures($v, $phone_unknown) {
		$f = isset($v['failures']) && is_array($v['failures']) ? $v['failures'] : array();
		if ($phone_unknown) {
			$f = array_values(array_diff($f, array('CUSTOMER_NOT_ELIGIBLE', 'CUSTOMER_REQUIRED')));
		}
		return $f;
	}

	private static function known_phone() {
		if (function_exists('WC') && WC()->customer) {
			$phone = (string) WC()->customer->get_billing_phone();
			if ($phone !== '') {
				return $phone;
			}
		}
		return '';
	}

	/**
	 * The basket as WINZ prices it: the cart while shopping, the order's products once it exists (the same products
	 * at their prices before any coupon), so the hold works out the same discount as the check did.
	 *
	 * @return array{bill:int, lines:array<int,array<string,mixed>>}
	 */
	private static function basket($order = null) {
		$currency = $order ? $order->get_currency() : get_woocommerce_currency();
		$items    = array();
		if ($order) {
			foreach ($order->get_items('line_item') as $item) {
				$qty = (float) $item->get_quantity();
				if ($qty > 0) {
					$items[] = array($item->get_product(), $qty, (float) $item->get_subtotal() / $qty);
				}
			}
		} elseif (function_exists('WC') && WC()->cart) {
			foreach (WC()->cart->get_cart() as $item) {
				if (!empty($item['data'])) {
					$items[] = array($item['data'], (float) $item['quantity'], (float) $item['data']->get_price());
				}
			}
		}
		$lines = array();
		$bill  = 0;
		foreach ($items as $i) {
			list($product, $qty, $price) = $i;
			if (!$product) {
				continue;
			}
			$unit   = Winz_Api::to_minor($price, $currency);
			$bill  += (int) round($unit * $qty);
			$parent = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$cats   = (array) wp_get_post_terms($parent, 'product_cat', array('fields' => 'slugs'));
			$lines[] = array(
				'sku'            => substr($product->get_sku() ? $product->get_sku() : 'wc-' . $parent, 0, 100),
				'categories'     => array_slice(array_values(array_filter($cats, 'is_string')), 0, 20),
				'quantity'       => round($qty, 3),
				'unitPriceMinor' => max(0, $unit),
			);
		}
		return array('bill' => $bill, 'lines' => array_slice($lines, 0, 200));
	}

	/** @return array|null WINZ's answer, or null when WINZ could not be reached. */
	private static function validate($code, $phone) {
		$basket = self::basket();
		$body   = array('code' => $code, 'channel' => 'ecommerce', 'billAmountMinor' => $basket['bill'], 'lines' => $basket['lines']);
		if ($phone !== '') {
			$body['customer'] = array('phone' => $phone);
		}
		$key = md5(wp_json_encode($body));
		if (isset(self::$cache[$key])) {
			return self::$cache[$key];
		}
		$cached = get_transient('winz_v_' . $key);
		if (is_array($cached)) {
			return self::$cache[$key] = $cached;
		}
		$res = Winz_Api::request('POST', '/v1/partner/coupons/validate', $body);
		// A phone WINZ has never seen (a new customer): the coupon's answer without a customer. A coupon given to a
		// member says CUSTOMER_NOT_ELIGIBLE; a shared code (e.g. RAMADAN25) is fine.
		if ($phone !== '' && !is_wp_error($res) && $res['status'] === 404) {
			$anon = self::validate($code, '');
			if ($anon && !empty($anon['failures'])) {
				$anon['discountMinor'] = 0;
			}
			return $anon ? (self::$cache[$key] = $anon) : null;
		}
		if (!Winz_Api::ok($res) || !is_array($res['body'])) {
			return null;
		}
		set_transient('winz_v_' . $key, $res['body'], 30);
		return self::$cache[$key] = $res['body'];
	}

	public static function message($failure) {
		$m = array(
			'COUPON_ALREADY_USED'     => __('This WINZ coupon was already used.', 'winz-loyalty'),
			'COUPON_EXPIRED'          => __('This WINZ coupon has expired.', 'winz-loyalty'),
			'COUPON_NOT_YET_VALID'    => __('This WINZ coupon is not valid yet.', 'winz-loyalty'),
			'COUPON_NOT_ACTIVE'       => __('This WINZ coupon is no longer active.', 'winz-loyalty'),
			'COUPON_LIMIT_REACHED'    => __('This WINZ coupon has been used up.', 'winz-loyalty'),
			'COUPON_NOT_STACKABLE'    => __('This WINZ coupon cannot be combined with your other coupon.', 'winz-loyalty'),
			'CUSTOMER_NOT_ELIGIBLE'   => __('This WINZ coupon belongs to another customer. Check the phone number you entered.', 'winz-loyalty'),
			'CUSTOMER_REQUIRED'       => __('A WINZ coupon needs your phone number: it is how your card is found.', 'winz-loyalty'),
			'CHANNEL_NOT_ELIGIBLE'    => __('This WINZ coupon is for use in the shop, not online.', 'winz-loyalty'),
			'MIN_PURCHASE_NOT_MET'    => __('Your basket is below this WINZ coupon\'s minimum.', 'winz-loyalty'),
			'SPEND_THRESHOLD_NOT_MET' => __('Your basket is below this WINZ coupon\'s minimum.', 'winz-loyalty'),
			'BRANCH_NOT_ELIGIBLE'     => __('This WINZ coupon is not valid for this store.', 'winz-loyalty'),
		);
		return isset($m[$failure]) ? $m[$failure] : __('This WINZ coupon cannot be used on this order.', 'winz-loyalty');
	}
}
