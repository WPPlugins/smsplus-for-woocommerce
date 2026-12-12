<?php
/**
 * Registers reminder and maintenance jobs with the site's available scheduler.
 *
 * @package Ewa\SmsPlusReminder\Scheduler
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use Closure;
use Ewa\SmsPlusReminder\Config\SettingsRepository;
use Ewa\SmsPlusReminder\Storage\LogRepository;
use WC_Order;

/** Coordinates Action Scheduler, the WP-Cron fallback and the order status hook. */
final class ReminderScheduler {

	private const GROUP        = 'ewa_smsplus';
	private const QUARTER_HOUR = 'ewa_smsplus_quarter_hour';
	private const RUNNER_LOCK  = 'ewa_smsplus_runner_lock';
	private const PROCESS_HOOK = 'ewa_smsplus_process_reminders';
	private const POLL_HOOK    = 'ewa_smsplus_poll_statuses';
	private const PURGE_HOOK   = 'ewa_smsplus_purge_logs';
	private const NOTIFY_HOOK  = 'ewa_smsplus_send_notifications';
	private const JOBS         = [
		self::PROCESS_HOOK => [ 'run_reminder_batch', self::QUARTER_HOUR, 15 * MINUTE_IN_SECONDS ],
		self::NOTIFY_HOOK  => [ 'run_notification_batch', self::QUARTER_HOUR, 15 * MINUTE_IN_SECONDS ],
		self::POLL_HOOK    => [ 'run_status_poll', self::QUARTER_HOUR, 15 * MINUTE_IN_SECONDS ],
		self::PURGE_HOOK   => [ 'run_log_purge', 'daily', DAY_IN_SECONDS ],
	];

	/**
	 * Transitions after which WooCommerce sends its new order email.
	 */
	private const NEW_ORDER_FROM = [ 'pending', 'failed', 'cancelled' ];
	private const NEW_ORDER_TO   = [ 'processing', 'completed', 'on-hold' ];

	/**
	 * Use shared runtime services for scheduled callbacks.
	 *
	 * @param ReminderProcessor          $processor     Reminder dispatch and delivery status processor.
	 * @param LogRepository              $logs          Delivery history repository.
	 * @param NotificationProcessor|null $notifications Order Status Notifications.
	 */
	public function __construct(
		private readonly ReminderProcessor $processor,
		private readonly LogRepository $logs,
		private readonly ?NotificationProcessor $notifications = null
	) {}

	/** Register scheduling, job and status transition hooks. */
	public function register(): void {
		add_filter( 'cron_schedules', [ $this, 'cron_schedules' ] );
		add_action( 'init', [ $this, 'ensureScheduled' ], 20 );
		add_action( 'action_scheduler_ensure_recurring_actions', [ $this, 'ensureScheduled' ] );
		add_action( 'woocommerce_order_status_changed', [ $this, 'record_status_transition' ], 10, 4 );

		foreach ( self::JOBS as $hook => [ $callback ] ) {
			add_action( $hook, [ $this, $callback ] );
		}
	}

	/**
	 * Register the recurrence used by reminder dispatch and status polling.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Available WP-Cron recurrences.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function cron_schedules( array $schedules ): array {
		$schedules[ self::QUARTER_HOUR ] = [
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (SMSPlus for WooCommerce)', 'smsplus-for-woocommerce' ),
		];

		return $schedules;
	}

	/** Ensure one schedule for each job and migrate existing WP-Cron events when possible. */
	public function ensureScheduled(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Task 10 public interface.
		$use_action_scheduler = self::action_scheduler_ready();
		$now                  = time();
		foreach ( self::JOBS as $hook => [ , $schedule, $interval ] ) {
			$next = false;
			if ( $use_action_scheduler ) {
				$next = as_next_scheduled_action( $hook, [], self::GROUP );
				if ( false === $next ) {
					$next = as_schedule_recurring_action( $now + $interval, $interval, $hook, [], self::GROUP, true );
				}
			}

			$has_wp_cron = false !== wp_next_scheduled( $hook );
			if ( $next && $has_wp_cron ) {
				wp_clear_scheduled_hook( $hook );
			} elseif ( ! $next && ! $has_wp_cron ) {
				wp_schedule_event( $now + $interval, $schedule, $hook );
			}
		}
	}

	/** Remove the recurring tasks and the fallback runner transient. */
	public function unschedule(): void {
		self::clearScheduledHooks();
	}

	/** Clear plugin jobs during deactivation without constructing a processor. */
	public static function clearScheduledHooks(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Shared lifecycle entry point.
		$clear_action_scheduler = did_action( 'action_scheduler_init' ) > 0 && function_exists( 'as_unschedule_all_actions' );

		foreach ( array_keys( self::JOBS ) as $hook ) {
			if ( $clear_action_scheduler ) {
				as_unschedule_all_actions( $hook, [], self::GROUP );
			}
			wp_clear_scheduled_hook( $hook );
		}
		delete_transient( self::RUNNER_LOCK );
	}

	/**
	 * Store the time of a WooCommerce status transition in the plugin table. The order is not changed.
	 *
	 * The transitions that send WooCommerce's new order email also record the new order event. When a
	 * matching notification is on, its batch is queued to run as soon as possible.
	 *
	 * @param int      $order_id WooCommerce order ID.
	 * @param string   $from     Previous WooCommerce status.
	 * @param string   $to       New WooCommerce status.
	 * @param WC_Order $order    WooCommerce order that changed status.
	 */
	public function record_status_transition( int $order_id, string $from, string $to, WC_Order $order ): void {
		$from = str_starts_with( $from, 'wc-' ) ? substr( $from, 3 ) : $from;
		$to   = str_starts_with( $to, 'wc-' ) ? substr( $to, 3 ) : $to;
		if ( $order_id <= 0 || $order->get_id() !== $order_id || $to === $from || $order->get_status() !== $to || 1 !== preg_match( '/\A[a-z0-9_-]+\z/', $to ) ) {
			return;
		}

		$now    = time();
		$events = [ $to ];
		if ( in_array( $from, self::NEW_ORDER_FROM, true ) && in_array( $to, self::NEW_ORDER_TO, true ) ) {
			$events[] = SettingsRepository::NEW_ORDER_EVENT;
		}
		$queue = false;
		foreach ( $events as $event ) {
			$recorded = $this->logs->record_status_change( $order_id, $event, $now );
			$queue    = $queue || ( $recorded && true === $this->notifications?->wants( $event ) );
		}
		if ( $queue && self::action_scheduler_ready() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::NOTIFY_HOOK, [], self::GROUP, true );
		}
	}

	/** Process eligible reminders when the scheduler invokes the batch. */
	public function run_reminder_batch(): void {
		$this->run_scheduled( self::PROCESS_HOOK, $this->processor->processBatch( ... ) );
	}

	/** Send due Order Status Notifications. */
	public function run_notification_batch(): void {
		if ( null !== $this->notifications ) {
			$this->run_scheduled( self::NOTIFY_HOOK, $this->notifications->process( ... ) );
		}
	}

	/** Refresh outstanding SMS delivery statuses. */
	public function run_status_poll(): void {
		$this->run_scheduled( self::POLL_HOOK, $this->processor->pollPendingStatuses( ... ) );
	}

	/** Delete history outside the configured retention policy. */
	public function run_log_purge(): void {
		$this->run_scheduled( self::PURGE_HOOK, $this->logs->purge_older_than_days( ... ) );
	}

	/** Use Action Scheduler only after its data store has initialized. */
	private static function action_scheduler_ready(): bool {
		return did_action( 'action_scheduler_init' ) > 0
			&& function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_next_scheduled_action' );
	}

	/**
	 * Run a background task and serialize the WP-Cron fallback across requests.
	 *
	 * @param string  $hook     Scheduled WordPress action.
	 * @param Closure $callback Scheduled job handler.
	 * @phpstan-param Closure(): mixed $callback
	 */
	private function run_scheduled( string $hook, Closure $callback ): void {
		if ( self::action_scheduler_ready() && false === wp_next_scheduled( $hook ) ) {
			$callback();
			return;
		}
		if ( false !== get_transient( self::RUNNER_LOCK ) ) {
			return;
		}

		global $wpdb;
		$database = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '';
		$name     = hash( 'sha256', $database . ':' . $wpdb->options . ':' . self::RUNNER_LOCK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient reads and writes alone cannot acquire a mutex atomically.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) {
			return;
		}
		try {
			if ( false !== get_transient( self::RUNNER_LOCK ) || ! set_transient( self::RUNNER_LOCK, true, 15 * MINUTE_IN_SECONDS ) ) {
				return;
			}
			try {
				$callback();
			} finally {
				delete_transient( self::RUNNER_LOCK );
			}
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only this database connection can release the acquired lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}
}
