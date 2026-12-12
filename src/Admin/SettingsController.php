<?php
/**
 * Authenticated AJAX actions for the WooCommerce SMS settings.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Admin;

use Ewa\SmsPlusReminder\Api\SmsPlusClient;
use Ewa\SmsPlusReminder\Api\SmsPlusSendResult;
use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Courier\CourierRegistry;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use Ewa\SmsPlusReminder\Scanner\UniversalOrderScanner;
use Ewa\SmsPlusReminder\Scheduler\ReminderProcessor;
use Ewa\SmsPlusReminder\Scheduler\WorkingCalendar;
use Ewa\SmsPlusReminder\Storage\LogRepository;
use Ewa\SmsPlusReminder\Support\PhoneNormalizer;
use Ewa\SmsPlusReminder\Support\Transliterator;
use WC_Order;

/** Executes explicit, nonce-protected administrative operations. */
final class SettingsController {

	private const CAPABILITY = 'manage_woocommerce';

	/** Action names used as their individual nonce scopes. */
	public const ACTIONS = [
		'ewa_smsplus_test_sms',
		'ewa_smsplus_test_connection',
		'ewa_smsplus_inspect_order',
		'ewa_smsplus_run_check',
		'ewa_smsplus_sync_statuses',
		'ewa_smsplus_purge_logs',
		'ewa_smsplus_clear_test_history',
		'ewa_smsplus_reset_circuit_breaker',
	];

	private const COURIER_NAMES = [
		'speedy' => 'Speedy',
		'econt'  => 'Econt',
		'boxnow' => 'BOX NOW',
		'pigeon' => 'Pigeon Express',
	];

	/**
	 * Use shared settings, storage, and reminder processing services.
	 *
	 * @param SettingsRepository    $settings Options and gateway pause state.
	 * @param LogRepository         $logs History retention.
	 * @param ReminderProcessor     $processor Reminder dispatch and status polling.
	 * @param SmsPlusClient         $sms SMS gateway transport.
	 * @param UniversalOrderScanner $scanner Order metadata inspection.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly LogRepository $logs,
		private readonly ReminderProcessor $processor,
		private readonly SmsPlusClient $sms = new SmsPlusClient(),
		private readonly UniversalOrderScanner $scanner = new UniversalOrderScanner()
	) {}

	/** Register authenticated admin actions. */
	public function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'wp_ajax_' . $action, [ $this, substr( $action, strlen( 'ewa_smsplus_' ) ) ] );
		}
	}


	/** Check the configured gateway key and display credit information without sending. */
	public function test_connection(): void {
		$this->authorize( 'ewa_smsplus_test_connection' );

		$settings = $this->settings->get_settings();
		$mode     = self::post_string( 'key_mode' );
		$test     = match ( $mode ) {
			'test'  => true,
			'live'  => false,
			default => (bool) $settings['dry_run'],
		};
		$draft = self::post_string( 'connection_key' );
		$key   = '' !== $draft ? $draft : (string) $settings[ $test ? 'test_api_key' : 'api_key' ];
		if ( '' === $key ) {
			wp_send_json_error( [ 'message' => __( 'Save the SMSPlus API key for the selected mode first.', 'smsplus-for-woocommerce' ) ], 409 );
		}
		if ( str_starts_with( $key, 'sk_test_' ) !== $test ) {
			wp_send_json_error( [ 'message' => __( 'Enter the sk_test_ key in the test key field and the live key in the live key field.', 'smsplus-for-woocommerce' ) ], 400 );
		}

		$account = $this->sms->get_credits( $key );
		if ( $account instanceof \WP_Error ) {
			$status = (int) $account->get_error_data();
			if ( in_array( $status, [ 401, 403 ], true ) ) {
				/* translators: %d: HTTP status code from SMSPlus. */
				$message = sprintf( __( 'SMSPlus rejected the saved key for this check (HTTP %d).', 'smsplus-for-woocommerce' ), $status );
			} elseif ( 0 !== $status ) {
				/* translators: %d: HTTP status code from SMSPlus. */
				$message = sprintf( __( 'SMSPlus did not return the credit balance (HTTP %d).', 'smsplus-for-woocommerce' ), $status );
			} elseif ( 'ewa_smsplus_credits_response' === $account->get_error_code() ) {
				$message = __( 'SMSPlus responded, but the credit balance could not be read.', 'smsplus-for-woocommerce' );
			} else {
				$message = __( 'WordPress could not reach SMSPlus. Try again or check the server connection.', 'smsplus-for-woocommerce' );
			}
			wp_send_json_error( [ 'message' => $message ], 502 );
		}
		if ( null !== $account['test_mode'] && $test !== $account['test_mode'] ) {
			wp_send_json_error( [ 'message' => __( 'SMSPlus reported a mode that does not match the saved key.', 'smsplus-for-woocommerce' ) ], 502 );
		}

		$lines = [
			$test ? __( 'SMSPlus connected in test mode.', 'smsplus-for-woocommerce' ) : __( 'SMSPlus connected in live mode.', 'smsplus-for-woocommerce' ),
			/* translators: %s: number of remaining SMS credits. */
			sprintf( __( 'Available credits: %s', 'smsplus-for-woocommerce' ), number_format_i18n( $account['credits'] ) ),
		];
		if ( null !== $account['monthly_plan'] ) {
			/* translators: %s: number of SMS credits in the monthly plan. */
			$lines[] = sprintf( __( 'Monthly credits: %s', 'smsplus-for-woocommerce' ), number_format_i18n( $account['monthly_plan'] ) );
		}
		if ( null !== $account['credits_reset_date'] ) {
			/* translators: %s: next date credits are reset (YYYY-MM-DD). */
			$lines[] = sprintf( __( 'Next credit reset: %s', 'smsplus-for-woocommerce' ), $account['credits_reset_date'] );
		}
		if ( false === $account['sms_enabled'] ) {
			$lines[] = __( 'Sending is disabled in this SMSPlus account.', 'smsplus-for-woocommerce' );
		}
		wp_send_json_success( [ 'message' => implode( ' ', $lines ) ] );
	}

	/** Send one test message to an explicitly entered number using the selected SMSPlus key. */
	public function test_sms(): void {
		$this->authorize( 'ewa_smsplus_test_sms' );

		$settings = $this->settings->get_settings();
		$phone    = PhoneNormalizer::normalize( self::post_string( 'phone' ), (string) $settings['phone_country_code'] );
		$message  = self::test_message( self::post_string( 'message' ) );
		if ( null === $phone || '' === $message ) {
			wp_send_json_error( [ 'message' => __( 'Enter a valid phone number and a message for the test SMS.', 'smsplus-for-woocommerce' ) ], 400 );
		}

		$test    = (bool) $settings['dry_run'];
		$api_key = (string) $settings[ $test ? 'test_api_key' : 'api_key' ];
		if ( '' === $api_key ) {
			wp_send_json_error( [ 'message' => __( 'Save the SMSPlus API key for the selected mode first.', 'smsplus-for-woocommerce' ) ], 409 );
		}

		$result = $this->sms->send_sms( $api_key, $phone, $settings['transliterate_latin'] ? Transliterator::to_latin( $message ) : $message );
		if ( SmsPlusSendResult::ACCEPTED === $result->outcome ) {
			$message = $test
				? __( 'SMSPlus accepted the simulation. No SMS was sent.', 'smsplus-for-woocommerce' )
				: __( 'SMSPlus accepted the test SMS for sending.', 'smsplus-for-woocommerce' );
			wp_send_json_success( [ 'message' => $message ] );
		}
		if ( SmsPlusSendResult::UNKNOWN === $result->outcome ) {
			wp_send_json_error( [ 'message' => __( 'The sending result is unknown. Check SMSPlus before trying again.', 'smsplus-for-woocommerce' ) ], 502 );
		}
		if ( SmsPlusSendResult::RATE_LIMITED === $result->outcome ) {
			wp_send_json_error( [ 'message' => __( 'SMSPlus is temporarily limiting requests. Try again later.', 'smsplus-for-woocommerce' ) ], 429 );
		}

		if ( ! $test && $result->is_fatal_auth_or_credit_error() ) {
			$this->settings->trip_circuit_breaker( $result->http_code, 'SMSPlus rejected authorization or reported insufficient credit.' );
		}
		wp_send_json_error( [ 'message' => __( 'SMSPlus rejected the test SMS. Check the settings and available credit.', 'smsplus-for-woocommerce' ) ], 502 );
	}

	/** Inspect an order's tracking identifiers, key names, and a read-only courier result. */
	public function inspect_order(): void {
		$this->authorize( 'ewa_smsplus_inspect_order' );

		$input    = self::post_string( 'order_id' );
		$order_id = 1 === preg_match( '/\A[1-9][0-9]*\z/', $input ) ? filter_var( $input, FILTER_VALIDATE_INT ) : false;
		if ( false === $order_id ) {
			wp_send_json_error( [ 'message' => __( 'Enter a valid order ID.', 'smsplus-for-woocommerce' ) ], 400 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'smsplus-for-woocommerce' ) ], 404 );
		}

		$settings         = $this->settings->get_settings();
		$scanner_settings = (array) $settings['scanner'];
		$keys             = array_filter( (array) ( $scanner_settings['meta_keys'] ?? [] ), 'is_string' );
		$pattern          = $scanner_settings['tracking_regex'] ?? null;
		$inspection       = $this->scanner->inspect_order_raw( $order, $keys, is_string( $pattern ) ? $pattern : null );
		$details          = [];

		foreach ( array_slice( $inspection['tracking'], 0, 20 ) as $candidate ) {
			$hint    = $candidate['courierHint'];
			$courier = self::COURIER_NAMES[ $hint ?? '' ] ?? __( 'courier not stated in the order', 'smsplus-for-woocommerce' );
			$number  = $candidate['trackingNumber'];
			/* translators: 1: tracking number, 2: courier. */
			$details[] = sprintf( __( 'Tracking number %1$s · %2$s', 'smsplus-for-woocommerce' ), $number, $courier );
		}

		$preview = count( $inspection['tracking'] ) > 20 ? [] : $this->courier_preview( $order, $settings );
		foreach ( $preview as $line ) {
			$details[] = $line;
		}
		if ( count( $inspection['tracking'] ) > 20 ) {
			$details[] = __( 'Only the first matching records are shown.', 'smsplus-for-woocommerce' );
		}

		wp_send_json_success(
			[
				'message' => [] === $inspection['tracking']
					? __( 'No tracking numbers were found in the order data.', 'smsplus-for-woocommerce' )
					: __( 'Tracking data found.', 'smsplus-for-woocommerce' ),
				'details' => $details,
			]
		);
	}

	/** Run the same processor as the scheduled dispatch. */
	public function run_check(): void {
		$this->authorize( 'ewa_smsplus_run_check' );

		$result = $this->processor->processBatch( true );
		wp_send_json_success(
			[
				'message' => __( 'The check is complete.', 'smsplus-for-woocommerce' ),
				'details' => [
					/* translators: %d: checked order count. */
					sprintf( __( 'Checked: %d', 'smsplus-for-woocommerce' ), $result['checked'] ),
					/* translators: %d: sent reminder count. */
					sprintf( __( 'Sent: %d', 'smsplus-for-woocommerce' ), $result['sent'] ),
					/* translators: %d: Dry-Run candidate count. */
					sprintf( __( 'Dry-Run candidates: %d', 'smsplus-for-woocommerce' ), $result['dryRun'] ),
					/* translators: %d: skipped order count. */
					sprintf( __( 'Skipped: %d', 'smsplus-for-woocommerce' ), $result['skipped'] ),
					/* translators: %d: failed attempt count. */
					sprintf( __( 'Failed: %d', 'smsplus-for-woocommerce' ), $result['failed'] ),
				],
			]
		);
	}

	/** Refresh delivery states for previously accepted reminder messages. */
	public function sync_statuses(): void {
		$this->authorize( 'ewa_smsplus_sync_statuses' );

		$changed = $this->processor->pollPendingStatuses();
		/* translators: %d: updated delivery status count. */
		wp_send_json_success( [ 'message' => sprintf( __( 'Updated delivery statuses: %d.', 'smsplus-for-woocommerce' ), $changed ) ] );
	}

	/** Clear SMS simulation history on explicit request. */
	public function clear_test_history(): void {
		$this->authorize( 'ewa_smsplus_clear_test_history' );

		$deleted = $this->logs->clear_test_history();
		if ( null === $deleted ) {
			wp_send_json_error( [ 'message' => __( 'Could not clear the test history.', 'smsplus-for-woocommerce' ) ], 500 );
		}
		/* translators: %d: number of deleted test history rows. */
		wp_send_json_success( [ 'message' => sprintf( __( 'Test history records removed: %d.', 'smsplus-for-woocommerce' ), $deleted ) ] );
	}

	/** Run the normal 90-day history retention cleanup on demand. */
	public function purge_logs(): void {
		$this->authorize( 'ewa_smsplus_purge_logs' );

		$deleted = $this->logs->purge_older_than_days();
		/* translators: %d: deleted history row count. */
		wp_send_json_success( [ 'message' => sprintf( __( 'History records removed: %d.', 'smsplus-for-woocommerce' ), $deleted ) ] );
	}

	/** Allow an administrator to resume reminders after resolving a gateway issue. */
	public function reset_circuit_breaker(): void {
		$this->authorize( 'ewa_smsplus_reset_circuit_breaker' );

		$this->settings->reset_circuit_breaker();
		wp_send_json_success( [ 'message' => __( 'The SMSPlus sending pause has been cleared.', 'smsplus-for-woocommerce' ) ] );
	}

	/**
	 * Check the capability, HTTP method, and nonce scoped to this action.
	 *
	 * @param string $action Action used when generating the nonce.
	 */
	private function authorize( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to perform this action.', 'smsplus-for-woocommerce' ) ], 403 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Strict literal comparison rejects any other request method.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_send_json_error( [ 'message' => __( 'This action requires a POST request.', 'smsplus-for-woocommerce' ) ], 405 );
		}

		$nonce = sanitize_text_field( self::post_string( 'nonce' ) );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, $action ) ) {
			wp_send_json_error( [ 'message' => __( 'The request has expired or is invalid. Reload this page.', 'smsplus-for-woocommerce' ) ], 403 );
		}
	}

	/**
	 * Read a string from POST without accepting data from the query string.
	 *
	 * @param string $field Input field name.
	 */
	private static function post_string( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- All handlers authorize before reading payloads and validate each field at its point of use.
		return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
	}

	/**
	 * Keep multiline test text and encoded URLs while removing HTML and control characters.
	 *
	 * @param string $message Explicit sample message.
	 */
	private static function test_message( string $message ): string {
		$message = html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$message = wp_strip_all_tags( $message );
		return trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message ) ?? '' );
	}

	/**
	 * Preview the courier status the reminder processor would use, without raw response bodies.
	 *
	 * A parcel waiting for pickup also reports its pickup point and whether today counts as a pickup day.
	 *
	 * @param WC_Order             $order Order to inspect.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return list<string> Report lines, empty when no courier result is available.
	 */
	private function courier_preview( WC_Order $order, array $settings ): array {
		$providers = CourierRegistry::from_settings( $settings )->get_configured_providers();
		if ( [] === $providers ) {
			return [];
		}

		$tracking = $this->processor->resolve_tracking( $order, $providers, (array) $settings['scanner'] );
		if ( null === $tracking || '' === $tracking->tracking_number || ! isset( self::COURIER_NAMES[ $tracking->provider ] ) ) {
			return [];
		}

		$status = CourierTrackingResult::state_label( $tracking->state );
		if ( '' === $status ) {
			$status = __( 'No confirmed status', 'smsplus-for-woocommerce' );
		}
		/* translators: 1: courier name, 2: tracking number, 3: shipment status. */
		$lines = [ sprintf( __( 'Courier check via %1$s · %2$s · %3$s', 'smsplus-for-woocommerce' ), self::COURIER_NAMES[ $tracking->provider ], $tracking->tracking_number, $status ) ];
		if ( CourierTrackingResult::AWAITING_PICKUP === $tracking->state ) {
			array_push( $lines, ...$this->pickup_day_lines( $tracking, $providers, $settings ) );
		}
		return $lines;
	}

	/**
	 * Describe the pickup point, where its opening days come from, and whether today is a pickup day.
	 *
	 * The courier is asked for office hours only when non-working days are skipped.
	 *
	 * @param CourierTrackingResult $tracking  Parcel waiting for pickup.
	 * @param array                 $providers Configured providers.
	 * @param array<string, mixed>  $settings  Plugin settings.
	 * @phpstan-param list<\Ewa\SmsPlusReminder\Courier\CourierProviderInterface> $providers
	 * @return list<string>
	 */
	private function pickup_day_lines( CourierTrackingResult $tracking, array $providers, array $settings ): array {
		$calendar = new WorkingCalendar( $settings );
		$schedule = $calendar->is_enabled() ? $this->processor->office_schedule( $tracking, $providers ) : null;
		$today    = current_datetime();
		$point    = match ( $tracking->pickup_point_type ) {
			'office' => __( 'Office', 'smsplus-for-woocommerce' ),
			'locker' => __( 'Locker', 'smsplus-for-woocommerce' ),
			default  => __( 'Unknown', 'smsplus-for-woocommerce' ),
		};
		if ( '' !== $tracking->pickup_point_id ) {
			$point .= ' · ' . sanitize_text_field( $tracking->pickup_point_id );
		}

		return [
			/* translators: %s: Office, Locker or Unknown, with the courier's identifier. */
			sprintf( __( 'Pickup point: %s', 'smsplus-for-woocommerce' ), $point ),
			/* translators: %s: courier or local settings. */
			sprintf( __( 'Working hours from: %s', 'smsplus-for-woocommerce' ), $calendar->uses_courier_hours( $today, $tracking, $schedule ) ? __( 'courier', 'smsplus-for-woocommerce' ) : __( 'local settings', 'smsplus-for-woocommerce' ) ),
			/* translators: %s: Yes or No. */
			sprintf( __( 'Today is a pickup day: %s', 'smsplus-for-woocommerce' ), $calendar->is_pickup_day( $today, $tracking, $schedule ) ? __( 'Yes', 'smsplus-for-woocommerce' ) : __( 'No', 'smsplus-for-woocommerce' ) ),
		];
	}
}
