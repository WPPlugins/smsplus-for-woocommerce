<?php
/**
 * Contract for read-only courier tracking services.
 *
 * @package Ewa\SmsPlusReminder\Courier
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier;

use WC_Order;

/** Resolves tracking numbers and retrieves parcel state without altering shipments. */
interface CourierProviderInterface {

	/** Return the stable courier slug. */
	public function get_slug(): string;

	/** Return whether the provider is enabled and has the required credentials. */
	public function is_configured(): bool;

	/**
	 * Look up a tracking number by WooCommerce order reference, if supported.
	 *
	 * @param WC_Order $order Order to identify.
	 * @return string|null Tracking identifier, or null when unavailable.
	 */
	public function find_tracking_by_order( WC_Order $order ): ?string;

	/**
	 * Look up the current state of a parcel.
	 *
	 * @param string $tracking_number Tracking identifier.
	 * @return CourierTrackingResult Normalized tracking result.
	 */
	public function track_shipment( string $tracking_number ): CourierTrackingResult;
}
