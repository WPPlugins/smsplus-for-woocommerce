<?php
/**
 * SMSPlus Notification Handler.
 *
 * @package SMSPlus_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SMSPlus_Notifications {

	/**
	 * Constructor — register WooCommerce hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'handle_status_change' ), 10, 4 );
	}

	/**
	 * Handle an order status change.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Previous status slug.
	 * @param string   $new_status New status slug.
	 * @param WC_Order $order      Order object.
	 */
	public function handle_status_change( $order_id, $old_status, $new_status, $order ) {
		// Check if notifications are enabled for this status.
		$enabled = get_option( 'smsplus_enabled_' . $new_status, 'no' );
		if ( 'yes' !== $enabled ) {
			SMSPlus_Logger::debug( sprintf( 'SMS notifications disabled for status "%s", skipping order #%d.', $new_status, $order_id ) );
			return;
		}

		// Get customer phone number.
		$phone_field = get_option( 'smsplus_phone_field', 'billing_phone' );
		$phone       = $this->get_phone_number( $order, $phone_field );

		if ( empty( $phone ) ) {
			SMSPlus_Logger::info( sprintf( 'No phone number for order #%d, skipping SMS.', $order_id ) );
			$order->add_order_note(
				__( 'SMSPlus: No phone number found, SMS notification skipped.', 'smsplus-for-woocommerce' )
			);
			return;
		}

		// Load the message template and render it.
		$template = get_option( 'smsplus_template_' . $new_status, '' );
		if ( empty( $template ) ) {
			SMSPlus_Logger::info( sprintf( 'No SMS template for status "%s", skipping order #%d.', $new_status, $order_id ) );
			return;
		}

		$message = $this->render_template( $template, $order, $new_status );

		// Send the SMS.
		$api_url = get_option( 'smsplus_api_url', '' );
		$api_key = get_option( 'smsplus_api_key', '' );

		if ( empty( $api_url ) || empty( $api_key ) ) {
			SMSPlus_Logger::error( 'SMSPlus API URL or API Key not configured.' );
			$order->add_order_note(
				__( 'SMSPlus: API not configured. SMS notification not sent.', 'smsplus-for-woocommerce' )
			);
			return;
		}

		$api    = new SMSPlus_API( $api_url, $api_key );
		$result = $api->send_sms( $phone, $message );

		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Phone number, 2: Error message */
					__( 'SMSPlus: Failed to send SMS to %1$s. Error: %2$s', 'smsplus-for-woocommerce' ),
					$phone,
					$result->get_error_message()
				)
			);
		} else {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Phone number */
					__( 'SMSPlus: SMS notification sent to %s.', 'smsplus-for-woocommerce' ),
					$phone
				)
			);
		}
	}

	/**
	 * Get the customer phone number from the order.
	 *
	 * @param WC_Order $order       Order object.
	 * @param string   $phone_field The phone field to use.
	 * @return string Phone number, or empty string.
	 */
	private function get_phone_number( $order, $phone_field ) {
		if ( 'billing_phone' === $phone_field ) {
			return $order->get_billing_phone();
		}

		// Support custom meta fields.
		$phone = $order->get_meta( '_' . $phone_field );
		if ( ! empty( $phone ) ) {
			return $phone;
		}

		// Fallback to billing phone.
		return $order->get_billing_phone();
	}

	/**
	 * Render a message template with order data.
	 *
	 * @param string   $template   The message template.
	 * @param WC_Order $order      Order object.
	 * @param string   $new_status The new order status slug.
	 * @return string Rendered message.
	 */
	private function render_template( $template, $order, $new_status ) {
		// Build item names list.
		$items      = $order->get_items();
		$item_names = array();
		foreach ( $items as $item ) {
			$item_names[] = $item->get_name();
		}

		// Get tracking number if available (compatible with common tracking plugins).
		$tracking_number = $order->get_meta( '_tracking_number' );
		if ( empty( $tracking_number ) ) {
			// Try WooCommerce Shipment Tracking plugin format.
			$tracking_items = $order->get_meta( '_wc_shipment_tracking_items' );
			if ( is_array( $tracking_items ) && ! empty( $tracking_items ) ) {
				$tracking_number = $tracking_items[0]['tracking_number'] ?? '';
			}
		}

		// Human-readable status.
		$status_labels = wc_get_order_statuses();
		$status_label  = isset( $status_labels[ 'wc-' . $new_status ] ) ? $status_labels[ 'wc-' . $new_status ] : $new_status;

		$placeholders = array(
			'{order_number}'    => $order->get_order_number(),
			'{customer_name}'   => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'{first_name}'      => $order->get_billing_first_name(),
			'{status}'          => $status_label,
			'{total}'           => $order->get_formatted_order_total(),
			'{site_name}'       => get_bloginfo( 'name' ),
			'{items}'           => implode( ', ', $item_names ),
			'{tracking_number}' => $tracking_number ? $tracking_number : '',
		);

		return str_replace( array_keys( $placeholders ), array_values( $placeholders ), $template );
	}
}
