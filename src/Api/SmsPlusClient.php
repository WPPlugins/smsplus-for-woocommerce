<?php
/**
 * SMSPlus gateway transport.
 *
 * @package Ewa\SmsPlusReminder\Api
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Api;

/** Sends SMS messages and queries their delivery status. */
final class SmsPlusClient {

	private const SMS_ENDPOINT = 'https://api.smsplus.bg/api/sms';

	private const CREDITS_ENDPOINT = 'https://api.smsplus.bg/api/credits';

	/**
	 * Check the selected key and read the account's SMS credits.
	 *
	 * @param string $api_key SMSPlus API key.
	 * @return array{credits: int, monthly_plan: int|null, credits_reset_date: string|null, sms_enabled: bool|null, test_mode: bool|null}|\WP_Error Account details or the reason the check failed.
	 */
	public function get_credits( string $api_key ): array|\WP_Error {
		$response = wp_remote_request(
			self::CREDITS_ENDPOINT,
			[
				'method'      => 'GET',
				'headers'     => [ 'X-API-Key' => $api_key ],
				'timeout'     => 15,
				'redirection' => 0,
			]
		);
		if ( $response instanceof \WP_Error ) {
			return new \WP_Error( 'ewa_smsplus_credits_transport' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return new \WP_Error( 'ewa_smsplus_credits_http', '', $status );
		}

		$data      = json_decode( wp_remote_retrieve_body( $response ), true );
		$credits   = self::credit_count( $data['credits'] ?? null );
		$test_mode = self::account_flag( $data['test_mode'] ?? null );
		if ( ! is_array( $data ) || null === $credits || ( isset( $data['test_mode'] ) && null === $test_mode ) ) {
			return new \WP_Error( 'ewa_smsplus_credits_response' );
		}

		return [
			'credits'            => $credits,
			'monthly_plan'       => self::credit_count( $data['monthly_plan'] ?? null ),
			'credits_reset_date' => is_string( $data['credits_reset_date'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $data['credits_reset_date'] ) ? $data['credits_reset_date'] : null,
			'sms_enabled'        => self::account_flag( $data['sms_enabled'] ?? null ),
			'test_mode'          => $test_mode,
		];
	}

	/**
	 * Read a credit count returned as an integer or a numeric string.
	 *
	 * @param mixed $value Gateway field.
	 */
	private static function credit_count( mixed $value ): ?int {
		$count = is_int( $value ) || is_string( $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;
		return false === $count ? null : $count;
	}

	/**
	 * Interpret a boolean or equivalent scalar value from the gateway.
	 *
	 * @param mixed $value Gateway field.
	 */
	private static function account_flag( mixed $value ): ?bool {
		return match ( $value ) {
			true, 1, '1', 'true'   => true,
			false, 0, '0', 'false' => false,
			default               => null,
		};
	}

	/**
	 * Make at most one POST attempt.
	 *
	 * An interrupted request or an unrecognized response may follow gateway
	 * acceptance. The caller must keep its reservation in that case.
	 *
	 * @param string $api_key SMSPlus API key.
	 * @param string $phone   Recipient's normalized phone number.
	 * @param string $message Plain-text message.
	 * @param bool   $dry_run Whether to suppress the HTTP request.
	 * @return SmsPlusSendResult Result of the attempt.
	 */
	public function send_sms( string $api_key, string $phone, string $message, bool $dry_run = false ): SmsPlusSendResult {
		if ( $dry_run ) {
			return new SmsPlusSendResult( SmsPlusSendResult::DRY_RUN );
		}

		$body = wp_json_encode(
			[
				'phone'   => $phone,
				'message' => $message,
			]
		);
		if ( false === $body ) {
			return new SmsPlusSendResult( SmsPlusSendResult::REJECTED );
		}

		$response = wp_remote_request(
			self::SMS_ENDPOINT,
			[
				'method'      => 'POST',
				'headers'     => [
					'X-API-Key'    => $api_key,
					'Content-Type' => 'application/json',
				],
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
			]
		);

		if ( $response instanceof \WP_Error ) {
			return new SmsPlusSendResult( SmsPlusSendResult::UNKNOWN );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $http_code ) {
			return new SmsPlusSendResult( SmsPlusSendResult::RATE_LIMITED, $http_code );
		}
		if ( in_array( $http_code, [ 401, 402, 403, 422 ], true ) ) {
			return new SmsPlusSendResult( SmsPlusSendResult::REJECTED, $http_code );
		}

		if ( 200 === $http_code ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $data ) && true === ( $data['success'] ?? false ) ) {
				$message_id = $data['message_id'] ?? null;
				if ( is_string( $message_id ) && self::is_usable_message_id( $message_id ) ) {
					return new SmsPlusSendResult( SmsPlusSendResult::ACCEPTED, $http_code, $message_id );
				}
			}
		}

		return new SmsPlusSendResult( SmsPlusSendResult::UNKNOWN, $http_code );
	}

	/**
	 * Look up the delivery state by the gateway message ID returned when sending.
	 *
	 * @param string $api_key    SMSPlus API key.
	 * @param string $message_id Opaque gateway message identifier.
	 * @return SmsPlusResult Result of a single lookup.
	 */
	public function get_status( string $api_key, string $message_id ): SmsPlusResult {
		if ( ! self::is_usable_message_id( $message_id ) ) {
			return new SmsPlusResult( SmsPlusResult::INVALID_ID );
		}

		$response = wp_remote_request(
			self::SMS_ENDPOINT . '/' . rawurlencode( $message_id ) . '/status',
			[
				'method'      => 'GET',
				'headers'     => [ 'X-API-Key' => $api_key ],
				'timeout'     => 15,
				'redirection' => 0,
			]
		);

		if ( $response instanceof \WP_Error ) {
			return new SmsPlusResult( SmsPlusResult::TRANSPORT_ERROR );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $http_code ) {
			return new SmsPlusResult( SmsPlusResult::NOT_FOUND, $http_code );
		}
		if ( 200 !== $http_code ) {
			return new SmsPlusResult( SmsPlusResult::HTTP_ERROR, $http_code );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ( $data['message_id'] ?? null ) !== $message_id ) {
			return new SmsPlusResult( SmsPlusResult::INVALID_RESPONSE, $http_code );
		}

		$status     = $data['status'] ?? null;
		$error_code = $data['error_code'] ?? null;
		$error_name = $data['error_name'] ?? null;
		if (
			! in_array( $status, [ 'pending', 'sent', 'delivered', 'failed' ], true )
			|| ( null !== $error_code && ! is_string( $error_code ) && ! is_int( $error_code ) )
			|| ( null !== $error_name && ! is_string( $error_name ) )
		) {
			return new SmsPlusResult( SmsPlusResult::INVALID_RESPONSE, $http_code );
		}

		return new SmsPlusResult(
			SmsPlusResult::FOUND,
			$http_code,
			$status,
			$message_id,
			null === $error_code ? null : (string) $error_code,
			$error_name
		);
	}

	/**
	 * Check whether an opaque ID can identify a message in a URL path segment.
	 *
	 * @param string $message_id Gateway message identifier.
	 * @return bool Whether the ID can be used for a status lookup.
	 */
	private static function is_usable_message_id( string $message_id ): bool {
		return '' !== trim( $message_id ) && ! in_array( $message_id, [ '.', '..' ], true );
	}
}
