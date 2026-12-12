<?php
/**
 * Placeholder values for an order's SMS text.
 *
 * @package Ewa\SmsPlusReminder\Scheduler
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use WC_Order;

/** Builds the values that both Pickup Reminders and Order Status Notifications can insert. */
final class MessageContext {

	/** Customer-facing courier names by slug. */
	public const COURIER_NAMES = [
		'speedy' => 'Speedy',
		'econt'  => 'Econt',
		'boxnow' => 'BOX NOW',
		'pigeon' => 'Pigeon Express',
	];

	/**
	 * Use Bulgarian customer-facing labels independently of the administration locale.
	 *
	 * @param string      $status WooCommerce status slug without the wc- prefix.
	 * @param string|null $label  Already available label for a custom status.
	 * @return string Status text for an SMS.
	 */
	public static function status_label( string $status, ?string $label = null ): string {
		return match ( $status ) {
			'pending'    => 'В очакване на плащане',
			'processing' => 'В обработка',
			'on-hold'    => 'Задържана',
			'completed'  => 'Завършена',
			'cancelled'  => 'Отказана',
			'refunded'   => 'Възстановена',
			'failed'     => 'Неуспешна',
			default      => $label ?? wc_get_order_status_name( $status ),
		};
	}

	/**
	 * Return the placeholder values for an order.
	 *
	 * @param WC_Order                   $order    WooCommerce order.
	 * @param CourierTrackingResult|null $tracking Shipment found for the order, if any.
	 * @param int|null                   $days     Days waiting, for Pickup Reminders.
	 * @return array<string, int|string>
	 */
	public static function for_order( WC_Order $order, ?CourierTrackingResult $tracking, ?int $days = null ): array {
		$first_name = $order->get_billing_first_name();
		$items      = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[] = $item->get_name();
			}
		}

		return [
			'order_number'    => $order->get_order_number(),
			'order_status'    => self::status_label( $order->get_status() ),
			'items'           => implode( ', ', $items ),
			'tracking_number' => $tracking->tracking_number ?? '',
			'courier_name'    => self::COURIER_NAMES[ $tracking->provider ?? '' ] ?? '',
			'customer_name'   => trim( $first_name . ' ' . $order->get_billing_last_name() ),
			'first_name'      => $first_name,
			'site_name'       => get_bloginfo( 'name' ),
			'total'           => $order->get_formatted_order_total(),
			'days_waiting'    => $days ?? '',
			'pickup_location' => $tracking->pickup_location ?? '',
		];
	}
}
