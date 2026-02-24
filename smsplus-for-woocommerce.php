<?php
/**
 * Plugin Name: SMSPlus for WooCommerce
 * Description: Send SMS notifications to customers when WooCommerce order statuses change, powered by the SMSPlus API.
 * Version:     1.0.0
 * Author:      SMSPlus
 * Author URI:  https://smsplus.bg
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: smsplus-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SMSPLUS_WC_VERSION', '1.0.0' );
define( 'SMSPLUS_WC_PLUGIN_FILE', __FILE__ );
define( 'SMSPLUS_WC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SMSPLUS_WC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Check if WooCommerce is active before loading the plugin.
 */
function smsplus_wc_check_woocommerce() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'smsplus_wc_woocommerce_missing_notice' );
		return false;
	}
	return true;
}

/**
 * Admin notice when WooCommerce is not active.
 */
function smsplus_wc_woocommerce_missing_notice() {
	?>
	<div class="notice notice-error">
		<p>
			<?php
			printf(
				/* translators: %s: WooCommerce plugin name */
				esc_html__( '%1$sSMSPlus for WooCommerce%2$s requires %1$sWooCommerce%2$s to be installed and active.', 'smsplus-for-woocommerce' ),
				'<strong>',
				'</strong>'
			);
			?>
		</p>
	</div>
	<?php
}

/**
 * Initialize the plugin.
 */
function smsplus_wc_init() {
	if ( ! smsplus_wc_check_woocommerce() ) {
		return;
	}

	require_once SMSPLUS_WC_PLUGIN_DIR . 'includes/class-smsplus-logger.php';
	require_once SMSPLUS_WC_PLUGIN_DIR . 'includes/class-smsplus-api.php';
	require_once SMSPLUS_WC_PLUGIN_DIR . 'includes/class-smsplus-settings.php';
	require_once SMSPLUS_WC_PLUGIN_DIR . 'includes/class-smsplus-notifications.php';

	new SMSPlus_Settings();
	new SMSPlus_Notifications();
}
add_action( 'plugins_loaded', 'smsplus_wc_init' );

/**
 * Plugin activation.
 */
function smsplus_wc_activate() {
	$defaults = array(
		'smsplus_api_url'            => '',
		'smsplus_api_key'            => '',
		'smsplus_phone_field'        => 'billing_phone',
		'smsplus_enabled_processing' => 'yes',
		'smsplus_enabled_completed'  => 'yes',
		'smsplus_enabled_on-hold'    => 'yes',
		'smsplus_enabled_cancelled'  => 'yes',
		'smsplus_enabled_refunded'   => 'yes',
		'smsplus_enabled_failed'     => 'yes',
		'smsplus_template_processing' => 'Hi {first_name}, your order #{order_number} is being processed. Thank you for shopping with {site_name}!',
		'smsplus_template_completed'  => 'Hi {first_name}, great news! Your order #{order_number} has been completed. Thank you for shopping with {site_name}!',
		'smsplus_template_on-hold'    => 'Hi {first_name}, your order #{order_number} is on hold. We\'ll update you when it progresses. - {site_name}',
		'smsplus_template_cancelled'  => 'Hi {first_name}, your order #{order_number} has been cancelled. If this was a mistake, please contact us. - {site_name}',
		'smsplus_template_refunded'   => 'Hi {first_name}, your order #{order_number} has been refunded. The refund of {total} will appear in your account shortly. - {site_name}',
		'smsplus_template_failed'     => 'Hi {first_name}, unfortunately your order #{order_number} could not be processed. Please try again or contact us. - {site_name}',
	);

	foreach ( $defaults as $key => $value ) {
		if ( false === get_option( $key ) ) {
			add_option( $key, $value );
		}
	}
}
register_activation_hook( __FILE__, 'smsplus_wc_activate' );

/**
 * Plugin deactivation.
 */
function smsplus_wc_deactivate() {
	// Nothing to clean up on deactivation.
	// Full cleanup happens in uninstall.php.
}
register_deactivation_hook( __FILE__, 'smsplus_wc_deactivate' );

/**
 * Add "Settings" link on the plugins page.
 *
 * @param array $links Plugin action links.
 * @return array
 */
function smsplus_wc_plugin_action_links( $links ) {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=wc-settings&tab=smsplus' ) ),
		esc_html__( 'Settings', 'smsplus-for-woocommerce' )
	);
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'smsplus_wc_plugin_action_links' );
