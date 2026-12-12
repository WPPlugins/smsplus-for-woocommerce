<?php
/**
 * Read-only Speedy shipment lookup and tracking.
 *
 * @package Ewa\SmsPlusReminder\Courier\Provider
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier\Provider;

use DateTimeImmutable;
use Ewa\SmsPlusReminder\Courier\CourierProviderInterface;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use Ewa\SmsPlusReminder\Courier\OfficeSchedule;
use Ewa\SmsPlusReminder\Courier\OfficeScheduleCache;
use Ewa\SmsPlusReminder\Courier\OfficeScheduleProviderInterface;
use stdClass;
use WC_Order;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Speedy's JSON response field names.

/**
 * Queries Speedy's REST API without modifying shipments.
 *
 * @phpstan-type Operation array{code: int, date: DateTimeImmutable, place: string, redirect: string|null, office: string}
 */
final class SpeedyProvider implements CourierProviderInterface, OfficeScheduleProviderInterface {

	private const BASE_URL      = 'https://api.speedy.bg/v1';
	private const MAX_REDIRECTS = 3;
	private const REDIRECTED    = 115;
	private const PREDICT       = 175;
	private const NOTIFICATION  = 1134;
	private const SELF_COLLECT  = 134;

	private const PICKUP_CODES    = [ 11, 134, self::NOTIFICATION ];
	private const TERMINAL_STATES = [
		-14 => CourierTrackingResult::DELIVERED,
		111 => CourierTrackingResult::RETURNED,
		123 => CourierTrackingResult::RETURNED,
		124 => CourierTrackingResult::RETURNED,
		125 => CourierTrackingResult::CANCELLED,
		127 => CourierTrackingResult::CANCELLED,
		128 => CourierTrackingResult::CANCELLED,
		129 => CourierTrackingResult::CANCELLED,
	];
	private const TRANSIT_CODES   = [ 1, 2, 12, 21, 38, 39, 44, 69, 112, 114, 116, 120, 121, 136, 144, 148, 152, 164, 169, 176, 181, 190, 195, 217 ];

	/**
	 * Authenticated request fields, or null when the provider is unavailable.
	 *
	 * @var array{userName: string, password: string, language: string, clientSystemId?: int}|null
	 */
	private readonly ?array $authentication;

	/**
	 * Validate the Speedy settings against the documented production endpoint.
	 *
	 * @param array<string, mixed> $settings Normalized Speedy entry from the settings repository.
	 */
	public function __construct( array $settings ) {
		$username  = $settings['username'] ?? '';
		$password  = $settings['password'] ?? '';
		$client_id = $settings['client_system_id'] ?? '';

		// Speedy's API reference only documents the production endpoint.
		if ( true !== ( $settings['enabled'] ?? false ) || 'prod' !== ( $settings['environment'] ?? 'prod' ) ||
			! is_string( $username ) || '' === trim( $username ) || ! is_string( $password ) || '' === trim( $password ) ) {
			$this->authentication = null;
			return;
		}

		$authentication = [
			'userName' => $username,
			'password' => $password,
			'language' => 'BG',
		];
		if ( '' !== $client_id ) {
			$id = is_string( $client_id ) && ctype_digit( $client_id ) ? filter_var( ltrim( $client_id, '0' ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] ) : false;
			if ( false === $id ) {
				$this->authentication = null;
				return;
			}
			$authentication['clientSystemId'] = $id;
		}
		$this->authentication = $authentication;
	}

	/** {@inheritDoc} */
	public function get_slug(): string {
		return 'speedy';
	}

	/** {@inheritDoc} */
	public function is_configured(): bool {
		return null !== $this->authentication;
	}

	/**
	 * Look for the first valid barcode attached to the WooCommerce order reference.
	 *
	 * @param WC_Order $order Order to identify.
	 */
	public function find_tracking_by_order( WC_Order $order ): ?string {
		$order_id = $order->get_id();
		if ( ! $this->is_configured() || $order_id <= 0 ) {
			return null;
		}

		$references = array_unique( [ trim( $order->get_order_number() ), (string) $order_id ] );
		foreach ( $references as $reference ) {
			if ( '' === $reference ) {
				continue;
			}

			$response = $this->request(
				'/shipment/search',
				[
					'ref'            => $reference,
					'searchInRef'    => 0,
					'shipmentsOnly'  => true,
					'includeReturns' => false,
				]
			);
			$barcodes = $response->barcodes ?? null;
			if ( ! is_array( $barcodes ) ) {
				return null;
			}
			foreach ( $barcodes as $barcode ) {
				if ( self::is_parcel_id( $barcode ) ) {
					return $barcode;
				}
			}
		}

		return null;
	}

	/**
	 * Retrieve the active Speedy shipment while preserving the original identifier.
	 *
	 * @param string $tracking_number Original parcel ID.
	 */
	public function track_shipment( string $tracking_number ): CourierTrackingResult {
		$parcel_id  = $tracking_number;
		$visited    = [];
		$redirects  = 0;
		$raw_status = '';

		while ( self::is_parcel_id( $parcel_id ) && ! isset( $visited[ $parcel_id ] ) && $redirects <= self::MAX_REDIRECTS ) {
			$visited[ $parcel_id ] = true;
			$operations            = $this->get_operations( $parcel_id );
			if ( [] === $operations ) {
				break;
			}

			$latest     = self::current_operation( $operations );
			$code       = $latest['code'];
			$raw_status = (string) $code;
			if ( self::REDIRECTED === $code ) {
				$parcel_id = $latest['redirect'];
				++$redirects;
				continue;
			}

			$state = self::TERMINAL_STATES[ $code ] ?? CourierTrackingResult::UNKNOWN;
			if ( in_array( $code, self::PICKUP_CODES, true ) ) {
				return $this->pickup_result( $tracking_number, $operations );
			}
			if ( in_array( $code, self::TRANSIT_CODES, true ) ) {
				$state = CourierTrackingResult::IN_TRANSIT;
			}
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, $state, raw_status: $raw_status );
		}

		return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::UNKNOWN, raw_status: $raw_status );
	}

	/**
	 * Retrieve validated operations ordered from newest to oldest.
	 *
	 * @param string $parcel_id Requested parcel ID.
	 * @return list<Operation>
	 */
	private function get_operations( string $parcel_id ): array {
		$response = $this->request(
			'/track',
			[
				'lastOperationOnly' => false,
				'parcels'           => [ [ 'id' => $parcel_id ] ],
			]
		);
		$parcels  = $response->parcels ?? null;
		$parcel   = is_array( $parcels ) && 1 === count( $parcels ) ? $parcels[0] : null;
		if ( ! $parcel instanceof stdClass ) {
			return [];
		}
		$parcel = get_object_vars( $parcel );
		if ( ( $parcel['parcelId'] ?? null ) !== $parcel_id || isset( $parcel['error'] ) || ! is_array( $parcel['operations'] ?? null ) ) {
			return [];
		}

		$operations = [];
		foreach ( $parcel['operations'] as $entry ) {
			$operation = $entry instanceof stdClass ? get_object_vars( $entry ) : [];
			$code      = $operation['operationCode'] ?? null;
			if ( ! is_int( $code ) ) {
				return [];
			}
			if ( self::PREDICT === $code ) {
				continue;
			}
			$date = self::parse_timestamp( $operation['dateTime'] ?? null );
			if ( null === $date ) {
				return [];
			}
			$redirect     = $operation['redirectShipmentId'] ?? null;
			$operations[] = [
				'code'     => $code,
				'date'     => $date,
				'place'    => is_string( $operation['place'] ?? null ) ? trim( $operation['place'] ) : '',
				'redirect' => self::is_parcel_id( $redirect ) ? $redirect : null,
				'office'   => self::SELF_COLLECT === $code ? self::office_id( $operation['additionalInfo'] ?? null ) : '',
			];
		}

		// At identical timestamps, transitions away from pickup take precedence.
		usort(
			$operations,
			static fn ( array $left, array $right ): int => [ $right['date'], self::operation_priority( $right['code'] ), $right['code'], $right['place'], '#' . $right['redirect'] ]
				<=> [ $left['date'], self::operation_priority( $left['code'] ), $left['code'], $left['place'], '#' . $left['redirect'] ]
		);
		return $operations;
	}

	/**
	 * Resolve terminal scans and notifications queued before a departure or redirect.
	 *
	 * @param array $operations Newest-first tracking operations.
	 * @return array Normalized current operation.
	 * @phpstan-param non-empty-list<Operation> $operations
	 * @phpstan-return Operation
	 */
	private static function current_operation( array $operations ): array {
		$latest   = $operations[0];
		$previous = null;
		foreach ( $operations as $operation ) {
			$code = $operation['code'];
			if ( isset( self::TERMINAL_STATES[ $code ] ) ) {
				return $operation;
			}
			if ( self::NOTIFICATION !== $latest['code'] ) {
				continue;
			}
			if ( null === $previous ) {
				if ( self::NOTIFICATION === $code ) {
					continue;
				}
				$previous = $operation;
				if ( self::REDIRECTED === $code ) {
					$latest = $operation;
				}
			} elseif ( in_array( $code, self::PICKUP_CODES, true ) && ! in_array( $previous['code'], self::PICKUP_CODES, true ) ) {
				$latest = $previous;
			}
		}
		return $latest;
	}

	/**
	 * Get tie-breaking priority for scans recorded at the same instant.
	 *
	 * @param int $code Speedy operation code.
	 */
	private static function operation_priority( int $code ): int {
		return match ( true ) {
			isset( self::TERMINAL_STATES[ $code ] ) => 3,
			self::REDIRECTED === $code => 2,
			in_array( $code, self::PICKUP_CODES, true ) => 0,
			default => 1,
		};
	}

	/**
	 * Find the start and most recent named place of the current uninterrupted wait.
	 *
	 * @param string $tracking_number Original parcel ID.
	 * @param array  $operations      Newest-first operations starting with a pickup scan.
	 * @phpstan-param non-empty-list<Operation> $operations
	 */
	private function pickup_result( string $tracking_number, array $operations ): CourierTrackingResult {
		$arrived_at = $operations[0]['date'];
		$location   = '';
		$office     = '';

		foreach ( $operations as $operation ) {
			if ( ! in_array( $operation['code'], self::PICKUP_CODES, true ) ) {
				break;
			}
			if ( '' === $office ) {
				$office = $operation['office'];
			}
			$place = $operation['place'];
			if ( '' !== $place ) {
				if ( '' !== $location && $place !== $location ) {
					break;
				}
				$location = $place;
			}
			$arrived_at = $operation['date'];
		}

		return new CourierTrackingResult(
			$this->get_slug(),
			$tracking_number,
			CourierTrackingResult::AWAITING_PICKUP,
			$arrived_at,
			'' === $location ? null : $location,
			(string) $operations[0]['code'],
			pickup_point_id: $office
		);
	}

	/**
	 * Read the opening days of an office from Speedy's office record.
	 *
	 * @param string $pickup_point_id Numeric Speedy office ID.
	 */
	public function office_schedule( string $pickup_point_id ): ?OfficeSchedule {
		if ( null === $this->authentication || 1 !== preg_match( '/\A[1-9][0-9]{0,9}\z/', $pickup_point_id ) ) {
			return null;
		}
		$data = OfficeScheduleCache::remember(
			$this->get_slug(),
			self::BASE_URL . '|' . $pickup_point_id,
			function () use ( $pickup_point_id ): ?array {
				$office = $this->request( '/location/office/' . $pickup_point_id, [] );
				if ( null === $office ) {
					return null;
				}
				return self::parse_office( ( $office->office ?? null ) instanceof stdClass ? $office->office : $office )->to_array();
			}
		);
		return OfficeSchedule::from_array( $data );
	}

	/**
	 * Convert an office record into opening days. A day without hours, or with equal opening and
	 * closing times, is closed. Dated entries that only repeat the standard schedule are ignored.
	 *
	 * @param stdClass $office Speedy office.
	 */
	private static function parse_office( stdClass $office ): OfficeSchedule {
		$locker = 'APT' === ( $office->type ?? null );
		if ( ! isset( $office->workingTimeFrom ) && ! isset( $office->workingTimeTo ) ) {
			return new OfficeSchedule( $locker );
		}

		$weekday  = self::is_working( $office->workingTimeFrom ?? null, $office->workingTimeTo ?? null );
		$saturday = self::is_working( $office->workingTimeHalfFrom ?? null, $office->workingTimeHalfTo ?? null );
		$sunday   = self::is_working( $office->workingTimeDayOffFrom ?? null, $office->workingTimeDayOffTo ?? null );
		$dates    = [];
		$schedule = $office->workingTimeSchedule ?? null;
		foreach ( is_array( $schedule ) ? $schedule : [] as $entry ) {
			if ( ! $entry instanceof stdClass || true === ( $entry->standardSchedule ?? false ) || ! is_string( $entry->date ?? null ) ) {
				continue;
			}
			if ( 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2})/', $entry->date, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
				$dates[ $parts[1] . '-' . $parts[2] . '-' . $parts[3] ] = self::is_working( $entry->workingTimeFrom ?? null, $entry->workingTimeTo ?? null );
			}
		}
		return new OfficeSchedule(
			$locker,
			[
				1 => $weekday,
				2 => $weekday,
				3 => $weekday,
				4 => $weekday,
				5 => $weekday,
				6 => $saturday,
				7 => $sunday,
			],
			$dates
		);
	}

	/**
	 * Tell whether opening and closing times describe a working day.
	 *
	 * @param mixed $from Opening time.
	 * @param mixed $to   Closing time.
	 */
	private static function is_working( mixed $from, mixed $to ): bool {
		$from = is_scalar( $from ) ? trim( (string) $from ) : '';
		$to   = is_scalar( $to ) ? trim( (string) $to ) : '';
		return '' !== $from && '' !== $to && $from !== $to;
	}

	/**
	 * Derive a numeric office ID from the extra data of a self-collection scan.
	 *
	 * Only a plain positive integer in geoPUDOId, or the officeId or id query parameter of
	 * officeURL, is accepted. Anything else leaves the office unknown.
	 *
	 * @param mixed $info The operation's additionalInfo.
	 */
	private static function office_id( mixed $info ): string {
		if ( ! $info instanceof stdClass ) {
			return '';
		}
		$id = $info->geoPUDOId ?? null;
		if ( is_int( $id ) && $id > 0 ) {
			return (string) $id;
		}
		if ( is_string( $id ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/', trim( $id ) ) ) {
			return trim( $id );
		}
		$url = $info->officeURL ?? null;
		if ( is_string( $url ) && 1 === preg_match( '/[?&](?:officeId|id)=([1-9][0-9]{0,9})(?:&|#|\z)/i', $url, $parts ) ) {
			return $parts[1];
		}
		return '';
	}

	/**
	 * Send an authenticated JSON request and decode a successful response.
	 *
	 * @param string               $path    Read-only Speedy endpoint: search, track, or one office.
	 * @param array<string, mixed> $payload Method-specific request fields.
	 */
	private function request( string $path, array $payload ): ?stdClass {
		if ( null === $this->authentication ) {
			return null;
		}

		$body = wp_json_encode( $this->authentication + $payload );
		if ( false === $body ) {
			return null;
		}

		$response = wp_remote_request(
			self::BASE_URL . $path,
			[
				'method'      => 'POST',
				'headers'     => [ 'Content-Type' => 'application/json; charset=utf-8' ],
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
			]
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ) );
		return $decoded instanceof stdClass && ! isset( $decoded->error ) ? $decoded : null;
	}

	/**
	 * Validate a barcode without altering its digits.
	 *
	 * @param mixed $value Barcode supplied by the order or courier.
	 * @phpstan-assert-if-true string $value
	 */
	private static function is_parcel_id( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,64}\z/', $value ) && '' !== ltrim( $value, '0' );
	}

	/**
	 * Parse an exact timestamp with an explicit time zone.
	 *
	 * @param mixed $value Timestamp supplied by Speedy.
	 */
	private static function parse_timestamp( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)\z/', $value ) ) {
			return null;
		}

		$format = str_contains( $value, '.' ) ? '!Y-m-d\TH:i:s.uO' : '!Y-m-d\TH:i:sO';
		$date   = DateTimeImmutable::createFromFormat( $format, $value );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $date && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ? $date : null;
	}
}
