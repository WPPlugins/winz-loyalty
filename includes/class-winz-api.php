<?php
/**
 * The WINZ partner API (docs/integrators/partner-api.md). Keys stay on the server; nothing here runs in the browser.
 */

defined('ABSPATH') || exit;

class Winz_Api {
	/** Minor-unit exponents that differ from 2 (WINZ stores IQD without fils). */
	const EXPONENTS = array('IQD' => 0, 'JPY' => 0, 'KRW' => 0, 'KWD' => 3, 'BHD' => 3, 'OMR' => 3, 'JOD' => 3, 'LYD' => 3, 'TND' => 3);

	/**
	 * @return array{status:int, body:array<string,mixed>|null}|WP_Error A WP_Error only when WINZ could not be reached.
	 */
	public static function request($method, $path, $body = null, $idempotency_key = null, $api_key = null) {
		$key = $api_key !== null ? $api_key : Winz_Settings::get('api_key');
		if (!$key) {
			return new WP_Error('winz_no_key', __('Paste your WINZ store key first.', 'winz-loyalty'));
		}
		$headers = array(
			'Authorization' => 'Bearer ' . $key,
			'Accept'        => 'application/json',
			'User-Agent'    => 'winz-woocommerce/' . WINZ_VERSION,
		);
		if ($body !== null) {
			$headers['Content-Type'] = 'application/json';
		}
		if ($idempotency_key) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$res = wp_remote_request(
			untrailingslashit(WINZ_API_URL) . $path,
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => $body !== null ? wp_json_encode($body) : null,
				'timeout' => 15,
			)
		);
		if (is_wp_error($res)) {
			return $res;
		}
		$decoded = json_decode(wp_remote_retrieve_body($res), true);
		return array('status' => (int) wp_remote_retrieve_response_code($res), 'body' => is_array($decoded) ? $decoded : null);
	}

	/** Worth trying again later: WINZ unreachable, busy or failing. */
	public static function retryable($res) {
		return is_wp_error($res) || $res['status'] === 429 || $res['status'] >= 500;
	}

	public static function ok($res) {
		return !is_wp_error($res) && $res['status'] >= 200 && $res['status'] < 300;
	}

	/** A short reason for an order note or the log. */
	public static function reason($res) {
		if (is_wp_error($res)) {
			return $res->get_error_message();
		}
		$code = isset($res['body']['code']) ? $res['body']['code'] : 'HTTP_' . $res['status'];
		$msg  = isset($res['body']['message']) ? $res['body']['message'] : '';
		return trim($code . ' ' . $msg);
	}

	public static function exponent($currency) {
		return isset(self::EXPONENTS[$currency]) ? self::EXPONENTS[$currency] : 2;
	}

	/** Store money (a float in the store's units) to WINZ minor units. */
	public static function to_minor($amount, $currency) {
		return (int) round(((float) $amount) * pow(10, self::exponent($currency)));
	}

	public static function from_minor($minor, $currency) {
		return ((int) $minor) / pow(10, self::exponent($currency));
	}
}
