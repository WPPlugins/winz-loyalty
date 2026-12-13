<?php
/**
 * Removing the plugin forgets the key and settings. Orders keep their WINZ notes; WINZ keeps the customers' cards.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('winz_settings');
delete_option('winz_shop');
delete_option('winz_log');
