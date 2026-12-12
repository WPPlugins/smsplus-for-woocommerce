<?php
/**
 * Outcome of a single SMSPlus delivery status lookup.
 *
 * @package Ewa\SmsPlusReminder\Api
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Api;

/** Holds the lookup outcome and, when found, the gateway's delivery state. */
final class SmsPlusResult {

	public const FOUND            = 'found';
	public const NOT_FOUND        = 'not_found';
	public const HTTP_ERROR       = 'http_error';
	public const TRANSPORT_ERROR  = 'transport_error';
	public const INVALID_RESPONSE = 'invalid_response';
	public const INVALID_ID       = 'invalid_id';

	/**
	 * Create the result.
	 *
	 * @param string      $outcome    Lookup outcome.
	 * @param int         $http_code  HTTP status, or zero without a gateway response.
	 * @param string|null $status     Delivery state when a matching record was found.
	 * @param string|null $message_id Gateway message identifier for that record.
	 * @param string|null $error_code Gateway delivery error code.
	 * @param string|null $error_name Gateway delivery error name.
	 */
	public function __construct(
		public readonly string $outcome,
		public readonly int $http_code = 0,
		public readonly ?string $status = null,
		public readonly ?string $message_id = null,
		public readonly ?string $error_code = null,
		public readonly ?string $error_name = null
	) {}

	/** Return whether a transient error permits a later status lookup. */
	public function is_retryable(): bool {
		return self::TRANSPORT_ERROR === $this->outcome
			|| 429 === $this->http_code
			|| ( $this->http_code >= 500 && $this->http_code <= 599 );
	}

	/** Return whether the gateway reported authorization or credit issues. */
	public function is_fatal_auth_or_credit_error(): bool {
		return in_array( $this->http_code, [ 401, 402, 403 ], true );
	}
}
