<?php
/**
 * Plugin Name: SMSPlus for WooCommerce
 * Description: WooCommerce SMS notifications developed by Error Web Agency in collaboration with SMSPlus, the SMS API provider.
 * Version: 1.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * Author: Error Web Agency
 * Author URI: https://error.bg/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: smsplus-for-woocommerce
 * Domain Path: /languages
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'EWA_SMSPLUS_VERSION', '1.1.0' );
define( 'EWA_SMSPLUS_FILE', __FILE__ );
define( 'EWA_SMSPLUS_PATH', plugin_dir_path( __FILE__ ) );
define( 'EWA_SMSPLUS_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Ewa\\SmsPlusReminder\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

register_activation_hook( __FILE__, [ \Ewa\SmsPlusReminder\Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \Ewa\SmsPlusReminder\Plugin::class, 'deactivate' ] );

add_filter(
	'plugin_row_meta',
	/**
	 * Add the collaboration link and topics to this plugin's information.
	 *
	 * @param string[] $links Existing plugin metadata links.
	 * @param string   $file  Plugin path relative to the plugins directory.
	 * @return string[] Plugin metadata links.
	 */
	static function ( array $links, string $file ): array {
		if ( plugin_basename( __FILE__ ) !== $file ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( 'https://smsplus.bg/' ),
			esc_html__( 'SMSPlus', 'smsplus-for-woocommerce' )
		);
		$links[] = esc_html__( 'Tags: WooCommerce, SMS, parcel reminders, courier tracking, Bulgaria', 'smsplus-for-woocommerce' );

		return $links;
	},
	10,
	2
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		\Ewa\SmsPlusReminder\Plugin::instance()->boot();
	}
);
