<?php
/**
 * What shoppers see (design: Store / Checkout / Flow .dc.html, 2026-12-03): the "My card" button (WINZ's widget.js),
 * "Use on this order" from the card, the "Collect WINZ points" box at checkout, and a note on the order-received page.
 */

defined('ABSPATH') || exit;

class Winz_Storefront {
	const CONSENT_FIELD = 'winz/consent';

	public static function init() {
		add_action('wp_enqueue_scripts', array(__CLASS__, 'scripts'));
		add_filter('script_loader_tag', array(__CLASS__, 'widget_tag'), 10, 2);

		// Classic checkout.
		add_action('woocommerce_review_order_before_submit', array(__CLASS__, 'consent_classic'));
		add_action('woocommerce_checkout_create_order', array(__CLASS__, 'save_consent_classic'), 10, 2);
		// Checkout block (WooCommerce 8.9+).
		add_action('woocommerce_init', array(__CLASS__, 'consent_block'));
		add_filter('woocommerce_get_default_value_for_' . self::CONSENT_FIELD, array(__CLASS__, 'consent_default'), 10, 3);

		add_action('woocommerce_thankyou', array(__CLASS__, 'thank_you'), 5);
	}

	private static function lang() {
		return strpos(determine_locale(), 'ar') === 0 ? 'ar' : 'en';
	}

	public static function scripts() {
		$shop = Winz_Settings::shop();
		if (!$shop || Winz_Settings::get('show_button') !== 'yes' || is_admin()) {
			return;
		}
		wp_enqueue_script('winz-widget', untrailingslashit(WINZ_APP_URL) . '/widget.js', array(), null, array('in_footer' => true, 'strategy' => 'defer'));
		if (Winz_Settings::get('accept_coupons') === 'yes') {
			wp_enqueue_script('winz-store', plugins_url('assets/winz-store.js', WINZ_FILE), array(), WINZ_VERSION, array('in_footer' => true));
			wp_localize_script('winz-store', 'winzStore', array(
				'storeApi' => esc_url_raw(rest_url('wc/store/v1/cart/apply-coupon')),
				'nonce'    => wp_create_nonce('wc_store_api'),
				'applied'  => __('WINZ coupon added to your basket.', 'winz-loyalty'),
				'failed'   => __('This coupon could not be added. Copy the code and type it at checkout.', 'winz-loyalty'),
			));
		}
	}

	/** widget.js reads its settings from its own tag. */
	public static function widget_tag($tag, $handle) {
		if ($handle !== 'winz-widget') {
			return $tag;
		}
		$shop  = Winz_Settings::shop();
		$attrs = sprintf(
			' data-shop="%s" data-lang="%s" data-position="%s"%s',
			esc_attr($shop['slug']),
			esc_attr(self::lang()),
			Winz_Settings::get('position') === 'left' ? 'left' : 'right',
			Winz_Settings::get('accept_coupons') === 'yes' ? ' data-apply="1"' : ''
		);
		return str_replace(' src=', $attrs . ' src=', $tag);
	}

	private static function remembered() {
		return is_user_logged_in() && get_user_meta(get_current_user_id(), 'winz_consent', true) === 'yes';
	}

	public static function consent_label() {
		return __('Collect WINZ points with this order', 'winz-loyalty');
	}

	public static function consent_help() {
		return __('Your points and stamps are added to your WINZ card when your order arrives. By ticking you agree to join this store\'s loyalty program.', 'winz-loyalty');
	}

	public static function consent_classic() {
		if (!Winz_Settings::shop()) {
			return;
		}
		$checked = self::remembered();
		?>
		<p class="form-row winz-consent" style="background:#f6f5f0;border-radius:12px;padding:12px;margin:0 0 12px">
			<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" style="display:flex;gap:10px;align-items:flex-start">
				<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="winz_consent" value="1" <?php checked($checked); ?> style="margin-top:4px">
				<span><strong><?php echo esc_html(self::consent_label()); ?></strong><br><small><?php echo esc_html(self::consent_help()); ?></small></span>
			</label>
		</p>
		<?php
	}

	public static function save_consent_classic($order, $data) {
		// WooCommerce has already checked the checkout nonce.
		$order->update_meta_data('_winz_consent', !empty($_POST['winz_consent']) ? 'yes' : 'no'); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	public static function consent_block() {
		if (!function_exists('woocommerce_register_additional_checkout_field') || !Winz_Settings::shop()) {
			return;
		}
		woocommerce_register_additional_checkout_field(array(
			'id'       => self::CONSENT_FIELD,
			'label'    => self::consent_label() . ' — ' . self::consent_help(),
			'location' => 'order',
			'type'     => 'checkbox',
		));
	}

	public static function consent_default($value, $group = null, $wc_object = null) {
		return self::remembered() ? true : $value;
	}

	public static function thank_you($order_id) {
		static $shown = false;
		$order = wc_get_order($order_id);
		$shop  = Winz_Settings::shop();
		if ($shown || !$order || !$shop) {
			return;
		}
		$for_winz = Winz_Orders::consented($order) || Winz_Orders::winz_codes($order);
		if (!$for_winz || trim((string) $order->get_billing_phone()) === '') {
			return;
		}
		$shown = true;
		$paid  = Winz_Settings::get('award_on') === 'processing';
		$card  = untrailingslashit(WINZ_APP_URL) . '/m/' . rawurlencode($shop['slug']) . '?lang=' . self::lang();
		?>
		<section class="winz-thanks" style="background:#340059;color:#fff;border-radius:18px;padding:16px 18px;margin:0 0 24px;display:flex;flex-direction:column;gap:8px">
			<strong style="color:#f2ff26;font-size:1.1em"><?php esc_html_e('Your WINZ points are waiting', 'winz-loyalty'); ?></strong>
			<span><?php echo esc_html($paid ? __('Your points and stamps are added to your card once your payment is confirmed.', 'winz-loyalty') : __('Your points and stamps are added to your card when your order arrives.', 'winz-loyalty')); ?></span>
			<a href="<?php echo esc_url($card); ?>" target="_blank" rel="noopener" style="align-self:flex-start;display:inline-flex;align-items:center;min-height:44px;padding:0 18px;border-radius:999px;background:#ff7340;color:#340059;font-weight:700;text-decoration:none"><?php esc_html_e('Open my card', 'winz-loyalty'); ?></a>
			<small style="opacity:.85"><?php esc_html_e('First time with WINZ? “Open my card” asks for your phone number and finds your order by itself.', 'winz-loyalty'); ?></small>
		</section>
		<?php
	}
}
