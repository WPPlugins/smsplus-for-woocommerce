<?php
/**
 * SMSPlus Logger - wraps WooCommerce's WC_Logger.
 *
 * @package SMSPlus_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SMSPlus_Logger {

	/**
	 * Log source identifier.
	 *
	 * @var string
	 */
	const LOG_SOURCE = 'smsplus-for-woocommerce';

	/**
	 * WC_Logger instance.
	 *
	 * @var WC_Logger|null
	 */
	private static $logger = null;

	/**
	 * Get the WC_Logger instance.
	 *
	 * @return WC_Logger
	 */
	private static function get_logger() {
		if ( null === self::$logger ) {
			self::$logger = wc_get_logger();
		}
		return self::$logger;
	}

	/**
	 * Log an informational message.
	 *
	 * @param string $message The message to log.
	 */
	public static function info( $message ) {
		self::get_logger()->info( $message, array( 'source' => self::LOG_SOURCE ) );
	}

	/**
	 * Log an error message.
	 *
	 * @param string $message The message to log.
	 */
	public static function error( $message ) {
		self::get_logger()->error( $message, array( 'source' => self::LOG_SOURCE ) );
	}

	/**
	 * Log a debug message.
	 *
	 * @param string $message The message to log.
	 */
	public static function debug( $message ) {
		self::get_logger()->debug( $message, array( 'source' => self::LOG_SOURCE ) );
	}
}
