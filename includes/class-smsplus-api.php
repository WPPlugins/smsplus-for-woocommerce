<?php
/**
 * SMSPlus API Client.
 *
 * @package SMSPlus_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SMSPlus_API {

	/**
	 * API base URL.
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * HTTP request timeout in seconds.
	 *
	 * @var int
	 */
	const TIMEOUT = 30;

	/**
	 * Constructor.
	 *
	 * @param string $api_url Base URL of the SMSPlus API.
	 * @param string $api_key API key for authentication.
	 */
	public function __construct( $api_url, $api_key ) {
		$this->api_url = untrailingslashit( $api_url );
		$this->api_key = $api_key;
	}

	/**
	 * Send an SMS message.
	 *
	 * @param string $phone   Recipient phone number.
	 * @param string $message Message content.
	 * @return array|WP_Error Response array with 'id' on success, or WP_Error on failure.
	 */
	public function send_sms( $phone, $message ) {
		$url = $this->api_url . '/api/sms-bulk';

		SMSPlus_Logger::info( sprintf( 'Sending SMS to %s', $phone ) );

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Content-Type' => 'application/json',
					'X-API-Key'    => $this->api_key,
				),
				'body'    => wp_json_encode(
					array(
						'phone'          => $phone,
						'custom_message' => $message,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			SMSPlus_Logger::error( sprintf( 'SMS send failed (HTTP error): %s', $response->get_error_message() ) );
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		SMSPlus_Logger::debug( sprintf( 'API response [%d]: %s', $code, $body ) );

		if ( $code < 200 || $code >= 300 ) {
			$decoded = json_decode( $body, true );
			$error_message = isset( $decoded['message'] ) ? $decoded['message'] : $body;

			SMSPlus_Logger::error( sprintf( 'SMS send failed [%d]: %s', $code, $error_message ) );

			return new WP_Error(
				'smsplus_api_error',
				sprintf(
					/* translators: 1: HTTP status code, 2: Error message */
					__( 'API error (%1$d): %2$s', 'smsplus-for-woocommerce' ),
					$code,
					$error_message
				)
			);
		}

		$decoded = json_decode( $body, true );

		SMSPlus_Logger::info( sprintf( 'SMS sent successfully to %s', $phone ) );

		return $decoded;
	}

	/**
	 * Check the status of a sent SMS.
	 *
	 * @param string $message_id The message ID returned from send_sms.
	 * @return array|WP_Error Response array on success, or WP_Error on failure.
	 */
	public function check_status( $message_id ) {
		$url = $this->api_url . '/api/sms-bulk/' . rawurlencode( $message_id ) . '/status';

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'X-API-Key' => $this->api_key,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			$decoded = json_decode( $body, true );
			$error_message = isset( $decoded['message'] ) ? $decoded['message'] : $body;

			return new WP_Error(
				'smsplus_api_error',
				sprintf(
					/* translators: 1: HTTP status code, 2: Error message */
					__( 'API error (%1$d): %2$s', 'smsplus-for-woocommerce' ),
					$code,
					$error_message
				)
			);
		}

		return json_decode( $body, true );
	}

	/**
	 * Test the API connection.
	 *
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function test_connection() {
		$url = $this->api_url . '/api/ping';

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'X-API-Key' => $this->api_key,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 401 === $code || 403 === $code ) {
			return new WP_Error(
				'smsplus_auth_error',
				__( 'Authentication failed. Please check your API key.', 'smsplus-for-woocommerce' )
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'smsplus_server_error',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Unexpected API response (%d). Please try again later.', 'smsplus-for-woocommerce' ),
					$code
				)
			);
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) || ! isset( $decoded['company'] ) ) {
			return new WP_Error(
				'smsplus_invalid_response',
				__( 'Unexpected response from this URL. Please verify the API URL points to your SMSPlus API.', 'smsplus-for-woocommerce' )
			);
		}

		return $decoded;
	}
}
