<?php
/**
 * Plugin-independent WooCommerce order tracking discovery.
 *
 * @package Ewa\SmsPlusReminder\Scanner
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scanner;

use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Support\PhoneNormalizer;
use stdClass;
use WC_Meta_Data;
use WC_Order;
use WC_Order_Item_Shipping;

/**
 * Reads tracking numbers from WooCommerce metadata and labelled order notes.
 *
 * @phpstan-type TrackingCandidate array{trackingNumber: string, courierHint: ?string, source: string}
 */
final class UniversalOrderScanner {

	/**
	 * Field names accepted in a structured tracking record, in priority order.
	 *
	 * @var list<string>
	 */
	private const TRACKING_FIELDS = [
		'tracking_number',
		'trackingNumber',
		'awb',
		'barcode',
		'shipment_number',
		'shipmentNumber',
		'parcel_id',
		'parcelId',
		'reference_number',
		'referenceNumber',
	];

	/**
	 * Tracking labels immediately preceding a value in an order note.
	 *
	 * @var string
	 */
	private const NOTE_LABEL = '/(?<![\p{L}\p{N}_])(?:tracking\h+(?:number|no\.?|code|#)|waybill(?:\h+(?:number|no\.?))?|awb|товарителница|номер\h+за\h+проследяване)\h*(?:[:#№=\-]\h*)*/iu';

	/**
	 * Find tracking identifiers in an order, including configured metadata.
	 *
	 * @param WC_Order    $order            WooCommerce order to scan.
	 * @param string[]    $custom_meta_keys Additional WooCommerce metadata keys.
	 * @param string|null $tracking_regex   Optional pattern matching the tracking identifier or capturing it in group 1.
	 * @return list<TrackingCandidate>
	 */
	public function scan_order( WC_Order $order, array $custom_meta_keys = [], ?string $tracking_regex = null ): array {
		return $this->inspect_order_raw( $order, $custom_meta_keys, $tracking_regex )['tracking'];
	}

	/**
	 * Inspect tracking results and metadata key names for an order.
	 *
	 * @param WC_Order    $order            WooCommerce order to inspect.
	 * @param string[]    $custom_meta_keys Additional WooCommerce metadata keys.
	 * @param string|null $tracking_regex   Optional tracking pattern.
	 * @return array{tracking: list<TrackingCandidate>, orderMetaKeys: list<string>, shippingItemMetaKeys: list<string>}
	 */
	public function inspect_order_raw( WC_Order $order, array $custom_meta_keys = [], ?string $tracking_regex = null ): array {
		/**
		 * Canonical defaults shared with the settings form.
		 *
		 * @var array{meta_keys: list<string>, tracking_regex: string} $defaults
		 */
		$defaults = ( new SettingsRepository() )->get_defaults()['scanner'];
		$regex    = $this->get_usable_pattern( $tracking_regex, $defaults['tracking_regex'] );
		$keys     = array_unique( array_merge( $defaults['meta_keys'], $custom_meta_keys ) );

		$tracking      = [];
		$order_meta    = $this->group_metadata( $order->get_meta_data() );
		$shipping_keys = [];
		$this->scan_metadata( $order_meta, $keys, $regex, 'order_meta', null, $tracking );

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Shipping ) {
				continue;
			}

			$shipping_meta = $this->group_metadata( $item->get_meta_data() );
			$shipping_keys = array_merge( $shipping_keys, array_map( 'strval', array_keys( $shipping_meta ) ) );
			$this->scan_metadata( $shipping_meta, $keys, $regex, 'shipping_item_meta', $this->courier_hint( $item->get_method_id() ), $tracking );
		}

		$this->scan_notes( $order, $regex, $regex !== $defaults['tracking_regex'], $tracking );

		return [
			'tracking'             => $this->without_customer_phones( $order, $tracking ),
			'orderMetaKeys'        => array_map( 'strval', array_keys( $order_meta ) ),
			'shippingItemMetaKeys' => array_values( array_unique( $shipping_keys ) ),
		];
	}

	/**
	 * Fall back to the default if a caller supplies a malformed pattern.
	 *
	 * @param string|null $pattern  Configured pattern.
	 * @param string      $fallback Default pattern.
	 */
	private function get_usable_pattern( ?string $pattern, string $fallback ): string {
		if ( null === $pattern || '' === $pattern ) {
			return $fallback;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Avoids reporting a malformed input regex; immediately restored.
		set_error_handler( static fn (): bool => true );
		try {
			return false === preg_match( $pattern, '' ) ? $fallback : $pattern;
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Keep all entries when WooCommerce stores several values under one key.
	 *
	 * @param WC_Meta_Data[] $metadata WooCommerce metadata.
	 * @return array<array-key, list<mixed>>
	 */
	private function group_metadata( array $metadata ): array {
		$values = [];
		foreach ( $metadata as $entry ) {
			$data = $entry->get_data();
			$key  = $data['key'] ?? null;
			if ( is_string( $key ) && '' !== $key ) {
				$values[ $key ][] = $data['value'] ?? null;
			}
		}
		return $values;
	}

	/**
	 * Read recognized metadata keys in configured order.
	 *
	 * @param array<array-key, list<mixed>>    $metadata   Metadata grouped by key.
	 * @param array<int, string>               $keys       Recognized tracking keys.
	 * @param string                           $regex      Tracking number pattern.
	 * @param string                           $source     Metadata source.
	 * @param string|null                      $hint       Courier from the shipping method, when available.
	 * @param array<string, TrackingCandidate> $tracking   Tracking numbers indexed by canonical identifier.
	 */
	private function scan_metadata( array $metadata, array $keys, string $regex, string $source, ?string $hint, array &$tracking ): void {
		foreach ( $keys as $key ) {
			foreach ( $metadata[ $key ] ?? [] as $value ) {
				$key_hint = $this->courier_hint( $key ) ?? $hint;
				$entries  = is_array( $value ) && array_filter( $value, 'is_int', ARRAY_FILTER_USE_KEY ) === $value ? $value : [ $value ];
				foreach ( $entries as $entry ) {
					$this->scan_meta_entry( $entry, $key, $regex, $source . ':' . $key, $key_hint, $tracking );
				}
			}
		}
	}

	/**
	 * Read a direct tracking value or explicit fields in a structured record.
	 *
	 * @param mixed                            $entry    WooCommerce metadata value.
	 * @param string                           $key      Tracking key.
	 * @param string                           $regex    Tracking number pattern.
	 * @param string                           $source   Tracking source for diagnostics.
	 * @param string|null                      $hint     Existing courier hint.
	 * @param array<string, TrackingCandidate> $tracking Tracking numbers indexed by canonical identifier.
	 */
	private function scan_meta_entry( mixed $entry, string $key, string $regex, string $source, ?string $hint, array &$tracking ): void {
		if ( $entry instanceof stdClass ) {
			$entry = get_object_vars( $entry );
		}

		if ( is_array( $entry ) ) {
			foreach ( self::TRACKING_FIELDS as $field ) {
				$number = $this->match_tracking( $entry[ $field ] ?? null, $regex );
				if ( null !== $number ) {
					$hint = $this->courier_hint( $entry['tracking_provider'] ?? null )
						?? $this->courier_hint( $entry['custom_tracking_provider'] ?? null )
						?? $hint;
					$this->add_tracking( $tracking, $number, $hint, $source );
					return;
				}
			}
			return;
		}

		if ( '_wc_shipment_tracking_items' !== $key ) {
			$number = $this->match_tracking( $entry, $regex );
			if ( null !== $number ) {
				$this->add_tracking( $tracking, $number, $hint, $source );
			}
		}
	}

	/**
	 * Scan note text immediately following an explicit tracking label.
	 *
	 * @param WC_Order                         $order      WooCommerce order to scan.
	 * @param string                           $regex      Tracking number pattern.
	 * @param bool                             $contextual Whether the custom pattern can recognize additional note formats.
	 * @param array<string, TrackingCandidate> $tracking   Tracking numbers indexed by canonical identifier.
	 */
	private function scan_notes( WC_Order $order, string $regex, bool $contextual, array &$tracking ): void {
		$order_id = $order->get_id();
		if ( $order_id <= 0 ) {
			return;
		}

		foreach ( wc_get_order_notes( [ 'order_id' => $order_id ] ) as $note ) {
			$content = html_entity_decode( wp_strip_all_tags( $note->content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			preg_match_all( self::NOTE_LABEL, $content, $labels, PREG_OFFSET_CAPTURE );
			foreach ( $labels[0] as [ $label, $start ] ) {
				$tail = substr( $content, $start + strlen( $label ) );
				if ( ! preg_match( '/\A[\p{L}\p{N}][\p{L}\p{N}_.\/-]*/u', $tail, $token ) ) {
					continue;
				}

				$number = $this->match_tracking( rtrim( $token[0], '.' ), $regex );
				if ( null !== $number && (string) $order_id !== $number ) {
					$this->add_tracking( $tracking, $number, $this->note_courier_hint( $content, $start ), 'order_note' );
				}
			}

			if ( $contextual ) {
				$this->scan_custom_note( $content, $regex, (string) $order_id, $tracking );
			}
		}
	}

	/**
	 * Read a custom note format when the pattern captures an identifier within a larger match.
	 *
	 * @param string                           $content  Plain-text order note.
	 * @param string                           $regex    Custom pattern with tracking_number or group 1.
	 * @param string                           $order_id Order identifier.
	 * @param array<string, TrackingCandidate> $tracking Tracking numbers indexed by canonical identifier.
	 */
	private function scan_custom_note( string $content, string $regex, string $order_id, array &$tracking ): void {
		preg_match_all( $regex, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			[ $number, $offset ] = $match['tracking_number'] ?? $match[1] ?? [ '', -1 ];
			if ( $offset < 0 || $number === $match[0][0] || $number === $order_id || ! $this->is_tracking_number( $number ) ) {
				continue;
			}

			$before = substr( $content, 0, $offset );
			$after  = substr( $content, $offset + strlen( $number ) );
			if ( preg_match( '/[\p{L}\p{N}_.\/-]\z/u', $before ) || preg_match( '/\A(?:[\p{L}\p{N}_\/-]|\.[\p{L}\p{N}])/u', $after ) ) {
					continue;
			}
			$this->add_tracking( $tracking, $number, $this->note_courier_hint( $content, $offset ), 'order_note' );
		}
	}

	/**
	 * Infer a courier from the portion of the current sentence preceding a tracking match.
	 *
	 * @param string $content Plain-text order note.
	 * @param int    $offset  Byte offset of the match.
	 */
	private function note_courier_hint( string $content, int $offset ): ?string {
		$statements = preg_split( '/[.;\r\n]/u', substr( $content, 0, $offset ) );
		return $this->courier_hint( is_array( $statements ) ? end( $statements ) : null );
	}

	/**
	 * Remove identifiers matching the order's billing or shipping phone number.
	 *
	 * @param WC_Order                         $order    WooCommerce order to scan.
	 * @param array<string, TrackingCandidate> $tracking Discovered tracking results.
	 * @return list<TrackingCandidate>
	 */
	private function without_customer_phones( WC_Order $order, array $tracking ): array {
		$phones = array_filter(
			[
				PhoneNormalizer::normalize( $order->get_billing_phone() ),
				PhoneNormalizer::normalize( $order->get_shipping_phone() ),
			]
		);

		return array_values(
			array_filter(
				$tracking,
				static fn ( array $candidate ): bool => ! in_array( PhoneNormalizer::normalize( $candidate['trackingNumber'] ), $phones, true )
			)
		);
	}

	/**
	 * Validate the complete value and preserve leading zeros in identifiers.
	 *
	 * @param mixed  $value Tracking field or labelled note token.
	 * @param string $regex Configured tracking pattern.
	 */
	private function match_tracking( mixed $value, string $regex ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}

		$text = trim( (string) $value );
		if ( ! preg_match( $regex, $text, $matches ) || $matches[0] !== $text ) {
			return null;
		}

		$number = $matches['tracking_number'] ?? $matches[1] ?? $matches[0];
		return $this->is_tracking_number( $number ) ? $number : null;
	}

	/**
	 * Validate that a complete tracking identifier fits the storage and request formats.
	 *
	 * @param string $number Extracted tracking identifier.
	 */
	private function is_tracking_number( string $number ): bool {
		return 1 === preg_match( '/\A[A-Z0-9][A-Z0-9_-]{0,63}\z/i', $number );
	}

	/**
	 * Infer a canonical courier slug from names used by shipping modules and notes.
	 *
	 * @param mixed $value Provider name, metadata key or note prefix.
	 */
	private function courier_hint( mixed $value ): ?string {
		if ( ! is_string( $value ) || ! preg_match( '/(?<![\p{L}\p{N}])(speedy|спиди|econt|еконт|box[\h_-]*now|бокс[\h_-]*нау|pigeon|пиджън)(?![\p{L}\p{N}])/iu', $value, $matches ) ) {
			return null;
		}

		$name = $matches[1];
		return match ( true ) {
			1 === preg_match( '/\A(?:speedy|спиди)\z/iu', $name ) => 'speedy',
			1 === preg_match( '/\A(?:econt|еконт)\z/iu', $name ) => 'econt',
			1 === preg_match( '/\A(?:box|бокс)/iu', $name ) => 'boxnow',
			default => 'pigeon',
		};
	}

	/**
	 * Deduplicate by identifier and fill missing courier hints from later sources.
	 *
	 * @param array<string, TrackingCandidate> $tracking Tracking numbers indexed by canonical identifier.
	 * @param string                           $number   Tracking identifier in its original case.
	 * @param string|null                      $hint     Recognized courier slug when available.
	 * @param string                           $source   Tracking discovery source.
	 */
	private function add_tracking( array &$tracking, string $number, ?string $hint, string $source ): void {
		$key = 'awb:' . strtoupper( $number );
		if ( ! isset( $tracking[ $key ] ) ) {
			$tracking[ $key ] = [
				'trackingNumber' => $number,
				'courierHint'    => $hint,
				'source'         => $source,
			];
		} elseif ( null === $tracking[ $key ]['courierHint'] && null !== $hint ) {
			$tracking[ $key ]['courierHint'] = $hint;
		}
	}
}
