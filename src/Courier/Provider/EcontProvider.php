<?php
/**
 * Read-only Econt shipment tracking.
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
use Ewa\SmsPlusReminder\Scanner\UniversalOrderScanner;
use stdClass;
use WC_Order;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Econt's JSON response field names.

/**
 * Reads Econt's shipment status and identifies Econt AWBs stored in WooCommerce.
 *
 * @phpstan-type TrackingEvent array{time: DateTimeImmutable, type: string, office: string, code: string, pickup: bool}
 */
final class EcontProvider implements CourierProviderInterface, OfficeScheduleProviderInterface {

	private const ENDPOINTS          = [
		'prod'    => 'https://ee.econt.com/services',
		'sandbox' => 'https://demo.econt.com/ee/services',
	];
	private const STATUS_PATH        = '/Shipments/ShipmentService.getShipmentStatuses.json';
	private const OFFICES_PATH       = '/Nomenclatures/NomenclaturesService.getOffices.json';
	private const PICKUP_TYPES       = [ 'office', 'in_delivery_office', 'failed_delivery' ];
	private const TRANSIT_TYPES      = [ 'courier', 'courier_direction', 'first_try', 'second_try', 'redirect', 'in_pickup_courier', 'in_pickup_office', 'in_delivery_courier', 'arrival_departure_from_hub' ];
	private const TRANSIT_SUMMARIES  = [ 'Prepared in eEcont', 'Accepted in Econt', 'In route', 'In courier', 'In pick up courier', 'Accepted in office', 'Arrival departure from hub' ];
	private const TERMINAL_TYPES     = [
		'client'                 => CourierTrackingResult::DELIVERED,
		'return'                 => CourierTrackingResult::RETURNED,
		'is_returning_to_sender' => CourierTrackingResult::RETURNED,
		'returned_to_sender'     => CourierTrackingResult::RETURNED,
		'destroy'                => CourierTrackingResult::CANCELLED,
	];
	private const TERMINAL_SUMMARIES = [
		'Delivered'                       => 'client',
		'Cancelled before sending'        => 'destroy',
		'Cancelled after sending'         => 'destroy',
		'Is returning to sender'          => 'is_returning_to_sender',
		'Returned to sender'              => 'returned_to_sender',
		'Доставена'                       => 'client',
		'Анулирана след изпращане'        => 'destroy',
		'Анулирана преди изпращане'       => 'destroy',
		'Върната'                         => 'return',
		'Връща се към подател'            => 'is_returning_to_sender',
		'Върната и доставена към подател' => 'returned_to_sender',
	];

	/**
	 * Fixed HTTPS service endpoint, when the environment is supported.
	 *
	 * @var string|null
	 */
	private readonly ?string $base_url;

	/**
	 * HTTP Basic authorization value, when credentials are configured.
	 *
	 * @var string|null
	 */
	private readonly ?string $authorization;

	/**
	 * Accept credentials for the fixed production or demo service.
	 *
	 * @param array<string, mixed> $settings Normalized Econt entry from the settings repository.
	 */
	public function __construct( array $settings ) {
		$environment    = $settings['environment'] ?? 'prod';
		$this->base_url = is_string( $environment ) ? ( self::ENDPOINTS[ $environment ] ?? null ) : null;
		$username       = $settings['username'] ?? '';
		$password       = $settings['password'] ?? '';

		if ( true !== ( $settings['enabled'] ?? false ) || ! is_string( $username ) || '' === trim( $username ) || str_contains( $username, ':' ) || ! is_string( $password ) || '' === trim( $password ) ) {
			$this->authorization = null;
			return;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by HTTP Basic authentication.
		$this->authorization = 'Basic ' . base64_encode( $username . ':' . $password );
	}

	/** {@inheritDoc} */
	public function get_slug(): string {
		return 'econt';
	}

	/** {@inheritDoc} */
	public function is_configured(): bool {
		return null !== $this->base_url && null !== $this->authorization;
	}

	/**
	 * Use a single explicitly identified Econt AWB already attached to the order.
	 *
	 * @param WC_Order $order Order to identify.
	 */
	public function find_tracking_by_order( WC_Order $order ): ?string {
		if ( ! $this->is_configured() || $order->get_id() <= 0 ) {
			return null;
		}

		// The getMyAWB listing has no order reference. Phone and dates cannot prove order ownership.
		$tracking_number = null;
		foreach ( ( new UniversalOrderScanner() )->scan_order( $order ) as $candidate ) {
			if ( $this->get_slug() !== $candidate['courierHint'] || ! self::is_awb( $candidate['trackingNumber'] ) ) {
				continue;
			}
			if ( null !== $tracking_number ) {
				return null;
			}
			$tracking_number = $candidate['trackingNumber'];
		}

		return $tracking_number;
	}

	/**
	 * Track a shipment identified by its exact Econt AWB.
	 *
	 * @param string $tracking_number Econt shipment number.
	 */
	public function track_shipment( string $tracking_number ): CourierTrackingResult {
		$status = $this->get_status( $tracking_number );
		if ( null === $status ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::UNKNOWN );
		}

		$summary    = self::as_text( $status->shortDeliveryStatusEn ?? null );
		$raw_events = $status->trackingEvents ?? [];
		$terminal   = self::terminal_type( $status, $raw_events, $summary );
		if ( null !== $terminal ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, self::TERMINAL_TYPES[ $terminal ], raw_status: $terminal );
		}

		$delivery_time = $status->deliveryTime ?? '';
		if ( '' !== $delivery_time ) {
			$state = null !== self::parse_timestamp( $delivery_time ) ? CourierTrackingResult::DELIVERED : CourierTrackingResult::UNKNOWN;
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, $state, raw_status: $summary );
		}

		return $this->current_tracking( $tracking_number, $status, $raw_events, $summary );
	}

	/**
	 * Fetch the status of exactly the requested shipment.
	 *
	 * @param string $tracking_number Requested AWB.
	 */
	private function get_status( string $tracking_number ): ?stdClass {
		if ( null === $this->base_url || null === $this->authorization || ! self::is_awb( $tracking_number ) ) {
			return null;
		}
		$body = wp_json_encode( [ 'shipmentNumbers' => [ $tracking_number ] ] );
		if ( false === $body ) {
			return null;
		}

		$response = wp_remote_request(
			$this->base_url . self::STATUS_PATH,
			[
				'method'      => 'POST',
				'headers'     => [
					'Authorization' => $this->authorization,
					'Content-Type'  => 'application/json; charset=utf-8',
				],
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
			]
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), false, 512, JSON_BIGINT_AS_STRING );
		if ( ! $decoded instanceof stdClass || isset( $decoded->error ) || ! is_array( $decoded->shipmentStatuses ?? null ) || 1 !== count( $decoded->shipmentStatuses ) ) {
			return null;
		}
		$entry  = $decoded->shipmentStatuses[0];
		$status = $entry instanceof stdClass && ! isset( $entry->error ) ? ( $entry->status ?? null ) : null;
		return $status instanceof stdClass && ( $status->shipmentNumber ?? null ) === $tracking_number ? $status : null;
	}

	/**
	 * Find a terminal signal even if the courier omitted its timestamp.
	 *
	 * @param stdClass $status     Validated shipment status.
	 * @param mixed    $raw_events Tracking events from the response.
	 * @param string   $summary    English short status, if supplied.
	 */
	private static function terminal_type( stdClass $status, mixed $raw_events, string $summary ): ?string {
		$types = [ self::TERMINAL_SUMMARIES[ $summary ] ?? '', self::TERMINAL_SUMMARIES[ self::as_text( $status->shortDeliveryStatus ?? null ) ] ?? '' ];
		foreach ( is_array( $raw_events ) ? $raw_events : [] as $event ) {
			if ( $event instanceof stdClass && true !== ( $event->isReceipt ?? false ) ) {
				$types[] = self::as_text( $event->destinationType ?? null );
			}
		}
		$next_shipments = $status->nextShipments ?? [];
		foreach ( is_array( $next_shipments ) ? $next_shipments : [] as $shipment ) {
			$reason = $shipment instanceof stdClass ? self::as_text( $shipment->reason ?? null ) : '';
			$reason = strtolower( $reason );
			if ( CourierTrackingResult::RETURNED === ( self::TERMINAL_TYPES[ $reason ] ?? null ) ) {
				$types[] = $reason;
			}
		}

		foreach ( [ 'returned_to_sender', 'is_returning_to_sender', 'return', 'destroy', 'client' ] as $type ) {
			if ( in_array( $type, $types, true ) ) {
				return $type;
			}
		}
		return null;
	}

	/**
	 * Determine the current state and the start of the active office visit.
	 *
	 * @param string   $tracking_number Requested AWB.
	 * @param stdClass $status          Validated shipment status.
	 * @param mixed    $raw_events      Tracking events from the response.
	 * @param string   $summary         English short status, if supplied.
	 */
	private function current_tracking( string $tracking_number, stdClass $status, mixed $raw_events, string $summary ): CourierTrackingResult {
		$storage  = self::as_text( $status->storageOfficeName ?? null );
		$receiver = self::as_text( $status->receiverOfficeCode ?? null );
		$events   = self::tracking_events( $raw_events, $receiver );
		$unknown  = new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::UNKNOWN, raw_status: $summary );
		if ( null === $events ) {
			return $unknown;
		}
		if ( in_array( $summary, self::TRANSIT_SUMMARIES, true ) ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::IN_TRANSIT, raw_status: $summary );
		}
		if ( [] === $events ) {
			return '' !== $storage ? new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::AWAITING_PICKUP, pickup_location: $storage, raw_status: $summary, pickup_point_id: self::point_id( $receiver ) ) : $unknown;
		}

		$latest = $events[0];
		$sent   = self::parse_timestamp( $status->sendTime ?? null );
		if ( 'office' === $latest['type'] && null !== $sent && $latest['time'] <= $sent ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::IN_TRANSIT, raw_status: $latest['type'] );
		}
		if ( ! $latest['pickup'] ) {
			return in_array( $latest['type'], array_merge( self::TRANSIT_TYPES, self::PICKUP_TYPES ), true ) ? new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::IN_TRANSIT, raw_status: $latest['type'] ) : $unknown;
		}
		if ( '' !== $storage && '' !== $latest['office'] && $storage !== $latest['office'] ) {
			return $unknown;
		}

		$arrived = $latest['time'];
		foreach ( array_slice( $events, 1 ) as $event ) {
			if ( null !== $sent && $event['time'] <= $sent ) {
				break;
			}
			if ( ! $event['pickup'] || ! self::same_office( $latest, $event ) ) {
				if ( 0 === ( $event['time'] <=> $arrived ) ) {
					return $unknown;
				}
				break;
			}
			$arrived = $event['time'];
		}
		$office = '' !== $storage ? $storage : $latest['office'];
		return new CourierTrackingResult(
			$this->get_slug(),
			$tracking_number,
			CourierTrackingResult::AWAITING_PICKUP,
			$arrived,
			'' === $office ? null : $office,
			$latest['type'],
			pickup_point_id: self::point_id( '' !== $latest['code'] ? $latest['code'] : $receiver )
		);
	}

	/**
	 * Read the opening days of an office from the cached country office list.
	 *
	 * @param string $pickup_point_id Office code from the tracking result.
	 */
	public function office_schedule( string $pickup_point_id ): ?OfficeSchedule {
		if ( null === $this->base_url || null === $this->authorization || '' === $pickup_point_id ) {
			return null;
		}
		$map = OfficeScheduleCache::remember( $this->get_slug(), $this->base_url . '|offices', fn (): ?array => $this->fetch_office_map() );
		return OfficeSchedule::from_array( $map[ $pickup_point_id ] ?? null );
	}

	/**
	 * Fetch all Bulgarian offices and keep only their opening days.
	 *
	 * @return array<string, array{is_locker: bool, weekdays: array<int, bool>, dates: array<string, bool>}>|null Null on any failure.
	 */
	private function fetch_office_map(): ?array {
		$body = wp_json_encode( [ 'countryCode' => 'BGR' ] );
		if ( null === $this->base_url || null === $this->authorization || false === $body ) {
			return null;
		}
		$response = wp_remote_request(
			$this->base_url . self::OFFICES_PATH,
			[
				'method'      => 'POST',
				'headers'     => [
					'Authorization' => $this->authorization,
					'Content-Type'  => 'application/json; charset=utf-8',
				],
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
			]
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), false, 512, JSON_BIGINT_AS_STRING );
		if ( ! $decoded instanceof stdClass || isset( $decoded->error ) || ! is_array( $decoded->offices ?? null ) ) {
			return null;
		}

		$map = [];
		foreach ( $decoded->offices as $office ) {
			$code = $office instanceof stdClass ? self::as_text( $office->code ?? null ) : '';
			if ( '' !== $code ) {
				$map[ $code ] = self::parse_office( $office )->to_array();
			}
		}
		return $map;
	}

	/**
	 * Convert an office into opening days: weekdays from the normal hours, Saturday from the
	 * half-day hours, and Sunday closed. An automatic locker is always open.
	 *
	 * @param stdClass $office Econt office.
	 */
	private static function parse_office( stdClass $office ): OfficeSchedule {
		if ( true === ( $office->isAPS ?? false ) ) {
			return new OfficeSchedule( true );
		}
		$normal = self::has_hours( $office->normalBusinessHoursFrom ?? null, $office->normalBusinessHoursTo ?? null );
		if ( ! $normal && ! self::has_hours( $office->halfDayBusinessHoursFrom ?? null, $office->halfDayBusinessHoursTo ?? null ) ) {
			return new OfficeSchedule( false );
		}
		$half = self::has_hours( $office->halfDayBusinessHoursFrom ?? null, $office->halfDayBusinessHoursTo ?? null );
		return new OfficeSchedule(
			false,
			[
				1 => $normal,
				2 => $normal,
				3 => $normal,
				4 => $normal,
				5 => $normal,
				6 => $half,
				7 => false,
			]
		);
	}

	/**
	 * Tell whether an opening and closing time describe a working day.
	 *
	 * @param mixed $from Opening time.
	 * @param mixed $to   Closing time.
	 */
	private static function has_hours( mixed $from, mixed $to ): bool {
		$from = is_scalar( $from ) ? trim( (string) $from ) : '';
		$to   = is_scalar( $to ) ? trim( (string) $to ) : '';
		return '' !== $from && '' !== $to && $from !== $to;
	}

	/**
	 * Accept only a plain office code.
	 *
	 * @param string $code Office code from the courier.
	 */
	private static function point_id( string $code ): string {
		return 1 === preg_match( '/\A[A-Za-z0-9._-]{1,40}\z/', $code ) ? $code : '';
	}

	/**
	 * Sort original parcel events newest first, putting movement ahead of pickup in a tie.
	 *
	 * @param mixed  $raw_events Tracking events from the response.
	 * @param string $receiver   Destination office code, if supplied.
	 * @return list<TrackingEvent>|null
	 */
	private static function tracking_events( mixed $raw_events, string $receiver ): ?array {
		if ( ! is_array( $raw_events ) ) {
			return null;
		}
		$events = [];
		foreach ( $raw_events as $event ) {
			if ( ! $event instanceof stdClass ) {
				return null;
			}
			$type = self::as_text( $event->destinationType ?? null );
			// Return receipts and instructions do not move the original parcel.
			if ( true === ( $event->isReceipt ?? false ) || 'instruction' === $type ) {
				continue;
			}
			$time = self::parse_timestamp( $event->time ?? null );
			if ( '' === $type || null === $time ) {
				return null;
			}
			$code     = self::as_text( $event->officeCode ?? null );
			$events[] = [
				'time'   => $time,
				'type'   => $type,
				'office' => self::as_text( $event->officeName ?? null ),
				'code'   => $code,
				'pickup' => in_array( $type, self::PICKUP_TYPES, true ) && ( '' === $receiver || '' === $code || $receiver === $code ),
			];
		}
		usort(
			$events,
			static function ( array $left, array $right ): int {
				$by_time = $right['time'] <=> $left['time'];
				return 0 !== $by_time ? $by_time : $left['pickup'] <=> $right['pickup'];
			}
		);
		return $events;
	}

	/**
	 * Compare office codes when both are available, or compare the supplied office names.
	 *
	 * @param array $latest Current visit event.
	 * @param array $event  Earlier event.
	 * @phpstan-param TrackingEvent $latest
	 * @phpstan-param TrackingEvent $event
	 */
	private static function same_office( array $latest, array $event ): bool {
		if ( '' !== $latest['code'] && '' !== $event['code'] ) {
			return $latest['code'] === $event['code'];
		}
		return '' !== $latest['office'] && $latest['office'] === $event['office'];
	}

	/**
	 * Preserve digit-only AWBs as strings.
	 *
	 * @param string $value Shipment number.
	 */
	private static function is_awb( string $value ): bool {
		return 1 === preg_match( '/\A[0-9]{1,64}\z/', $value ) && '' !== ltrim( $value, '0' );
	}

	/**
	 * Read a string field without coercing other response values.
	 *
	 * @param mixed $value Response field.
	 */
	private static function as_text( mixed $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Parse explicit-zone ISO timestamps and the Unix milliseconds used in Econt's JSON example.
	 *
	 * @param mixed $value Courier timestamp.
	 */
	private static function parse_timestamp( mixed $value ): ?DateTimeImmutable {
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( 1 === preg_match( '/\A[1-9][0-9]{12}\z/', $value ) ) {
			$format = 'U.u';
			$value  = substr( $value, 0, -3 ) . '.' . substr( $value, -3 );
		} elseif ( 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)\z/', $value ) ) {
			$format = str_contains( $value, '.' ) ? '!Y-m-d\TH:i:s.uO' : '!Y-m-d\TH:i:sO';
		} else {
			return null;
		}

		$date   = DateTimeImmutable::createFromFormat( $format, $value );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $date && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ? $date : null;
	}
}
