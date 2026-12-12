<?php
/**
 * Durable dispatch reservations, independent of the SMS history retention window.
 *
 * @package Ewa\SmsPlusReminder\Storage
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Storage;

use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;

/**
 * A revisioned row per order lets one SQL write serialize competing reservations.
 */
final class DispatchClaims {

	/**
	 * Unprefixed reservations table name.
	 */
	public const TABLE_SUFFIX = 'ewa_smsplus_dispatch_claims';

	/**
	 * Tracking-independent claim used when no waybill is available.
	 */
	private const FALLBACK_KEY    = 'fallback';
	private const OBSERVED_PREFIX = 'observed:';
	private const STATE_PREFIX    = 'state:';

	/**
	 * State prefix of an Order Status Notification, such as `notice:processing`. One claim per order
	 * and status, independent of parcels, so it never blocks or is blocked by a Pickup Reminder.
	 */
	public const NOTICE_PREFIX = 'notice:';

	/**
	 * Rule-state prefix of a repeat Pickup Reminder; the step number follows it.
	 */
	public const REPEAT_PREFIX = 'repeat:';

	/**
	 * Maximum compare-and-swap attempts before deferring the dispatch.
	 */
	private const MAX_WRITE_ATTEMPTS = 5;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Create the reservations table.
	 */
	public function create_table(): void {
		$table           = $this->get_table_name();
		$charset_collate = $this->wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				order_id bigint(20) unsigned NOT NULL,
				revision bigint(20) unsigned NOT NULL,
				claims longtext NOT NULL,
				PRIMARY KEY  (order_id)
			) ENGINE=InnoDB {$charset_collate};"
		);
	}

	/**
	 * Check that the reservations table can be read after schema creation.
	 *
	 * @return bool Whether the database accepted the query.
	 */
	public function is_available(): bool {
		return null !== $this->read( 0 );
	}

	/**
	 * Check whether another send could already cover the parcel.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @param string $state           Rule state, or empty for a legacy reminder.
	 * @return bool Whether dispatch is blocked.
	 */
	public function blocks( int $order_id, string $tracking_number, string $state = '' ): bool {
		$row = $this->read( $order_id );
		if ( null === $row ) {
			return true;
		}
		$exact = $this->exact_key( $tracking_number, $state );
		return null !== $exact ? isset( $row['claims'][ $exact ] ) : $this->conflicts( $row['claims'], $this->get_claim_key( $tracking_number ), $state );
	}

	/**
	 * Atomically reserve a new send.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @param string $token           Unique attempt token.
	 * @param string $state           Rule state, or empty for a legacy reminder.
	 * @return bool Whether this caller acquired the reservation.
	 */
	public function reserve( int $order_id, string $tracking_number, string $token, string $state = '' ): bool {
		$exact = $this->exact_key( $tracking_number, $state );
		if ( null !== $exact ) {
			return $this->change(
				$order_id,
				static function ( array $claims ) use ( $exact, $token ): ?array {
					if ( isset( $claims[ $exact ] ) ) {
						return null;
					}
					$claims[ $exact ] = $token;
					return $claims;
				}
			);
		}
		$key = $this->get_claim_key( $tracking_number );
		return $this->change(
			$order_id,
			function ( array $claims ) use ( $key, $token, $state ): ?array {
				$observation = $claims[ self::OBSERVED_PREFIX . $key ] ?? null;
				if ( $this->conflicts( $claims, $key, $state )
					|| ( '' !== $state && null !== $observation && ! str_starts_with( $observation, $state . ':' ) ) ) {
					return null;
				}

				$claims[ '' === $state ? $key : self::STATE_PREFIX . $key . ':' . $state ] = $token;
				return $claims;
			}
		);
	}

	/**
	 * Record a verified state and return when its current occurrence was first seen.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Canonical shipment number.
	 * @param string $state           Current verified state.
	 * @param int    $now             Observation timestamp.
	 * @return int|null First observation, or null if persistence failed or a newer observation won.
	 */
	public function observe_state( int $order_id, string $tracking_number, string $state, int $now ): ?int {
		$key   = self::OBSERVED_PREFIX . $this->get_claim_key( $tracking_number );
		$since = $now;
		$saved = $this->change(
			$order_id,
			static function ( array $claims ) use ( $key, $state, $now, &$since ): ?array {
				$observation = explode( ':', $claims[ $key ] ?? ':0:0' );
				if ( 3 !== count( $observation ) ) {
					return null;
				}
				[ $previous, $first, $last ] = $observation;
				if ( (int) $last > $now || ( (int) $last === $now && $previous !== $state ) ) {
					return null;
				}
				$since          = $previous === $state ? (int) $first : $now;
				$claims[ $key ] = $state . ':' . $since . ':' . $now;
				return $claims;
			}
		);
		return $saved ? $since : null;
	}

	/**
	 * Restore a claim from pre-upgrade history, including historically overlapping claims.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @return bool Whether the claim is present.
	 */
	public function restore_legacy( int $order_id, string $tracking_number ): bool {
		$key = $this->get_claim_key( $tracking_number );
		return $this->change(
			$order_id,
			static function ( array $claims ) use ( $key ): array {
				$claims[ $key ] ??= 'legacy';
				return $claims;
			}
		);
	}

	/**
	 * Remove only the reservation belonging to a definitely rejected attempt.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $token    Unique attempt token.
	 * @return bool Whether the reservation was removed.
	 */
	public function release( int $order_id, string $token ): bool {
		return $this->change(
			$order_id,
			static function ( array $claims ) use ( $token ): ?array {
				$key = array_search( $token, $claims, true );
				if ( false === $key ) {
					return null;
				}

				unset( $claims[ $key ] );
				return $claims;
			}
		);
	}

	/**
	 * Inspect overlapping tracked and fallback claims in the same order.
	 *
	 * @param array<string, string> $claims Current claims.
	 * @param string                $key    Candidate tracking key.
	 * @param string                $state  Rule state or empty for a legacy reminder.
	 * @return bool Whether the candidate overlaps a claim.
	 */
	private function conflicts( array $claims, string $key, string $state ): bool {
		$legacy_overlap = isset( $claims[ self::FALLBACK_KEY ] ) || isset( $claims[ $key ] );
		$state_prefix   = self::STATE_PREFIX . $key . ':';
		if ( '' !== $state ) {
			// Old reminders may already have notified the customer to collect the parcel.
			return self::FALLBACK_KEY === $key || isset( $claims[ $state_prefix . $state ] )
				|| ( CourierTrackingResult::AWAITING_PICKUP === $state && $legacy_overlap );
		}
		if ( $legacy_overlap ) {
			return true;
		}
		foreach ( array_keys( $claims ) as $claim ) {
			if ( self::FALLBACK_KEY === $key ? ! str_starts_with( $claim, self::OBSERVED_PREFIX ) && ! self::is_notice( $claim ) && ! str_starts_with( $claim, self::REPEAT_PREFIX ) : str_starts_with( $claim, $state_prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return the single claim key of a notification or repeat reminder, or null for other states.
	 *
	 * A notification is claimed once per order; a repeat reminder once per parcel and step.
	 *
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @param string $state           Rule state.
	 */
	private function exact_key( string $tracking_number, string $state ): ?string {
		if ( self::is_notice( $state ) ) {
			return $state;
		}
		return str_starts_with( $state, self::REPEAT_PREFIX ) ? $state . ':' . $this->get_claim_key( $tracking_number ) : null;
	}

	/**
	 * Check whether a state or claim key belongs to an Order Status Notification.
	 *
	 * @param string $state State or claim key.
	 */
	private static function is_notice( string $state ): bool {
		return str_starts_with( $state, self::NOTICE_PREFIX );
	}

	/**
	 * Use an opaque digest for a tracking number and a dedicated key for fallback.
	 *
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @return string Claim key.
	 */
	private function get_claim_key( string $tracking_number ): string {
		$tracking_number = strtolower( trim( $tracking_number ) );
		return '' === $tracking_number ? self::FALLBACK_KEY : hash( 'sha256', $tracking_number );
	}

	/**
	 * Fetch a row and distinguish a missing reservation from a failed lookup.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array{revision: int, claims: array<string, string>}|null Reservation state or null on error.
	 */
	private function read( int $order_id ): ?array {
		$sql = $this->wpdb->prepare(
			'SELECT revision, claims FROM %i WHERE order_id = %d',
			$this->get_table_name(),
			$order_id
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Reservation reads must use the current database state.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		if ( '' !== $this->wpdb->last_error ) {
			return null;
		}
		if ( null === $row ) {
			return [
				'revision' => 0,
				'claims'   => [],
			];
		}

		$claims = json_decode( (string) $row['claims'], true );
		if ( ! is_array( $claims ) ) {
			return null;
		}
		foreach ( $claims as $key => $token ) {
			if ( ! is_string( $key ) || ! is_string( $token ) ) {
				return null;
			}
		}

		return [
			'revision' => (int) $row['revision'],
			'claims'   => $claims,
		];
	}

	/**
	 * Apply one durable revision change without assuming a request keeps its connection.
	 *
	 * A failed SQL write never grants ownership. A revision conflict gets a fresh read.
	 *
	 * @param int                                                           $order_id WooCommerce order ID.
	 * @param callable(array<string, string>): (array<string, string>|null) $change   Claim mutation or rejection.
	 * @return bool Whether the change succeeded.
	 */
	private function change( int $order_id, callable $change ): bool {
		$table = $this->get_table_name();
		for ( $attempt = 0; $attempt < self::MAX_WRITE_ATTEMPTS; ++$attempt ) {
			$row = $this->read( $order_id );
			if ( null === $row ) {
				return false;
			}

			$next = $change( $row['claims'] );
			if ( null === $next ) {
				return false;
			}
			if ( $next === $row['claims'] ) {
				return true;
			}

			$encoded = wp_json_encode( $next );
			if ( false === $encoded ) {
				return false;
			}

			$sql = 0 === $row['revision']
				? $this->wpdb->prepare(
					'INSERT IGNORE INTO %i (order_id, revision, claims) VALUES (%d, 1, %s)',
					$table,
					$order_id,
					$encoded
				)
				: $this->wpdb->prepare(
					'UPDATE %i SET claims = %s, revision = revision + 1 WHERE order_id = %d AND revision = %d',
					$table,
					$encoded,
					$order_id,
					$row['revision']
				);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The compare-and-swap update must use the current database state.
			$written = $this->wpdb->query( $sql );
			if ( 1 === $written ) {
				return true;
			}
			if ( 0 !== $written ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * Return the reservation table for the current site.
	 *
	 * @return string Prefixed table name.
	 */
	private function get_table_name(): string {
		return $this->wpdb->prefix . self::TABLE_SUFFIX;
	}
}
