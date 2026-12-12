<?php
/**
 * Send Order Status Notifications chosen by the store owner.
 *
 * @package Ewa\SmsPlusReminder\Scheduler
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use Ewa\SmsPlusReminder\Scanner\UniversalOrderScanner;
use Ewa\SmsPlusReminder\Storage\DispatchClaims;
use Ewa\SmsPlusReminder\Storage\LogRepository;
use Ewa\SmsPlusReminder\Support\PhoneNormalizer;
use Ewa\SmsPlusReminder\Support\TemplateRenderer;
use WC_Order;

/**
 * Sends one SMS per order and store status, following only the store's Order Status.
 *
 * A change that happens outside the sending window waits for it and is sent only if the order is
 * still in that status. Changes older than two days, or made before the notification was switched
 * on, are never sent.
 *
 * @phpstan-import-type BatchSummary from ReminderProcessor
 * @phpstan-import-type Candidate from ReminderProcessor
 */
final class NotificationProcessor {

	private const BATCH_SIZE = 20;
	private const MAX_AGE    = 2 * DAY_IN_SECONDS;

	/**
	 * A new order is no longer one to thank the customer for once it reaches these statuses.
	 */
	private const NOT_NEW_STATUSES = [ 'pending', 'failed', 'cancelled', 'refunded', 'trash' ];

	/**
	 * Construct the processor.
	 *
	 * @param SettingsRepository    $settings  Plugin settings and circuit breaker.
	 * @param LogRepository         $logs      History, claims and status changes.
	 * @param ReminderProcessor     $reminders Shared sending window and gateway handling.
	 * @param UniversalOrderScanner $scanner   Order tracking discovery for {tracking_number}.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly LogRepository $logs,
		private readonly ReminderProcessor $reminders,
		private readonly UniversalOrderScanner $scanner = new UniversalOrderScanner()
	) {}

	/**
	 * Check whether a notification key is switched on.
	 *
	 * @param string $key Unprefixed Order Status or the new order event.
	 */
	public function wants( string $key ): bool {
		return isset( self::enabled( $this->settings->get_settings() )[ $key ] );
	}

	/**
	 * Send due notifications inside the sending window, or record them in Dry-Run.
	 *
	 * @return BatchSummary
	 */
	public function process(): array {
		$summary  = [
			'checked' => 0,
			'sent'    => 0,
			'dryRun'  => 0,
			'skipped' => 0,
			'failed'  => 0,
		];
		$settings = $this->settings->get_settings();
		$enabled  = self::enabled( $settings );
		$dry_run  = (bool) $settings['dry_run'];
		$now      = current_datetime();
		if ( [] === $enabled || ! ReminderProcessor::in_window( $settings, $now ) ) {
			return $summary;
		}
		if ( ! $dry_run && ( '' === $settings['api_key'] || $this->settings->is_circuit_breaker_tripped() ) ) {
			return $summary;
		}

		if ( ! $dry_run ) {
			// A status change from before Dry-Run ended is never sent late.
			$live_since = (int) $settings['live_since'];
			$enabled    = array_map( static fn ( int $at ): int => max( $at, $live_since ), $enabled );
		}

		foreach ( $this->logs->due_notifications( $enabled, $now->getTimestamp() - self::MAX_AGE, self::BATCH_SIZE ) as $change ) {
			if ( ! $dry_run && ! $this->reminders->may_dispatch( $settings, current_datetime() ) ) {
				return $summary;
			}
			++$summary['checked'];
			$order     = wc_get_order( $change['order_id'] );
			$candidate = $order instanceof WC_Order ? $this->candidate( $order, $change['status'], $settings ) : null;
			if ( ! is_array( $candidate ) ) {
				// Record the decision so that the same change is not checked again.
				$this->logs->insert_attempt(
					[
						'order_id'       => $change['order_id'],
						'shipment_state' => DispatchClaims::NOTICE_PREFIX . $change['status'],
						'status'         => 'skipped',
						'anchor_mode'    => 'order_status',
						'error_code'     => is_string( $candidate ) ? $candidate : 'order_missing',
					]
				);
				++$summary['skipped'];
				continue;
			}
			if ( $dry_run ) {
				++$summary[ $this->reminders->simulate( (string) $settings['test_api_key'], $candidate ) ];
				continue;
			}
			$claim = $this->logs->reserve_dispatch( ReminderProcessor::with_message_details( $candidate ) );
			if ( null === $claim ) {
				++$summary['skipped'];
				continue;
			}
			if ( ! $this->reminders->send( (string) $settings['api_key'], $candidate, $claim['log_id'], $claim['dispatch_token'], 1, $summary, false ) ) {
				return $summary;
			}
		}
		return $summary;
	}

	/**
	 * Return switch-on times of the active notifications by key.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 * @return array<string, int>
	 */
	private static function enabled( array $settings ): array {
		$enabled = [];
		foreach ( (array) $settings['order_notifications'] as $key => $notification ) {
			if ( is_array( $notification ) && ! empty( $notification['enabled'] ) && (int) $notification['enabled_at'] > 0 ) {
				$enabled[ (string) $key ] = (int) $notification['enabled_at'];
			}
		}
		return $enabled;
	}

	/**
	 * Build the SMS for an order, or return why it is not sent.
	 *
	 * @param WC_Order             $order    WooCommerce order.
	 * @param string               $key      Notification key.
	 * @param array<string, mixed> $settings Normalized settings.
	 * @return Candidate|string
	 */
	private function candidate( WC_Order $order, string $key, array $settings ): array|string {
		$status = $order->get_status();
		$moved  = SettingsRepository::NEW_ORDER_EVENT === $key ? in_array( $status, self::NOT_NEW_STATUSES, true ) : $status !== $key;
		if ( $moved ) {
			return 'status_changed';
		}
		$field = (string) $settings['notification_phone_field'];
		$value = match ( $field ) {
			'billing_phone'  => $order->get_billing_phone(),
			'shipping_phone' => $order->get_shipping_phone(),
			default          => $order->get_meta( $field ),
		};
		$phone = is_string( $value ) ? PhoneNormalizer::normalize( $value, (string) $settings['phone_country_code'] ) : null;
		if ( null === $phone ) {
			return 'no_phone';
		}
		$scanner = (array) $settings['scanner'];
		$pattern = $scanner['tracking_regex'] ?? null;
		$found   = $this->scanner->scan_order( $order, array_filter( (array) ( $scanner['meta_keys'] ?? [] ), 'is_string' ), is_string( $pattern ) ? $pattern : null );
		$parcel  = 1 === count( $found ) ? new CourierTrackingResult( $found[0]['courierHint'] ?? 'fallback', $found[0]['trackingNumber'], CourierTrackingResult::UNKNOWN ) : null;
		$text    = (string) ( $settings['order_notifications'][ $key ]['message'] ?? '' );
		$message = TemplateRenderer::render( $text, MessageContext::for_order( $order, $parcel ), (bool) $settings['transliterate_latin'] );
		if ( '' === trim( $message ) ) {
			return 'empty_message';
		}
		return [
			'phone'   => $phone,
			'message' => $message,
			'record'  => [
				'order_id'        => $order->get_id(),
				'tracking_number' => '',
				'shipment_state'  => DispatchClaims::NOTICE_PREFIX . $key,
				'courier'         => '',
				'phone_masked'    => ReminderProcessor::mask_phone( $phone ),
				'anchor_mode'     => 'order_status',
				// Display only: the dispatch identity keeps an empty tracking number.
				'waybill'         => null !== $parcel ? $parcel->tracking_number : '',
			],
		];
	}
}
