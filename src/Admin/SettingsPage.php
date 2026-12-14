<?php
/**
 * Native WooCommerce settings tab for SMSPlus for WooCommerce.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Admin;

use Ewa\SmsPlusReminder\Api\SmsPlusClient;
use Ewa\SmsPlusReminder\Config\SecretMasker;
use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Courier\CourierRegistry;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use Ewa\SmsPlusReminder\Scheduler\MessageContext;
use Ewa\SmsPlusReminder\Scheduler\ReminderProcessor;
use Ewa\SmsPlusReminder\Storage\DispatchClaims;
use Ewa\SmsPlusReminder\Storage\LogRepository;
use Ewa\SmsPlusReminder\Support\SegmentCounter;
use Ewa\SmsPlusReminder\Support\TemplateRenderer;
use Ewa\SmsPlusReminder\Support\Transliterator;
use WC_Order;

/** Renders the WooCommerce settings sections and saves the namespaced form. */
final class SettingsPage {

	private const TAB               = 'ewa_smsplus';
	private const CAPABILITY        = 'manage_woocommerce';
	private const FORM              = 'ewa_smsplus_admin';
	private const NONCE_ACTION      = 'ewa_smsplus_save_settings';
	private const NONCE_FIELD       = 'ewa_smsplus_settings_nonce';
	private const CHECKBOXES        = [ 'dry_run', 'transliterate_latin', 'standard_reminders_enabled', 'pickup_use_courier', 'pickup_use_store_status', 'skip_closed_days' ];
	private const STATUS_SWITCHES   = 'ewa_smsplus_status_switches';
	private const CREDITS_TRANSIENT = 'ewa_smsplus_credits';
	private const SECTIONS          = [ 'pickup', 'notifications', 'connections', 'dashboard', 'advanced', 'wizard' ];
	private const HISTORY_PER_PAGE  = 20;
	private const PARAM_PAGE        = 'ewa_smsplus_history_page';
	private const PARAM_ORDER       = 'ewa_smsplus_order';
	private const PARAM_STATUS      = 'ewa_smsplus_status';
	private const PARAM_KIND        = 'ewa_smsplus_kind';
	private const PARAM_PERIOD      = 'ewa_smsplus_period';
	private const PERIODS           = [ 1, 7, 14, 30, 90 ];
	private const DEFAULT_PERIOD    = 30;

	/**
	 * WooCommerce's own statuses. Any other registered status is marked as the store's own.
	 */
	private const CORE_STATUSES = [ 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ];

	/**
	 * Folder of the official SMSPlus plugin on WordPress.org.
	 */
	private const OFFICIAL_PLUGIN_DIR = 'smsplus-for-woocommerce/';
	private const COURIER_FIELDS      = [
		'speedy' => [
			'username'         => 'text',
			'password'         => 'password',
			'client_system_id' => 'text',
		],
		'econt'  => [
			'username' => 'text',
			'password' => 'password',
		],
		'boxnow' => [
			'client_id'     => 'text',
			'client_secret' => 'password',
			'partner_id'    => 'text',
		],
		'pigeon' => [
			'base_url'   => 'url',
			'api_key'    => 'password',
			'api_secret' => 'password',
		],
	];

	/**
	 * Construct the tab with shared plugin services.
	 *
	 * @param SettingsRepository $settings Plugin settings repository.
	 * @param LogRepository|null $logs Optional shared history repository.
	 */
	public function __construct( private readonly SettingsRepository $settings, private readonly ?LogRepository $logs = null ) {}

	/**
	 * Register the WooCommerce tab, assets and Plugins screen Settings link.
	 *
	 * @param string $plugin_file Main plugin file.
	 */
	public function register( string $plugin_file ): void {
		add_filter( 'woocommerce_settings_tabs_array', [ $this, 'add_tab' ], PHP_INT_MAX );
		add_action( 'woocommerce_settings_' . self::TAB, [ $this, 'render' ] );
		add_action( 'woocommerce_settings_save_' . self::TAB, [ $this, 'save' ] );
		add_action( 'woocommerce_admin_field_' . self::STATUS_SWITCHES, [ $this, 'render_status_switches' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( $plugin_file ), [ $this, 'add_settings_link' ] );
		add_action(
			'admin_enqueue_scripts',
			fn ( string $hook ) => $this->enqueue_assets( $hook, $plugin_file )
		);
	}

	/**
	 * Add the plugin to WooCommerce's settings navigation.
	 *
	 * @param array<string, string> $tabs Existing tab titles.
	 * @return array<string, string>
	 */
	public function add_tab( array $tabs ): array {
		if ( current_user_can( self::CAPABILITY ) ) {
			unset( $tabs[ self::TAB ] );
			$tabs[ self::TAB ] = __( 'SMSPlus for WooCommerce', 'smsplus-for-woocommerce' );
		}
		return $tabs;
	}

	/**
	 * Link from the Plugins screen to the WooCommerce settings tab.
	 *
	 * @param array<int|string, string> $links Existing plugin action links.
	 * @return array<int|string, string>
	 */
	public function add_settings_link( array $links ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}
		return [
			'settings' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB ) ),
				esc_html__( 'Settings', 'smsplus-for-woocommerce' )
			),
		] + $links;
	}

	/**
	 * Load the panel's assets on the authorized WooCommerce settings screen.
	 *
	 * @param string $hook Admin screen hook suffix.
	 * @param string $plugin_file Main plugin file used for asset URLs.
	 */
	public function enqueue_assets( string $hook, string $plugin_file ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Strict literal comparison of a read-only tab selector.
		if ( 'woocommerce_page_wc-settings' !== $hook || self::TAB !== ( $_GET['tab'] ?? null ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$nonces = [];
		foreach ( SettingsController::ACTIONS as $action ) {
			$nonces[ $action ] = wp_create_nonce( $action );
		}
		$has_editors = in_array( $this->section(), [ 'pickup', 'notifications', 'wizard' ], true );
		$version     = defined( 'EWA_SMSPLUS_VERSION' ) ? EWA_SMSPLUS_VERSION : false;
		wp_enqueue_style( 'ewa-smsplus-admin', plugins_url( 'assets/css/admin.css', $plugin_file ), [], $version );
		wp_enqueue_script( 'ewa-smsplus-admin', plugins_url( 'assets/js/admin.js', $plugin_file ), [], $version, true );
		wp_localize_script(
			'ewa-smsplus-admin',
			'ewaSmsPlusAdmin',
			[
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonces'         => $nonces,
				'previewContext' => $has_editors ? $this->preview_context() : [],
				'strings'        => [
					'requestFailed'  => __( 'The request failed. Reload the page and try again.', 'smsplus-for-woocommerce' ),
					'segmentSummary' => __( '{characters} characters · {encoding} · {segments} SMS', 'smsplus-for-woocommerce' ),
					'segmentCount'   => __( '{segments} SMS', 'smsplus-for-woocommerce' ),
					'switchedOn'     => __( '{count} on', 'smsplus-for-woocommerce' ),
					'edit'           => __( 'Edit', 'smsplus-for-woocommerce' ),
					'close'          => __( 'Close', 'smsplus-for-woocommerce' ),
					'configure'      => __( 'Configure', 'smsplus-for-woocommerce' ),
					'repeatMeta'     => __( '{characters} characters · {segments} SMS', 'smsplus-for-woocommerce' ),
					'verified'       => __( 'Connection verified', 'smsplus-for-woocommerce' ),
					'keyEntered'     => __( 'Entered, connection unverified', 'smsplus-for-woocommerce' ),
					'keySaved'       => __( 'Saved, connection unverified', 'smsplus-for-woocommerce' ),
					'noKey'          => __( 'No API key', 'smsplus-for-woocommerce' ),
					'disabled'       => __( 'Switched off', 'smsplus-for-woocommerce' ),
					'noSource'       => __( 'Choose how parcels are detected', 'smsplus-for-woocommerce' ),
					'courierSource'  => __( 'Ask the courier', 'smsplus-for-woocommerce' ),
					'courierPending' => __( 'Courier selected. Check its configuration in Integrations after saving.', 'smsplus-for-woocommerce' ),
					'keyModeError'   => __( 'Enter the sk_test_ key in the test key field and the live key in the live key field.', 'smsplus-for-woocommerce' ),
					'keyMissing'     => __( 'Enter the key for the current mode or choose Set up later.', 'smsplus-for-woocommerce' ),
				],
			]
		);
	}

	/** Render the current section inside WooCommerce's existing settings form. */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$sections    = $this->sections();
		$section     = $this->section();
		$section_url = $this->section_url( ... );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Fixed read-only flag used after the nonce-protected wizard submission.
		$wizard_saved   = 'dashboard' === $section && 'done' === ( $_GET['ewa_smsplus_setup'] ?? null );
		$settings       = $this->settings->get_settings();
		$registry       = CourierRegistry::from_settings( $settings );
		$connected      = array_map( static fn ( $provider ): string => MessageContext::COURIER_NAMES[ $provider->get_slug() ] ?? $provider->get_slug(), $registry->get_configured_providers() );
		$badges         = $this->section_badges( $settings, $connected );
		$setup          = $this->setup_steps( $settings, $connected, $section );
		$wizard         = 'wizard' === $section;
		$courier_groups = $wizard || 'connections' === $section ? $this->courier_groups( $settings, $registry ) : [];
		$fields         = match ( $section ) {
			'advanced'    => $this->advanced_fields( $settings ),
			'connections', 'wizard' => $this->api_fields( $settings ),
			default       => [],
		};
		$expert_fields   = 'advanced' === $section ? $this->expert_fields( $settings ) : [];
		$circuit         = $this->settings->get_circuit_breaker();
		$official_active = $this->official_plugin_active();
		$api_key_saved   = '' !== (string) $settings[ $settings['dry_run'] ? 'test_api_key' : 'api_key' ];
		$live_key_saved  = '' !== (string) $settings['api_key'];
		$test_key_saved  = '' !== (string) $settings['test_api_key'];
		$logo_url        = defined( 'EWA_SMSPLUS_URL' ) ? EWA_SMSPLUS_URL . 'assets/images/smsplus.png' : '';
		$mismatches      = [];
		$shadow          = [];
		$pickup          = [];
		$notifications   = [];
		$history         = [];
		$history_view    = [];
		$stats           = [];
		$credits         = [];
		if ( $wizard || 'pickup' === $section || 'advanced' === $section ) {
			$pickup = $this->pickup_view( $settings, $connected );
		}
		if ( $wizard || 'notifications' === $section ) {
			$notifications = $this->notification_rows( $settings );
		} elseif ( 'dashboard' === $section ) {
			$logs         = $this->logs ?? new LogRepository();
			$statuses     = $this->status_names();
			$history_view = $this->history_view( $statuses );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only history pagination.
			$requested_page = sanitize_text_field( wp_unslash( is_string( $_GET[ self::PARAM_PAGE ] ?? null ) ? $_GET[ self::PARAM_PAGE ] : '' ) );
			$history        = $logs->query_history( max( 1, (int) $requested_page ), self::HISTORY_PER_PAGE, $history_view['filters'] );
			$stats          = $logs->dashboard_stats( $history_view['since'], (int) wp_timezone()->getOffset( current_datetime() ) );
			$shadow         = $logs->shadow_report( $history_view['since'] );
			$mismatches     = $this->status_mismatches();
			$credits        = $this->credit_view( $settings );
			add_action( 'admin_footer', [ $this, 'render_history_form' ] );
		}

		$editable = 'dashboard' !== $section;
		if ( $editable ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false );
			foreach ( array_merge( $fields, $expert_fields, ...array_column( $courier_groups, 'fields' ) ) as $field ) {
				if ( 'checkbox' === $field['type'] && ! isset( $field['custom_attributes']['data-ewa-locked'] ) ) {
					printf( '<input type="hidden" name="%s" value="0" />', esc_attr( (string) $field['field_name'] ) );
				}
			}
			if ( 'advanced' === $section ) {
				printf( '<input type="hidden" name="%s" value="" />', esc_attr( self::FORM . '[excluded_statuses][]' ) );
			}
		}
		// WooCommerce prints its own Save button below the form; the sticky bar in the layout replaces it.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce reads this flag to hide its native Save button.
		$GLOBALS['hide_save_button'] = true;

		$dry_run             = (bool) $settings['dry_run'];
		$transliterate_latin = (bool) $settings['transliterate_latin'];
		$form                = self::FORM;
		unset( $settings );
		require dirname( __DIR__, 2 ) . '/templates/admin/layout.php';
	}

	/**
	 * Read the live account's SMS credits for the Overview, cached for five minutes.
	 *
	 * Test mode never calls SMSPlus: a test key has no credit balance to report.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return array{state: string, account?: array<string, mixed>, code?: int}
	 */
	private function credit_view( array $settings ): array {
		if ( $settings['dry_run'] ) {
			return [ 'state' => 'test' ];
		}
		$key = (string) $settings['api_key'];
		if ( '' === $key ) {
			return [ 'state' => 'no_key' ];
		}

		$fingerprint = hash( 'sha256', $key );
		$cached      = get_transient( self::CREDITS_TRANSIENT );
		if ( is_array( $cached ) && ( $cached['key'] ?? null ) === $fingerprint && is_array( $cached['view'] ?? null ) ) {
			return $cached['view'];
		}

		$account = ( new SmsPlusClient() )->get_credits( $key );
		$view    = is_array( $account )
			? [
				'state'   => 'ok',
				'account' => $account,
			]
			: [
				'state' => 'error',
				'code'  => (int) $account->get_error_data(),
			];
		set_transient(
			self::CREDITS_TRANSIENT,
			[
				'key'  => $fingerprint,
				'view' => $view,
			],
			'ok' === $view['state'] ? 5 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS
		);
		return $view;
	}

	/**
	 * Print the empty GET form that the history filter controls belong to.
	 *
	 * WooCommerce wraps the tab in its own POST form and forms cannot nest, so the controls point to this
	 * form through their `form` attribute.
	 */
	public function render_history_form(): void {
		?>
		<form method="get" id="ewa-smsplus-history-form" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="wc-settings">
			<input type="hidden" name="tab" value="<?php echo esc_attr( self::TAB ); ?>">
			<input type="hidden" name="section" value="dashboard">
		</form>
		<?php
	}

	/** Save the namespaced fields through WooCommerce's settings form. */
	public function save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] )
			? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) )
			: '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Checked against fixed submit actions.
		$wizard_action = $_POST['save'] ?? '';
		if ( 'ewa_smsplus_wizard_skip' === $wizard_action ) {
			$this->close_wizard( false );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only allowlisted fields are read and sanitized or validated below.
		$submitted = $_POST[ self::FORM ] ?? null;
		if ( ! is_array( $submitted ) || [] === $submitted ) {
			return;
		}

		$input = [];
		foreach ( [ 'days_threshold', 'store_pickup_status', 'sending_window_start', 'sending_window_end', 'notification_phone_field' ] as $key ) {
			if ( is_string( $submitted[ $key ] ?? null ) ) {
				$input[ $key ] = sanitize_text_field( wp_unslash( $submitted[ $key ] ) );
			}
		}
		foreach ( self::CHECKBOXES as $key ) {
			$value = $submitted[ $key ] ?? null;
			if ( '0' === $value || '1' === $value ) {
				$input[ $key ] = '1' === $value;
			}
		}
		foreach ( [ 'api_key', 'test_api_key' ] as $key ) {
			if ( ! is_string( $submitted[ $key ] ?? null ) ) {
				continue;
			}
			$value = trim( wp_unslash( $submitted[ $key ] ) );
			if ( '' !== $value && ( 'test_api_key' === $key ) !== str_starts_with( $value, 'sk_test_' ) ) {
				\WC_Admin_Settings::add_error( __( 'Enter the sk_test_ key in the test key field and the live key in the live key field.', 'smsplus-for-woocommerce' ) );
				if ( 'ewa_smsplus_wizard_finish' === $wizard_action ) {
					return;
				}
				continue;
			}
			$input[ $key ] = $value;
		}
		if ( is_array( $submitted['excluded_statuses'] ?? null ) ) {
			$statuses = array_filter( $submitted['excluded_statuses'], 'is_string' );
			if ( [] !== $statuses ) {
				$input['excluded_statuses'] = array_map( 'sanitize_key', wp_unslash( $statuses ) );
			}
		}
		if ( is_string( $submitted['message_template'] ?? null ) ) {
			$input['message_template'] = wp_strip_all_tags( wp_unslash( $submitted['message_template'] ) );
		}
		if ( is_string( $submitted['meta_keys'] ?? null ) ) {
			$input['scanner']['meta_keys'] = sanitize_textarea_field( wp_unslash( $submitted['meta_keys'] ) );
		}
		if ( is_string( $submitted['tracking_regex'] ?? null ) ) {
			// The repository validates the pattern without changing its syntax.
			$input['scanner']['tracking_regex'] = wp_unslash( $submitted['tracking_regex'] );
		}
		if ( is_array( $submitted['couriers'] ?? null ) ) {
			$couriers = $this->parse_couriers( $submitted['couriers'] );
			if ( [] !== $couriers ) {
				$input['couriers'] = $couriers;
			}
		}
		if ( is_array( $submitted['pickup_repeats'] ?? null ) ) {
			$repeats = $this->parse_repeats( $submitted['pickup_repeats'] );
			if ( [] !== $repeats ) {
				$input['pickup_repeats'] = $repeats;
			}
		}
		if ( is_array( $submitted['working_days'] ?? null ) ) {
			$days = array_map( static fn ( string $day ): int => absint( wp_unslash( $day ) ), array_filter( $submitted['working_days'], 'is_string' ) );
			if ( [] !== $days ) {
				$input['working_days'] = $days;
			}
		}
		if ( is_string( $submitted['extra_closed_dates'] ?? null ) ) {
			$input['extra_closed_dates'] = SettingsRepository::parse_closed_dates( sanitize_textarea_field( wp_unslash( $submitted['extra_closed_dates'] ) ) );
		}
		if ( is_array( $submitted['order_notifications'] ?? null ) ) {
			$notifications = $this->parse_notifications( $submitted['order_notifications'] );
			if ( [] !== $notifications ) {
				$input['order_notifications'] = $notifications;
			}
		}

		if ( [] !== $input ) {
			if ( 'ewa_smsplus_wizard_finish' === $wizard_action ) {
				unset( $input['dry_run'] );
			}
			if ( false === ( $input['dry_run'] ?? true ) ) {
				$current = $this->settings->get_settings();
				if ( $current['dry_run'] ) {
					$key     = '' !== ( $input['api_key'] ?? '' ) ? $input['api_key'] : (string) $current['api_key'];
					$account = '' !== $key ? ( new SmsPlusClient() )->get_credits( $key ) : null;
					if ( ! is_array( $account ) || true === $account['test_mode'] || false === $account['sms_enabled'] ) {
						unset( $input['dry_run'] );
						\WC_Admin_Settings::add_error( __( 'Test mode stays on until SMSPlus verifies an active live API key.', 'smsplus-for-woocommerce' ) );
					}
				}
			}
			$this->settings->update_settings( $input );
		}
		if ( 'ewa_smsplus_wizard_finish' === $wizard_action ) {
			$this->close_wizard( true );
		}
	}

	/**
	 * Return to the Overview after a nonce-protected completion or skip.
	 *
	 * @param bool $saved Whether the administrator saved the wizard settings.
	 */
	private function close_wizard( bool $saved ): void {
		delete_option( SettingsRepository::OPTION_SETUP_PENDING );
		wp_safe_redirect( $this->section_url( 'dashboard', $saved ? [ 'ewa_smsplus_setup' => 'done' ] : [] ) );
		exit;
	}

	/**
	 * Validate the known courier fields while preserving credential characters.
	 *
	 * @param array<string, mixed> $submitted Courier form data.
	 * @return array<string, array<string, mixed>>
	 */
	private function parse_couriers( array $submitted ): array {
		$couriers = [];
		foreach ( self::COURIER_FIELDS as $slug => $fields ) {
			$entry = $submitted[ $slug ] ?? null;
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( 'speedy' === $slug && 'sandbox' === ( $entry['environment'] ?? null ) ) {
				continue;
			}
			$enabled = $entry['enabled'] ?? null;
			if ( '0' === $enabled || '1' === $enabled ) {
				$couriers[ $slug ]['enabled'] = '1' === $enabled;
			}
			$environments = 'speedy' === $slug ? [ 'prod' ] : [ 'prod', 'sandbox' ];
			if ( in_array( $entry['environment'] ?? null, $environments, true ) ) {
				$couriers[ $slug ]['environment'] = $entry['environment'];
			}
			foreach ( $fields as $name => $type ) {
				if ( ! is_string( $entry[ $name ] ?? null ) ) {
					continue;
				}
				$value                      = wp_unslash( $entry[ $name ] );
				$couriers[ $slug ][ $name ] = 'url' === $type ? esc_url_raw( $value, [ 'https' ] ) : $value;
			}
		}
		return $couriers;
	}

	/**
	 * Validate the submitted repeat Pickup Reminder steps.
	 *
	 * @param array<mixed> $input Steps by zero-based index.
	 * @return array<int, array{enabled: bool, days?: int, message?: string}>
	 */
	private function parse_repeats( array $input ): array {
		$repeats = [];
		for ( $index = 0; $index < SettingsRepository::MAX_PICKUP_REPEATS; $index++ ) {
			$entry = $input[ $index ] ?? null;
			if ( ! is_array( $entry ) || ! in_array( $entry['enabled'] ?? null, [ '0', '1' ], true ) ) {
				continue;
			}
			$repeats[ $index ] = [ 'enabled' => '1' === $entry['enabled'] ];
			if ( is_string( $entry['days'] ?? null ) ) {
				$repeats[ $index ]['days'] = absint( wp_unslash( $entry['days'] ) );
			}
			if ( is_string( $entry['message'] ?? null ) ) {
				$repeats[ $index ]['message'] = wp_strip_all_tags( wp_unslash( $entry['message'] ) );
			}
		}
		return $repeats;
	}

	/**
	 * Validate the submitted Order Status Notifications.
	 *
	 * @param array<mixed> $input Notifications by key.
	 * @return array<string, array<string, mixed>>
	 */
	private function parse_notifications( array $input ): array {
		$notifications = [];
		foreach ( $input as $key => $entry ) {
			$key = (string) $key;
			if ( ! SettingsRepository::is_notification_key( $key ) || ! is_array( $entry ) || ! in_array( $entry['enabled'] ?? null, [ '0', '1' ], true ) ) {
				continue;
			}
			$notifications[ $key ] = [ 'enabled' => '1' === $entry['enabled'] ];
			if ( is_string( $entry['message'] ?? null ) ) {
				$notifications[ $key ]['message'] = wp_strip_all_tags( wp_unslash( $entry['message'] ) );
			}
		}
		return $notifications;
	}

	/**
	 * Render the gateway settings including a masked key.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @return list<array<string, mixed>>
	 */
	private function api_fields( array $settings ): array {
		return [
			[ 'type' => 'title' ],
			$this->password_field( 'api_key', __( 'SMSPlus API key', 'smsplus-for-woocommerce' ), (string) $settings['api_key'] ),
			$this->password_field( 'test_api_key', __( 'SMSPlus test API key (sk_test_)', 'smsplus-for-woocommerce' ), (string) $settings['test_api_key'] ),
			[ 'type' => 'sectionend' ],
		];
	}

	/**
	 * Prepare the native fields for each courier configuration panel.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @param CourierRegistry      $registry Providers with saved configuration.
	 * @return array<string, array{name: string, configured: bool, enabled: bool, switch_id: string, switch_key: string, fields: list<array<string, mixed>>}>
	 */
	private function courier_groups( array $settings, CourierRegistry $registry ): array {
		$names  = [
			'speedy' => 'Speedy',
			'econt'  => 'Econt',
			'boxnow' => 'BOX NOW',
			'pigeon' => 'Pigeon Express',
		];
		$titles = [
			'username'         => __( 'Username', 'smsplus-for-woocommerce' ),
			'password'         => __( 'Password', 'smsplus-for-woocommerce' ),
			'client_system_id' => __( 'Client system ID', 'smsplus-for-woocommerce' ),
			'client_id'        => __( 'OAuth client ID', 'smsplus-for-woocommerce' ),
			'client_secret'    => __( 'OAuth client secret', 'smsplus-for-woocommerce' ),
			'partner_id'       => __( 'Partner ID', 'smsplus-for-woocommerce' ),
			'base_url'         => __( 'API base URL (HTTPS)', 'smsplus-for-woocommerce' ),
			'api_key'          => __( 'API key', 'smsplus-for-woocommerce' ),
			'api_secret'       => __( 'API secret', 'smsplus-for-woocommerce' ),
		];
		$groups = [];
		foreach ( self::COURIER_FIELDS as $slug => $config ) {
			$entry       = (array) ( $settings['couriers'][ $slug ] ?? [] );
			$prefix      = 'couriers][' . $slug . '][';
			$fields      = [ [ 'type' => 'title' ] ];
			$environment = (string) ( $entry['environment'] ?? 'prod' );
			$options     = [ 'prod' => __( 'Production', 'smsplus-for-woocommerce' ) ];
			$notice      = '';
			if ( 'speedy' !== $slug ) {
				$options['sandbox'] = __( 'Sandbox', 'smsplus-for-woocommerce' );
			} elseif ( 'sandbox' === $environment ) {
				$environment = '';
				$options     = [ '' => __( 'Select an environment', 'smsplus-for-woocommerce' ) ] + $options;
				$notice      = __( 'Speedy tracking is paused in Sandbox. Select Production and save to enable tracking.', 'smsplus-for-woocommerce' );
			}
			$fields[] = $this->field(
				$prefix . 'environment',
				__( 'Environment', 'smsplus-for-woocommerce' ),
				'select',
				$environment,
				[
					'options' => $options,
					'desc'    => $notice,
				]
			);

			foreach ( $config as $key => $type ) {
				$value = (string) ( $entry[ $key ] ?? '' );
				$field = 'password' === $type
					? $this->password_field( $prefix . $key, $titles[ $key ], $value )
					: $this->field( $prefix . $key, $titles[ $key ], $type, $value );

				if ( 'speedy' === $slug ) {
					$field['custom_attributes'] = ( $field['custom_attributes'] ?? [] ) + [
						'data-ewa-depends-on' => self::TAB . '_couriers_speedy_environment',
						'data-ewa-show-for'   => 'prod',
					];
				}
				$fields[] = $field;
			}
			$fields[]        = [ 'type' => 'sectionend' ];
			$groups[ $slug ] = [
				'name'       => $names[ $slug ],
				'configured' => true === $registry->get_provider( $slug )?->is_configured(),
				'enabled'    => ! empty( $entry['enabled'] ),
				'switch_id'  => self::TAB . '_couriers_' . $slug . '_enabled',
				'switch_key' => self::FORM . '[couriers][' . $slug . '][enabled]',
				'fields'     => $fields,
			];
		}
		return $groups;
	}

	/**
	 * Prepare the sending window, Latin letters and excluded statuses shown on the Advanced section.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @return list<array<string, mixed>>
	 */
	private function advanced_fields( array $settings ): array {
		return [
			[ 'type' => 'title' ],
			$this->field( 'sending_window_start', __( 'Send from', 'smsplus-for-woocommerce' ), 'time', (string) $settings['sending_window_start'], [ 'desc' => __( 'Times use the store timezone. Messages due outside these hours wait for the next day.', 'smsplus-for-woocommerce' ) ] ),
			$this->field( 'sending_window_end', __( 'Send until', 'smsplus-for-woocommerce' ), 'time', (string) $settings['sending_window_end'] ),
			$this->field(
				'notification_phone_field',
				__( 'Order status notification phone field', 'smsplus-for-woocommerce' ),
				'text',
				(string) $settings['notification_phone_field'],
				[ 'desc' => __( 'Use billing_phone, shipping_phone, or a custom order metadata key containing the recipient phone number.', 'smsplus-for-woocommerce' ) ]
			),
			$this->field(
				'transliterate_latin',
				__( 'Write in Latin letters', 'smsplus-for-woocommerce' ),
				'checkbox',
				$settings['transliterate_latin'] ? 'yes' : 'no',
				[ 'desc' => __( 'Convert Bulgarian Cyrillic text to Latin letters when sending. Latin text fits more characters into one SMS. Follow the guidance from SMSPlus.', 'smsplus-for-woocommerce' ) ]
			),
			$this->field(
				'excluded_statuses',
				__( 'No pickup reminder for orders in', 'smsplus-for-woocommerce' ),
				self::STATUS_SWITCHES,
				array_map( static fn ( string $status ): string => 'wc-' . $status, (array) $settings['excluded_statuses'] ),
				[
					'options' => $this->eligible_statuses( $settings ),
					'locked'  => $this->locked_statuses(),
					'desc'    => __( 'Completed, cancelled, refunded, failed and deleted orders never receive a pickup reminder.', 'smsplus-for-woocommerce' ),
				]
			),
			[ 'type' => 'sectionend' ],
		];
	}

	/**
	 * Prepare the waybill lookup settings shown in the collapsed "For advanced users" disclosure.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @return list<array<string, mixed>>
	 */
	private function expert_fields( array $settings ): array {
		$scanner = (array) $settings['scanner'];
		return [
			[ 'type' => 'title' ],
			$this->field( 'meta_keys', __( 'Where the order keeps the waybill', 'smsplus-for-woocommerce' ), 'textarea', implode( "\n", (array) ( $scanner['meta_keys'] ?? [] ) ), [ 'desc' => __( 'Filled in automatically. Change it only if the waybill is not found. Enter one key per line.', 'smsplus-for-woocommerce' ) ] ),
			$this->field( 'tracking_regex', __( 'Waybill number pattern', 'smsplus-for-woocommerce' ), 'text', (string) ( $scanner['tracking_regex'] ?? '' ) ),
			[ 'type' => 'sectionend' ],
		];
	}

	/**
	 * Return the always-excluded statuses with their labels, by prefixed key.
	 *
	 * @return array<string, string>
	 */
	private function locked_statuses(): array {
		$known  = wc_get_order_statuses();
		$locked = [];
		foreach ( SettingsRepository::HARD_EXCLUDED_STATUSES as $status ) {
			$key            = 'wc-' . $status;
			$locked[ $key ] = 'trash' === $status
				? __( 'Deleted', 'smsplus-for-woocommerce' )
				: (string) ( $known[ $key ] ?? ucfirst( $status ) );
		}
		return $locked;
	}

	/**
	 * Render the excluded statuses as on/off switches inside a WooCommerce settings row.
	 *
	 * Always-excluded statuses are shown switched on and disabled, so they are never posted.
	 *
	 * @param array<string, mixed> $field WooCommerce field definition.
	 */
	public function render_status_switches( array $field ): void {
		$selected = array_map( 'strval', (array) ( $field['value'] ?? [] ) );
		$locked   = (array) ( $field['locked'] ?? [] );
		$name     = (string) ( $field['field_name'] ?? '' ) . '[]';
		$help     = (string) ( $field['desc_tip'] ?? '' );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<?php echo esc_html( (string) ( $field['title'] ?? '' ) ); ?>
				<?php if ( '' !== $help && function_exists( 'wc_help_tip' ) ) : ?>
					<?php echo wc_help_tip( $help ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes the tip. ?>
				<?php endif; ?>
			</th>
			<td class="forminp">
				<fieldset id="<?php echo esc_attr( (string) ( $field['id'] ?? '' ) ); ?>">
					<legend class="screen-reader-text"><?php echo esc_html( (string) ( $field['title'] ?? '' ) ); ?></legend>
					<ul class="ewa-smsplus-switch-list">
						<?php foreach ( (array) ( $field['options'] ?? [] ) as $value => $label ) : ?>
							<li>
								<label class="ewa-smsplus-switch">
									<input type="checkbox" role="switch" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" <?php checked( in_array( (string) $value, $selected, true ) ); ?>>
									<span class="ewa-smsplus-switch-label"><?php echo esc_html( (string) $label ); ?></span>
								</label>
							</li>
						<?php endforeach; ?>
						<?php foreach ( $locked as $value => $label ) : ?>
							<li class="is-locked" title="<?php esc_attr_e( 'Always excluded', 'smsplus-for-woocommerce' ); ?>">
								<label class="ewa-smsplus-switch">
									<input type="checkbox" role="switch" value="<?php echo esc_attr( (string) $value ); ?>" data-ewa-locked="1" checked="checked" disabled="disabled">
									<span class="ewa-smsplus-switch-label"><?php echo esc_html( (string) $label ); ?></span>
								</label>
								<svg class="ewa-smsplus-lock" width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true" focusable="false"><rect x="3" y="7" width="10" height="7" rx="1.5"/><path d="M5 7V5a3 3 0 0 1 6 0v2"/></svg>
								<span class="screen-reader-text"><?php esc_html_e( 'Always excluded', 'smsplus-for-woocommerce' ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
					<?php if ( '' !== (string) ( $field['desc'] ?? '' ) ) : ?>
						<p class="description"><?php echo esc_html( (string) $field['desc'] ); ?></p>
					<?php endif; ?>
				</fieldset>
			</td>
		</tr>
		<?php
	}

	/**
	 * Return the store statuses that may receive a pickup reminder, by prefixed key.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @return array<string, string>
	 */
	private function eligible_statuses( array $settings ): array {
		$pickup   = (string) $settings['store_pickup_status'];
		$statuses = wc_get_order_statuses() + ( '' !== $pickup ? [ $pickup => $pickup ] : [] );
		return array_diff_key( $statuses, array_flip( array_map( static fn ( string $status ): string => 'wc-' . $status, SettingsRepository::HARD_EXCLUDED_STATUSES ) ) );
	}

	/**
	 * Prepare the Pickup Reminder card.
	 *
	 * @param array<string, mixed> $settings  Normalized plugin settings.
	 * @param string[]             $connected Names of the couriers whose API details are saved.
	 * @return array<string, mixed>
	 */
	private function pickup_view( array $settings, array $connected ): array {
		$preview  = TemplateRenderer::render( (string) $settings['message_template'], $this->preview_context(), (bool) $settings['transliterate_latin'] );
		$statuses = $this->eligible_statuses( $settings );
		$repeats  = $this->repeat_rows( $settings );
		return [
			'enabled'          => (bool) $settings['standard_reminders_enabled'],
			'days'             => (int) $settings['days_threshold'],
			'use_courier'      => (bool) $settings['pickup_use_courier'],
			'use_store_status' => (bool) $settings['pickup_use_store_status'],
			'store_status'     => (string) $settings['store_pickup_status'],
			'statuses'         => $statuses,
			'connected'        => $connected,
			'window_start'     => (string) $settings['sending_window_start'],
			'window_end'       => (string) $settings['sending_window_end'],
			'message'          => $settings['transliterate_latin'] ? Transliterator::to_latin( (string) $settings['message_template'] ) : (string) $settings['message_template'],
			'preview'          => $preview,
			'repeats'          => $repeats,
			'overview'         => $this->pickup_overview( $settings, $connected, $statuses, $repeats ),
			'skip_closed'      => (bool) $settings['skip_closed_days'],
			'working_days'     => array_map( 'intval', (array) $settings['working_days'] ),
			'weekdays'         => [
				1 => __( 'Monday', 'smsplus-for-woocommerce' ),
				2 => __( 'Tuesday', 'smsplus-for-woocommerce' ),
				3 => __( 'Wednesday', 'smsplus-for-woocommerce' ),
				4 => __( 'Thursday', 'smsplus-for-woocommerce' ),
				5 => __( 'Friday', 'smsplus-for-woocommerce' ),
				6 => __( 'Saturday', 'smsplus-for-woocommerce' ),
				7 => __( 'Sunday', 'smsplus-for-woocommerce' ),
			],
			'closed_dates'     => implode(
				"\n",
				array_map(
					static fn ( string $date ): string => implode( '.', array_reverse( explode( '-', $date ) ) ),
					array_map( 'strval', (array) $settings['extra_closed_dates'] )
				)
			),
		] + $this->segment_summary( $preview );
	}

	/**
	 * Describe in plain language what the saved Pickup Reminder settings will do.
	 *
	 * @param array<string, mixed>       $settings  Normalized plugin settings.
	 * @param string[]                   $connected Names of the connected couriers.
	 * @param array<string, string>      $statuses  Store statuses by key.
	 * @param list<array<string, mixed>> $repeats Prepared repeat rows.
	 * @return list<string>
	 */
	private function pickup_overview( array $settings, array $connected, array $statuses, array $repeats ): array {
		$days    = (int) $settings['days_threshold'];
		$skip    = (bool) $settings['skip_closed_days'];
		$sources = [];
		if ( $settings['pickup_use_courier'] && [] !== $connected ) {
			$sources[] = sprintf(
				/* translators: %s: names of the connected couriers. */
				__( 'parcels that %s reports as waiting at an office or locker', 'smsplus-for-woocommerce' ),
				implode( ', ', $connected )
			);
		}
		$status = (string) $settings['store_pickup_status'];
		if ( $settings['pickup_use_store_status'] && '' !== $status ) {
			$sources[] = sprintf(
				/* translators: %s: name of the store order status. */
				__( 'orders in the status "%s"', 'smsplus-for-woocommerce' ),
				(string) ( $statuses[ $status ] ?? $status )
			);
		}

		$lines = [];
		if ( [] === $sources ) {
			$lines[] = __( 'No source is active yet. Switch on the courier check with a connected courier, or choose a store status.', 'smsplus-for-woocommerce' );
		} else {
			$lines[] = sprintf(
				/* translators: %s: list of the parcel sources. */
				__( 'Watching: %s.', 'smsplus-for-woocommerce' ),
				implode( '; ', $sources )
			);
		}
		$lines[] = $skip
			? sprintf(
				/* translators: %s: number of working days. */
				_n( 'The first SMS is sent after %s working day of waiting (parcels in an office).', 'The first SMS is sent after %s working days of waiting (parcels in an office).', $days, 'smsplus-for-woocommerce' ),
				number_format_i18n( $days )
			)
			: sprintf(
				/* translators: %s: number of days. */
				_n( 'The first SMS is sent after %s day of waiting.', 'The first SMS is sent after %s days of waiting.', $days, 'smsplus-for-woocommerce' ),
				number_format_i18n( $days )
			);
		$lines[] = sprintf(
			/* translators: 1: sending window start time, 2: sending window end time. */
			__( 'SMS are sent only between %1$s and %2$s (store timezone).', 'smsplus-for-woocommerce' ),
			(string) $settings['sending_window_start'],
			(string) $settings['sending_window_end']
		);
		if ( $skip ) {
			$lines[] = __( 'Parcels in a locker are counted every day, including weekends and holidays.', 'smsplus-for-woocommerce' );
		}

		$steps = [];
		foreach ( $repeats as $repeat ) {
			if ( ! empty( $repeat['enabled'] ) ) {
				$steps[] = sprintf(
					/* translators: 1: reminder number, 2: number of days after the previous reminder. */
					_n( 'no. %1$s after %2$s more day', 'no. %1$s after %2$s more days', (int) $repeat['days'], 'smsplus-for-woocommerce' ),
					number_format_i18n( (int) $repeat['number'] ),
					number_format_i18n( (int) $repeat['days'] )
				);
			}
		}
		$lines[] = [] === $steps
			? __( 'Repeat reminders: off.', 'smsplus-for-woocommerce' )
			: sprintf(
				/* translators: %s: list of the repeat reminders. */
				__( 'Repeat reminders: %s.', 'smsplus-for-woocommerce' ),
				implode( '; ', $steps )
			);
		$lines[] = $settings['dry_run']
			? __( 'Test mode is on: nothing is sent to customers, and the Dashboard shows what would have been sent.', 'smsplus-for-woocommerce' )
			: __( 'Test mode is off: SMS are sent to customers.', 'smsplus-for-woocommerce' );
		return $lines;
	}

	/**
	 * Prepare the setup steps bar shown above every section.
	 *
	 * @param array<string, mixed> $settings  Normalized plugin settings.
	 * @param string[]             $connected Names of the connected couriers.
	 * @param string               $section   Current section.
	 * @return array{steps: list<array{number: int, label: string, section: string, status: string, state: string, done: bool}>, done: int, total: int, complete: bool}
	 */
	private function setup_steps( array $settings, array $connected, string $section ): array {
		$days     = (int) $settings['days_threshold'];
		$has_key  = '' !== (string) $settings['api_key'];
		$sources  = ( $settings['pickup_use_courier'] && [] !== $connected ) || ( $settings['pickup_use_store_status'] && '' !== (string) $settings['store_pickup_status'] );
		$pickup   = (bool) $settings['standard_reminders_enabled'] && $sources;
		$notices  = $this->enabled_notification_count( $settings );
		$live     = ! $settings['dry_run'];
		$pickup_s = __( 'Switched off', 'smsplus-for-woocommerce' );
		if ( $pickup ) {
			$pickup_s = sprintf(
				/* translators: %s: number of days a parcel waits before the first reminder. */
				_n( 'On, %s day', 'On, %s days', $days, 'smsplus-for-woocommerce' ),
				number_format_i18n( $days )
			);
		} elseif ( $settings['standard_reminders_enabled'] ) {
			$pickup_s = __( 'Choose how parcels are detected', 'smsplus-for-woocommerce' );
		}

		$steps = [
			[
				'label'   => __( 'SMSPlus connection', 'smsplus-for-woocommerce' ),
				'section' => 'connections',
				'status'  => $has_key ? __( 'API key saved', 'smsplus-for-woocommerce' ) : __( 'Enter the API key', 'smsplus-for-woocommerce' ),
				'done'    => $has_key,
			],
			[
				'label'   => __( 'Couriers', 'smsplus-for-woocommerce' ),
				'section' => 'connections',
				'status'  => [] !== $connected
					? sprintf(
						/* translators: %s: names of the connected couriers. */
						__( 'Connected: %s', 'smsplus-for-woocommerce' ),
						implode( ', ', $connected )
					)
					: __( 'No courier connected', 'smsplus-for-woocommerce' ),
				'done'    => [] !== $connected,
			],
			[
				'label'   => __( 'Pickup reminder', 'smsplus-for-woocommerce' ),
				'section' => 'pickup',
				'status'  => $pickup_s,
				'done'    => $pickup,
			],
			[
				'label'   => __( 'Status notifications', 'smsplus-for-woocommerce' ),
				'section' => 'notifications',
				'status'  => $notices > 0 ? str_replace( '{count}', (string) $notices, __( '{count} on', 'smsplus-for-woocommerce' ) ) : __( 'Optional', 'smsplus-for-woocommerce' ),
				'done'    => true,
			],
			[
				'label'   => __( 'Test period', 'smsplus-for-woocommerce' ),
				'section' => 'dashboard',
				'status'  => $live ? __( 'Finished', 'smsplus-for-woocommerce' ) : __( 'Check the Dashboard for 2–3 days', 'smsplus-for-woocommerce' ),
				'done'    => $live,
			],
			[
				'label'   => __( 'Go live', 'smsplus-for-woocommerce' ),
				'section' => 'dashboard' === $section ? 'pickup' : $section,
				'status'  => $live ? __( 'Sending is on', 'smsplus-for-woocommerce' ) : __( 'Switch off test mode', 'smsplus-for-woocommerce' ),
				'done'    => $live,
			],
		];

		$current = false;
		$done    = 0;
		foreach ( $steps as $index => $step ) {
			$steps[ $index ]['number'] = $index + 1;
			if ( $step['done'] ) {
				$steps[ $index ]['state'] = 'done';
				++$done;
			} elseif ( ! $current ) {
				$steps[ $index ]['state'] = 'current';
				$current                  = true;
			} else {
				$steps[ $index ]['state'] = 'todo';
			}
		}
		return [
			'steps'    => $steps,
			'done'     => $done,
			'total'    => count( $steps ),
			'complete' => count( $steps ) === $done,
		];
	}

	/**
	 * Count the Order Status Notifications that are switched on.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 */
	private function enabled_notification_count( array $settings ): int {
		$on = 0;
		foreach ( (array) $settings['order_notifications'] as $key => $entry ) {
			if ( SettingsRepository::is_notification_key( (string) $key ) && is_array( $entry ) && ! empty( $entry['enabled'] ) ) {
				++$on;
			}
		}
		return $on;
	}

	/**
	 * Prepare the repeat Pickup Reminder steps for the editor.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @return list<array{number: int, enabled: bool, days: int, message: string, preview: string, when: string, meta: string, summary: string, segments: int}>
	 */
	private function repeat_rows( array $settings ): array {
		$rows = [];
		foreach ( array_values( (array) $settings['pickup_repeats'] ) as $index => $repeat ) {
			$repeat  = is_array( $repeat ) ? $repeat : [];
			$message = (string) ( $repeat['message'] ?? SettingsRepository::default_repeat_message( $index ) );
			$days    = (int) ( $repeat['days'] ?? 2 );
			$preview = TemplateRenderer::render( $message, $this->preview_context(), (bool) $settings['transliterate_latin'] );
			$summary = $this->segment_summary( $preview );
			$rows[]  = [
				'number'  => $index + 2,
				'enabled' => ! empty( $repeat['enabled'] ),
				'days'    => $days,
				'message' => $settings['transliterate_latin'] ? Transliterator::to_latin( $message ) : $message,
				'preview' => $preview,
				'when'    => 0 === $index
					? sprintf(
						/* translators: %s: number of days. */
						_n( '%s day after the first reminder', '%s days after the first reminder', $days, 'smsplus-for-woocommerce' ),
						number_format_i18n( $days )
					)
					: sprintf(
						/* translators: 1: number of days, 2: number of the previous reminder. */
						_n( '%1$s day after no. %2$s', '%1$s days after no. %2$s', $days, 'smsplus-for-woocommerce' ),
						number_format_i18n( $days ),
						number_format_i18n( $index + 1 )
					),
			] + $summary;
		}
		return $rows;
	}

	/**
	 * Describe the encoding and SMS count of a rendered message for the no-JavaScript view.
	 *
	 * @param string $text Rendered message.
	 * @return array{summary: string, meta: string, segments: int}
	 */
	private function segment_summary( string $text ): array {
		$measure = SegmentCounter::analyze( $text );
		return [
			'meta'     => strtr(
				__( '{characters} characters · {segments} SMS', 'smsplus-for-woocommerce' ),
				[
					'{characters}' => (string) $measure['length'],
					'{segments}'   => (string) $measure['segments'],
				]
			),
			'summary'  => strtr(
				__( '{characters} characters · {encoding} · {segments} SMS', 'smsplus-for-woocommerce' ),
				[
					'{characters}' => (string) $measure['length'],
					'{encoding}'   => $measure['encoding'],
					'{segments}'   => (string) $measure['segments'],
				]
			),
			'segments' => $measure['segments'],
		];
	}

	/**
	 * Prepare one row per store status, after the new order row, for the notification table.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @return list<array{key: string, label: string, own: bool, available: bool, enabled: bool, message: string, preview: string, summary: string, segments: int}>
	 */
	private function notification_rows( array $settings ): array {
		$saved = (array) $settings['order_notifications'];
		$rows  = [ SettingsRepository::NEW_ORDER_EVENT => __( 'New order', 'smsplus-for-woocommerce' ) ];
		foreach ( wc_get_order_statuses() as $status => $label ) {
			$slug = str_starts_with( (string) $status, 'wc-' ) ? substr( (string) $status, 3 ) : (string) $status;
			if ( 'checkout-draft' !== $slug ) {
				$rows[ $slug ] = (string) $label;
			}
		}
		$list = [];
		foreach ( $rows as $key => $label ) {
			$entry      = is_array( $saved[ $key ] ?? null ) ? $saved[ $key ] : [];
			$message    = (string) ( $entry['message'] ?? SettingsRepository::default_notification_message( (string) $key ) );
			$sms_status = SettingsRepository::NEW_ORDER_EVENT === $key ? 'Нова поръчка' : MessageContext::status_label( (string) $key, $label );
			$preview    = TemplateRenderer::render( $message, [ 'order_status' => $sms_status ] + $this->preview_context(), (bool) $settings['transliterate_latin'] );
			$list[]     = [
				'key'        => (string) $key,
				'label'      => $label,
				'own'        => SettingsRepository::NEW_ORDER_EVENT !== $key && ! in_array( $key, self::CORE_STATUSES, true ),
				'available'  => SettingsRepository::is_notification_key( (string) $key ),
				'enabled'    => ! empty( $entry['enabled'] ),
				'message'    => $settings['transliterate_latin'] ? Transliterator::to_latin( $message ) : $message,
				'sms_status' => $sms_status,
				'preview'    => $preview,
			] + $this->segment_summary( $preview );
		}
		return $list;
	}

	/**
	 * Return store status names by unprefixed key, for history labels.
	 *
	 * @return array<string, string>
	 */
	private function status_names(): array {
		$names = [ SettingsRepository::NEW_ORDER_EVENT => __( 'New order', 'smsplus-for-woocommerce' ) ];
		foreach ( wc_get_order_statuses() as $status => $label ) {
			$names[ str_starts_with( (string) $status, 'wc-' ) ? substr( (string) $status, 3 ) : (string) $status ] = (string) $label;
		}
		return $names;
	}

	/** Detect an active official SMSPlus plugin, which could send a second SMS for the same order. */
	private function official_plugin_active(): bool {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		$current = defined( 'EWA_SMSPLUS_FILE' ) ? plugin_basename( EWA_SMSPLUS_FILE ) : '';
		foreach ( $active as $plugin ) {
			if ( is_string( $plugin ) && $plugin !== $current && str_starts_with( $plugin, self::OFFICIAL_PLUGIN_DIR ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build a WooCommerce password field that never receives the raw credential.
	 *
	 * @param string $key   Setting key.
	 * @param string $title Field label.
	 * @param string $value Stored credential.
	 * @return array<string, mixed>
	 */
	private function password_field( string $key, string $title, string $value ): array {
		return $this->field(
			$key,
			$title,
			'password',
			'',
			[
				'desc'              => __( 'Leave blank to keep the saved value.', 'smsplus-for-woocommerce' ),
				'placeholder'       => SecretMasker::mask( $value ),
				'custom_attributes' => [ 'autocomplete' => 'new-password' ],
			]
		);
	}

	/**
	 * Build a WooCommerce field with a stable HTML ID and namespaced form name.
	 *
	 * @param string               $key   Setting key, with ][ between nested keys.
	 * @param string               $title Field label.
	 * @param string               $type  WooCommerce field type.
	 * @param int|string|string[]  $value Current value.
	 * @param array<string, mixed> $args  Additional WooCommerce field attributes.
	 * @return array<string, mixed>
	 */
	private function field( string $key, string $title, string $type, int|string|array $value, array $args = [] ): array {
		$help = $args['help'] ?? $this->field_help( $key );
		unset( $args['help'] );
		if ( 'checkbox' === $type ) {
			// Every true/false setting is a switch; the native checkbox stays for posting and accessibility.
			$args['custom_attributes'] = [ 'role' => 'switch' ] + (array) ( $args['custom_attributes'] ?? [] );
		}
		return [
			'id'         => self::TAB . '_' . str_replace( '][', '_', $key ),
			'field_name' => self::FORM . '[' . $key . ']',
			'title'      => $title,
			'type'       => $type,
			'value'      => $value,
			'desc_tip'   => 'checkbox' === $type ? false : $help,
			'tooltip'    => 'checkbox' === $type ? $help : '',
		] + $args;
	}

	/**
	 * Explain each setting using WooCommerce's native help icon.
	 *
	 * @param string $key Setting key, including nested courier keys.
	 */
	private function field_help( string $key ): string {
		if ( str_starts_with( $key, 'couriers][' ) ) {
			[ , $courier, $field ] = explode( '][', $key );
			if ( 'enabled' === $field ) {
				return __( 'Enable tracking to show the courier API settings. Tracking checks read shipment status and never create shipping labels.', 'smsplus-for-woocommerce' );
			}
			if ( 'environment' === $field ) {
				return __( 'Use Production for your courier account. Sandbox requires separate test credentials. Speedy has no verified sandbox endpoint, so its Sandbox setting disables API calls.', 'smsplus-for-woocommerce' );
			}
			if ( 'client_system_id' === $field ) {
				return __( 'Optional Speedy integration identifier. Leave blank unless Speedy supplied one for your account.', 'smsplus-for-woocommerce' );
			}
			if ( 'partner_id' === $field ) {
				return __( 'Optional BOX NOW partner identifier. Enter it only if BOX NOW instructed you to use one.', 'smsplus-for-woocommerce' );
			}
			if ( 'base_url' === $field ) {
				return __( 'Use the HTTPS API address supplied by Pigeon Express. The default production address is https://api.pigeonexpress.com/v1. Select Sandbox only with test credentials.', 'smsplus-for-woocommerce' );
			}
			return match ( $courier ) {
				'speedy' => __( 'Enter the Speedy Web API account credentials supplied by Speedy. Ask your account manager to enable API access. Leave a saved password blank to keep it.', 'smsplus-for-woocommerce' ),
				'econt'  => __( 'Enter the Econt integration account credentials supplied by Econt. Production and demo accounts can differ. Leave a saved password blank to keep it.', 'smsplus-for-woocommerce' ),
				'boxnow' => __( 'Request an OAuth client ID and client secret from BOX NOW for this store. Use credentials for the selected environment. Leave a saved secret blank to keep it.', 'smsplus-for-woocommerce' ),
				default => __( 'Copy the API key and API secret supplied by Pigeon Express for this store. Both are required. Leave saved secrets blank to keep them.', 'smsplus-for-woocommerce' ),
			};
		}

		return match ( $key ) {
			'api_key'              => __( 'Copy the API key from your SMSPlus account or request it from SMSPlus support. Save it before a live test. Leave blank to keep the saved key.', 'smsplus-for-woocommerce' ),
			'test_api_key'         => __( 'Copy the key starting with sk_test_ from your SMSPlus account.', 'smsplus-for-woocommerce' ),
			'sending_window_start' => __( 'Earliest time to send reminders, using the timezone in WordPress Settings. Choose a start time earlier than the end time.', 'smsplus-for-woocommerce' ),
			'sending_window_end'   => __( 'Stop sending reminders at this time, using the store timezone. Orders still waiting are checked again during the next sending window.', 'smsplus-for-woocommerce' ),
			'excluded_statuses'    => __( 'Select any additional order statuses that must never receive reminders. Completed, cancelled, refunded, failed and deleted orders are always excluded.', 'smsplus-for-woocommerce' ),
			'meta_keys'            => __( 'Enter one order or shipping metadata key per line. Keep the defaults unless your shipping integration stores tracking under another key. Use Order Inspector below to find key names.', 'smsplus-for-woocommerce' ),
			'tracking_regex'       => __( 'Advanced setting for recognizing tracking numbers. Keep the default unless your courier uses a different format. The first capturing group should contain the complete tracking number.', 'smsplus-for-woocommerce' ),
			'transliterate_latin'  => __( 'Convert Bulgarian Cyrillic letters to Latin letters before sending. This can reduce SMS segments. The preview shows the converted text and the resulting segment count.', 'smsplus-for-woocommerce' ),
			default               => __( 'Save your changes before testing this setting.', 'smsplus-for-woocommerce' ),
		};
	}

	/**
	 * Read the Status Mismatch report, leaving out orders whose status changed since the last check.
	 *
	 * The report is read-only: the plugin never changes these orders.
	 *
	 * @return list<array{order: string, edit_url: string, kind: string, order_status: string, courier: string, shipment_state: string, tracking_number: string, seen_at: int}>
	 */
	private function status_mismatches(): array {
		$stored = get_option( ReminderProcessor::MISMATCH_OPTION, [] );
		$rows   = [];
		foreach ( is_array( $stored ) ? $stored : [] as $order_id => $entry ) {
			$order = is_array( $entry ) ? wc_get_order( (int) $order_id ) : null;
			if ( ! $order instanceof WC_Order || $order->get_status() !== ( $entry['order_status'] ?? null ) ) {
				continue;
			}
			$rows[] = [
				'order'           => '#' . $order->get_order_number(),
				'edit_url'        => $order->get_edit_order_url(),
				'kind'            => (string) ( $entry['kind'] ?? '' ),
				'order_status'    => wc_get_order_status_name( $order->get_status() ),
				'courier'         => (string) ( $entry['courier'] ?? '' ),
				'shipment_state'  => CourierTrackingResult::state_label( (string) ( $entry['shipment_state'] ?? '' ) ),
				'tracking_number' => (string) ( $entry['tracking_number'] ?? '' ),
				'seen_at'         => (int) ( $entry['seen_at'] ?? 0 ),
			];
		}
		return $rows;
	}

	/**
	 * Return the allowlisted sections and their localized labels.
	 *
	 * @return array<string, string>
	 */
	private function sections(): array {
		return [
			'dashboard'     => __( 'Overview', 'smsplus-for-woocommerce' ),
			'notifications' => __( 'Notifications', 'smsplus-for-woocommerce' ),
			'pickup'        => __( 'Reminders', 'smsplus-for-woocommerce' ),
			'connections'   => __( 'Integrations', 'smsplus-for-woocommerce' ),
			'advanced'      => __( 'Settings', 'smsplus-for-woocommerce' ),
		];
	}

	/**
	 * Small count badges for the section tabs.
	 *
	 * @param array<string, mixed> $settings  Normalized plugin settings.
	 * @param string[]             $connected Names of the connected couriers.
	 * @return array<string, string>
	 */
	private function section_badges( array $settings, array $connected ): array {
		$badges = [];
		$on     = $this->enabled_notification_count( $settings );
		if ( $on > 0 ) {
			$badges['notifications'] = str_replace( '{count}', (string) $on, __( '{count} on', 'smsplus-for-woocommerce' ) );
		}
		if ( [] !== $connected ) {
			$badges['connections'] = implode( ', ', $connected );
		}
		return $badges;
	}

	/** Select a known section from WooCommerce's read-only navigation. */
	private function section(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only an exact allowlisted display section is selected.
		$value = $_GET['section'] ?? '';
		if ( 'messages' === $value ) {
			// The former Messages section is now the Pickup reminder section.
			return 'pickup';
		}
		if ( is_string( $value ) && in_array( $value, self::SECTIONS, true ) ) {
			return $value;
		}
		return 'yes' === get_option( SettingsRepository::OPTION_SETUP_PENDING, '' ) ? 'wizard' : 'dashboard';
	}

	/**
	 * Build a URL for a settings section with optional query arguments.
	 *
	 * @param string                $section Tab section.
	 * @param array<string, string> $args    Extra query arguments, such as history filters and page.
	 */
	private function section_url( string $section, array $args = [] ): string {
		return add_query_arg(
			[
				'page'    => 'wc-settings',
				'tab'     => self::TAB,
				'section' => $section,
			] + $args,
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Read and validate the read-only history filters from the query string.
	 *
	 * @param array<string, string> $statuses Store status names by unprefixed key.
	 * @return array{filters: array{order_id: int, status: string, kind: string, since: int}, order: string, status: string, kind: string, period: int, periods: array<int, string>, since: int, status_options: array<string, string>, kind_options: array<string, string>, args: array<string, string>}
	 */
	private function history_view( array $statuses ): array {
		$status_options = [
			'delivered'        => __( 'Delivered', 'smsplus-for-woocommerce' ),
			'awaiting'         => __( 'Sent, awaiting confirmation', 'smsplus-for-woocommerce' ),
			'failed'           => __( 'Failed', 'smsplus-for-woocommerce' ),
			'dispatch_unknown' => __( 'Not confirmed', 'smsplus-for-woocommerce' ),
			'skipped'          => __( 'Not sent', 'smsplus-for-woocommerce' ),
			'dry_run'          => __( 'Test', 'smsplus-for-woocommerce' ),
		];
		$periods        = [
			1  => __( 'Today', 'smsplus-for-woocommerce' ),
			7  => __( '7 days', 'smsplus-for-woocommerce' ),
			14 => __( '14 days', 'smsplus-for-woocommerce' ),
			30 => __( '30 days', 'smsplus-for-woocommerce' ),
			90 => __( '90 days', 'smsplus-for-woocommerce' ),
		];
		$kind_options   = [
			'pickup' => __( 'Pickup reminder', 'smsplus-for-woocommerce' ),
			'notice' => __( 'Order status notification', 'smsplus-for-woocommerce' ),
		];
		foreach ( $statuses as $key => $label ) {
			/* translators: %s: store status name, or "New order". */
			$kind_options[ 'notice-' . $key ] = sprintf( __( 'Notification: %s', 'smsplus-for-woocommerce' ), $label );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters; every value is validated against an allowlist or reduced to digits below.
		$order  = ltrim( trim( sanitize_text_field( wp_unslash( is_string( $_GET[ self::PARAM_ORDER ] ?? null ) ? $_GET[ self::PARAM_ORDER ] : '' ) ) ), '#' );
		$status = sanitize_key( wp_unslash( is_string( $_GET[ self::PARAM_STATUS ] ?? null ) ? $_GET[ self::PARAM_STATUS ] : '' ) );
		$kind   = sanitize_key( wp_unslash( is_string( $_GET[ self::PARAM_KIND ] ?? null ) ? $_GET[ self::PARAM_KIND ] : '' ) );
		$period = absint( wp_unslash( is_string( $_GET[ self::PARAM_PERIOD ] ?? null ) ? $_GET[ self::PARAM_PERIOD ] : '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$period = in_array( $period, self::PERIODS, true ) ? $period : self::DEFAULT_PERIOD;
		// A period starts at local midnight, so "Today" means the calendar day in the store time zone.
		$since    = current_datetime()->setTime( 0, 0 )->modify( '-' . ( $period - 1 ) . ' days' )->getTimestamp();
		$order_id = 1 === preg_match( '/\A[0-9]{1,18}\z/', $order ) ? absint( $order ) : 0;
		$status   = isset( $status_options[ $status ] ) ? $status : '';
		$kind     = isset( $kind_options[ $kind ] ) ? $kind : '';

		$args = [];
		if ( $order_id > 0 ) {
			$args[ self::PARAM_ORDER ] = (string) $order_id;
		}
		if ( '' !== $status ) {
			$args[ self::PARAM_STATUS ] = $status;
		}
		if ( '' !== $kind ) {
			$args[ self::PARAM_KIND ] = $kind;
		}
		if ( self::DEFAULT_PERIOD !== $period ) {
			$args[ self::PARAM_PERIOD ] = (string) $period;
		}

		$repository_kind = str_starts_with( $kind, 'notice-' ) ? DispatchClaims::NOTICE_PREFIX . substr( $kind, 7 ) : $kind;
		return [
			'filters'        => [
				'order_id' => $order_id,
				'status'   => $status,
				'kind'     => $repository_kind,
				'since'    => $since,
			],
			'order'          => $order_id > 0 ? (string) $order_id : '',
			'status'         => $status,
			'kind'           => $kind,
			'period'         => $period,
			'periods'        => $periods,
			'since'          => $since,
			'status_options' => $status_options,
			'kind_options'   => $kind_options,
			'args'           => $args,
		];
	}

	/**
	 * Provide preview values independent of customer orders.
	 *
	 * @return array<string, string>
	 */
	private function preview_context(): array {
		return [
			'first_name'      => __( 'Maria', 'smsplus-for-woocommerce' ),
			'customer_name'   => __( 'Maria Ivanova', 'smsplus-for-woocommerce' ),
			'order_number'    => '1042',
			'order_status'    => __( 'Processing', 'smsplus-for-woocommerce' ),
			'items'           => __( 'Sample product', 'smsplus-for-woocommerce' ),
			'tracking_number' => '123456789012',
			'courier_name'    => 'Speedy',
			'pickup_location' => __( 'Sofia Center', 'smsplus-for-woocommerce' ),
			'days_waiting'    => '3',
			'total'           => '49,90 EUR',
			'site_name'       => get_bloginfo( 'name' ),
		];
	}
}
