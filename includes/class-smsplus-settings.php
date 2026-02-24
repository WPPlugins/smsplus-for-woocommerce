<?php
/**
 * SMSPlus WooCommerce Settings Tab.
 *
 * @package SMSPlus_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SMSPlus_Settings {

	/**
	 * Order statuses that can have SMS notifications.
	 *
	 * @var array
	 */
	private $statuses = array(
		'processing' => 'Processing',
		'completed'  => 'Completed',
		'on-hold'    => 'On hold',
		'cancelled'  => 'Cancelled',
		'refunded'   => 'Refunded',
		'failed'     => 'Failed',
	);

	/**
	 * Constructor — register hooks.
	 */
	public function __construct() {
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_settings_tab' ), 50 );
		add_action( 'woocommerce_settings_tabs_smsplus', array( $this, 'render_settings_page' ) );
		add_action( 'woocommerce_update_options_smsplus', array( $this, 'save_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_smsplus_test_connection', array( $this, 'ajax_test_connection' ) );
	}

	/**
	 * Add the SMSPlus tab to WooCommerce settings.
	 *
	 * @param array $tabs Existing tabs.
	 * @return array
	 */
	public function add_settings_tab( $tabs ) {
		$tabs['smsplus'] = __( 'SMSPlus', 'smsplus-for-woocommerce' );
		return $tabs;
	}

	/**
	 * Render the settings page.
	 */
	public function render_settings_page() {
		include SMSPLUS_WC_PLUGIN_DIR . 'admin/views/settings-page.php';
	}

	/**
	 * Save settings.
	 */
	public function save_settings() {
		if ( ! isset( $_POST['smsplus_settings_nonce'] ) ||
			 ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['smsplus_settings_nonce'] ) ), 'smsplus_save_settings' ) ) {
			return;
		}

		// API settings.
		if ( isset( $_POST['smsplus_api_url'] ) ) {
			update_option( 'smsplus_api_url', sanitize_url( wp_unslash( $_POST['smsplus_api_url'] ) ) );
		}
		if ( isset( $_POST['smsplus_api_key'] ) ) {
			update_option( 'smsplus_api_key', sanitize_text_field( wp_unslash( $_POST['smsplus_api_key'] ) ) );
		}
		if ( isset( $_POST['smsplus_phone_field'] ) ) {
			update_option( 'smsplus_phone_field', sanitize_text_field( wp_unslash( $_POST['smsplus_phone_field'] ) ) );
		}

		// Per-status enable/disable and templates.
		foreach ( $this->statuses as $slug => $label ) {
			$enabled_key  = 'smsplus_enabled_' . $slug;
			$template_key = 'smsplus_template_' . $slug;

			$enabled = isset( $_POST[ $enabled_key ] ) ? 'yes' : 'no';
			update_option( $enabled_key, $enabled );

			if ( isset( $_POST[ $template_key ] ) ) {
				update_option( $template_key, sanitize_textarea_field( wp_unslash( $_POST[ $template_key ] ) ) );
			}
		}
	}

	/**
	 * Enqueue admin CSS and JS on the WooCommerce settings page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( 'woocommerce_page_wc-settings' !== $hook_suffix ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['tab'] ) || 'smsplus' !== $_GET['tab'] ) {
			return;
		}

		wp_enqueue_style(
			'smsplus-admin',
			SMSPLUS_WC_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			SMSPLUS_WC_VERSION
		);

		$config = array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'smsplus_test_connection' ),
			'i18n'     => array(
				'testing' => __( 'Testing...', 'smsplus-for-woocommerce' ),
				'success' => __( 'Connection successful!', 'smsplus-for-woocommerce' ),
				'error'   => __( 'Connection failed: ', 'smsplus-for-woocommerce' ),
				'test'    => __( 'Test Connection', 'smsplus-for-woocommerce' ),
			),
		);

		wp_add_inline_script(
			'jquery',
			'var smsplus_admin = ' . wp_json_encode( $config ) . ';' . "\n" . $this->get_inline_js(),
			'after'
		);
	}

	/**
	 * Get inline JavaScript for the test connection button.
	 *
	 * @return string
	 */
	private function get_inline_js() {
		return "
			jQuery(function($) {
				$('#smsplus-test-connection').on('click', function(e) {
					e.preventDefault();
					var btn = $(this);
					var result = $('#smsplus-test-result');

					btn.prop('disabled', true).text(smsplus_admin.i18n.testing);
					result.removeClass('success error').text('');

					$.post(smsplus_admin.ajax_url, {
						action: 'smsplus_test_connection',
						nonce: smsplus_admin.nonce,
						api_url: $('#smsplus_api_url').val(),
						api_key: $('#smsplus_api_key').val()
					}, function(response) {
						btn.prop('disabled', false).text(smsplus_admin.i18n.test);
						if (response.success) {
							var msg = smsplus_admin.i18n.success;
							if (response.data) {
								msg += ' (' + response.data + ')';
							}
							result.addClass('success').text(msg);
						} else {
							result.addClass('error').text(smsplus_admin.i18n.error + response.data);
						}
					}).fail(function() {
						btn.prop('disabled', false).text(smsplus_admin.i18n.test);
						result.addClass('error').text(smsplus_admin.i18n.error + 'Request failed.');
					});
				});
			});
		";
	}

	/**
	 * AJAX handler to test the API connection.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'smsplus_test_connection', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'smsplus-for-woocommerce' ) );
		}

		$api_url = isset( $_POST['api_url'] ) ? sanitize_url( wp_unslash( $_POST['api_url'] ) ) : '';
		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

		if ( empty( $api_url ) || empty( $api_key ) ) {
			wp_send_json_error( __( 'Please enter both API URL and API Key.', 'smsplus-for-woocommerce' ) );
		}

		$api    = new SMSPlus_API( $api_url, $api_key );
		$result = $api->test_connection();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		$company_name = isset( $result['company'] ) ? $result['company'] : '';
		wp_send_json_success( $company_name );
	}

	/**
	 * Get available statuses.
	 *
	 * @return array
	 */
	public function get_statuses() {
		return $this->statuses;
	}
}
