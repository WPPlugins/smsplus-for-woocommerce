<?php
/**
 * Read-only BOX NOW order lookup and parcel tracking.
 *
 * @package Ewa\SmsPlusReminder\Courier\Provider
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier\Provider;

use DateTimeImmutable;
use Ewa\SmsPlusReminder\Courier\CourierProviderInterface;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use stdClass;
use WC_Order;

/** Queries the BOX NOW Partner API using OAuth client credentials. */
final class BoxNowProvider implements CourierProviderInterface {

	private const BASE_URLS = [
		'prod'    => 'https://api-production.boxnow.bg',
		'sandbox' => 'https://api-stage.boxnow.bg',
	];
	private const PICKUP    = 'final-destination';
	private const STATES    = [
		'new'              => CourierTrackingResult::IN_TRANSIT,
		'in-transit'       => CourierTrackingResult::IN_TRANSIT,
		'in-depot'         => CourierTrackingResult::IN_TRANSIT,
		'wait-for-load'    => CourierTrackingResult::IN_TRANSIT,
		self::PICKUP       => CourierTrackingResult::AWAITING_PICKUP,
		'delivered'        => CourierTrackingResult::DELIVERED,
		'expired-return'   => CourierTrackingResult::RETURNED,
		'returned'         => CourierTrackingResult::RETURNED,
		'lost'             => CourierTrackingResult::CANCELLED,
		'missing'          => CourierTrackingResult::CANCELLED,
		'cancelled'        => CourierTrackingResult::CANCELLED,
		'canceled'         => CourierTrackingResult::CANCELLED,
		'cancelled-return' => CourierTrackingResult::CANCELLED,
		'canceled-return'  => CourierTrackingResult::CANCELLED,
	];

	/**
	 * Fixed API origin for the configured environment.
	 *
	 * @var string
	 */
	private readonly string $base_url;

	/**
	 * Optional partner identifier for parcel requests.
	 *
	 * @var string
	 */
	private readonly string $partner_id;

	/**
	 * OAuth request fields, or null if the configured provider is unavailable.
	 *
	 * @var array{grant_type: string, client_id: string, client_secret: string}|null
	 */
	private readonly ?array $authentication;

	/**
	 * Initialize the provider from the BOX NOW settings entry.
	 *
	 * @param array<string, mixed> $settings Normalized BOX NOW settings.
	 */
	public function __construct( array $settings ) {
		$environment = $settings['environment'] ?? 'prod';
		$client_id   = $settings['client_id'] ?? '';
		$secret      = $settings['client_secret'] ?? '';
		$partner_id  = $settings['partner_id'] ?? '';

		$this->base_url   = is_string( $environment ) ? ( self::BASE_URLS[ $environment ] ?? '' ) : '';
		$this->partner_id = is_string( $partner_id ) ? $partner_id : '';

		if ( true !== ( $settings['enabled'] ?? false ) || '' === $this->base_url ||
			! is_string( $client_id ) || '' === trim( $client_id ) ||
			! is_string( $secret ) || '' === trim( $secret ) ||
			! is_string( $partner_id ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $partner_id ) ) {
			$this->authentication = null;
			return;
		}

		$this->authentication = [
			'grant_type'    => 'client_credentials',
			'client_id'     => $client_id,
			'client_secret' => $secret,
		];
	}

	/** {@inheritDoc} */
	public function get_slug(): string {
		return 'boxnow';
	}

	/** {@inheritDoc} */
	public function is_configured(): bool {
		return null !== $this->authentication;
	}

	/**
	 * Find an unambiguous parcel for the exact external order number.
	 *
	 * @param WC_Order $order Order to identify.
	 */
	public function find_tracking_by_order( WC_Order $order ): ?string {
		if ( ! $this->is_configured() || $order->get_id() <= 0 ) {
			return null;
		}

		$reference = $order->get_order_number();
		if ( '' === trim( $reference ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $reference ) ) {
			return null;
		}

		$response = $this->request_parcels( 'orderNumber', $reference );
		$parcels  = $response->data ?? null;
		if ( ! is_array( $parcels ) || ! empty( $response->pagination->next ) ) {
			return null;
		}

		$matched_id = null;
		foreach ( $parcels as $parcel ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- API field names.
			if ( ! $parcel instanceof stdClass || ( $parcel->deliveryRequest->orderNumber ?? null ) !== $reference ) {
				continue;
			}
			$parcel_id = self::parcel_id( $parcel->id ?? null );
			if ( null === $parcel_id ) {
				continue;
			}
			if ( null !== $matched_id && $parcel_id !== $matched_id ) {
				return null;
			}
			$matched_id = $parcel_id;
		}
		return $matched_id;
	}

	/**
	 * Retrieve the carrier's current state for the requested parcel.
	 *
	 * @param string $tracking_number Original parcel ID.
	 */
	public function track_shipment( string $tracking_number ): CourierTrackingResult {
		$response = null !== self::parcel_id( $tracking_number ) ? $this->request_parcels( 'parcelId', $tracking_number ) : null;
		$parcels  = $response->data ?? null;
		$parcel   = is_array( $parcels ) && 1 === count( $parcels ) ? $parcels[0] : null;
		$raw      = $parcel->state ?? null;
		if ( ! $parcel instanceof stdClass || self::parcel_id( $parcel->id ?? null ) !== $tracking_number ||
			! is_string( $raw ) || ! isset( self::STATES[ $raw ] ) ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::UNKNOWN );
		}

		if ( self::PICKUP === $raw ) {
			return $this->pickup_result( $tracking_number, $parcel );
		}
		return new CourierTrackingResult( $this->get_slug(), $tracking_number, self::STATES[ $raw ], raw_status: $raw );
	}

	/**
	 * Get matching parcels, refreshing authentication at most once.
	 *
	 * @param 'orderNumber'|'parcelId' $filter    Partner API filter.
	 * @param string                   $reference Exact order number or parcel ID.
	 */
	private function request_parcels( string $filter, string $reference ): ?stdClass {
		if ( null === $this->authentication ) {
			return null;
		}

		$cache_key = 'ewa_smsplus_boxnow_' . hash(
			'sha256',
			implode(
				':',
				[
					get_current_blog_id(),
					$this->base_url,
					hash( 'sha256', $this->authentication['client_id'] ),
					hash( 'sha256', $this->authentication['client_secret'] ),
				]
			)
		);
		$token     = get_transient( $cache_key );
		$url       = $this->base_url . '/api/v1/parcels?' . $filter . '=' . rawurlencode( $reference );

		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			if ( ! self::is_bearer_token( $token ) ) {
				$token = $this->request_token( $cache_key );
			}
			if ( null === $token ) {
				return null;
			}

			$headers = [
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			];
			if ( '' !== $this->partner_id ) {
				$headers['X-PartnerID'] = $this->partner_id;
			}

			$response = wp_remote_request(
				$url,
				[
					'method'      => 'GET',
					'timeout'     => 15,
					'redirection' => 0,
					'headers'     => $headers,
				]
			);
			if ( is_wp_error( $response ) || 401 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return self::response_json( $response );
			}

			if ( get_transient( $cache_key ) === $token ) {
				delete_transient( $cache_key );
			}
			$token = null;
		}
		return null;
	}

	/**
	 * Request and cache a bearer token before its reported expiry.
	 *
	 * @param string $cache_key Credential- and environment-specific transient key.
	 */
	private function request_token( string $cache_key ): ?string {
		$body = wp_json_encode( $this->authentication );
		if ( false === $body ) {
			return null;
		}

		$started_at = microtime( true );
		$response   = wp_remote_request(
			$this->base_url . '/api/v1/auth-sessions',
			[
				'method'      => 'POST',
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => [
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json; charset=utf-8',
				],
				'body'        => $body,
			]
		);
		$payload    = self::response_json( $response );
		$token      = $payload->access_token ?? null;
		$token_type = $payload->token_type ?? null;
		$expires_in = $payload->expires_in ?? null;
		$elapsed    = (int) ( microtime( true ) - $started_at );
		if ( ! self::is_bearer_token( $token ) || ! is_string( $token_type ) || 0 !== strcasecmp( $token_type, 'Bearer' ) ||
			! is_int( $expires_in ) || $expires_in <= $elapsed ) {
			return null;
		}

		$margin   = min( 300, max( 1, intdiv( $expires_in, 10 ) ) );
		$lifetime = min( 3300, $expires_in - $elapsed - $margin );
		if ( $lifetime > 0 ) {
			set_transient( $cache_key, $token, $lifetime );
		}
		return $token;
	}

	/**
	 * Decode successful JSON responses without surfacing external error details.
	 *
	 * @param array<string, mixed>|\WP_Error $response WordPress HTTP response.
	 */
	private static function response_json( array|\WP_Error $response ): ?stdClass {
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$payload = json_decode( wp_remote_retrieve_body( $response ), false, 512, JSON_BIGINT_AS_STRING );
		return $payload instanceof stdClass ? $payload : null;
	}

	/**
	 * Confirm the token can safely be used as an OAuth bearer header.
	 *
	 * @param mixed $token Candidate access token.
	 *
	 * @phpstan-assert-if-true string $token
	 */
	private static function is_bearer_token( mixed $token ): bool {
		return is_string( $token ) && 1 === preg_match( '/\A[A-Za-z0-9._~+\/-]+=*\z/', $token );
	}

	/**
	 * Validate a parcel ID without dropping leading zeros.
	 *
	 * @param mixed $value Candidate parcel ID.
	 */
	private static function parcel_id( mixed $value ): ?string {
		$id = is_string( $value ) || is_int( $value ) ? (string) $value : '';
		return 1 === preg_match( '/\A[0-9]{10}\z/', $id ) ? $id : null;
	}

	/**
	 * Select the latest dated arrival within the parcel's current pickup period.
	 *
	 * @param string   $tracking_number Requested parcel ID.
	 * @param stdClass $parcel          Matched parcel.
	 */
	private function pickup_result( string $tracking_number, stdClass $parcel ): CourierTrackingResult {
		$events     = is_array( $parcel->events ?? null ) ? $parcel->events : [];
		$arrived_at = null;
		$last_move  = null;
		$location   = null;

		foreach ( $events as $event ) {
			$type = $event->type ?? null;
			if ( ! is_string( $type ) || ! isset( self::STATES[ $type ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- API field name.
			$date = self::parse_timestamp( $event->createTime ?? null );
			if ( null === $date ) {
				continue;
			}
			if ( self::PICKUP === $type ) {
				if ( null === $arrived_at || $date > $arrived_at ) {
					$arrived_at = $date;
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- API field name.
					$name     = $event->locationDisplayName ?? null;
					$location = is_string( $name ) ? sanitize_text_field( $name ) : null;
				}
			} elseif ( null === $last_move || $date > $last_move ) {
				$last_move = $date;
			}
		}

		if ( null === $arrived_at || ( null !== $last_move && $arrived_at <= $last_move ) ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- API field name.
			$arrived_at = self::parse_timestamp( $parcel->updateTime ?? null );
			$location   = null;
			if ( null !== $arrived_at && null !== $last_move && $arrived_at <= $last_move ) {
				$arrived_at = null;
			}
		}

		return new CourierTrackingResult(
			$this->get_slug(),
			$tracking_number,
			CourierTrackingResult::AWAITING_PICKUP,
			$arrived_at,
			'' === $location ? null : $location,
			self::PICKUP,
			pickup_point_type: 'locker'
		);
	}

	/**
	 * Parse an API timestamp with an explicit UTC offset and reject invalid dates.
	 *
	 * @param mixed $value Candidate ISO-8601 timestamp.
	 */
	private static function parse_timestamp( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value, $parts ) ) {
			return null;
		}

		$format = isset( $parts[1] ) ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
		$date   = DateTimeImmutable::createFromFormat( $format, $value );
		$errors = DateTimeImmutable::getLastErrors();
		// PHP 8.1 returns zero counts for a successful parse, while later versions return false.
		return false !== $date && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ? $date : null;
	}
}
