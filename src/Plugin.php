<?php
/**
 * Main plugin lifecycle and container coordinator.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder;

use Ewa\SmsPlusReminder\Admin\SettingsPage;
use Ewa\SmsPlusReminder\Admin\SettingsController;
use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Scheduler\NotificationProcessor;
use Ewa\SmsPlusReminder\Scheduler\ReminderProcessor;
use Ewa\SmsPlusReminder\Scheduler\ReminderScheduler;
use Ewa\SmsPlusReminder\Storage\LogRepository;

/**
 * Coordinates plugin activation, deactivation, textdomain loading, and module bootstrapping.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether hooks have already been registered in this request.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Settings repository.
	 *
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private LogRepository $logs;

	/**
	 * Private constructor; obtain via Plugin::instance().
	 */
	private function __construct() {
		$this->settings = new SettingsRepository();
		$this->logs     = new LogRepository();
	}

	/**
	 * Return shared plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boot runtime hooks once per request.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		add_action(
			'init',
			function (): void {
				$this->settings->ensure_defaults();
				$this->logs->ensure_storage();
			},
			5
		);
		add_action( 'init', [ $this, 'register_bundled_translations' ], 0 );
		$processor     = new ReminderProcessor( $this->settings, $this->logs );
		$notifications = new NotificationProcessor( $this->settings, $this->logs, $processor );
		( new ReminderScheduler( $processor, $this->logs, $notifications ) )->register();

		if ( is_admin() && defined( 'EWA_SMSPLUS_FILE' ) ) {
			add_action( 'admin_init', [ $this, 'register_privacy_policy' ] );
			( new SettingsPage( $this->settings, $this->logs ) )->register( EWA_SMSPLUS_FILE );
			( new SettingsController( $this->settings, $this->logs, $processor ) )->register();
		}
	}

	/**
	 * Provide suggested text for the store's WordPress Privacy Policy Guide.
	 */
	public function register_privacy_policy(): void {
		$content  = '<p>' . esc_html__( 'We use SMSPlus to send order updates and parcel pickup reminders. When we submit an SMS, including a test submission, SMSPlus receives the recipient phone number and the message text. The text may contain details from the order or shipment, depending on the message template.', 'smsplus-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If courier tracking is enabled, the configured courier receives the order or shipment reference needed for the lookup.', 'smsplus-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Our store keeps an SMS history that can include order and shipment references, masked phone numbers, message text, and delivery status. Scheduled cleanup removes history records older than 90 days. Separate dispatch records help prevent duplicate messages.', 'smsplus-for-woocommerce' ) . '</p>';
		$content .= '<p><a href="https://smsplus.bg/bg/privacy-policy/">' . esc_html__( 'SMSPlus Privacy Policy', 'smsplus-for-woocommerce' ) . '</a></p>';

		wp_add_privacy_policy_content( 'SMSPlus for WooCommerce', $content );
	}

	/**
	 * Register the bundled catalog as a fallback for WordPress language packs.
	 */
	public function register_bundled_translations(): void {
		global $wp_textdomain_registry;

		if ( $wp_textdomain_registry instanceof \WP_Textdomain_Registry && defined( 'EWA_SMSPLUS_PATH' ) ) {
			$wp_textdomain_registry->set_custom_path( 'smsplus-for-woocommerce', EWA_SMSPLUS_PATH . 'languages' );
		}
	}

	/**
	 * Create database tables and initialize default options on plugin activation.
	 */
	public static function activate(): void {
		$plugin = self::instance();
		$plugin->logs->ensure_storage();
		$plugin->settings->ensure_defaults();
	}

	/**
	 * Clear scheduled recurring tasks and runner locks on plugin deactivation.
	 */
	public static function deactivate(): void {
		ReminderScheduler::clearScheduledHooks();
	}
}
