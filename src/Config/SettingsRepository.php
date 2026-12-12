<?php
/**
 * Plugin settings and circuit-breaker repository.
 *
 * @package Ewa\SmsPlusReminder\Config
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Config;

use Ewa\SmsPlusReminder\Support\Transliterator;

/**
 * Manages persisted plugin configuration and gateway circuit-breaker state in WordPress options.
 */
final class SettingsRepository {

	/**
	 * Option name storing plugin configuration.
	 */
	public const OPTION_SETTINGS      = 'ewa_smsplus_settings';
	public const OPTION_SETUP_PENDING = 'ewa_smsplus_setup_pending';

	/**
	 * Option name storing gateway circuit-breaker state.
	 */
	public const OPTION_CIRCUIT_BREAKER = 'ewa_smsplus_circuit_breaker';

	/**
	 * Order statuses that must always be excluded from reminders.
	 *
	 * @var list<string>
	 */
	public const HARD_EXCLUDED_STATUSES = [
		'completed',
		'cancelled',
		'refunded',
		'failed',
		'trash',
	];

	/**
	 * Supported courier identifiers.
	 *
	 * @var list<string>
	 */
	private const COURIER_KEYS = [
		'speedy',
		'econt',
		'boxnow',
		'pigeon',
	];

	/**
	 * Notification key for a new paid or confirmed order, sent with WooCommerce's new order email.
	 */
	public const NEW_ORDER_EVENT = '_new_order';

	// These customer message defaults stay Bulgarian for every WordPress admin locale.
	private const NEW_ORDER_TEXT    = 'Благодарим за поръчка #{order_number} в {site_name}. Ще ви уведомим, когато бъде изпратена.';
	private const STATUS_TEXT       = '{site_name}: поръчка #{order_number} вече е "{order_status}".';
	private const FIRST_REPEAT_TEXT = 'Напомняне: пратка {tracking_number} за поръчка #{order_number} все още ви очаква в {pickup_location}. Моля, вземете я.';
	private const LAST_REPEAT_TEXT  = 'Последно напомняне: пратка {tracking_number} за поръчка #{order_number} скоро ще бъде върната на подателя. Моля, вземете я от {pickup_location}.';
	private const PICKUP_TEXT       = 'Здравейте, {first_name}! Пратка {tracking_number} ({courier_name}) по поръчка #{order_number} Ви очаква вече {days_waiting} дни в {pickup_location}. Моля, вземете я навреме.';

	private const PREVIOUS_DEFAULTS = [
		'Thank you for your order #{order_number} at {site_name}. We will let you know when it ships.' => self::NEW_ORDER_TEXT,
		'{site_name}: order #{order_number} is now "{order_status}".' => self::STATUS_TEXT,
		'Reminder: parcel {tracking_number} for order #{order_number} is still waiting for you at {pickup_location}. Please pick it up.' => self::FIRST_REPEAT_TEXT,
		'Last reminder: parcel {tracking_number} for order #{order_number} will soon be returned to the sender. Please pick it up at {pickup_location}.' => self::LAST_REPEAT_TEXT,
		'Hello, {first_name}! Parcel {tracking_number} ({courier_name}) for order #{order_number} has been waiting for {days_waiting} days at {pickup_location}. Please pick it up soon.' => self::PICKUP_TEXT,
	];

	/**
	 * Check that a key names the new order event or an unprefixed Order Status that fits the history.
	 *
	 * @param string $key Candidate notification key.
	 */
	public static function is_notification_key( string $key ): bool {
		return self::NEW_ORDER_EVENT === $key || ( 'trash' !== $key && 1 === preg_match( '/\A[a-z0-9][a-z0-9_-]{0,16}\z/', $key ) );
	}

	/**
	 * Return the ready-made text for a notification that the owner has not written yet.
	 *
	 * @param string $key Notification key.
	 */
	public static function default_notification_message( string $key ): string {
		return self::NEW_ORDER_EVENT === $key
			? self::NEW_ORDER_TEXT
			: self::STATUS_TEXT;
	}

	/**
	 * Most repeat Pickup Reminders after the first one.
	 */
	public const MAX_PICKUP_REPEATS = 2;

	/**
	 * Return the ready-made text of a repeat Pickup Reminder.
	 *
	 * @param int $index Zero-based repeat index.
	 */
	public static function default_repeat_message( int $index ): string {
		return 0 === $index
			? self::FIRST_REPEAT_TEXT
			: self::LAST_REPEAT_TEXT;
	}

	/**
	 * Return canonical default settings.
	 *
	 * @return array<string, mixed>
	 */
	public function get_defaults(): array {
		return [
			'api_key'                    => '',
			'test_api_key'               => '',
			'dry_run'                    => true,
			'live_since'                 => 0,
			'standard_reminders_enabled' => true,
			'pickup_use_courier'         => false,
			'pickup_use_store_status'    => false,
			'order_notifications'        => [],
			'notification_phone_field'   => 'billing_phone',
			'sending_window_start'       => '11:00',
			'sending_window_end'         => '19:00',
			'days_threshold'             => 2,
			'store_pickup_status'        => '',
			'excluded_statuses'          => self::HARD_EXCLUDED_STATUSES,
			'phone_country_code'         => '+359',
			'transliterate_latin'        => true,
			'message_template'           => self::PICKUP_TEXT,
			'pickup_repeats'             => $this->normalize_repeats( [] ),
			'skip_closed_days'           => false,
			'working_days'               => [ 1, 2, 3, 4, 5 ],
			'extra_closed_dates'         => [],
			'couriers'                   => [
				'speedy' => [
					'enabled'          => false,
					'environment'      => 'prod',
					'username'         => '',
					'password'         => '',
					'client_system_id' => '',
				],
				'econt'  => [
					'enabled'     => false,
					'environment' => 'prod',
					'username'    => '',
					'password'    => '',
				],
				'boxnow' => [
					'enabled'       => false,
					'environment'   => 'prod',
					'client_id'     => '',
					'client_secret' => '',
					'partner_id'    => '',
				],
				'pigeon' => [
					'enabled'     => false,
					'environment' => 'prod',
					'base_url'    => 'https://api.pigeonexpress.com/v1',
					'api_key'     => '',
					'api_secret'  => '',
				],
			],
			'scanner'                    => [
				'meta_keys'      => [
					'_tracking_number',
					'_wc_shipment_tracking_items',
					'tracking_number',
					'awb',
					'speedy_bol',
					'econt_loading_num',
					'boxnow_parcel_id',
					'pigeon_reference_number',
				],
				'tracking_regex' => '/\b(\d{9,15}(?:-\d+)?)\b/',
			],
		];
	}

	/**
	 * Initialize the current option and import legacy values on the first upgraded request.
	 */
	public function ensure_defaults(): void {
		if ( false !== get_option( self::OPTION_SETTINGS, false ) ) {
			return;
		}

		$defaults = $this->get_defaults();
		$legacy   = $this->legacy_settings();
		if ( add_option( self::OPTION_SETTINGS, $this->normalize_settings( $legacy + $defaults, $defaults ), '', false ) && [] === $legacy ) {
			add_option( self::OPTION_SETUP_PENDING, 'yes', '', false );
		}
	}

	/**
	 * Read the settings contract used by SMSPlus for WooCommerce 1.0.1.
	 *
	 * @return array<string, mixed> Settings to use for a first-time upgrade.
	 */
	private function legacy_settings(): array {
		$url = get_option( 'smsplus_api_url', false );
		if ( ! is_string( $url ) ) {
			return [];
		}

		$settings = [
			'standard_reminders_enabled' => false,
			'pickup_use_courier'         => true,
			'notification_phone_field'   => get_option( 'smsplus_phone_field', 'billing_phone' ),
			'order_notifications'        => [],
		];

		$now = time();
		foreach ( [ 'processing', 'completed', 'on-hold', 'cancelled', 'refunded', 'failed' ] as $status ) {
			$legacy  = get_option( 'smsplus_template_' . $status, '' );
			$message = is_string( $legacy ) ? $this->sanitize_template( str_replace( '{status}', '{order_status}', $legacy ), '' ) : '';
			$enabled = '' !== $message && 'yes' === get_option( 'smsplus_enabled_' . $status, 'no' );

			$settings['order_notifications'][ $status ] = [
				'enabled'    => $enabled,
				'message'    => $message,
				'enabled_at' => $enabled ? $now : 0,
			];
		}

		return $settings;
	}

	/**
	 * Load and normalize persisted settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$stored = get_option( self::OPTION_SETTINGS, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		if ( [] !== $stored && ! array_key_exists( 'pickup_use_courier', $stored ) ) {
			// Earlier versions treated an omitted courier source as enabled.
			$stored['pickup_use_courier'] = true;
		}

		if ( empty( $stored['sms_alphabet_selected'] ) ) {
			$stored['transliterate_latin'] = true;
		}

		$settings = $this->normalize_settings( $stored, $this->get_defaults() );
		if (
			( '' !== $settings['api_key'] || '' !== $settings['test_api_key'] )
			&& ( $stored['smsplus_api_site'] ?? '' ) !== self::api_site()
		) {
			$settings['api_key']      = '';
			$settings['test_api_key'] = '';
			$settings['dry_run']      = true;
		}

		return $settings;
	}

	/**
	 * Identify the WordPress site that supplied credentials, regardless of request scheme.
	 */
	private static function api_site(): string {
		return hash( 'sha256', home_url( '/', 'https' ) );
	}

	/**
	 * Validate, normalize, and persist partial or full settings updates.
	 *
	 * Preserves existing secrets on masked/blank submissions unless explicitly cleared via `clear_secrets`.
	 *
	 * @param array<string, mixed> $input Submitted settings fields.
	 */
	public function update_settings( array $input ): void {
		$existing      = $this->get_settings();
		$clear_secrets = $input['clear_secrets'] ?? false;

		$merged            = $existing;
		$merged['api_key'] = SecretMasker::resolve_updated_secret(
			isset( $input['api_key'] ) ? (string) $input['api_key'] : '',
			(string) $existing['api_key'],
			$this->should_clear_secret( $clear_secrets, 'api_key' )
		);

		$test_api_key = SecretMasker::resolve_updated_secret(
			(string) ( $input['test_api_key'] ?? '' ),
			(string) $existing['test_api_key'],
			$this->should_clear_secret( $clear_secrets, 'test_api_key' )
		);
		if ( '' === $test_api_key || str_starts_with( $test_api_key, 'sk_test_' ) ) {
			$merged['test_api_key'] = $test_api_key;
		}

		$scalar_keys = [
			'dry_run',
			'standard_reminders_enabled',
			'pickup_use_courier',
			'pickup_use_store_status',
			'sending_window_start',
			'sending_window_end',
			'days_threshold',
			'store_pickup_status',
			'excluded_statuses',
			'phone_country_code',
			'notification_phone_field',
			'transliterate_latin',
			'message_template',
			'skip_closed_days',
			'working_days',
			'extra_closed_dates',
		];

		foreach ( $scalar_keys as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$merged[ $key ] = $input[ $key ];
			}
		}

		if ( array_key_exists( 'transliterate_latin', $input ) ) {
			$merged['sms_alphabet_selected'] = true;
		}
		if ( is_string( $input['message_template'] ?? null ) ) {
			$merged['message_template'] = $this->keep_original_template( $input['message_template'], (string) $existing['message_template'], (bool) $existing['transliterate_latin'] );
		}

		$existing_couriers = is_array( $existing['couriers'] ?? null ) ? $existing['couriers'] : [];
		$input_couriers    = is_array( $input['couriers'] ?? null ) ? $input['couriers'] : [];
		$merged_couriers   = $existing_couriers;

		foreach ( self::COURIER_KEYS as $courier ) {
			$current_courier = is_array( $existing_couriers[ $courier ] ?? null ) ? $existing_couriers[ $courier ] : [];
			$submitted       = is_array( $input_couriers[ $courier ] ?? null ) ? $input_couriers[ $courier ] : [];
			$next_courier    = array_merge( $current_courier, $submitted );

			foreach ( $this->get_courier_secret_fields( $courier ) as $secret_field ) {
				$submitted_secret              = isset( $submitted[ $secret_field ] ) ? (string) $submitted[ $secret_field ] : '';
				$existing_secret               = isset( $current_courier[ $secret_field ] ) ? (string) $current_courier[ $secret_field ] : '';
				$next_courier[ $secret_field ] = SecretMasker::resolve_updated_secret(
					$submitted_secret,
					$existing_secret,
					$this->should_clear_secret( $clear_secrets, $courier . '.' . $secret_field )
				);
			}

			$merged_couriers[ $courier ] = $next_courier;
		}
		$merged['couriers'] = $merged_couriers;

		if ( is_array( $input['scanner'] ?? null ) ) {
			$existing_scanner  = is_array( $existing['scanner'] ?? null ) ? $existing['scanner'] : [];
			$merged['scanner'] = array_merge( $existing_scanner, $input['scanner'] );
		}

		if ( is_array( $input['pickup_repeats'] ?? null ) ) {
			$saved_repeats = (array) $existing['pickup_repeats'];
			foreach ( $input['pickup_repeats'] as $index => $entry ) {
				if ( is_array( $entry ) && isset( $saved_repeats[ $index ] ) ) {
					if ( is_string( $entry['message'] ?? null ) ) {
						$entry['message'] = $this->keep_original_template( $entry['message'], (string) $saved_repeats[ $index ]['message'], (bool) $existing['transliterate_latin'] );
					}
					$saved_repeats[ $index ] = array_merge( (array) $saved_repeats[ $index ], array_intersect_key( $entry, array_flip( [ 'enabled', 'days', 'message' ] ) ) );
				}
			}
			$merged['pickup_repeats'] = $saved_repeats;
		}

		if ( is_array( $input['order_notifications'] ?? null ) ) {
			$merged['order_notifications'] = $this->merge_notifications( $input['order_notifications'], (array) $existing['order_notifications'], (bool) $existing['transliterate_latin'] );
		}

		// Leaving Dry-Run starts the live period; status changes from before it are never sent late.
		if ( $existing['dry_run'] && ! $this->to_bool( $merged['dry_run'] ) ) {
			$merged['live_since'] = time();
		}

		$settings = $this->normalize_settings( $merged, $existing );
		if ( '' !== $settings['api_key'] || '' !== $settings['test_api_key'] ) {
			$settings['smsplus_api_site'] = self::api_site();
		}
		update_option( self::OPTION_SETTINGS, $settings, false );
	}

	/**
	 * Apply submitted notification changes and stamp when each notification was switched on.
	 *
	 * Only status changes after that moment can send, so switching a notification on never
	 * messages customers about older orders.
	 *
	 * @param array<mixed>                        $input    Submitted notifications by key.
	 * @param array<string, array<string, mixed>> $existing Saved notifications by key.
	 * @param bool                                $latin    Whether the editor displayed the Latin script.
	 * @return array<string, array<string, mixed>>
	 */
	private function merge_notifications( array $input, array $existing, bool $latin ): array {
		$merged = $existing;
		foreach ( $input as $key => $entry ) {
			$key = (string) $key;
			if ( ! self::is_notification_key( $key ) || ! is_array( $entry ) ) {
				continue;
			}
			$saved = is_array( $existing[ $key ] ?? null ) ? $existing[ $key ] : [];
			if ( is_string( $entry['message'] ?? null ) ) {
				$entry['message'] = $this->keep_original_template( $entry['message'], (string) ( $saved['message'] ?? self::default_notification_message( $key ) ), $latin );
			}
			$next = array_merge( $saved, array_intersect_key( $entry, array_flip( [ 'enabled', 'message' ] ) ) );
			if ( ! $this->to_bool( $next['enabled'] ?? false ) ) {
				$next['enabled_at'] = 0;
			} elseif ( empty( $saved['enabled'] ) || (int) ( $saved['enabled_at'] ?? 0 ) <= 0 ) {
				$next['enabled_at'] = time();
			}
			$merged[ $key ] = $next;
		}
		return $merged;
	}

	/**
	 * Determine whether the SMSPlus API circuit breaker is currently tripped.
	 *
	 * @return bool
	 */
	public function is_circuit_breaker_tripped(): bool {
		$state = $this->get_circuit_breaker();
		return (bool) $state['tripped'];
	}

	/**
	 * Return normalized circuit-breaker state for admin diagnostics.
	 *
	 * @return array{tripped: bool, code: int, message: string, tripped_at: string}
	 */
	public function get_circuit_breaker(): array {
		$state = get_option( self::OPTION_CIRCUIT_BREAKER, [] );
		if ( ! is_array( $state ) ) {
			$state = [];
		}

		return [
			'tripped'    => ! empty( $state['tripped'] ),
			'code'       => isset( $state['code'] ) ? (int) $state['code'] : 0,
			'message'    => isset( $state['message'] ) ? (string) $state['message'] : '',
			'tripped_at' => isset( $state['tripped_at'] ) ? (string) $state['tripped_at'] : '',
		];
	}

	/**
	 * Trip the SMSPlus circuit breaker after an auth or billing failure (401/402/403).
	 *
	 * @param int    $code    HTTP status code returned by SMSPlus.
	 * @param string $message Error summary to surface in admin notices.
	 */
	public function trip_circuit_breaker( int $code, string $message ): void {
		$clean_message = $this->sanitize_single_line( $message );
		if ( strlen( $clean_message ) > 255 ) {
			$clean_message = substr( $clean_message, 0, 255 );
		}

		update_option(
			self::OPTION_CIRCUIT_BREAKER,
			[
				'tripped'    => true,
				'code'       => $code,
				'message'    => $clean_message,
				'tripped_at' => gmdate( 'Y-m-d H:i:s' ),
			],
			false
		);
	}

	/**
	 * Clear the circuit-breaker pause state.
	 */
	public function reset_circuit_breaker(): void {
		delete_option( self::OPTION_CIRCUIT_BREAKER );
	}

	/**
	 * Normalize an arbitrary settings array against safe fallback defaults.
	 *
	 * @param array<string, mixed> $raw      Candidate settings array.
	 * @param array<string, mixed> $fallback Fallback settings array.
	 * @return array<string, mixed>
	 */
	private function normalize_settings( array $raw, array $fallback ): array {
		$defaults = $this->get_defaults();

		$api_key = array_key_exists( 'api_key', $raw )
			? $this->sanitize_single_line( (string) $raw['api_key'] )
			: (string) ( $fallback['api_key'] ?? $defaults['api_key'] );

		$test_api_key = $this->sanitize_single_line( (string) ( $raw['test_api_key'] ?? $fallback['test_api_key'] ?? '' ) );
		// Preserve installations that previously put the SMSPlus test key in the only available field.
		if ( str_starts_with( $api_key, 'sk_test_' ) ) {
			$test_api_key = '' === $test_api_key ? $api_key : $test_api_key;
			$api_key      = '';
		}

		$dry_run = array_key_exists( 'dry_run', $raw )
			? $this->to_bool( $raw['dry_run'] )
			: (bool) ( $fallback['dry_run'] ?? $defaults['dry_run'] );

		$window_start = $this->sanitize_time_window(
			(string) ( $raw['sending_window_start'] ?? '' ),
			(string) ( $fallback['sending_window_start'] ?? $defaults['sending_window_start'] )
		);

		$window_end = $this->sanitize_time_window(
			(string) ( $raw['sending_window_end'] ?? '' ),
			(string) ( $fallback['sending_window_end'] ?? $defaults['sending_window_end'] )
		);

		$days_raw       = $raw['days_threshold'] ?? ( $fallback['days_threshold'] ?? $defaults['days_threshold'] );
		$days_threshold = max( 1, (int) $days_raw );

		// An empty value switches off the store-status fallback for Pickup Reminders.
		$pickup_fallback     = (string) ( $fallback['store_pickup_status'] ?? $defaults['store_pickup_status'] );
		$store_pickup_status = array_key_exists( 'store_pickup_status', $raw )
			? $this->sanitize_order_status_slug( (string) $raw['store_pickup_status'], true, '' )
			: $pickup_fallback;

		$excluded_statuses = $this->normalize_excluded_statuses(
			$raw['excluded_statuses'] ?? ( $fallback['excluded_statuses'] ?? self::HARD_EXCLUDED_STATUSES )
		);

		$phone_country_code = $this->sanitize_country_code(
			(string) ( $raw['phone_country_code'] ?? '' ),
			(string) ( $fallback['phone_country_code'] ?? $defaults['phone_country_code'] )
		);

		$transliterate_latin = array_key_exists( 'transliterate_latin', $raw )
			? $this->to_bool( $raw['transliterate_latin'] )
			: (bool) ( $fallback['transliterate_latin'] ?? $defaults['transliterate_latin'] );

		$message_template = $this->sanitize_template(
			(string) ( $raw['message_template'] ?? '' ),
			(string) ( $fallback['message_template'] ?? $defaults['message_template'] )
		);

		$couriers = $this->normalize_couriers(
			is_array( $raw['couriers'] ?? null ) ? $raw['couriers'] : [],
			is_array( $fallback['couriers'] ?? null ) ? $fallback['couriers'] : $defaults['couriers']
		);

		$scanner = $this->normalize_scanner(
			is_array( $raw['scanner'] ?? null ) ? $raw['scanner'] : [],
			is_array( $fallback['scanner'] ?? null ) ? $fallback['scanner'] : $defaults['scanner']
		);

		return [
			'api_key'                    => $api_key,
			'test_api_key'               => str_starts_with( $test_api_key, 'sk_test_' ) ? $test_api_key : '',
			'dry_run'                    => $dry_run,
			'live_since'                 => max( 0, (int) ( $raw['live_since'] ?? $fallback['live_since'] ?? 0 ) ),
			'standard_reminders_enabled' => $this->to_bool( $raw['standard_reminders_enabled'] ?? $fallback['standard_reminders_enabled'] ?? true ),
			'pickup_use_courier'         => $this->to_bool( $raw['pickup_use_courier'] ?? $fallback['pickup_use_courier'] ?? false ),
			'pickup_use_store_status'    => $this->to_bool( $raw['pickup_use_store_status'] ?? $fallback['pickup_use_store_status'] ?? false ),
			'order_notifications'        => $this->normalize_notifications( $raw['order_notifications'] ?? $fallback['order_notifications'] ?? [] ),
			'notification_phone_field'   => self::normalize_notification_phone_field( $raw['notification_phone_field'] ?? '', (string) ( $fallback['notification_phone_field'] ?? 'billing_phone' ) ),
			'sending_window_start'       => $window_start,
			'sending_window_end'         => $window_end,
			'days_threshold'             => $days_threshold,
			'store_pickup_status'        => $store_pickup_status,
			'excluded_statuses'          => $excluded_statuses,
			'phone_country_code'         => $phone_country_code,
			'transliterate_latin'        => $transliterate_latin,
			'sms_alphabet_selected'      => $this->to_bool( $raw['sms_alphabet_selected'] ?? false ),
			'message_template'           => $message_template,
			'pickup_repeats'             => $this->normalize_repeats( $raw['pickup_repeats'] ?? $fallback['pickup_repeats'] ?? [] ),
			'skip_closed_days'           => $this->to_bool( $raw['skip_closed_days'] ?? $fallback['skip_closed_days'] ?? false ),
			'working_days'               => $this->normalize_working_days( $raw['working_days'] ?? $fallback['working_days'] ?? $defaults['working_days'], (array) $defaults['working_days'] ),
			'extra_closed_dates'         => self::parse_closed_dates( $raw['extra_closed_dates'] ?? $fallback['extra_closed_dates'] ?? [] ),
			'couriers'                   => $couriers,
			'scanner'                    => $scanner,
		];
	}

	/**
	 * Normalize the ISO weekdays on which an office is assumed open. An empty list falls back to the default.
	 *
	 * @param mixed $raw      Candidate weekday numbers, 1 (Monday) to 7 (Sunday).
	 * @param array $fallback Weekdays to use when none is valid.
	 * @phpstan-param list<int> $fallback
	 * @return list<int>
	 */
	private function normalize_working_days( mixed $raw, array $fallback ): array {
		$days = [];
		foreach ( is_array( $raw ) ? $raw : [] as $day ) {
			if ( ( is_int( $day ) || ( is_string( $day ) && ctype_digit( $day ) ) ) && (int) $day >= 1 && (int) $day <= 7 ) {
				$days[] = (int) $day;
			}
		}
		$days = array_values( array_unique( $days ) );
		sort( $days );
		return [] === $days ? $fallback : $days;
	}

	/**
	 * Parse closed dates typed as DD.MM.YYYY or YYYY-MM-DD, one per line or comma separated.
	 *
	 * Invalid dates are dropped. The result is sorted and has no duplicates.
	 *
	 * @param mixed $raw Text, or a list of date strings.
	 * @return list<string> Dates as 'Y-m-d'.
	 */
	public static function parse_closed_dates( mixed $raw ): array {
		$items = is_string( $raw ) ? preg_split( '/[\r\n,;]+/', $raw ) : ( is_array( $raw ) ? $raw : [] );
		$dates = [];
		foreach ( is_array( $items ) ? $items : [] as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$item = trim( $item );
			if ( 1 === preg_match( '/\A(\d{1,2})\.(\d{1,2})\.(\d{4})\z/', $item, $parts ) ) {
				$parts = [ $parts[0], $parts[3], $parts[2], $parts[1] ];
			} elseif ( 1 !== preg_match( '/\A(\d{4})-(\d{1,2})-(\d{1,2})\z/', $item, $parts ) ) {
				continue;
			}
			if ( checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
				$dates[] = sprintf( '%04d-%02d-%02d', (int) $parts[1], (int) $parts[2], (int) $parts[3] );
			}
		}
		$dates = array_values( array_unique( $dates ) );
		sort( $dates );
		return $dates;
	}

	/**
	 * Normalize all courier sub-configurations.
	 *
	 * @param array<string, mixed> $raw      Candidate courier settings.
	 * @param array<string, mixed> $fallback Fallback courier settings.
	 * @return array<string, array<string, mixed>>
	 */
	private function normalize_couriers( array $raw, array $fallback ): array {
		$defaults   = $this->get_defaults()['couriers'];
		$normalized = [];

		foreach ( self::COURIER_KEYS as $courier ) {
			$source      = is_array( $raw[ $courier ] ?? null ) ? $raw[ $courier ] : [];
			$base        = is_array( $fallback[ $courier ] ?? null ) ? $fallback[ $courier ] : $defaults[ $courier ];
			$env_raw     = isset( $source['environment'] ) ? strtolower( trim( (string) $source['environment'] ) ) : '';
			$environment = in_array( $env_raw, [ 'prod', 'sandbox' ], true )
				? $env_raw
				: (string) ( $base['environment'] ?? 'prod' );

			$entry = [
				'enabled'     => array_key_exists( 'enabled', $source )
					? $this->to_bool( $source['enabled'] )
					: (bool) ( $base['enabled'] ?? false ),
				'environment' => $environment,
			];

			foreach ( $defaults[ $courier ] as $field => $default_value ) {
				if ( 'enabled' === $field || 'environment' === $field ) {
					continue;
				}

				$candidate = array_key_exists( $field, $source )
					? (string) $source[ $field ]
					: (string) ( $base[ $field ] ?? $default_value );

				if ( 'base_url' === $field ) {
					$entry[ $field ] = $this->sanitize_http_url(
						$candidate,
						(string) ( $base['base_url'] ?? $default_value )
					);
				} else {
					$entry[ $field ] = $this->sanitize_single_line( $candidate );
				}
			}

			$normalized[ $courier ] = $entry;
		}

		return $normalized;
	}

	/**
	 * Normalize Order Status Notifications. A notification sends only after it has been switched on.
	 *
	 * @param mixed $raw Candidate notifications by key.
	 * @return array<string, array{enabled: bool, message: string, enabled_at: int}>
	 */
	private function normalize_notifications( mixed $raw ): array {
		$notifications = [];
		foreach ( is_array( $raw ) ? $raw : [] as $key => $entry ) {
			$key = (string) $key;
			if ( ! self::is_notification_key( $key ) || ! is_array( $entry ) ) {
				continue;
			}
			$since                 = max( 0, (int) ( $entry['enabled_at'] ?? 0 ) );
			$enabled               = $since > 0 && $this->to_bool( $entry['enabled'] ?? false );
			$notifications[ $key ] = [
				'enabled'    => $enabled,
				'message'    => $this->sanitize_template( is_string( $entry['message'] ?? null ) ? $entry['message'] : '', self::default_notification_message( $key ) ),
				'enabled_at' => $enabled ? $since : 0,
			];
		}
		ksort( $notifications );
		return $notifications;
	}

	/**
	 * Normalize the repeat Pickup Reminder steps, which are off until the owner switches them on.
	 *
	 * @param mixed $raw Candidate steps.
	 * @return list<array{enabled: bool, days: int, message: string}>
	 */
	private function normalize_repeats( mixed $raw ): array {
		$raw     = is_array( $raw ) ? array_values( $raw ) : [];
		$repeats = [];
		for ( $index = 0; $index < self::MAX_PICKUP_REPEATS; $index++ ) {
			$entry     = is_array( $raw[ $index ] ?? null ) ? $raw[ $index ] : [];
			$repeats[] = [
				'enabled' => $this->to_bool( $entry['enabled'] ?? false ),
				'days'    => min( 30, max( 1, (int) ( $entry['days'] ?? 2 ) ) ),
				'message' => $this->sanitize_template( is_string( $entry['message'] ?? null ) ? $entry['message'] : '', self::default_repeat_message( $index ) ),
			];
		}
		return $repeats;
	}

	/**
	 * Normalize universal order scanner configuration.
	 *
	 * @param array<string, mixed> $raw      Candidate scanner settings.
	 * @param array<string, mixed> $fallback Fallback scanner settings.
	 * @return array{meta_keys: list<string>, tracking_regex: string}
	 */
	private function normalize_scanner( array $raw, array $fallback ): array {
		$meta_raw = $raw['meta_keys'] ?? ( $fallback['meta_keys'] ?? [] );
		if ( is_string( $meta_raw ) ) {
			$meta_raw = preg_split( '/[\r\n,]+/', $meta_raw );
		}

		$meta_keys = [];
		if ( is_array( $meta_raw ) ) {
			foreach ( $meta_raw as $key ) {
				$clean_key = $this->sanitize_single_line( (string) $key );
				if ( '' !== $clean_key ) {
					$meta_keys[] = $clean_key;
				}
			}
		}

		$meta_keys = array_values( array_unique( $meta_keys ) );
		if ( [] === $meta_keys && is_array( $fallback['meta_keys'] ?? null ) ) {
			$meta_keys = array_values( $fallback['meta_keys'] );
		}

		$regex_candidate = isset( $raw['tracking_regex'] )
			? trim( (string) $raw['tracking_regex'] )
			: (string) ( $fallback['tracking_regex'] ?? '' );

		$tracking_regex = $this->is_valid_regex( $regex_candidate )
			? $regex_candidate
			: (string) ( $fallback['tracking_regex'] ?? '' );

		return [
			'meta_keys'      => $meta_keys,
			'tracking_regex' => $tracking_regex,
		];
	}

	/**
	 * Return secret field names for a given courier key.
	 *
	 * @param string $courier Courier slug.
	 * @return list<string>
	 */
	private function get_courier_secret_fields( string $courier ): array {
		return match ( $courier ) {
			'speedy', 'econt' => [ 'password' ],
			'boxnow'          => [ 'client_secret' ],
			'pigeon'          => [ 'api_key', 'api_secret' ],
			default           => [],
		};
	}

	/**
	 * Check whether an explicit clear flag targets a given secret path.
	 *
	 * @param mixed  $clear_flag Clear flag (`bool`, list of paths, or nested map).
	 * @param string $path       Dot-delimited secret path (e.g. `api_key` or `speedy.password`).
	 * @return bool
	 */
	private function should_clear_secret( mixed $clear_flag, string $path ): bool {
		if ( true === $clear_flag || '1' === $clear_flag || 1 === $clear_flag ) {
			return true;
		}

		if ( ! is_array( $clear_flag ) ) {
			return false;
		}

		if ( in_array( $path, $clear_flag, true ) || ! empty( $clear_flag[ $path ] ) ) {
			return true;
		}

		if ( str_contains( $path, '.' ) ) {
			[ $courier, $field ] = explode( '.', $path, 2 );
			if (
				is_array( $clear_flag['couriers'][ $courier ] ?? null )
				&& ! empty( $clear_flag['couriers'][ $courier ][ $field ] )
			) {
				return true;
			}
			if (
				is_array( $clear_flag[ $courier ] ?? null )
				&& ! empty( $clear_flag[ $courier ][ $field ] )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enforce hard-excluded order statuses and normalize custom status slugs.
	 *
	 * @param mixed $statuses Candidate status list or comma-separated string.
	 * @return list<string>
	 */
	private function normalize_excluded_statuses( mixed $statuses ): array {
		if ( is_string( $statuses ) ) {
			$statuses = explode( ',', $statuses );
		}

		$normalized = self::HARD_EXCLUDED_STATUSES;
		if ( is_array( $statuses ) ) {
			foreach ( $statuses as $status ) {
				$slug = $this->sanitize_order_status_slug( (string) $status, false, '' );
				if ( '' !== $slug ) {
					$normalized[] = $slug;
				}
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Sanitize a WooCommerce order status slug with or without the `wc-` prefix.
	 *
	 * @param string $status      Candidate status string.
	 * @param bool   $with_prefix Whether to enforce the `wc-` prefix.
	 * @param string $fallback    Fallback value when candidate is empty.
	 * @return string
	 */
	private function sanitize_order_status_slug( string $status, bool $with_prefix, string $fallback ): string {
		$clean = strtolower( $this->sanitize_single_line( $status ) );
		$clean = preg_replace( '/[^a-z0-9_-]/', '', $clean );
		$clean = is_string( $clean ) ? $clean : '';

		if ( '' === $clean ) {
			return $fallback;
		}

		$bare = str_starts_with( $clean, 'wc-' ) ? substr( $clean, 3 ) : $clean;
		if ( '' === $bare ) {
			return $fallback;
		}

		return $with_prefix ? 'wc-' . $bare : $bare;
	}

	/**
	 * Validate a 24-hour `HH:MM` clock string.
	 *
	 * @param string $time     Candidate time string.
	 * @param string $fallback Fallback time string.
	 * @return string
	 */
	private function sanitize_time_window( string $time, string $fallback ): string {
		$trimmed = trim( $time );
		if ( 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $trimmed ) ) {
			return $trimmed;
		}

		return $fallback;
	}

	/**
	 * Validate an international dialing prefix (e.g. `+359`).
	 *
	 * @param string $code     Candidate dialing prefix.
	 * @param string $fallback Fallback dialing prefix.
	 * @return string
	 */
	private function sanitize_country_code( string $code, string $fallback ): string {
		$trimmed = trim( $code );
		if ( 1 === preg_match( '/^\+?(\d{1,4})$/', $trimmed, $matches ) ) {
			return '+' . $matches[1];
		}

		return $fallback;
	}

	/**
	 * Normalize the shipping, billing, or custom metadata field for status notifications.
	 *
	 * @param mixed  $value    Candidate field name.
	 * @param string $fallback Last known field name.
	 */
	private static function normalize_notification_phone_field( mixed $value, string $fallback ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[a-zA-Z0-9_-]{1,190}\z/', trim( $value ) ) ) {
			return $fallback;
		}

		$field = trim( $value );
		return in_array( $field, [ 'billing_phone', 'shipping_phone' ], true ) || str_starts_with( $field, '_' )
			? $field
			: '_' . $field;
	}

	/**
	 * Sanitize a multiline SMS message template without stripping placeholders.
	 *
	 * @param string $template Candidate template text.
	 * @param string $fallback Fallback template text.
	 * @return string
	 */
	private function sanitize_template( string $template, string $fallback ): string {
		$normalized = str_replace( [ "\r\n", "\r" ], "\n", $template );
		$cleaned    = preg_replace( '/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', '', $normalized );
		$trimmed    = trim( is_string( $cleaned ) ? $cleaned : '' );

		return '' !== $trimmed ? ( self::PREVIOUS_DEFAULTS[ $trimmed ] ?? $trimmed ) : $fallback;
	}

	/**
	 * Preserve the original script when an unchanged Latin view is saved.
	 *
	 * @param string $submitted Submitted editor text.
	 * @param string $original  Original saved template.
	 * @param bool   $latin     Whether the editor displayed Latin letters.
	 * @return string The template to retain.
	 */
	private function keep_original_template( string $submitted, string $original, bool $latin ): string {
		return $latin && $this->sanitize_template( $submitted, '' ) === Transliterator::to_latin( $original ) ? $original : $submitted;
	}

	/**
	 * Validate an HTTP or HTTPS base URL.
	 *
	 * @param string $url      Candidate URL.
	 * @param string $fallback Fallback URL.
	 * @return string
	 */
	private function sanitize_http_url( string $url, string $fallback ): string {
		$trimmed = rtrim( trim( $url ), '/' );
		if ( '' === $trimmed ) {
			return $fallback;
		}

		$validated = filter_var( $trimmed, FILTER_VALIDATE_URL );
		if ( ! is_string( $validated ) ) {
			return $fallback;
		}

		$scheme = strtolower( (string) wp_parse_url( $validated, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return $fallback;
		}

		return $validated;
	}

	/**
	 * Strip ASCII control characters and surrounding whitespace from a single-line value.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function sanitize_single_line( string $value ): string {
		$cleaned = preg_replace( '/[\x00-\x1F\x7F]/u', '', trim( $value ) );
		return is_string( $cleaned ) ? $cleaned : '';
	}

	/**
	 * Check whether a non-empty PCRE pattern compiles cleanly.
	 *
	 * @param string $pattern PCRE pattern string.
	 * @return bool
	 */
	private function is_valid_regex( string $pattern ): bool {
		if ( '' === $pattern ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Suppresses PCRE compilation warning during regex validation; immediately restored.
		set_error_handler(
			static function (): bool {
				return true;
			}
		);
		$result = preg_match( $pattern, '' );
		restore_error_handler();

		return false !== $result;
	}

	/**
	 * Convert form/option values into a strict boolean.
	 *
	 * @param mixed $value Raw input value.
	 * @return bool
	 */
	private function to_bool( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
		}

		return ! empty( $value );
	}
}
