<?php
/**
 * Orders → WINZ (design: Flow.dc.html, 2026-12-03).
 *
 * checkout   → a WINZ coupon in the order is held before the order is placed (Winz_Coupons::hold); no hold, no order.
 * placed     → POST /v1/partner/purchases (status pending), then the hold is confirmed and linked to it: the coupon is
 *              used when the order is placed (a hold lasts 15 minutes, a delivery days).
 * completed  → POST …/purchases/{ref}/complete: points, stamps (or "processing", by the setting).
 * cancelled / failed → POST …/cancel: nothing earned, the coupon goes back to the customer.
 * refunded   → POST …/refunds: points come off by the refunded amount.
 *
 * Every step runs in the background (Action Scheduler, part of WooCommerce), is safe to repeat, and tries again
 * later when WINZ cannot be reached. State lives on the order: _winz_state = pending | completed | cancelled.
 */

defined('ABSPATH') || exit;

class Winz_Orders {
	const HOOK         = 'winz_sync_order';
	const MAX_ATTEMPTS = 6;

	public static function init() {
		add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'placed_classic'), 20, 3);
		add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'placed'), 20, 1);
		add_action('woocommerce_order_status_changed', array(__CLASS__, 'status_changed'), 20, 4);
		add_action('woocommerce_order_refunded', array(__CLASS__, 'refunded'), 20, 2);
		add_action(self::HOOK, array(__CLASS__, 'run'), 10, 3);
	}

	public static function placed_classic($order_id, $posted = array(), $order = null) {
		self::placed($order ? $order : wc_get_order($order_id));
	}

	public static function placed($order) {
		if (!$order instanceof WC_Order || !Winz_Settings::get('api_key')) {
			return;
		}
		if (self::consented($order) && $order->get_customer_id()) {
			update_user_meta($order->get_customer_id(), 'winz_consent', 'yes');
		}
		self::queue($order->get_id(), 'place');
	}

	public static function status_changed($order_id, $from, $to, $order) {
		if (!Winz_Settings::get('api_key')) {
			return;
		}
		$award_on = Winz_Settings::get('award_on');
		if ($to === 'completed' || ($award_on === 'processing' && $to === 'processing')) {
			self::queue($order_id, 'complete');
		} elseif ($to === 'cancelled' || $to === 'failed') {
			self::queue($order_id, 'cancel');
		}
	}

	public static function refunded($order_id, $refund_id) {
		if (Winz_Settings::get('api_key')) {
			self::queue($order_id, 'refund', $refund_id);
		}
	}

	private static function queue($order_id, $step, $refund_id = 0, $attempt = 1, $delay = 0) {
		$args = array((int) $order_id, $step, array('refund' => (int) $refund_id, 'attempt' => (int) $attempt));
		if (function_exists('as_schedule_single_action')) {
			as_schedule_single_action(time() + $delay, self::HOOK, $args, 'winz');
		} else {
			self::run($args[0], $args[1], $args[2]);
		}
	}

	/** Background job: one step for one order. */
	public static function run($order_id, $step, $opts = array()) {
		$order = wc_get_order($order_id);
		if (!$order || $order instanceof WC_Order_Refund) {
			return;
		}
		$attempt = isset($opts['attempt']) ? (int) $opts['attempt'] : 1;
		$refund  = isset($opts['refund']) ? (int) $opts['refund'] : 0;

		switch ($step) {
			case 'place':
				$res = self::place($order);
				break;
			case 'complete':
				$res = self::complete($order);
				break;
			case 'cancel':
				$res = self::cancel($order);
				break;
			case 'refund':
				$res = self::refund($order, $refund);
				break;
			default:
				return;
		}
		if ($res === null) {
			return; // nothing to send for this order
		}
		if (Winz_Api::retryable($res) && $attempt < self::MAX_ATTEMPTS) {
			// 2, 4, 8, 16, 32 minutes.
			self::queue($order_id, $step, $refund, $attempt + 1, 60 * pow(2, $attempt));
			Winz_Settings::log($order_id, $step, __('will try again', 'winz-loyalty') . ': ' . Winz_Api::reason($res));
			return;
		}
		if (Winz_Api::ok($res)) {
			Winz_Settings::log($order_id, $step, 'OK');
		} else {
			Winz_Settings::log($order_id, $step, Winz_Api::reason($res));
			/* translators: 1: step, 2: reason */
			$order->add_order_note(sprintf(__('WINZ: could not send this order (%1$s): %2$s', 'winz-loyalty'), $step, Winz_Api::reason($res)));
		}
	}

	/** The customer ticked "Collect WINZ points" (classic checkout or the checkout block). */
	public static function consented($order) {
		if ($order->get_meta('_winz_consent') === 'yes') {
			return true;
		}
		foreach ($order->get_meta_data() as $meta) {
			$k = $meta->get_data()['key'];
			if (substr($k, -strlen('winz/consent')) === 'winz/consent' && in_array($meta->get_data()['value'], array(true, 1, '1', 'yes', 'true'), true)) {
				return true;
			}
		}
		return false;
	}

	/** Coupon codes in the order that are WINZ's (not the store's own WooCommerce coupons). */
	public static function winz_codes($order) {
		$out = array();
		foreach ($order->get_coupon_codes() as $code) {
			if (!wc_get_coupon_id_by_code($code) && Winz_Coupons::looks_like_winz($code)) {
				$out[] = $code;
			}
		}
		return $out;
	}

	private static function ref($order) {
		return 'woo-' . $order->get_id();
	}

	private static function phone($order) {
		$phone = trim((string) $order->get_billing_phone());
		if ($phone === '' && method_exists($order, 'get_shipping_phone')) {
			$phone = trim((string) $order->get_shipping_phone());
		}
		return $phone;
	}

	/** @return array|WP_Error|null null when the order is not for WINZ. */
	private static function place($order) {
		if ($order->get_meta('_winz_state')) {
			return array('status' => 200, 'body' => array()); // already sent
		}
		$codes = self::winz_codes($order);
		$phone = self::phone($order);
		if ($phone === '' || (!$codes && !self::consented($order))) {
			return null;
		}
		$ref = self::ref($order);

		// 1. The order itself, pending until it is delivered (or paid). Its WINZ coupons were held at checkout
		// (Winz_Coupons::hold), before the order could be placed.
		$res = Winz_Api::request('POST', '/v1/partner/purchases', self::purchase_body($order, $phone), $ref . '-place');
		if (!Winz_Api::ok($res)) {
			return $res;
		}
		$order->update_meta_data('_winz_state', 'pending');
		$order->save();

		// 2. The coupon is used now; a cancelled order gives it back.
		self::confirm_coupons($order, $phone);
		/* translators: %s: order reference in WINZ */
		$order->add_order_note(sprintf(__('WINZ: order sent (%s). Points are added when it is completed.', 'winz-loyalty'), $ref));

		// Already paid or delivered by the time this ran.
		$status = $order->get_status();
		if ($status === 'completed' || (Winz_Settings::get('award_on') === 'processing' && $status === 'processing')) {
			return self::complete($order);
		}
		return $res;
	}

	/**
	 * Confirms the coupons held at checkout and links them to the purchase. A hold that lapsed before this ran (WINZ
	 * was unreachable for a while) is held again under the same order reference, then confirmed.
	 */
	private static function confirm_coupons($order, $phone) {
		$ref  = self::ref($order);
		$held = $order->get_meta('_winz_holds');
		foreach ((is_array($held) ? $held : array()) as $id => $code) {
			$c = Winz_Api::request('POST', '/v1/partner/coupon-redemptions/' . rawurlencode($id) . '/confirm', array('purchaseExternalRef' => $ref));
			if (!Winz_Api::ok($c) && !Winz_Api::retryable($c) && isset($c['body']['code']) && $c['body']['code'] === 'RESERVATION_NOT_ACTIVE') {
				$again = Winz_Coupons::reserve((string) $code, $phone, $order);
				if (Winz_Api::ok($again) && !empty($again['body']['id'])) {
					$c = Winz_Api::request('POST', '/v1/partner/coupon-redemptions/' . rawurlencode($again['body']['id']) . '/confirm', array('purchaseExternalRef' => $ref));
				}
			}
			if (!Winz_Api::ok($c)) {
				/* translators: %s: reason */
				$order->add_order_note(sprintf(__('WINZ: could not mark the coupon as used: %s', 'winz-loyalty'), Winz_Api::reason($c)));
			}
		}
	}

	private static function purchase_body($order, $phone) {
		$currency = $order->get_currency();
		$lines    = array();
		foreach ($order->get_items('line_item') as $item) {
			$qty = (float) $item->get_quantity();
			if ($qty <= 0) {
				continue;
			}
			$product   = $item->get_product();
			$subtotal  = Winz_Api::to_minor($item->get_subtotal(), $currency);
			$total     = Winz_Api::to_minor($item->get_total(), $currency);
			$unit      = (int) round($subtotal / $qty);
			$sku       = $product && $product->get_sku() ? $product->get_sku() : 'wc-' . $item->get_product_id();
			$cats      = array();
			$parent_id = $product && $product->get_parent_id() ? $product->get_parent_id() : $item->get_product_id();
			foreach ((array) wp_get_post_terms($parent_id, 'product_cat', array('fields' => 'slugs')) as $slug) {
				if (is_string($slug) && $slug !== '') {
					$cats[] = substr($slug, 0, 60);
				}
			}
			$lines[] = array(
				'sku'            => substr($sku, 0, 100),
				'name'           => mb_substr($item->get_name(), 0, 200),
				'categories'     => array_slice($cats, 0, 20),
				'quantity'       => round($qty, 3),
				'unitPriceMinor' => max(0, $unit),
				// Coupons and sales are already in the line total; delivery is not part of what earns.
				'discountMinor'  => max(0, (int) round($unit * $qty) - $total),
			);
		}
		$created = $order->get_date_created();
		$when    = $created ? $created->getTimestamp() : time();
		// WINZ takes orders up to 72 hours old; an older one (sent late) is recorded as of now.
		if ($when < time() - 70 * HOUR_IN_SECONDS) {
			$when = time();
		}
		return array(
			'externalRef' => self::ref($order),
			'occurredAt'  => gmdate('Y-m-d\TH:i:s\Z', $when),
			'currency'    => $currency,
			'channel'     => 'ecommerce',
			'status'      => 'pending',
			'customer'    => array('phone' => $phone),
			'lines'       => $lines,
			'metadata'    => array('woocommerceOrder' => (string) $order->get_order_number()),
		);
	}

	private static function complete($order) {
		$state = $order->get_meta('_winz_state');
		if ($state === '') {
			$placed = self::place($order);
			// place() completes it when the order is already completed.
			return $placed;
		}
		if ($state !== 'pending') {
			return null;
		}
		$res = Winz_Api::request('POST', '/v1/partner/purchases/' . rawurlencode(self::ref($order)) . '/complete', array());
		if (Winz_Api::ok($res)) {
			$order->update_meta_data('_winz_state', 'completed');
			$order->save();
			$order->add_order_note(__('WINZ: points added to the customer\'s card.', 'winz-loyalty'));
		}
		return $res;
	}

	private static function cancel($order) {
		if ($order->get_meta('_winz_state') !== 'pending') {
			return null;
		}
		$res = Winz_Api::request('POST', '/v1/partner/purchases/' . rawurlencode(self::ref($order)) . '/cancel', array());
		if (Winz_Api::ok($res)) {
			$order->update_meta_data('_winz_state', 'cancelled');
			$order->save();
			$order->add_order_note(__('WINZ: order cancelled. No points; a coupon used for it is the customer\'s again.', 'winz-loyalty'));
		}
		return $res;
	}

	private static function refund($order, $refund_id) {
		if ($order->get_meta('_winz_state') !== 'completed' || !$refund_id) {
			return null;
		}
		$refund = wc_get_order($refund_id);
		if (!$refund) {
			return null;
		}
		$currency = $order->get_currency();
		// Only what was sent to WINZ can come back: the products, not delivery.
		$sent     = 0;
		foreach ($order->get_items('line_item') as $item) {
			$sent += Winz_Api::to_minor($item->get_total(), $currency);
		}
		$already = (int) $order->get_meta('_winz_refunded_minor');
		$amount  = min(Winz_Api::to_minor(abs((float) $refund->get_amount()), $currency), $sent - $already);
		if ($amount <= 0) {
			return null;
		}
		$res = Winz_Api::request('POST', '/v1/partner/purchases/' . rawurlencode(self::ref($order)) . '/refunds', array(
			'externalRef' => 'woo-refund-' . $refund_id,
			'occurredAt'  => gmdate('Y-m-d\TH:i:s\Z'),
			'amountMinor' => $amount,
		));
		if (Winz_Api::ok($res) && empty($res['body']['duplicate'])) {
			$order->update_meta_data('_winz_refunded_minor', $already + $amount);
			$order->save();
			$order->add_order_note(__('WINZ: refund sent; the points for it were taken off.', 'winz-loyalty'));
		}
		return $res;
	}
}
