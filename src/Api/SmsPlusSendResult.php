<?php
/**
 * Outcome of a single SMSPlus send request.
 *
 * @package Ewa\SmsPlusReminder\Api
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Api;

/** Describes whether the gateway accepted or definitively rejected a send. */
final class SmsPlusSendResult {

	public const ACCEPTED     = 'accepted';
	public const RATE_LIMITED = 'rate_limited';
	public const REJECTED     = 'rejected';
	public const UNKNOWN      = 'dispatch_unknown';
	public const DRY_RUN      = 'dry_run';

	/**
	 * Create the result.
	 *
	 * @param string      $outcome    Send outcome.
	 * @param int         $http_code  HTTP status, or zero without a gateway response.
	 * @param string|null $message_id Gateway message identifier for accepted sends.
	 */
	public function __construct(
		public readonly string $outcome,
		public readonly int $http_code = 0,
		public readonly ?string $message_id = null
	) {}

	/** Return whether a new POST is safe under the documented gateway contract. */
	public function is_retryable(): bool {
		return self::RATE_LIMITED === $this->outcome;
	}

	/** Return whether the queue should pause for authorization or credit issues. */
	public function is_fatal_auth_or_credit_error(): bool {
		return in_array( $this->http_code, [ 401, 402, 403 ], true );
	}
}
