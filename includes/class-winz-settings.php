<?php
/**
 * WINZ settings page (design: Main.dc.html, 2026-12-03): 1. paste the store key, 2. when points are given,
 * 3. what customers see. Plus the last orders sent.
 */

defined('ABSPATH') || exit;

class Winz_Settings {
	const OPTION = 'winz_settings';
	const SHOP   = 'winz_shop';
	const LOG    = 'winz_log';

	const DEFAULTS = array(
		'api_key'        => '',
		'award_on'       => 'completed', // or 'processing'
		'show_button'    => 'yes',
		'accept_coupons' => 'yes',
		'position'       => 'right',
	);

	public static function init() {
		add_action('admin_menu', array(__CLASS__, 'menu'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'styles'));
		add_action('admin_post_winz_save', array(__CLASS__, 'save'));
		add_filter('plugin_action_links_' . plugin_basename(WINZ_FILE), function ($links) {
			array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=winz')) . '">' . esc_html__('Settings', 'winz-loyalty') . '</a>');
			return $links;
		});
	}

	public static function get($key) {
		$all = wp_parse_args(get_option(self::OPTION, array()), self::DEFAULTS);
		return isset($all[$key]) ? $all[$key] : null;
	}

	/** The connected shop from GET /v1/partner/me, or null. */
	public static function shop() {
		$shop = get_option(self::SHOP);
		return is_array($shop) && !empty($shop['slug']) ? $shop : null;
	}

	public static function log($order_id, $step, $result) {
		$log = get_option(self::LOG, array());
		array_unshift($log, array('t' => time(), 'order' => (int) $order_id, 'step' => $step, 'result' => $result));
		update_option(self::LOG, array_slice($log, 0, 30), false);
	}

	public static function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M2 4h3l2 8 3-8h0l3 8 2-8h3l-4 13h-2l-2-6-2 6H6z"/></svg>');
		add_menu_page(__('WINZ Loyalty', 'winz-loyalty'), 'WINZ', 'manage_woocommerce', 'winz', array(__CLASS__, 'page'), $icon, 56);
	}

	/** The settings page's own styles, only on that page. */
	public static function styles($hook) {
		if ($hook === 'toplevel_page_winz') {
			wp_enqueue_style('winz-admin', plugins_url('assets/winz-admin.css', WINZ_FILE), array(), WINZ_VERSION);
		}
	}

	public static function save() {
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Not allowed.', 'winz-loyalty'));
		}
		check_admin_referer('winz_save');
		$current = wp_parse_args(get_option(self::OPTION, array()), self::DEFAULTS);
		$key     = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
		// The field shows a masked key; only a newly pasted one replaces it.
		if ($key !== '' && strpos($key, '•') === false) {
			$current['api_key'] = $key;
		}
		$current['award_on']       = (isset($_POST['award_on']) && $_POST['award_on'] === 'processing') ? 'processing' : 'completed';
		$current['show_button']    = empty($_POST['show_button']) ? 'no' : 'yes';
		$current['accept_coupons'] = empty($_POST['accept_coupons']) ? 'no' : 'yes';
		$current['position']       = (isset($_POST['position']) && $_POST['position'] === 'left') ? 'left' : 'right';
		update_option(self::OPTION, $current, false);

		$status = 'saved';
		if ($current['api_key']) {
			$res = Winz_Api::request('GET', '/v1/partner/me', null, null, $current['api_key']);
			if (Winz_Api::ok($res) && isset($res['body']['shop'])) {
				update_option(self::SHOP, array_merge($res['body']['shop'], array('branch' => $res['body']['branch'], 'environment' => $res['body']['environment'], 'scopes' => $res['body']['scopes'])), false);
				$status = 'connected';
			} else {
				delete_option(self::SHOP);
				$status = is_wp_error($res) ? 'unreachable' : ($res['status'] === 401 ? 'bad_key' : (isset($res['body']['code']) && $res['body']['code'] === 'FEATURE_DISABLED' ? 'not_online' : 'error'));
			}
		}
		// The result is kept for this admin for a minute and shown once, not passed in the address.
		set_transient('winz_notice_' . get_current_user_id(), $status, MINUTE_IN_SECONDS);
		wp_safe_redirect(add_query_arg(array('page' => 'winz'), admin_url('admin.php')));
		exit;
	}

	private static function masked($key) {
		return $key ? substr($key, 0, 8) . str_repeat('•', 16) . substr($key, -4) : '';
	}

	public static function page() {
		if (!current_user_can('manage_woocommerce')) {
			return;
		}
		$s    = wp_parse_args(get_option(self::OPTION, array()), self::DEFAULTS);
		$shop = self::shop();
		$flag = (string) get_transient('winz_notice_' . get_current_user_id());
		delete_transient('winz_notice_' . get_current_user_id());
		$log  = get_option(self::LOG, array());
		$messages = array(
			'bad_key'     => __('WINZ did not accept this key. Copy it again from your WINZ dashboard.', 'winz-loyalty'),
			'unreachable' => __('Could not reach WINZ. Check the site\'s internet connection and try again.', 'winz-loyalty'),
			'not_online'  => __('This WINZ shop is not set up for online orders yet. Ask WINZ to set your shop type to "Counter + online store".', 'winz-loyalty'),
			'error'       => __('WINZ could not check this key. Try again in a minute.', 'winz-loyalty'),
		);
		?>
		<div class="wrap winz-wrap">
			<div class="winz-head"><span class="winz-mark" aria-hidden="true">W</span><h1><?php esc_html_e('WINZ: loyalty program', 'winz-loyalty'); ?></h1></div>

			<?php if (isset($messages[$flag])) : ?>
				<div class="notice notice-error"><p><?php echo esc_html($messages[$flag]); ?></p></div>
			<?php elseif ($flag === 'saved' || $flag === 'connected') : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e('Saved.', 'winz-loyalty'); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="winz_save">
				<?php wp_nonce_field('winz_save'); ?>

				<div class="winz-card">
					<h2><?php esc_html_e('1. Connect your store to WINZ', 'winz-loyalty'); ?></h2>
					<p class="winz-muted"><?php esc_html_e('Copy the store key from your WINZ dashboard (Shop → Store connection) and paste it here. Once only.', 'winz-loyalty'); ?></p>
					<p>
						<label for="winz-key"><strong><?php esc_html_e('Store key', 'winz-loyalty'); ?></strong></label><br>
						<input id="winz-key" type="text" name="api_key" class="regular-text code" dir="ltr" autocomplete="off" spellcheck="false" value="<?php echo esc_attr(self::masked($s['api_key'])); ?>">
					</p>
					<p>
						<button type="submit" class="button button-primary"><?php esc_html_e('Save and test the connection', 'winz-loyalty'); ?></button>
						<?php if ($shop) : ?>
							&nbsp;<span class="winz-ok">✓ <?php
							/* translators: %s: the shop's name in WINZ */
							echo esc_html(sprintf(__('Connected to “%s”', 'winz-loyalty'), $shop['name']));
							if (!empty($shop['branch']['name'])) {
								echo ' · ' . esc_html(sprintf(/* translators: %s: branch name */ __('branch: %s', 'winz-loyalty'), $shop['branch']['name']));
							}
							?></span>
							<?php if ($shop['environment'] === 'test') : ?>
								<br><span class="winz-muted"><?php esc_html_e('This is a test key: orders go to WINZ\'s test data, not your real customers.', 'winz-loyalty'); ?></span>
							<?php endif; ?>
							<?php if ($shop['businessModel'] === 'in_store') : ?>
								<br><span style="color:#b32d2e"><?php echo esc_html($messages['not_online']); ?></span>
							<?php endif; ?>
						<?php endif; ?>
					</p>
				</div>

				<div class="winz-card">
					<h2><?php esc_html_e('2. When does the customer get their points?', 'winz-loyalty'); ?></h2>
					<label class="winz-choice"><input type="radio" name="award_on" value="completed" <?php checked($s['award_on'], 'completed'); ?>>
						<span><strong><?php esc_html_e('When the order arrives', 'winz-loyalty'); ?></strong> <?php esc_html_e('(status “Completed”).', 'winz-loyalty'); ?> <span class="winz-muted"><?php esc_html_e('Best for cash on delivery: no points for an order that was not received.', 'winz-loyalty'); ?></span></span></label>
					<label class="winz-choice"><input type="radio" name="award_on" value="processing" <?php checked($s['award_on'], 'processing'); ?>>
						<span><strong><?php esc_html_e('When it is paid', 'winz-loyalty'); ?></strong> <?php esc_html_e('(status “Processing”).', 'winz-loyalty'); ?> <span class="winz-muted"><?php esc_html_e('For stores paid online.', 'winz-loyalty'); ?></span></span></label>
					<p class="winz-muted"><?php esc_html_e('A cancelled order earns nothing and gives its coupon back. A refunded order loses its points.', 'winz-loyalty'); ?></p>
				</div>

				<div class="winz-card">
					<h2><?php esc_html_e('3. What your customers see', 'winz-loyalty'); ?></h2>
					<label class="winz-choice"><input type="checkbox" name="show_button" value="1" <?php checked($s['show_button'], 'yes'); ?>> <?php esc_html_e('The “My card” button on every store page', 'winz-loyalty'); ?></label>
					<label class="winz-choice"><input type="checkbox" name="accept_coupons" value="1" <?php checked($s['accept_coupons'], 'yes'); ?>> <?php esc_html_e('Accept WINZ coupons in the coupon box at checkout', 'winz-loyalty'); ?></label>
					<p><label><?php esc_html_e('Button position', 'winz-loyalty'); ?>
						<select name="position">
							<option value="right" <?php selected($s['position'], 'right'); ?>><?php esc_html_e('Bottom right', 'winz-loyalty'); ?></option>
							<option value="left" <?php selected($s['position'], 'left'); ?>><?php esc_html_e('Bottom left', 'winz-loyalty'); ?></option>
						</select></label></p>
					<p class="winz-muted"><?php esc_html_e('At checkout customers see “Collect WINZ points with this order”. Only customers who tick it are sent to WINZ.', 'winz-loyalty'); ?></p>
					<p><button type="submit" class="button"><?php esc_html_e('Save', 'winz-loyalty'); ?></button></p>
				</div>
			</form>

			<?php
			$stuck = function_exists('wc_get_orders') ? wc_get_orders(array(
				'limit'        => 1,
				'return'       => 'ids',
				'status'       => array('processing', 'on-hold'),
				'date_created' => '<' . (time() - 14 * DAY_IN_SECONDS),
				'meta_key'     => '_winz_state', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => 'pending', // phpcs:ignore WordPress.DB.SlowDBQuery
			)) : array();
			if ($stuck) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e('Some orders are more than 14 days old and still not Completed. Their customers are waiting for their points: mark delivered orders as Completed.', 'winz-loyalty'); ?></p></div>
			<?php endif; ?>

			<div class="winz-card">
				<h2><?php esc_html_e('Orders sent to WINZ', 'winz-loyalty'); ?></h2>
				<?php if (!$log) : ?>
					<p class="winz-muted"><?php esc_html_e('Nothing sent yet.', 'winz-loyalty'); ?></p>
				<?php else : ?>
					<table class="winz-log">
						<?php foreach (array_slice($log, 0, 10) as $row) : ?>
							<tr>
								<td><?php $o = wc_get_order($row['order']); ?><a href="<?php echo esc_url($o ? $o->get_edit_order_url() : '#'); ?>">#<?php echo (int) $row['order']; ?></a></td>
								<td><?php echo esc_html($row['step']); ?></td>
								<td><?php echo esc_html($row['result']); ?></td>
								<td class="winz-muted"><?php echo esc_html(sprintf(/* translators: %s: time ago */ __('%s ago', 'winz-loyalty'), human_time_diff($row['t']))); ?></td>
							</tr>
						<?php endforeach; ?>
					</table>
				<?php endif; ?>
				<p><a href="<?php echo esc_url(WINZ_DASHBOARD_URL); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open the WINZ dashboard', 'winz-loyalty'); ?></a></p>
			</div>
		</div>
		<?php
	}
}
