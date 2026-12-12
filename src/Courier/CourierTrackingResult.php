<?php
/**
 * Normalized read-only courier tracking result.
 *
 * @package Ewa\SmsPlusReminder\Courier
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier;

use DateTimeImmutable;

/** Describes the current parcel state and its pickup details when available. */
final class CourierTrackingResult {

	public const AWAITING_PICKUP = 'awaiting_pickup';
	public const IN_TRANSIT      = 'in_transit';
	public const DELIVERED       = 'delivered';
	public const RETURNED        = 'returned';
	public const CANCELLED       = 'cancelled';
	public const UNKNOWN         = 'unknown';

	public const NOTIFIABLE_STATES = [
		self::IN_TRANSIT,
		self::AWAITING_PICKUP,
		self::DELIVERED,
		self::RETURNED,
		self::CANCELLED,
	];

	/**
	 * Customer-readable label for a verified shipment state.
	 *
	 * @param string $state Normalized courier state.
	 */
	public static function state_label( string $state ): string {
		return match ( $state ) {
			self::IN_TRANSIT      => __( 'In transit', 'smsplus-for-woocommerce' ),
			self::AWAITING_PICKUP => __( 'Awaiting pickup', 'smsplus-for-woocommerce' ),
			self::DELIVERED       => __( 'Delivered', 'smsplus-for-woocommerce' ),
			self::RETURNED        => __( 'Returned', 'smsplus-for-woocommerce' ),
			self::CANCELLED       => __( 'Cancelled', 'smsplus-for-woocommerce' ),
			default               => '',
		};
	}

	/**
	 * Create the result.
	 *
	 * @param string                 $provider        Courier slug, or fallback.
	 * @param string                 $tracking_number Tracking identifier, empty for pure fallback.
	 * @param string                 $state           Normalized state.
	 * @param DateTimeImmutable|null $arrived_at      Time when the parcel became ready for pickup.
	 * @param string|null            $pickup_location Office or locker name.
	 * @param string                 $raw_status      Courier's original status code or description.
	 * @param string|null            $canonical_tracking_number Verified shipment ID when a lookup accepts a different alias.
	 * @param string                 $pickup_point_type 'office', 'locker', or '' when the courier does not say.
	 * @param string                 $pickup_point_id   Courier's identifier of the office or locker, or ''.
	 */
	public function __construct(
		public readonly string $provider,
		public readonly string $tracking_number,
		public readonly string $state,
		public readonly ?DateTimeImmutable $arrived_at = null,
		public readonly ?string $pickup_location = null,
		public readonly string $raw_status = '',
		public readonly ?string $canonical_tracking_number = null,
		public readonly string $pickup_point_type = '',
		public readonly string $pickup_point_id = ''
	) {}
}
