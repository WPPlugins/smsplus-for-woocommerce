<?php
/**
 * Read-only Pigeon Express shipment lookup and tracking.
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

/** Queries Pigeon Express without modifying shipments. */
final class PigeonProvider implements CourierProviderInterface, OfficeScheduleProviderInterface {

	private const PRODUCTION    = 'https://api.pigeonexpress.com/v1';
	private const SANDBOX       = 'https://api-demo.pigeonexpress.com/v1';
	private const MAX_REDIRECTS = 3;
	private const OFFICE_PAGES  = 30;
	private const WEEKDAYS      = [
		'monday'    => 1,
		'tuesday'   => 2,
		'wednesday' => 3,
		'thursday'  => 4,
		'friday'    => 5,
		'saturday'  => 6,
		'sunday'    => 7,
	];

	private const ACCEPTED   = 'shipment_accepted_in_office';
	private const UNTRACKED  = 'shipment_untracked';
	private const REDIRECTED = 'shipment_redirected';

	private const TERMINAL_STATES = [
		'shipment_delivered_to_recipient' => CourierTrackingResult::DELIVERED,
		'shipment_returning_to_sender'    => CourierTrackingResult::RETURNED,
		'shipment_cancelled'              => CourierTrackingResult::CANCELLED,
	];

	/**
	 * Validated base URL, or null when the provider is unavailable.
	 *
	 * @var string|null
	 */
	private readonly ?string $base_url;

	/**
	 * Pigeon Express request headers.
	 *
	 * @var array<string, string>
	 */
	private readonly array $headers;

	/**
	 * Apply the normalized Pigeon settings.
	 *
	 * @param array<string, mixed> $settings Normalized Pigeon courier settings.
	 */
	public function __construct( array $settings ) {
		$key         = $settings['api_key'] ?? null;
		$secret      = $settings['api_secret'] ?? null;
		$environment = $settings['environment'] ?? 'prod';
		$base_url    = $settings['base_url'] ?? '';

		if ( true !== ( $settings['enabled'] ?? false ) || ! is_string( $key ) || ! is_string( $secret ) ||
			'' === trim( $key ) || '' === trim( $secret ) || preg_match( '/[\x00-\x1F\x7F]/', $key . $secret ) ||
			! in_array( $environment, [ 'prod', 'sandbox' ], true ) || ! is_string( $base_url ) ) {
			$this->base_url = null;
			$this->headers  = [];
			return;
		}

		$this->base_url = self::normalize_base_url( $base_url, 'sandbox' === $environment );
		$this->headers  = [
			'Accept'       => 'application/json',
			'X-API-Key'    => trim( $key ),
			'X-API-Secret' => trim( $secret ),
		];
	}

	/** {@inheritDoc} */
	public function get_slug(): string {
		return 'pigeon';
	}

	/** {@inheritDoc} */
	public function is_configured(): bool {
		return null !== $this->base_url;
	}

	/**
	 * Resolve a unique Pigeon-labelled tracking number from the order scanner.
	 *
	 * The API does not expose a shipment search by external order reference.
	 *
	 * @param WC_Order $order Order to identify.
	 */
	public function find_tracking_by_order( WC_Order $order ): ?string {
		if ( ! $this->is_configured() || $order->get_id() <= 0 ) {
			return null;
		}

		$match = null;
		foreach ( ( new UniversalOrderScanner() )->scan_order( $order ) as $candidate ) {
			$number = $candidate['trackingNumber'];
			if ( $this->get_slug() !== $candidate['courierHint'] || null === self::shipment_reference( $number ) ) {
				continue;
			}
			if ( null !== $match ) {
				return null;
			}
			$match = $number;
		}
		return $match;
	}

	/**
	 * Track the current shipment and preserve the original order tracking number.
	 *
	 * @param string $tracking_number Original shipment reference or package barcode.
	 */
	public function track_shipment( string $tracking_number ): CourierTrackingResult {
		$reference  = self::shipment_reference( $tracking_number );
		$canonical  = null;
		$visited    = [];
		$raw_status = '';

		for ( $hop = 0; null !== $reference && ! isset( $visited[ $reference ] ) && $hop <= self::MAX_REDIRECTS; ++$hop ) {
			$visited[ $reference ] = true;
			$shipment              = $this->request_shipment( $reference, true );
			if ( null === $shipment || ( 0 === $hop && $tracking_number !== $reference && ! self::has_package( $shipment, $tracking_number ) ) ) {
				break;
			}
			$canonical ??= $reference;

			$raw_status = is_string( $shipment->status_code ?? null ) ? $shipment->status_code : '';
			$terminal   = self::terminal_state( $shipment, $raw_status );
			if ( null !== $terminal ) {
				return new CourierTrackingResult( $this->get_slug(), $tracking_number, $terminal, raw_status: $raw_status, canonical_tracking_number: $canonical );
			}
			if ( self::REDIRECTED === $raw_status ) {
				if ( self::MAX_REDIRECTS === $hop ) {
					break;
				}
				$reference = $this->redirect_reference( $reference, $shipment );
				continue;
			}
			if ( in_array( $raw_status, [ self::ACCEPTED, self::UNTRACKED ], true ) ) {
				return $this->pickup_result( $tracking_number, $reference, $shipment, $raw_status, $canonical );
			}

			$state = in_array( $raw_status, [ 'shipment_registered', 'shipment_courier_assigned' ], true )
				? CourierTrackingResult::IN_TRANSIT : CourierTrackingResult::UNKNOWN;
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, $state, raw_status: $raw_status, canonical_tracking_number: $canonical );
		}

		return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::UNKNOWN, raw_status: $raw_status, canonical_tracking_number: $canonical );
	}

	/**
	 * Normalize a versioned HTTPS API base and reject unsafe URL components.
	 *
	 * @param string $configured Configured URL from the courier settings.
	 * @param bool   $sandbox    Whether to use the sandbox default.
	 */
	private static function normalize_base_url( string $configured, bool $sandbox ): ?string {
		$url = rtrim( trim( $configured ), '/' );
		if ( '' === $url || ( $sandbox && self::PRODUCTION === $url ) ) {
			return $sandbox ? self::SANDBOX : self::PRODUCTION;
		}
		if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		$host  = $parts['host'] ?? '';
		$path  = $parts['path'] ?? '';
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ||
			isset( $parts['query'] ) || isset( $parts['fragment'] ) ||
			1 !== preg_match( '/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]\z/i', $host ) ||
			preg_match( '/\.(?:localhost|local|internal|test|invalid|lan|home)\z/i', $host ) ||
			1 !== preg_match( '#\A(?:/[a-z0-9_-]+)*\z#i', $path ) ) {
			return null;
		}

		return str_ends_with( $path, '/v1' ) ? $url : $url . '/v1';
	}

	/**
	 * Read a shipment's tracking history or details and verify response identity.
	 *
	 * @param string $reference Validated shipment reference.
	 * @param bool   $tracking  Whether to request tracking history.
	 */
	private function request_shipment( string $reference, bool $tracking = false ): ?stdClass {
		if ( null === $this->base_url ) {
			return null;
		}

		$response = wp_safe_remote_get(
			$this->base_url . '/shipments/' . rawurlencode( $reference ) . ( $tracking ? '/track' : '' ),
			[
				'headers'     => $this->headers,
				'timeout'     => 15,
				'redirection' => 0,
			]
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ) );
		$data    = $decoded->data ?? null;
		return true === ( $decoded->success ?? false ) && $data instanceof stdClass && ( $data->reference_number ?? null ) === $reference ? $data : null;
	}

	/**
	 * Extract the shipment reference from a reference or a package barcode.
	 *
	 * @param string $number Original tracking number.
	 */
	private static function shipment_reference( string $number ): ?string {
		return 1 === preg_match( '/\A([0-9]{1,50})(?:-[1-9][0-9]*)?\z/', $number, $parts ) &&
			strlen( $number ) <= 64 && '' !== ltrim( $parts[1], '0' ) ? $parts[1] : null;
	}

	/**
	 * Verify that the exact barcode appears in the requested shipment's packages.
	 *
	 * @param stdClass $shipment Shipment tracking data.
	 * @param string   $number   Original package barcode.
	 */
	private static function has_package( stdClass $shipment, string $number ): bool {
		$packages = $shipment->packages ?? null;
		foreach ( is_array( $packages ) ? $packages : [] as $package ) {
			if ( ( $package->tracking_number ?? null ) === $number ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Map current terminal outcomes, including a return linked to an uncollected shipment.
	 *
	 * @param stdClass $shipment Shipment tracking data.
	 * @param string   $status   Current shipment status code.
	 */
	private static function terminal_state( stdClass $shipment, string $status ): ?string {
		if ( isset( $shipment->delivery_date ) || ( $shipment->partial_acceptance ?? null ) instanceof stdClass ) {
			return CourierTrackingResult::DELIVERED;
		}
		if ( isset( self::TERMINAL_STATES[ $status ] ) ) {
			return self::TERMINAL_STATES[ $status ];
		}
		$links = $shipment->chain_after ?? null;
		if ( in_array( $status, [ self::ACCEPTED, self::UNTRACKED ], true ) && is_array( $links ) ) {
			foreach ( $links as $linked ) {
				if ( 'shipment_returning_to_sender' === ( $linked->status_code ?? null ) ) {
					return CourierTrackingResult::RETURNED;
				}
			}
		}
		return null;
	}

	/**
	 * Identify the linked redirect, using direct neighbour relations for a branched chain.
	 *
	 * @param string   $reference Current shipment reference.
	 * @param stdClass $shipment  Current tracking response.
	 */
	private function redirect_reference( string $reference, stdClass $shipment ): ?string {
		$chain = $shipment->chain_after ?? null;
		if ( ! is_array( $chain ) || [] === $chain ) {
			return null;
		}

		$references = [];
		foreach ( $chain as $entry ) {
			$linked = $entry->reference_number ?? null;
			if ( ! is_string( $linked ) || self::shipment_reference( $linked ) !== $linked ) {
				return null;
			}
			$references[] = $linked;
		}
		if ( 1 === count( $references ) ) {
			return $references[0];
		}

		$details = $this->request_shipment( $reference );
		$related = $details->related_shipments ?? null;
		$target  = null;
		foreach ( is_array( $related ) ? $related : [] as $entry ) {
			if ( 'redirected' !== ( $entry->relation ?? null ) ) {
				continue;
			}
			$linked = $entry->reference_number ?? null;
			if ( null !== $target || ! is_string( $linked ) || ! in_array( $linked, $references, true ) ) {
				return null;
			}
			$target = $linked;
		}
		return $target;
	}

	/**
	 * Resolve a pickup event and its courier office or locker.
	 *
	 * @param string   $tracking_number Original order tracking number.
	 * @param string   $reference       Current shipment reference.
	 * @param stdClass $shipment        Current tracking response.
	 * @param string   $status          Pickup-related shipment status.
	 * @param string   $canonical       Verified original shipment reference.
	 */
	private function pickup_result( string $tracking_number, string $reference, stdClass $shipment, string $status, string $canonical ): CourierTrackingResult {
		$event = self::latest_event( $shipment );
		if ( null !== $event && $status !== $event['code'] ) {
			$state = self::TERMINAL_STATES[ $event['code'] ] ?? CourierTrackingResult::UNKNOWN;
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, $state, raw_status: $event['code'], canonical_tracking_number: $canonical );
		}

		$details        = $this->request_shipment( $reference );
		$details_status = $details->status->code ?? null;
		$terminal       = null !== $details ? self::terminal_state( $details, is_string( $details_status ) ? $details_status : '' ) : null;
		if ( null !== $terminal ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, $terminal, raw_status: is_string( $details_status ) ? $details_status : $status, canonical_tracking_number: $canonical );
		}
		if ( is_string( $details_status ) && $details_status !== $status ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::UNKNOWN, raw_status: $details_status, canonical_tracking_number: $canonical );
		}
		$related = $details->related_shipments ?? null;
		foreach ( is_array( $related ) ? $related : [] as $entry ) {
			if ( 'return_to_sender' === ( $entry->relation ?? null ) ) {
				return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::RETURNED, raw_status: $status, canonical_tracking_number: $canonical );
			}
		}

		$office = in_array( $details->delivery->type ?? null, [ 'office', 'locker' ], true ) ? ( $details->delivery->office ?? null ) : null;
		$name   = $office->name ?? null;
		if ( self::ACCEPTED === $status && ! self::is_recipient_office_scan( $shipment, $details, $office, $event ) ) {
			return new CourierTrackingResult( $this->get_slug(), $tracking_number, CourierTrackingResult::IN_TRANSIT, raw_status: $status, canonical_tracking_number: $canonical );
		}

		$location = is_string( $name ) ? sanitize_text_field( $name ) : '';
		$type     = $details->delivery->type ?? null;
		$code     = $office->code ?? null;
		return new CourierTrackingResult(
			$this->get_slug(),
			$tracking_number,
			CourierTrackingResult::AWAITING_PICKUP,
			$event['date'] ?? null,
			'' !== $location ? $location : null,
			$status,
			$canonical,
			in_array( $type, [ 'office', 'locker' ], true ) ? $type : '',
			is_string( $code ) && 1 === preg_match( '/\A[A-Za-z0-9._-]{1,40}\z/', $code ) ? $code : ''
		);
	}

	/**
	 * Read the opening days of an office or locker from the paged office list.
	 *
	 * The shipment reports the office code, but the single-office endpoint takes a numeric ID, so
	 * the list is read once and cached whole.
	 *
	 * @param string $pickup_point_id Office code from the tracking result.
	 */
	public function office_schedule( string $pickup_point_id ): ?OfficeSchedule {
		if ( null === $this->base_url || '' === $pickup_point_id ) {
			return null;
		}
		$map = OfficeScheduleCache::remember( $this->get_slug(), $this->base_url . '|offices', fn (): ?array => $this->fetch_office_map() );
		return OfficeSchedule::from_array( $map[ $pickup_point_id ] ?? null );
	}

	/**
	 * Fetch every active office and locker and keep only its opening days.
	 *
	 * @return array<string, array{is_locker: bool, weekdays: array<int, bool>, dates: array<string, bool>}>|null Null when any page fails.
	 */
	private function fetch_office_map(): ?array {
		$map = [];
		for ( $page = 1; $page <= self::OFFICE_PAGES; $page++ ) {
			$response = wp_safe_remote_get(
				$this->base_url . '/offices?page=' . $page . '&per_page=100',
				[
					'headers'     => $this->headers,
					'timeout'     => 15,
					'redirection' => 0,
				]
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return null;
			}
			$decoded = json_decode( wp_remote_retrieve_body( $response ) );
			$offices = $decoded->data ?? null;
			if ( true !== ( $decoded->success ?? false ) || ! is_array( $offices ) ) {
				return null;
			}
			foreach ( $offices as $office ) {
				$code = $office->code ?? null;
				if ( $office instanceof stdClass && is_string( $code ) && '' !== $code ) {
					$map[ $code ] = self::parse_office( $office )->to_array();
				}
			}
			$last = $decoded->meta->last_page ?? 1;
			if ( ! is_int( $last ) || $page >= $last ) {
				break;
			}
		}
		return $map;
	}

	/**
	 * Convert an office into its opening days. A weekday without hours is closed.
	 *
	 * @param stdClass $office Office or locker.
	 */
	private static function parse_office( stdClass $office ): OfficeSchedule {
		$hours = $office->working_hours ?? null;
		if ( ! is_array( $hours ) || [] === $hours ) {
			return new OfficeSchedule( 'locker' === ( $office->type ?? null ) );
		}
		$weekdays = array_fill_keys( self::WEEKDAYS, false );
		foreach ( $hours as $entry ) {
			$day   = $entry->day ?? null;
			$open  = $entry->open ?? null;
			$close = $entry->close ?? null;
			if ( is_string( $day ) && isset( self::WEEKDAYS[ $day ] ) && is_string( $open ) && is_string( $close ) && '' !== $open && $open !== $close ) {
				$weekdays[ self::WEEKDAYS[ $day ] ] = true;
			}
		}
		return new OfficeSchedule( 'locker' === ( $office->type ?? null ), $weekdays );
	}

	/**
	 * Find the latest event to check the pickup status and determine arrival.
	 *
	 * @param stdClass $shipment Current tracking response.
	 * @return array{date: DateTimeImmutable, note: string, label: string, code: string}|null
	 */
	private static function latest_event( stdClass $shipment ): ?array {
		$events = $shipment->tracking ?? null;
		$latest = null;
		foreach ( is_array( $events ) ? $events : [] as $event ) {
			$code = $event->status_code ?? null;
			$date = self::parse_timestamp( $event->created_at ?? null );
			if ( ! is_string( $code ) || null === $date ) {
				continue;
			}
			$note  = is_string( $event->note ?? null ) ? trim( $event->note ) : '';
			$label = is_string( $event->status ?? null ) ? trim( $event->status ) : '';
			if ( null === $latest || $date > $latest['date'] ) {
				$latest = [
					'date'  => $date,
					'note'  => $note,
					'label' => $label,
					'code'  => $code,
				];
			} elseif ( 0 === ( $date <=> $latest['date'] ) && ( $code !== $latest['code'] || $note !== $latest['note'] || $label !== $latest['label'] ) ) {
				$latest['code'] = '';
			}
		}
		return $latest;
	}

	/**
	 * Confirm that an acceptance event names the recipient office, not the sender office.
	 *
	 * @param stdClass                                                                       $shipment Shipment tracking data.
	 * @param stdClass|null                                                                  $details  Shipment details.
	 * @param mixed                                                                          $office   Recipient office or locker from shipment details.
	 * @param array{date: DateTimeImmutable, note: string, label: string, code: string}|null $event Latest validated tracking event.
	 */
	private static function is_recipient_office_scan( stdClass $shipment, ?stdClass $details, mixed $office, ?array $event ): bool {
		$created = self::parse_timestamp( $shipment->created_at ?? null );
		if ( ! $office instanceof stdClass || null === $created || null === $event || $event['date'] <= $created || '' === $event['note'] ) {
			return false;
		}

		$sender = $details->pickup->office ?? null;
		foreach ( [ 'code', 'name', 'address' ] as $field ) {
			if ( isset( $sender->$field ) && ( $office->$field ?? null ) === $sender->$field ) {
				return false;
			}
		}

		foreach ( [ $office->name ?? null, $office->address ?? null ] as $location ) {
			if ( ! is_string( $location ) || '' === trim( $location ) ) {
				continue;
			}
			$location = trim( $location );
			$label    = $event['label'];
			if ( $event['note'] === $location || ( '' !== $label && in_array( $event['note'], [ $label . ' ' . $location, $label . ': ' . $location ], true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse an exact ISO 8601 timestamp with an explicit timezone.
	 *
	 * @param mixed $value Timestamp supplied by Pigeon Express.
	 */
	private static function parse_timestamp( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value ) ) {
			return null;
		}

		$format = str_contains( $value, '.' ) ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
		$date   = DateTimeImmutable::createFromFormat( $format, $value );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $date && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ? $date : null;
	}
}
