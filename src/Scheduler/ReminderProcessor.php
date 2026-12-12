<?php
/**
 * Process parcel reminders and reconcile SMSPlus delivery states.
 *
 * @package Ewa\SmsPlusReminder\Scheduler
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use DateTimeImmutable;
use Ewa\SmsPlusReminder\Api\SmsPlusClient;
use Ewa\SmsPlusReminder\Api\SmsPlusResult;
use Ewa\SmsPlusReminder\Api\SmsPlusSendResult;
use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Courier\CourierProviderInterface;
use Ewa\SmsPlusReminder\Courier\CourierRegistry;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use Ewa\SmsPlusReminder\Courier\OfficeSchedule;
use Ewa\SmsPlusReminder\Courier\OfficeScheduleProviderInterface;
use Ewa\SmsPlusReminder\Scanner\UniversalOrderScanner;
use Ewa\SmsPlusReminder\Storage\DispatchClaims;
use Ewa\SmsPlusReminder\Storage\LogRepository;
use Ewa\SmsPlusReminder\Support\PhoneNormalizer;
use Ewa\SmsPlusReminder\Support\SegmentCounter;
use Ewa\SmsPlusReminder\Support\TemplateRenderer;
use WC_Order;

/**
 * Coordinates courier lookup, eligibility, durable claims, and one POST per acquired attempt.
 *
 * @phpstan-type BatchSummary array{checked: int, sent: int, dryRun: int, skipped: int, failed: int}
 * @phpstan-type Candidate array{phone: string, message: string, record: array{order_id: int, tracking_number: string, courier: string, phone_masked: string, anchor_mode: string, shipment_state: string, waybill?: string}, context?: array<string, string>, calendar?: array{tracking: CourierTrackingResult|null, schedule: OfficeSchedule|null}}
 * @phpstan-type Skipped array{skip: string, record: array{order_id: int, tracking_number: string, courier: string, anchor_mode: string, shipment_state: string}}
 */
final class ReminderProcessor {

	/**
	 * Read-only report of orders whose Order Status and Shipment State disagree.
	 */
	public const MISMATCH_OPTION = 'ewa_smsplus_status_mismatches';

	private const SKIP_COURIER_UNKNOWN = 'courier_unknown';
	private const MISMATCH_LIMIT       = 100;
	private const BATCH_SIZE           = 20;
	private const PAGE_OPTION          = 'ewa_smsplus_order_page';
	private const DRY_PAGE_OPTION      = 'ewa_smsplus_dry_order_page';
	private const RETRY_DELAYS         = [
		1 => 900,
		2 => 1800,
		3 => 3600,
	];

	/**
	 * Construct the workflow with the shared settings and storage services.
	 *
	 * @param SettingsRepository    $settings Plugin settings and circuit breaker.
	 * @param LogRepository         $logs Durable reservations and history.
	 * @param CourierRegistry|null  $couriers Optional prebuilt courier registry.
	 * @param UniversalOrderScanner $scanner Order tracking discovery.
	 * @param AgingCalculator       $aging Waiting-time computation.
	 * @param SmsPlusClient         $sms Gateway transport.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly LogRepository $logs,
		private readonly ?CourierRegistry $couriers = null,
		private readonly UniversalOrderScanner $scanner = new UniversalOrderScanner(),
		private readonly AgingCalculator $aging = new AgingCalculator(),
		private readonly SmsPlusClient $sms = new SmsPlusClient()
	) {}

	/**
	 * Report changes found during the current batch, by order ID. Null removes an order.
	 *
	 * @var array<int, array<string, int|string>|null>
	 */
	private array $mismatches = [];

	/**
	 * Process due retries first, then a bounded page of WooCommerce orders.
	 *
	 * @param bool $ignoreWindow Bypass the sending window for a manual dry run.
	 * @return BatchSummary
	 */
	public function processBatch( bool $ignoreWindow = false ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Public Task 10 interface.
		$this->mismatches = [];
		try {
			return $this->run_batch( $ignoreWindow ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Public parameter name.
		} finally {
			$this->save_mismatches();
		}
	}

	/**
	 * Run one batch for processBatch().
	 *
	 * @param bool $ignore_window Bypass the sending window for a manual dry run.
	 * @return BatchSummary
	 */
	private function run_batch( bool $ignore_window ): array {
		$summary        = [
			'checked' => 0,
			'sent'    => 0,
			'dryRun'  => 0,
			'skipped' => 0,
			'failed'  => 0,
		];
		$settings       = $this->settings->get_settings();
		$dry_run        = (bool) $settings['dry_run'];
		$now            = current_datetime();
		$manual_dry_run = $dry_run && $ignore_window;
		if ( ! $manual_dry_run && ! self::in_window( $settings, $now ) ) {
			return $summary;
		}
		if ( ! $dry_run && ( '' === $settings['api_key'] || $this->settings->is_circuit_breaker_tripped() ) ) {
			return $summary;
		}

		if ( ! $settings['standard_reminders_enabled'] ) {
			return $summary;
		}
		$providers = $settings['pickup_use_courier'] ? ( $this->couriers ?? CourierRegistry::from_settings( $settings ) )->get_configured_providers() : [];
		$pickup    = self::pickup_status( $settings );
		if ( [] === $providers && '' === $pickup ) {
			return $summary;
		}
		if ( ! $dry_run && ! $this->process_retries( $settings, $providers, $summary ) ) {
			return $summary;
		}

		// Without courier checks only orders in the pickup status can qualify.
		$statuses = [] === $providers ? [ 'wc-' . $pickup ] : array_keys( wc_get_order_statuses() );
		$statuses = array_diff( $statuses, array_map( static fn ( string $status ): string => 'wc-' . self::status_slug( $status ), (array) $settings['excluded_statuses'] ) );
		if ( [] === $statuses ) {
			return $summary;
		}
		$page_option = $dry_run ? self::DRY_PAGE_OPTION : self::PAGE_OPTION;
		$page        = $manual_dry_run ? 1 : max( 1, (int) get_option( $page_option, 1 ) );
		$orders      = wc_get_orders(
			[
				'type'    => 'shop_order',
				'status'  => array_values( $statuses ),
				'limit'   => self::BATCH_SIZE,
				'paged'   => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
			]
		);
		foreach ( $orders as $order ) {
			$now = current_datetime();
			if ( ! $dry_run && ! $this->may_dispatch( $settings, $now ) ) {
				return $summary;
			}
			++$summary['checked'];
			$candidate = $this->candidate( $order, $providers, $settings, $now );
			if ( ! isset( $candidate['phone'] ) ) {
				// Only Dry-Run explains a skipped pickup candidate; a live run just moves on.
				if ( $dry_run && isset( $candidate['skip'] ) ) {
					$this->logs->insert_attempt(
						[
							'status'     => 'skipped',
							'error_code' => $candidate['skip'],
						] + $candidate['record']
					);
				}
				++$summary['skipped'];
				continue;
			}
			$candidate = $this->next_step( $candidate, $settings, $dry_run, $now );
			if ( null === $candidate ) {
				++$summary['skipped'];
				continue;
			}
			$record = $candidate['record'];
			if ( $dry_run ) {
				++$summary[ $this->simulate( (string) $settings['test_api_key'], $candidate ) ];
				continue;
			}
			if ( ! $this->may_dispatch( $settings, current_datetime() ) ) {
				return $summary;
			}

			$claim = $this->logs->reserve_dispatch( self::with_message_details( $candidate ) );
			if ( null === $claim ) {
				++$summary['skipped'];
				continue;
			}
			if ( ! $this->send( (string) $settings['api_key'], $candidate, $claim['log_id'], $claim['dispatch_token'], 1, $summary ) ) {
				return $summary;
			}
		}
		if ( ! $manual_dry_run ) {
			update_option( $page_option, count( $orders ) < self::BATCH_SIZE ? 1 : $page + 1, false );
		}
		return $summary;
	}

	/**
	 * Poll accepted messages and preserve order and reservation state.
	 *
	 * @return int Number of delivery state changes.
	 */
	public function pollPendingStatuses(): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Public Task 10 interface.
		$api_key = (string) $this->settings->get_settings()['api_key'];
		if ( '' === $api_key || $this->settings->is_circuit_breaker_tripped() ) {
			return 0;
		}

		$changed = 0;
		$rank    = [
			'queued'    => 0,
			'pending'   => 1,
			'sent'      => 2,
			'delivered' => 3,
			'failed'    => 3,
		];
		foreach ( $this->logs->find_pending_status_checks( self::BATCH_SIZE ) as $row ) {
			$message_id = (string) $row['message_id'];
			$previous   = (string) $row['status'];
			$result     = $this->sms->get_status( $api_key, $message_id );
			if ( $result->is_fatal_auth_or_credit_error() ) {
				$this->pause( $result->http_code );
				break;
			}
			$fields = [];
			if ( SmsPlusResult::FOUND === $result->outcome && null !== $result->status && $rank[ $result->status ] > $rank[ $previous ] ) {
				$fields = [
					'status'        => $result->status,
					'error_code'    => 'failed' === $result->status ? 'delivery_failed' : null,
					'error_message' => null,
				];
			}
			$updated = $this->logs->update_polled_status( (int) $row['id'], $message_id, $previous, $fields );
			if ( $updated && [] !== $fields ) {
				++$changed;
			}
			if ( 429 === $result->http_code ) {
				break;
			}
		}
		return $changed;
	}

	/**
	 * Retry only rows whose previous POST was definitively rate-limited.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 * @param array                $providers Configured providers.
	 * @param array                $summary Batch counters.
	 * @phpstan-param list<CourierProviderInterface> $providers
	 * @phpstan-param BatchSummary $summary
	 * @return bool Whether processing can continue in this invocation.
	 */
	private function process_retries( array $settings, array $providers, array &$summary ): bool {
		foreach ( $this->logs->find_due_dispatch_retries( current_datetime()->getTimestamp(), self::BATCH_SIZE ) as $row ) {
			$now = current_datetime();
			if ( ! $this->may_dispatch( $settings, $now ) ) {
				return false;
			}
			++$summary['checked'];
			$order     = wc_get_order( (int) $row['order_id'] );
			$candidate = $order instanceof WC_Order ? $this->candidate( $order, $providers, $settings, $now ) : null;
			$candidate = isset( $candidate['phone'] ) ? $candidate : null;
			$id        = (int) $row['id'];
			$token     = (string) $row['dispatch_token'];
			$attempts  = (int) $row['attempts'];
			$state     = (string) ( $row['shipment_state'] ?? '' );
			$step      = self::repeat_index( $state );
			if ( null !== $candidate && null !== $step ) {
				$candidate = $this->repeat_candidate( $candidate, $settings, $step );
			}
			$now = current_datetime();
			if ( ! $this->may_dispatch( $settings, $now ) ) {
				return false;
			}
			if ( ! $this->logs->acquire_dispatch_retry( $id, $token, $attempts, $now->getTimestamp() ) ) {
				++$summary['skipped'];
				continue;
			}
			++$attempts;
			if ( null === $candidate || $candidate['record']['tracking_number'] !== (string) $row['tracking_number'] ||
				$candidate['record']['courier'] !== (string) $row['courier'] ||
				$candidate['record']['shipment_state'] !== $state ) {
				$this->logs->release_rejected_dispatch( $id, $token, $attempts, 'retry_ineligible' );
				++$summary['skipped'];
				continue;
			}
			if ( ! $this->send( (string) $settings['api_key'], $candidate, $id, $token, $attempts, $summary ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Make one acquired POST and persist its result under the same token.
	 *
	 * @param string $api_key SMSPlus API key.
	 * @param array  $candidate Eligible order and rendered text.
	 * @param int    $id Log ID.
	 * @param string $token Reservation ownership token.
	 * @param int    $attempts Attempt number, including this POST.
	 * @param array  $summary Batch counters.
	 * @param bool   $allow_retry Whether a rate-limited POST is retried later. Order Status
	 *                            Notifications are not retried, because the order may have moved on.
	 * @phpstan-param Candidate $candidate
	 * @phpstan-param BatchSummary $summary
	 * @return bool Whether the gateway allows the batch to continue.
	 */
	public function send( string $api_key, array $candidate, int $id, string $token, int $attempts, array &$summary, bool $allow_retry = true ): bool {
		$result = $this->sms->send_sms( $api_key, $candidate['phone'], $candidate['message'] );
		if ( SmsPlusSendResult::ACCEPTED === $result->outcome ) {
			$this->logs->complete_dispatch(
				$id,
				$token,
				$attempts,
				[
					'status'        => 'pending',
					'message_id'    => $result->message_id,
					'sent_at'       => gmdate( 'Y-m-d H:i:s', current_datetime()->getTimestamp() ),
					'error_code'    => null,
					'error_message' => null,
				]
			);
			++$summary['sent'];
			return true;
		}

		++$summary['failed'];
		$code = 0 !== $result->http_code ? (string) $result->http_code : $result->outcome;
		if ( $result->is_fatal_auth_or_credit_error() ) {
			$this->pause( $result->http_code );
			$this->logs->release_rejected_dispatch( $id, $token, $attempts, $code );
			return false;
		}
		if ( $allow_retry && $result->is_retryable() && isset( self::RETRY_DELAYS[ $attempts ] ) ) {
			$this->logs->schedule_dispatch_retry( $id, $token, $attempts, current_datetime()->getTimestamp() + self::RETRY_DELAYS[ $attempts ] );
			return false;
		}
		$this->logs->complete_dispatch(
			$id,
			$token,
			$attempts,
			[
				'status'     => SmsPlusSendResult::UNKNOWN === $result->outcome ? 'dispatch_unknown' : 'failed',
				'error_code' => $code,
			]
		);
		return ! $result->is_retryable();
	}

	/**
	 * Evaluate an order and build a masked history row and ephemeral SMS payload.
	 *
	 * @param WC_Order             $order WooCommerce order.
	 * @param array                $providers Configured providers.
	 * @param array<string, mixed> $settings Normalized settings.
	 * @param DateTimeImmutable    $now Site-local time.
	 * @phpstan-param list<CourierProviderInterface> $providers
	 * @return Candidate|Skipped|null
	 */
	private function candidate( WC_Order $order, array $providers, array $settings, DateTimeImmutable $now ): ?array {
		$excluded = array_merge( SettingsRepository::HARD_EXCLUDED_STATUSES, (array) $settings['excluded_statuses'] );
		$status   = self::status_slug( $order->get_status() );
		if ( $order->get_id() <= 0 || in_array( $status, $excluded, true ) ) {
			return null;
		}

		$tracking = $this->resolve_tracking( $order, $providers, (array) $settings['scanner'] );
		$this->note_mismatch( $order, $status, $tracking, $providers, $settings, $now );
		$number  = $tracking->tracking_number ?? '';
		$courier = $tracking->provider ?? 'fallback';

		// An unverified barcode may later be identified as a Pigeon shipment alias.
		$unverified_alias = in_array( $courier, [ 'fallback', 'pigeon' ], true ) && 1 === preg_match( '/\A[0-9]+-[1-9][0-9]*\z/', $number );
		$claim_number     = $tracking->canonical_tracking_number ?? ( $unverified_alias ? '' : $number );
		$anchor           = $this->pickup_anchor( $order, $status, $tracking, $claim_number, $providers, $settings, $now );
		if ( self::SKIP_COURIER_UNKNOWN === $anchor ) {
			return self::skipped( $order, $claim_number, $courier, '', self::SKIP_COURIER_UNKNOWN );
		}
		if ( ! is_array( $anchor ) ) {
			return null;
		}
		$calendar = null;
		if ( $settings['skip_closed_days'] ) {
			// Parcels in an office wait only on days the customer can collect them; lockers are open every day.
			$schedule = $this->office_schedule( $tracking, $providers );
			$working  = new WorkingCalendar( $settings );
			if ( ! $working->is_pickup_day( $now, $tracking, $schedule ) ) {
				return null;
			}
			$calendar = [
				'tracking' => $tracking,
				'schedule' => $schedule,
			];
			$days     = $working->count_pickup_days( $anchor['time'], $now, $tracking, $schedule ) >= (int) $settings['days_threshold']
				? ( $this->aging->calculateDaysWaiting( $anchor['time'], 1, $now ) ?? 1 )
				: null;
		} else {
			$days = $this->aging->calculateDaysWaiting( $anchor['time'], (int) $settings['days_threshold'], $now );
		}
		if ( null === $days ) {
			return null;
		}

		$phone = PhoneNormalizer::normalize( $order->get_billing_phone(), (string) $settings['phone_country_code'] );
		if ( null === $phone ) {
			return self::skipped( $order, $claim_number, $courier, $anchor['mode'], 'no_phone' );
		}

		$context = MessageContext::for_order( $order, $tracking, $days );
		$message = TemplateRenderer::render( (string) $settings['message_template'], $context, (bool) $settings['transliterate_latin'] );
		if ( '' === trim( $message ) ) {
			return null;
		}

		$candidate = [
			'phone'   => $phone,
			'message' => $message,
			'context' => $context,
			'record'  => [
				'order_id'        => $order->get_id(),
				'tracking_number' => $claim_number,
				'shipment_state'  => '',
				'courier'         => $courier,
				'phone_masked'    => self::mask_phone( $phone ),
				'anchor_mode'     => $anchor['mode'],
				'waybill'         => $number,
			],
		];
		if ( null !== $calendar ) {
			$candidate['calendar'] = $calendar;
		}
		return $candidate;
	}

	/**
	 * Fetch the courier's office opening days when the parcel waits at a known pickup point.
	 *
	 * Used only when non-working days are skipped. The admin order inspector uses it too.
	 *
	 * @param CourierTrackingResult|null $tracking  Resolved shipment, if any.
	 * @param array                      $providers Configured providers.
	 * @phpstan-param list<CourierProviderInterface> $providers
	 */
	public function office_schedule( ?CourierTrackingResult $tracking, array $providers ): ?OfficeSchedule {
		if ( null === $tracking || '' === $tracking->pickup_point_id || 'locker' === $tracking->pickup_point_type ) {
			return null;
		}
		foreach ( $providers as $provider ) {
			if ( $provider->get_slug() === $tracking->provider && $provider instanceof OfficeScheduleProviderInterface ) {
				return $provider->office_schedule( $tracking->pickup_point_id );
			}
		}
		return null;
	}

	/**
	 * Choose the Pickup Reminder step that is due for an eligible parcel.
	 *
	 * The first reminder goes out once. Each switched-on repeat follows only after the previous
	 * step reached the customer (in Dry-Run: was recorded as a test) at least its number of days
	 * earlier, so a customer never gets two reminders on the same day.
	 *
	 * @param array                $candidate Eligible first reminder.
	 * @param array<string, mixed> $settings  Normalized settings.
	 * @param bool                 $dry_run   Whether this run only records tests.
	 * @param DateTimeImmutable    $now       Site-local time.
	 * @phpstan-param Candidate $candidate
	 * @phpstan-return Candidate|null
	 */
	private function next_step( array $candidate, array $settings, bool $dry_run, DateTimeImmutable $now ): ?array {
		$record   = $candidate['record'];
		$progress = $this->logs->step_progress( $record['order_id'], $record['tracking_number'], '', $dry_run );
		if ( 'open' === $progress['state'] ) {
			return $candidate;
		}
		foreach ( array_values( (array) $settings['pickup_repeats'] ) as $index => $repeat ) {
			if ( 'done' !== $progress['state'] || ! is_array( $repeat ) || empty( $repeat['enabled'] ) ) {
				return null;
			}
			$previous = $progress['at'];
			$progress = $this->logs->step_progress( $record['order_id'], $record['tracking_number'], self::repeat_state( $index ), $dry_run );
			if ( 'open' === $progress['state'] ) {
				return $this->repeat_is_due( $candidate, $previous, (int) $repeat['days'], $settings, $now ) ? $this->repeat_candidate( $candidate, $settings, $index ) : null;
			}
		}
		return null;
	}

	/**
	 * Tell whether a repeat is due: its days have passed since the previous reminder.
	 *
	 * With non-working days skipped, only pickup days count, and the previous reminder's own day does not.
	 *
	 * @param array                $candidate Eligible first reminder.
	 * @param int                  $previous  Send time of the previous reminder.
	 * @param int                  $days      Days to wait after the previous reminder.
	 * @param array<string, mixed> $settings  Normalized settings.
	 * @param DateTimeImmutable    $now       Site-local time.
	 * @phpstan-param Candidate $candidate
	 */
	private function repeat_is_due( array $candidate, int $previous, int $days, array $settings, DateTimeImmutable $now ): bool {
		if ( isset( $candidate['calendar'] ) ) {
			$sent = ( new DateTimeImmutable( '@' . $previous ) )->setTimezone( $now->getTimezone() );
			return ( new WorkingCalendar( $settings ) )->count_pickup_days( $sent, $now, $candidate['calendar']['tracking'], $candidate['calendar']['schedule'] ) >= $days;
		}
		return $previous + $days * DAY_IN_SECONDS <= $now->getTimestamp();
	}

	/**
	 * Turn the first reminder into the given repeat step with its own text.
	 *
	 * @param array                $candidate Eligible first reminder.
	 * @param array<string, mixed> $settings  Normalized settings.
	 * @param int                  $index     Zero-based repeat index.
	 * @phpstan-param Candidate $candidate
	 * @phpstan-return Candidate|null
	 */
	private function repeat_candidate( array $candidate, array $settings, int $index ): ?array {
		$repeat  = ( (array) $settings['pickup_repeats'] )[ $index ] ?? null;
		$message = is_array( $repeat ) ? TemplateRenderer::render( (string) $repeat['message'], $candidate['context'] ?? [], (bool) $settings['transliterate_latin'] ) : '';
		if ( '' === trim( $message ) ) {
			return null;
		}
		$candidate['message']                  = $message;
		$candidate['record']['shipment_state'] = self::repeat_state( $index );
		return $candidate;
	}

	/**
	 * Return the rule state of a repeat step; the first repeat is the second reminder.
	 *
	 * @param int $index Zero-based repeat index.
	 */
	public static function repeat_state( int $index ): string {
		return DispatchClaims::REPEAT_PREFIX . ( $index + 2 );
	}

	/**
	 * Return the zero-based repeat index of a rule state, or null for any other state.
	 *
	 * @param string $state Rule state.
	 */
	private static function repeat_index( string $state ): ?int {
		if ( 1 !== preg_match( '/\A' . preg_quote( DispatchClaims::REPEAT_PREFIX, '/' ) . '([2-9])\z/', $state, $match ) ) {
			return null;
		}
		return (int) $match[1] - 2;
	}

	/**
	 * Describe a pickup candidate that is not sent, for the Dry-Run history.
	 *
	 * @param WC_Order $order        WooCommerce order.
	 * @param string   $claim_number Canonical shipment number.
	 * @param string   $courier      Courier slug.
	 * @param string   $anchor_mode  Pickup source, when one was found.
	 * @param string   $reason       Skip reason code.
	 * @return Skipped
	 */
	private static function skipped( WC_Order $order, string $claim_number, string $courier, string $anchor_mode, string $reason ): array {
		return [
			'skip'   => $reason,
			'record' => [
				'order_id'        => $order->get_id(),
				'tracking_number' => $claim_number,
				'shipment_state'  => '',
				'courier'         => $courier,
				'anchor_mode'     => $anchor_mode,
			],
		];
	}

	/**
	 * Build a Dry-Run history row that also keeps the message the customer would have received.
	 *
	 * @param array $candidate Eligible order and rendered text.
	 * @phpstan-param Candidate $candidate
	 * @return array<string, int|string>
	 */
	public static function with_message_details( array $candidate ): array {
		$measure = SegmentCounter::analyze( $candidate['message'] );
		return $candidate['record'] + [
			'message_text'     => $candidate['message'],
			'message_length'   => $measure['length'],
			'message_encoding' => $measure['encoding'],
			'message_segments' => $measure['segments'],
		];
	}

	/**
	 * Mask a normalized phone number for history.
	 *
	 * @param string $phone Normalized phone number.
	 */
	public static function mask_phone( string $phone ): string {
		return substr( $phone, 0, 6 ) . '***' . substr( $phone, -3 );
	}

	/**
	 * Return the unprefixed pickup Order Status when the owner switched that source on.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 */
	private static function pickup_status( array $settings ): string {
		return $settings['pickup_use_store_status'] ? self::status_slug( (string) $settings['store_pickup_status'] ) : '';
	}

	/**
	 * Choose when a Pickup Reminder's waiting period began.
	 *
	 * The courier wins whenever it knows the shipment: only a parcel it verifies as awaiting pickup
	 * qualifies, and an unknown state (such as an unavailable API) defers the order. The owner-chosen
	 * pickup status decides only orders the courier has no data for: no waybill, several possible
	 * waybills, or a waybill of a courier that is not checked.
	 *
	 * @param WC_Order                   $order WooCommerce order.
	 * @param string                     $status Unprefixed current Order Status.
	 * @param CourierTrackingResult|null $tracking Resolved shipment, if any.
	 * @param string                     $claim_number Canonical shipment number.
	 * @param array                      $providers Configured providers.
	 * @param array<string, mixed>       $settings Normalized settings.
	 * @param DateTimeImmutable          $now Evaluation time.
	 * @phpstan-param list<CourierProviderInterface> $providers
	 * @return array{time: DateTimeImmutable, mode: string}|string|null A skip reason when an order that may qualify cannot be judged.
	 */
	private function pickup_anchor( WC_Order $order, string $status, ?CourierTrackingResult $tracking, string $claim_number, array $providers, array $settings, DateTimeImmutable $now ): array|string|null {
		$checked = array_map( static fn ( CourierProviderInterface $provider ): string => $provider->get_slug(), $providers );
		if ( null !== $tracking && '' !== $tracking->tracking_number && in_array( $tracking->provider, $checked, true ) ) {
			if ( CourierTrackingResult::UNKNOWN === $tracking->state ) {
				return self::SKIP_COURIER_UNKNOWN;
			}
			if ( CourierTrackingResult::AWAITING_PICKUP !== $tracking->state || '' === $claim_number ) {
				return null;
			}
			$time = $tracking->arrived_at;
			if ( null === $time ) {
				$seen = $this->logs->observe_shipment_state( $order->get_id(), $claim_number, $tracking->state, $now->getTimestamp() );
				$time = null !== $seen ? new DateTimeImmutable( '@' . $seen ) : null;
			}
			return null !== $time ? [
				'time' => $time,
				'mode' => 'courier_arrival',
			] : null;
		}

		$pickup = self::pickup_status( $settings );
		if ( '' === $pickup || $pickup !== $status ) {
			return null;
		}
		$since = $this->logs->status_entered_at( $order->get_id(), $status, $now->getTimestamp() );
		return null !== $since ? [
			'time' => new DateTimeImmutable( '@' . $since ),
			'mode' => 'store_status',
		] : null;
	}

	/**
	 * Compare the Order Status with the verified Shipment State for the read-only report.
	 *
	 * An unavailable courier leaves an existing entry unchanged. The order itself is never changed.
	 *
	 * @param WC_Order                   $order WooCommerce order.
	 * @param string                     $status Unprefixed current Order Status.
	 * @param CourierTrackingResult|null $tracking Resolved shipment, if any.
	 * @param array                      $providers Configured providers.
	 * @param array<string, mixed>       $settings Normalized settings.
	 * @param DateTimeImmutable          $now Evaluation time.
	 * @phpstan-param list<CourierProviderInterface> $providers
	 */
	private function note_mismatch( WC_Order $order, string $status, ?CourierTrackingResult $tracking, array $providers, array $settings, DateTimeImmutable $now ): void {
		$pickup   = self::status_slug( (string) $settings['store_pickup_status'] );
		$compare  = '' !== $pickup && [] !== $providers;
		$verified = null !== $tracking && '' !== $tracking->tracking_number && 'fallback' !== $tracking->provider && CourierTrackingResult::UNKNOWN !== $tracking->state;
		if ( $compare && null !== $tracking && ! $verified ) {
			return;
		}

		$kind = null;
		if ( $compare ) {
			$at_pickup = $verified && CourierTrackingResult::AWAITING_PICKUP === $tracking->state;
			if ( $status === $pickup ) {
				$kind = null === $tracking ? 'no_waybill' : ( $at_pickup ? null : 'courier_disagrees' );
			} elseif ( $at_pickup ) {
				$kind = 'store_lags';
			}
		}
		$this->mismatches[ $order->get_id() ] = null === $kind ? null : [
			'kind'            => $kind,
			'order_number'    => (string) $order->get_order_number(),
			'order_status'    => $status,
			'courier'         => $tracking->provider ?? '',
			'shipment_state'  => $tracking->state ?? '',
			'tracking_number' => $tracking->tracking_number ?? '',
			'seen_at'         => $now->getTimestamp(),
		];
	}

	/** Merge this batch's report changes and keep the most recent entries. */
	private function save_mismatches(): void {
		if ( [] === $this->mismatches ) {
			return;
		}
		$stored  = get_option( self::MISMATCH_OPTION, [] );
		$stored  = is_array( $stored ) ? $stored : [];
		$updated = $stored;
		foreach ( $this->mismatches as $order_id => $entry ) {
			if ( null === $entry ) {
				unset( $updated[ $order_id ] );
			} else {
				$updated[ $order_id ] = $entry;
			}
		}
		$this->mismatches = [];
		uasort( $updated, static fn ( mixed $a, mixed $b ): int => (int) ( $b['seen_at'] ?? 0 ) <=> (int) ( $a['seen_at'] ?? 0 ) );
		$updated = array_slice( $updated, 0, self::MISMATCH_LIMIT, true );
		if ( $updated !== $stored ) {
			update_option( self::MISMATCH_OPTION, $updated, false );
		}
	}

	/**
	 * Try direct order lookup before using WooCommerce tracking metadata.
	 *
	 * A cancelled shipment found by order reference yields to another waybill on the order,
	 * because a courier search can return a shipment that was replaced. The admin order
	 * inspector uses this method so that its preview matches the processor.
	 *
	 * @param WC_Order             $order WooCommerce order.
	 * @param array                $providers Configured providers.
	 * @param array<string, mixed> $scanner Scanner settings.
	 * @phpstan-param list<CourierProviderInterface> $providers
	 */
	public function resolve_tracking( WC_Order $order, array $providers, array $scanner ): ?CourierTrackingResult {
		$by_slug     = [];
		$attempted   = [];
		$cancelled   = [];
		$unavailable = null;
		$superseded  = null;
		foreach ( $providers as $provider ) {
			$slug             = $provider->get_slug();
			$by_slug[ $slug ] = $provider;
			$number           = $provider->find_tracking_by_order( $order );
			if ( null !== $number ) {
				$tracking = $provider->track_shipment( $number );
				if ( CourierTrackingResult::CANCELLED === $tracking->state ) {
					$superseded ??= $tracking;
					$cancelled[] = $number;
					$cancelled[] = $tracking->tracking_number;
					continue;
				}
				if ( CourierTrackingResult::UNKNOWN !== $tracking->state ) {
					return $tracking;
				}
				$unavailable      ??= $tracking;
				$attempted[ $slug ] = $number;
			}
		}

		$keys       = (array) ( $scanner['meta_keys'] ?? [] );
		$pattern    = $scanner['tracking_regex'] ?? null;
		$candidates = $this->scanner->scan_order( $order, array_filter( $keys, 'is_string' ), is_string( $pattern ) ? $pattern : null );
		$candidates = array_values(
			array_filter(
				$candidates,
				static fn ( array $candidate ): bool => ! in_array( $candidate['trackingNumber'], $cancelled, true )
			)
		);
		if ( [] === $candidates ) {
			return $unavailable ?? $superseded;
		}
		if ( 1 !== count( $candidates ) ) {
			// A generic order-age fallback must not override ambiguous shipment evidence.
			return new CourierTrackingResult( 'fallback', '', CourierTrackingResult::IN_TRANSIT );
		}

		$candidate = $candidates[0];
		$hint      = $candidate['courierHint'];
		$provider  = null !== $hint ? ( $by_slug[ $hint ] ?? null ) : ( 1 === count( $providers ) ? $providers[0] : null );
		if ( null !== $provider && ( $attempted[ $provider->get_slug() ] ?? null ) === $candidate['trackingNumber'] ) {
			return $unavailable;
		}
		return null !== $provider
			? $provider->track_shipment( $candidate['trackingNumber'] )
			: new CourierTrackingResult( $hint ?? 'fallback', $candidate['trackingNumber'], CourierTrackingResult::UNKNOWN );
	}

	/**
	 * Record a preview and, with a saved test key, submit it to the SMSPlus simulator.
	 *
	 * @param string               $test_key SMSPlus test credential.
	 * @param array<string, mixed> $candidate Rendered notification and log fields.
	 * @return 'dryRun'|'skipped'|'failed' Batch counter to increment.
	 */
	public function simulate( string $test_key, array $candidate ): string {
		$id = $this->logs->insert_attempt( [ 'status' => 'dry_run' ] + self::with_message_details( $candidate ) );
		if ( 0 === $id ) {
			return 'skipped';
		}
		if ( ! str_starts_with( $test_key, 'sk_test_' ) ) {
			return 'dryRun';
		}

		$result = $this->sms->send_sms( $test_key, (string) $candidate['phone'], (string) $candidate['message'] );
		if ( SmsPlusSendResult::ACCEPTED === $result->outcome ) {
			return 'dryRun';
		}

		// Keep test rows outside live reservations, status polling and circuit breaker state.
		$this->logs->update_delivery_status(
			$id,
			[
				'error_code'    => 'simulation_failed',
				'error_message' => __( 'SMSPlus did not confirm the simulation.', 'smsplus-for-woocommerce' ),
			],
			'dry_run'
		);
		return 'failed';
	}

	/**
	 * Check that a live send may begin now.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 * @param DateTimeImmutable    $now Site-local time.
	 */
	public function may_dispatch( array $settings, DateTimeImmutable $now ): bool {
		return self::in_window( $settings, $now ) && ! $this->settings->is_circuit_breaker_tripped();
	}

	/**
	 * Check the inclusive start and exclusive end of the local sending window.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 * @param DateTimeImmutable    $now Site-local time.
	 */
	public static function in_window( array $settings, DateTimeImmutable $now ): bool {
		$time = $now->format( 'H:i' );
		return $time >= $settings['sending_window_start'] && $time < $settings['sending_window_end'];
	}

	/**
	 * Remove WooCommerce's database status prefix when checking an order.
	 *
	 * @param string $status Status key.
	 */
	private static function status_slug( string $status ): string {
		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/**
	 * Record a gateway failure using a fixed summary without response or customer data.
	 *
	 * @param int $code Gateway HTTP status.
	 */
	private function pause( int $code ): void {
		$this->settings->trip_circuit_breaker( $code, 'SMSPlus rejected authorization or reported insufficient credit.' );
	}
}
