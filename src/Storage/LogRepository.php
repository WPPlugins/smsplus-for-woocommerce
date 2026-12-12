<?php
/**
 * Custom database table repository for SMS reminder logs and idempotency checks.
 *
 * @package Ewa\SmsPlusReminder\Storage
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Storage;

/**
 * Manages `{prefix}ewa_smsplus_logs` schema creation, idempotent attempt logging, polling queries, and retention.
 */
final class LogRepository {

	/**
	 * Unprefixed custom table name.
	 */
	public const TABLE_SUFFIX = 'ewa_smsplus_logs';

	/**
	 * Database schema version stored per site.
	 */
	private const SCHEMA_VERSION = '8';

	/**
	 * Plugin storage schema option.
	 */
	private const SCHEMA_OPTION = 'ewa_smsplus_db_version';

	/**
	 * One initial request plus three retries following a definitive gateway rejection.
	 */
	public const MAX_DISPATCH_ATTEMPTS = 4;

	/**
	 * Statuses that represent an active or completed send and must block duplicates.
	 *
	 * @var list<string>
	 */
	public const BLOCKING_STATUSES = [
		'queued',
		'pending',
		'sent',
		'delivered',
		'dispatch_unknown',
	];

	/**
	 * Statuses that can be safely replaced on a subsequent live attempt.
	 *
	 * @var list<string>
	 */
	public const REUSABLE_STATUSES = [
		'dry_run',
		'skipped',
		'failed',
	];

	/**
	 * Statuses awaiting delivery status polling via SMSPlus.
	 *
	 * @var list<string>
	 */
	public const POLLABLE_STATUSES = [
		'queued',
		'pending',
		'sent',
	];

	/**
	 * Dashboard history status filters mapped to stored statuses.
	 *
	 * @var array<string, list<string>>
	 */
	public const HISTORY_STATUS_FILTERS = [
		'sent'             => [ 'sent' ],
		'delivered'        => [ 'delivered' ],
		'failed'           => [ 'failed' ],
		'dry_run'          => [ 'dry_run' ],
		'skipped'          => [ 'skipped' ],
		'pending'          => [ 'queued', 'pending' ],
		'awaiting'         => [ 'queued', 'pending', 'sent' ],
		'dispatch_unknown' => [ 'dispatch_unknown' ],
	];

	/**
	 * Dashboard chart groups of stored statuses.
	 *
	 * @var array<string, string>
	 */
	public const DASHBOARD_GROUPS = [
		'delivered'        => 'delivered',
		'queued'           => 'awaiting',
		'pending'          => 'awaiting',
		'sent'             => 'awaiting',
		'dispatch_unknown' => 'awaiting',
		'failed'           => 'failed',
		'skipped'          => 'skipped',
		'dry_run'          => 'test',
	];

	/**
	 * Columns permitted in delivery status updates.
	 *
	 * @var array<string, string>
	 */
	private const ALLOWED_UPDATE_FORMATS = [
		'courier'       => '%s',
		'phone_masked'  => '%s',
		'message_id'    => '%s',
		'status'        => '%s',
		'anchor_mode'   => '%s',
		'attempts'      => '%d',
		'error_code'    => '%s',
		'error_message' => '%s',
		'sent_at'       => '%s',
	];

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Durable, order-scoped reservations.
	 *
	 * @var DispatchClaims
	 */
	private DispatchClaims $claims;

	/**
	 * Order status entry times.
	 *
	 * @var StatusEvents
	 */
	private StatusEvents $status_events;

	/**
	 * Constructor.
	 *
	 * @param \wpdb|null $wpdb Optional database handle override for tests.
	 */
	public function __construct( ?\wpdb $wpdb = null ) {
		if ( null === $wpdb ) {
			global $wpdb;
			$this->wpdb = $wpdb;
		} else {
			$this->wpdb = $wpdb;
		}
		$this->claims        = new DispatchClaims( $this->wpdb );
		$this->status_events = new StatusEvents( $this->wpdb );
	}

	/**
	 * Return the prefixed log table name.
	 *
	 * @return string
	 */
	public function get_table_name(): string {
		return $this->wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Create or migrate the custom log table using WordPress dbDelta.
	 */
	public function create_table(): void {
		if ( ! function_exists( 'dbDelta' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table           = $this->get_table_name();
		$charset_collate = $this->wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			tracking_number varchar(64) NOT NULL DEFAULT '',
			shipment_state varchar(24) NOT NULL DEFAULT '',
			waybill varchar(64) NULL DEFAULT NULL,
			dispatch_token char(32) NULL DEFAULT NULL,
			courier varchar(32) NOT NULL DEFAULT '',
			phone_masked varchar(32) NOT NULL DEFAULT '',
			message_id varchar(64) NULL DEFAULT NULL,
			status varchar(24) NOT NULL DEFAULT 'queued',
			anchor_mode varchar(24) NOT NULL DEFAULT '',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			error_code varchar(32) NULL DEFAULT NULL,
			error_message varchar(255) NULL DEFAULT NULL,
			message_text text NULL,
			message_length smallint(5) unsigned NULL DEFAULT NULL,
			message_encoding varchar(8) NULL DEFAULT NULL,
			message_segments tinyint(3) unsigned NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			sent_at datetime NULL DEFAULT NULL,
			retry_at datetime NULL DEFAULT NULL,
			status_checked_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_order_tracking_state (order_id, tracking_number, shipment_state),
			KEY idx_status_created (status, created_at),
			KEY idx_status_retry (status, retry_at),
			KEY idx_status_checked (status, status_checked_at),
			KEY idx_message_id (message_id)
		) {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Migrate all old potential sends before enabling new reservations or the history purge.
	 *
	 * @return bool Whether both tables and the historical claims are ready.
	 */
	public function ensure_storage(): bool {
		if ( $this->is_storage_ready() ) {
			return true;
		}

		$this->create_table();
		$this->claims->create_table();
		$this->status_events->create_table();
		if ( ! $this->claims->is_available() ) {
			return false;
		}
		$sql = $this->wpdb->prepare( 'SELECT retry_at, status_checked_at, shipment_state, message_segments, waybill FROM %i LIMIT 0', $this->get_table_name() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Verify the migration before allowing new writes.
		if ( false === $this->wpdb->query( $sql ) || ! $this->migrate_tracking_index() ) {
			return false;
		}

		$after_id = 0;
		do {
			$sql = $this->wpdb->prepare(
				'SELECT id, order_id, tracking_number FROM %i WHERE id > %d AND dispatch_token IS NULL
					AND (status IN (%s, %s, %s, %s, %s) OR message_id IS NOT NULL AND message_id != %s)
					ORDER BY id LIMIT 250',
				$this->get_table_name(),
				$after_id,
				self::BLOCKING_STATUSES[0],
				self::BLOCKING_STATUSES[1],
				self::BLOCKING_STATUSES[2],
				self::BLOCKING_STATUSES[3],
				self::BLOCKING_STATUSES[4],
				''
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read existing history before enabling retention.
			$rows = $this->wpdb->get_results( $sql, ARRAY_A );
			if ( '' !== $this->wpdb->last_error || null === $rows ) {
				return false;
			}

			foreach ( $rows as $row ) {
				if ( ! $this->claims->restore_legacy( (int) $row['order_id'], (string) $row['tracking_number'] ) ) {
					return false;
				}
				$after_id = (int) $row['id'];
			}
			$batch_size = count( $rows );
		} while ( 250 === $batch_size );

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		return $this->is_storage_ready();
	}

	/** Verify the new unique key before removing the legacy order/tracking constraint. */
	private function migrate_tracking_index(): bool {
		$table = $this->get_table_name();
		$sql   = $this->wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s AND Non_unique = 0', $table, 'uniq_order_tracking_state' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read the actual table schema before enabling dispatch.
		$index = $this->wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $this->wpdb->last_error || [ 'order_id', 'tracking_number', 'shipment_state' ] !== array_column( (array) $index, 'Column_name' ) ) {
			return false;
		}

		$previous = $this->legacy_tracking_index_exists();
		if ( true !== $previous ) {
			return false === $previous;
		}
		$drop = $this->wpdb->prepare( 'ALTER TABLE %i DROP INDEX uniq_order_tracking', $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Superseded unique constraint after the new key is verified.
		$this->wpdb->query( $drop );
		return false === $this->legacy_tracking_index_exists();
	}

	/** Detect the legacy key. Null indicates a failed schema read. */
	private function legacy_tracking_index_exists(): ?bool {
		$sql = $this->wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $this->get_table_name(), 'uniq_order_tracking' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Verify the key before and after the migration.
		$previous = $this->wpdb->get_var( $sql );
		return '' === $this->wpdb->last_error ? null !== $previous : null;
	}

	/**
	 * Check whether schema upgrade and history migration finished successfully.
	 *
	 * @return bool Whether new reservations and history retention may run.
	 */
	private function is_storage_ready(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION, '' );
	}

	/**
	 * Create an opaque token that a dispatch worker can retain for a definitive rejection.
	 *
	 * @return string New token.
	 */
	private static function new_dispatch_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Check whether an active or sent SMS already exists for the order/tracking pair.
	 *
	 * The result is advisory. A worker must still acquire a durable reservation.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Courier tracking/AWB number, or empty string in fallback mode.
	 * @param string $state           Rule state, or empty for a legacy reminder.
	 * @return bool
	 */
	public function has_sent_for_order_or_tracking( int $order_id, string $tracking_number, string $state = '' ): bool {
		return ! $this->is_storage_ready() || $this->claims->blocks( $order_id, $tracking_number, $state );
	}

	/**
	 * Describe how far one Pickup Reminder step has come for a parcel.
	 *
	 * `open` means the step may still be sent. `done` means it reached the customer (or, in
	 * Dry-Run, was recorded as a test) at `at`. `blocked` means it is in flight or its delivery is unknown, so no
	 * later step may follow it.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Canonical shipment number or empty fallback.
	 * @param string $state           Step rule state; empty for the first reminder.
	 * @param bool   $dry_run         Whether a Dry-Run row counts as done.
	 * @return array{state: 'open'|'done'|'blocked', at: int}
	 */
	public function step_progress( int $order_id, string $tracking_number, string $state, bool $dry_run ): array {
		$blocked = [
			'state' => 'blocked',
			'at'    => 0,
		];
		if ( ! $this->is_storage_ready() ) {
			return $blocked;
		}
		$sql = $this->wpdb->prepare(
			'SELECT status, message_id, created_at, sent_at FROM %i WHERE order_id = %d AND tracking_number = %s AND shipment_state = %s LIMIT 1',
			$this->get_table_name(),
			$order_id,
			$tracking_number,
			$state
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Step progress must use the current history.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		if ( '' !== $this->wpdb->last_error ) {
			return $blocked;
		}
		$status = is_array( $row ) ? (string) $row['status'] : '';
		if ( in_array( $status, [ 'pending', 'sent', 'delivered' ], true ) && '' !== (string) ( $row['message_id'] ?? '' ) ) {
			$time = strtotime( (string) ( $row['sent_at'] ?? $row['created_at'] ) . ' UTC' );
			return [
				'state' => 'done',
				'at'    => false === $time ? 0 : $time,
			];
		}
		if ( $dry_run && 'dry_run' === $status ) {
			$time = strtotime( (string) $row['created_at'] . ' UTC' );
			return [
				'state' => 'done',
				'at'    => false === $time ? 0 : $time,
			];
		}
		if ( '' === $status || in_array( $status, self::REUSABLE_STATUSES, true ) ) {
			return ! $this->claims->blocks( $order_id, $tracking_number, $state ) ? [
				'state' => 'open',
				'at'    => 0,
			] : $blocked;
		}
		return $blocked;
	}

	/**
	 * Record when an order entered a WooCommerce status.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $status   Unprefixed WooCommerce status.
	 * @param int    $time     Unix timestamp.
	 * @return bool Whether the time was stored.
	 */
	public function record_status_change( int $order_id, string $status, int $time ): bool {
		return $this->is_storage_ready() && $this->status_events->record( $order_id, $status, $time );
	}

	/**
	 * Return status changes that still need an Order Status Notification, oldest first.
	 *
	 * @param array<string, int> $enabled_at Switch-on time by notification key.
	 * @param int                $not_before Oldest change time to consider.
	 * @param int                $limit      Maximum rows.
	 * @return list<array{order_id: int, status: string, changed_at: int}>
	 */
	public function due_notifications( array $enabled_at, int $not_before, int $limit ): array {
		if ( ! $this->is_storage_ready() ) {
			return [];
		}
		return $this->status_events->due_transitions( $enabled_at, $not_before, $this->get_table_name(), DispatchClaims::NOTICE_PREFIX, $limit ) ?? [];
	}

	/**
	 * Return when an order entered its current status, counting an unrecorded status from now.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $status   Unprefixed WooCommerce status.
	 * @param int    $now      Observation timestamp.
	 */
	public function status_entered_at( int $order_id, string $status, int $now ): ?int {
		return $this->is_storage_ready() ? $this->status_events->entered_at( $order_id, $status, $now ) : null;
	}

	/**
	 * Persist the current state and return when this occurrence was first observed.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Canonical shipment number.
	 * @param string $state           Verified courier state.
	 * @param int    $now             Observation timestamp.
	 */
	public function observe_shipment_state( int $order_id, string $tracking_number, string $state, int $now ): ?int {
		return $this->is_storage_ready() ? $this->claims->observe_state( $order_id, $tracking_number, $state, $now ) : null;
	}

	/**
	 * Insert a new reminder attempt or safely replace an existing non-blocking row.
	 *
	 * Prevents unique-key collisions when a prior `dry_run`, `skipped`, or `failed` record
	 * already exists for `(order_id, tracking_number)`.
	 *
	 * @param array<string, mixed> $record Log row fields.
	 * @return int Inserted or updated row ID, or 0 if an active/sent row already exists or write failed.
	 */
	public function insert_attempt( array $record ): int {
		return $this->store_attempt( $record );
	}

	/**
	 * Reserve an upcoming send and return the ownership token for this attempt.
	 *
	 * @param array<string, mixed> $record Candidate log fields.
	 * @return array{log_id: int, dispatch_token: string}|null Reservation or null if blocked.
	 */
	public function reserve_dispatch( array $record ): ?array {
		$token  = self::new_dispatch_token();
		$log_id = $this->store_attempt(
			[
				'status'     => 'queued',
				'message_id' => null,
				'attempts'   => 1,
			] + $record,
			$token
		);
		if ( 0 === $log_id ) {
			return null;
		}

		return [
			'log_id'         => $log_id,
			'dispatch_token' => $token,
		];
	}

	/**
	 * Record an attempt and acquire a durable claim before writing live history.
	 *
	 * @param array<string, mixed> $record Log row fields.
	 * @param string|null          $token  Internally generated token if ownership will be returned.
	 * @return int Log row ID or 0 on conflict or failure.
	 */
	private function store_attempt( array $record, ?string $token = null ): int {
		$table           = $this->get_table_name();
		$order_id        = isset( $record['order_id'] ) ? (int) $record['order_id'] : 0;
		$tracking_number = isset( $record['tracking_number'] ) ? (string) $record['tracking_number'] : '';
		$state           = (string) ( $record['shipment_state'] ?? '' );

		if ( $order_id <= 0 || ! $this->is_storage_ready() ) {
			return 0;
		}

		$existing = $this->read_attempt( $order_id, $tracking_number, $state );
		if ( '' !== $this->wpdb->last_error ) {
			return 0;
		}
		if ( null !== $existing && ( ! in_array( (string) $existing['status'], self::REUSABLE_STATUSES, true ) || '' !== (string) ( $existing['message_id'] ?? '' ) ) ) {
			return 0;
		}

		$payload = [
			'order_id'         => $order_id,
			'tracking_number'  => $tracking_number,
			'shipment_state'   => $state,
			'waybill'          => $this->truncate_nullable_string( $record['waybill'] ?? null, 64 ),
			'courier'          => isset( $record['courier'] ) ? (string) $record['courier'] : '',
			'dispatch_token'   => null,
			'phone_masked'     => isset( $record['phone_masked'] ) ? (string) $record['phone_masked'] : '',
			'message_id'       => isset( $record['message_id'] ) && '' !== (string) $record['message_id'] ? (string) $record['message_id'] : null,
			'status'           => isset( $record['status'] ) ? (string) $record['status'] : 'queued',
			'anchor_mode'      => isset( $record['anchor_mode'] ) ? (string) $record['anchor_mode'] : '',
			'attempts'         => isset( $record['attempts'] ) ? max( 0, (int) $record['attempts'] ) : 0,
			'error_code'       => isset( $record['error_code'] ) && '' !== (string) $record['error_code'] ? (string) $record['error_code'] : null,
			'error_message'    => $this->truncate_nullable_string( $record['error_message'] ?? null, 255 ),
			'message_text'     => $this->truncate_nullable_string( $record['message_text'] ?? null, 1000 ),
			'message_length'   => isset( $record['message_length'] ) ? max( 0, (int) $record['message_length'] ) : null,
			'message_encoding' => $this->truncate_nullable_string( $record['message_encoding'] ?? null, 8 ),
			'message_segments' => isset( $record['message_segments'] ) ? max( 0, (int) $record['message_segments'] ) : null,
			'created_at'       => isset( $record['created_at'] ) && '' !== (string) $record['created_at']
				? (string) $record['created_at']
				: gmdate( 'Y-m-d H:i:s' ),
			'sent_at'          => isset( $record['sent_at'] ) && '' !== (string) $record['sent_at'] ? (string) $record['sent_at'] : null,
		];

		$requires_claim = in_array( $payload['status'], self::BLOCKING_STATUSES, true ) || null !== $payload['message_id'];
		if ( $requires_claim ) {
			$token ??= self::new_dispatch_token();
			if ( ! $this->claims->reserve( $order_id, $tracking_number, $token, $state ) ) {
				return 0;
			}
			$payload['dispatch_token'] = $token;
		}

		if ( null === $existing ) {
			$insert_formats = [ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' ];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to plugin's custom table.
			$inserted = $this->wpdb->insert( $table, $payload, $insert_formats );
			if ( 1 === $inserted && $this->wpdb->insert_id > 0 ) {
				return (int) $this->wpdb->insert_id;
			}
		} else {
			$existing_id = (int) $existing['id'];
			unset( $payload['order_id'], $payload['tracking_number'], $payload['shipment_state'] );
			$update_formats = [ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' ];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to plugin's custom table.
			$updated = $this->wpdb->update(
				$table,
				$payload,
				[
					'id'             => $existing_id,
					'status'         => $existing['status'],
					'dispatch_token' => $existing['dispatch_token'] ?? null,
					'message_id'     => $existing['message_id'] ?? null,
				],
				$update_formats,
				[ '%d', '%s', '%s', '%s' ]
			);
			if ( 1 === $updated || ( ! $requires_claim && 0 === $updated ) ) {
				return $existing_id;
			}
		}

		if ( $requires_claim ) {
			$this->release_unwritten_attempt( $order_id, $tracking_number, $state, $token );
		}

		return 0;
	}

	/**
	 * Read the history record for a candidate parcel.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @param string $state           Rule state or empty legacy state.
	 * @return array<string, mixed>|null Existing history, if any.
	 */
	private function read_attempt( int $order_id, string $tracking_number, string $state ): ?array {
		$sql = $this->wpdb->prepare(
			'SELECT id, status, message_id, dispatch_token FROM %i WHERE order_id = %d AND tracking_number = %s AND shipment_state = %s LIMIT 1',
			$this->get_table_name(),
			$order_id,
			$tracking_number,
			$state
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read the latest history before reusing a row.
		return $this->wpdb->get_row( $sql, ARRAY_A );
	}

	/**
	 * Release this attempt if a fresh read proves its queued history was not written.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $tracking_number Tracking number or empty fallback.
	 * @param string $state           Rule state or empty legacy state.
	 * @param string $token           Token acquired for the failed write.
	 */
	private function release_unwritten_attempt( int $order_id, string $tracking_number, string $state, string $token ): void {
		$history = $this->read_attempt( $order_id, $tracking_number, $state );
		if ( '' === $this->wpdb->last_error && ! hash_equals( $token, (string) ( $history['dispatch_token'] ?? '' ) ) ) {
			$this->claims->release( $order_id, $token );
		}
	}

	/**
	 * Record a retry due time while retaining the reservation after a confirmed rejection.
	 *
	 * @param int    $log_id   Reserved history row ID.
	 * @param string $token    Dispatch token.
	 * @param int    $attempts Number of the completed gateway attempt.
	 * @param int    $retry_at Due time as a Unix timestamp.
	 */
	public function schedule_dispatch_retry( int $log_id, string $token, int $attempts, int $retry_at ): bool {
		if ( $attempts < 1 || $attempts >= self::MAX_DISPATCH_ATTEMPTS || $retry_at <= 0 ) {
			return false;
		}

		return $this->update_owned_dispatch(
			$log_id,
			$token,
			$attempts,
			[ 'retry_at' => gmdate( 'Y-m-d H:i:s', $retry_at ) ],
			[ '%s' ]
		);
	}

	/**
	 * Fetch bounded due retry candidates; a worker still has to claim each candidate.
	 *
	 * @param int $now   Current Unix timestamp.
	 * @param int $limit Maximum rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_due_dispatch_retries( int $now, int $limit = 50 ): array {
		if ( ! $this->is_storage_ready() ) {
			return [];
		}

		$sql = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE status = %s AND message_id IS NULL AND dispatch_token IS NOT NULL
				AND retry_at <= %s AND attempts < %d ORDER BY retry_at ASC, id ASC LIMIT %d',
			$this->get_table_name(),
			'queued',
			gmdate( 'Y-m-d H:i:s', $now ),
			self::MAX_DISPATCH_ATTEMPTS,
			max( 1, min( 200, $limit ) )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Uncached read of due plugin work.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Atomically consume the due retry and increment the durable attempt count before dispatch.
	 *
	 * A crash after this point leaves the reservation in place with no scheduled replay.
	 *
	 * @param int    $log_id   Reserved history row ID.
	 * @param string $token    Dispatch token.
	 * @param int    $attempts Previous persisted attempt count.
	 * @param int    $now      Current Unix timestamp.
	 */
	public function acquire_dispatch_retry( int $log_id, string $token, int $attempts, int $now ): bool {
		if ( $attempts < 1 || $attempts >= self::MAX_DISPATCH_ATTEMPTS || ! $this->is_storage_ready() || ! $this->is_valid_dispatch_token( $token ) ) {
			return false;
		}

		$sql = $this->wpdb->prepare(
			'UPDATE %i SET attempts = attempts + 1, retry_at = NULL WHERE id = %d AND dispatch_token = %s
				AND attempts = %d AND status = %s AND message_id IS NULL AND retry_at <= %s',
			$this->get_table_name(),
			$log_id,
			$token,
			$attempts,
			'queued',
			gmdate( 'Y-m-d H:i:s', $now )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Atomically acquire a retry to make exactly one worker eligible to send.
		return 1 === $this->wpdb->query( $sql );
	}

	/**
	 * Record the result of an owned dispatch while keeping its durable reservation.
	 *
	 * @param int                  $log_id   Reserved history row ID.
	 * @param string               $token    Dispatch token.
	 * @param int                  $attempts Current persisted attempt count.
	 * @param array<string, mixed> $fields   Final status and associated log fields.
	 */
	public function complete_dispatch( int $log_id, string $token, int $attempts, array $fields ): bool {
		$status = $fields['status'] ?? '';
		if ( ! in_array( $status, [ ...self::POLLABLE_STATUSES, 'delivered', 'failed', 'dispatch_unknown' ], true ) ) {
			return false;
		}
		if ( in_array( $status, self::POLLABLE_STATUSES, true ) && '' === (string) ( $fields['message_id'] ?? '' ) ) {
			return false;
		}

		[ $data, $formats ] = $this->get_update_data(
			array_intersect_key( $fields, array_flip( [ 'status', 'message_id', 'error_code', 'error_message', 'sent_at' ] ) )
		);
		return $this->update_owned_dispatch( $log_id, $token, $attempts, $data, $formats );
	}

	/**
	 * Commit a change only while its dispatch token and current attempt still own the row.
	 *
	 * @param int                  $log_id   Reserved history row ID.
	 * @param string               $token    Dispatch token.
	 * @param int                  $attempts Current persisted attempt count.
	 * @param array<string, mixed> $data     Validated column values.
	 * @param string[]             $formats  Value formats.
	 */
	private function update_owned_dispatch( int $log_id, string $token, int $attempts, array $data, array $formats ): bool {
		if ( ! $this->is_storage_ready() || ! $this->is_valid_dispatch_token( $token ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scope a write to the current reservation and attempt.
		return 1 === $this->wpdb->update(
			$this->get_table_name(),
			$data,
			[
				'id'             => $log_id,
				'dispatch_token' => $token,
				'attempts'       => $attempts,
				'status'         => 'queued',
				'message_id'     => null,
				'retry_at'       => null,
			],
			$formats,
			[ '%d', '%s', '%d', '%s', '%s', '%s' ]
		);
	}

	/**
	 * Release a queued attempt after the gateway definitively rejected it.
	 *
	 * The history update happens first. If either database write is uncertain,
	 * the retained reservation prevents a subsequent worker from sending.
	 *
	 * @param int         $log_id         Log row ID returned by reserve_dispatch().
	 * @param string      $dispatch_token Token retained by the dispatching worker.
	 * @param int|null    $attempts       Expected attempt number when supplied by the worker.
	 * @param string|null $error_code     Safe rejection code to persist.
	 * @return bool Whether the reservation was released.
	 */
	public function release_rejected_dispatch( int $log_id, string $dispatch_token, ?int $attempts = null, ?string $error_code = null ): bool {
		if ( ! $this->is_valid_dispatch_token( $dispatch_token ) ) {
			return false;
		}

		$table = $this->get_table_name();
		$sql   = $this->wpdb->prepare(
			'SELECT order_id, attempts FROM %i WHERE id = %d AND dispatch_token = %s AND status = %s AND message_id IS NULL AND retry_at IS NULL',
			$table,
			$log_id,
			$dispatch_token,
			'queued'
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Query scoped to the current reservation.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		if ( null === $row || '' !== $this->wpdb->last_error ) {
			return false;
		}
		$updated = $this->update_owned_dispatch(
			$log_id,
			$dispatch_token,
			$attempts ?? (int) $row['attempts'],
			[
				'status'     => 'failed',
				'error_code' => $error_code,
			],
			[ '%s', '%s' ]
		);

		return $updated && $this->claims->release( (int) $row['order_id'], $dispatch_token );
	}

	/**
	 * Determine whether a dispatch token has the expected opaque format.
	 *
	 * @param string $token Dispatch reservation token.
	 * @return bool Whether the token is valid.
	 */
	private function is_valid_dispatch_token( string $token ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{32}\z/', $token );
	}

	/**
	 * Update delivery status or metadata fields for an existing log entry.
	 *
	 * @param int                  $id     Log row primary key.
	 * @param array<string, mixed> $fields Whitelisted fields to update.
	 * @param string|null          $expected_status Update only while the row still has this status.
	 */
	public function update_delivery_status( int $id, array $fields, ?string $expected_status = null ): void {
		if ( $id <= 0 ) {
			return;
		}

		[ $data, $formats ] = $this->get_update_data( $fields );
		if ( [] === $data ) {
			return;
		}

		$where        = [ 'id' => $id ];
		$where_format = [ '%d' ];
		if ( null !== $expected_status ) {
			$where['status'] = $expected_status;
			$where_format[]  = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write.
		$this->wpdb->update( $this->get_table_name(), $data, $where, $formats, $where_format );
	}

	/**
	 * Prepare allowed update values and their corresponding database formats.
	 *
	 * @param array<string, mixed> $fields Requested log fields.
	 * @return array{array<string, mixed>, list<string>}
	 */
	private function get_update_data( array $fields ): array {
		$data    = [];
		$formats = [];

		foreach ( self::ALLOWED_UPDATE_FORMATS as $column => $format ) {
			if ( ! array_key_exists( $column, $fields ) ) {
				continue;
			}

			$value = $fields[ $column ];
			if ( 'attempts' === $column ) {
				$data[ $column ] = max( 0, (int) $value );
			} elseif ( 'error_message' === $column ) {
				$data[ $column ] = $this->truncate_nullable_string( $value, 255 );
			} elseif ( null === $value ) {
				$data[ $column ] = null;
			} else {
				$data[ $column ] = (string) $value;
			}

			$formats[] = $format;
		}

		return [ $data, $formats ];
	}

	/**
	 * Fetch non-terminal log entries with gateway message IDs for status polling.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_pending_status_checks( int $limit = 50 ): array {
		$table = $this->get_table_name();
		$limit = max( 1, $limit );

		$sql = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE status IN (%s, %s, %s) AND message_id IS NOT NULL AND message_id != %s ORDER BY status_checked_at ASC, id ASC LIMIT %d',
			$table,
			self::POLLABLE_STATUSES[0],
			self::POLLABLE_STATUSES[1],
			self::POLLABLE_STATUSES[2],
			'',
			$limit
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Query prepared directly above; custom table uncached by design.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Record a poll and optional outcome if the matching message is still in its previous state.
	 *
	 * @param int                  $id         History row ID.
	 * @param string               $message_id Gateway message ID observed by the poller.
	 * @param string               $previous   Previously observed history status.
	 * @param array<string, mixed> $fields     Delivery state and sanitized error fields when known.
	 */
	public function update_polled_status( int $id, string $message_id, string $previous, array $fields ): bool {
		if ( $id <= 0 || '' === $message_id || ! in_array( $previous, self::POLLABLE_STATUSES, true ) ) {
			return false;
		}

		[ $data, $formats ]        = $this->get_update_data(
			array_intersect_key( $fields, array_flip( [ 'status', 'error_code', 'error_message' ] ) )
		);
		$data['status_checked_at'] = gmdate( 'Y-m-d H:i:s' );
		$formats[]                 = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A concurrent poll cannot overwrite an already advanced outcome.
		return 1 === $this->wpdb->update(
			$this->get_table_name(),
			$data,
			[
				'id'         => $id,
				'message_id' => $message_id,
				'status'     => $previous,
			],
			$formats,
			[ '%d', '%s', '%s' ]
		);
	}

	/**
	 * Query paginated log history ordered newest-first.
	 *
	 * Supported filters: `order_id` (exact match), `status` (a key of HISTORY_STATUS_FILTERS) and `kind`
	 * (`pickup`, `notice` or `notice:<status key>`). Unknown values are ignored.
	 *
	 * @param int                  $page     1-based page number.
	 * @param int                  $per_page Rows per page (clamped between 1 and 200).
	 * @param array<string, mixed> $filters  Optional history filters.
	 * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
	 */
	public function query_history( int $page, int $per_page, array $filters = [] ): array {
		$table    = $this->get_table_name();
		$page     = max( 1, $page );
		$per_page = max( 1, min( 200, $per_page ) );
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) );
		$where    = $this->history_conditions( $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The condition text holds only fixed literals and placeholders; every value is passed as an argument.
		$count_sql = $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s' . $where['sql'], $table, $cutoff, ...$where['args'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- history_conditions() adds only fixed SQL and placeholders; prepare() binds all values.
		$total = (int) $this->wpdb->get_var( $count_sql );
		$page  = min( $page, max( 1, (int) ceil( $total / $per_page ) ) );

		$items_sql = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE created_at >= %s' . $where['sql'] . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
			$table,
			$cutoff,
			...$where['args'],
			...[ $per_page, ( $page - 1 ) * $per_page ]
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- history_conditions() adds only fixed SQL and placeholders; prepare() binds all values.
		$items = $this->wpdb->get_results( $items_sql, ARRAY_A );

		return [
			'items'    => is_array( $items ) ? $items : [],
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		];
	}

	/**
	 * Translate history filters into extra WHERE conditions and their arguments.
	 *
	 * @param array<string, mixed> $filters Raw filters; unknown or malformed values are ignored.
	 * @return array{sql: string, args: list<int|string>}
	 */
	private function history_conditions( array $filters ): array {
		$sql  = '';
		$args = [];

		$since = isset( $filters['since'] ) && is_numeric( $filters['since'] ) ? (int) $filters['since'] : 0;
		if ( $since > 0 ) {
			$sql   .= ' AND created_at >= %s';
			$args[] = gmdate( 'Y-m-d H:i:s', $since );
		}

		$order_id = isset( $filters['order_id'] ) && is_numeric( $filters['order_id'] ) ? (int) $filters['order_id'] : 0;
		if ( $order_id > 0 ) {
			$sql   .= ' AND order_id = %d';
			$args[] = $order_id;
		}

		$status = is_string( $filters['status'] ?? null ) ? $filters['status'] : '';
		if ( isset( self::HISTORY_STATUS_FILTERS[ $status ] ) ) {
			$statuses = self::HISTORY_STATUS_FILTERS[ $status ];
			$sql     .= ' AND status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			array_push( $args, ...$statuses );
		}

		$kind   = is_string( $filters['kind'] ?? null ) ? $filters['kind'] : '';
		$prefix = DispatchClaims::NOTICE_PREFIX;
		if ( 'pickup' === $kind ) {
			$sql   .= ' AND shipment_state NOT LIKE %s';
			$args[] = $this->wpdb->esc_like( $prefix ) . '%';
		} elseif ( 'notice' === $kind ) {
			$sql   .= ' AND shipment_state LIKE %s';
			$args[] = $this->wpdb->esc_like( $prefix ) . '%';
		} elseif ( str_starts_with( $kind, $prefix ) && 1 === preg_match( '/\A[a-z0-9_-]{1,40}\z/', substr( $kind, strlen( $prefix ) ) ) ) {
			$sql   .= ' AND shipment_state = %s';
			$args[] = $kind;
		}

		return [
			'sql'  => $sql,
			'args' => $args,
		];
	}

	/**
	 * Count recent gateway acceptances and terminal results for the dashboard.
	 *
	 * @return array{sent: int, delivered: int, failed: int, dry_run: int}
	 */
	public function history_status_counts(): array {
		$sql = $this->wpdb->prepare(
			'SELECT SUM(CASE WHEN sent_at IS NOT NULL OR status IN (%s, %s) THEN 1 ELSE 0 END) AS sent,
			        SUM(status = %s) AS delivered, SUM(status = %s) AS failed, SUM(status = %s) AS dry_run
			 FROM %i WHERE created_at >= %s',
			'sent',
			'delivered',
			'delivered',
			'failed',
			'dry_run',
			$this->get_table_name(),
			gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read aggregated data from the plugin history table.
		$counts = $this->wpdb->get_row( $sql, ARRAY_A );
		return [
			'sent'      => (int) ( $counts['sent'] ?? 0 ),
			'delivered' => (int) ( $counts['delivered'] ?? 0 ),
			'failed'    => (int) ( $counts['failed'] ?? 0 ),
			'dry_run'   => (int) ( $counts['dry_run'] ?? 0 ),
		];
	}

	/**
	 * Summarize history since a moment for the dashboard: totals, a daily series, message kinds and skip reasons.
	 *
	 * Days follow the site time zone through the given UTC offset.
	 *
	 * @param int $since  First moment, as a Unix timestamp.
	 * @param int $offset Site time zone offset from UTC in seconds.
	 * @return array{totals: array{accepted: int, delivered: int, awaiting: int, failed: int, skipped: int, test: int, segments: int, test_segments: int}, days: array<string, array{delivered: int, awaiting: int, failed: int, skipped: int, test: int}>, kinds: array<string, int>, reasons: array<string, int>}
	 */
	public function dashboard_stats( int $since, int $offset ): array {
		$totals = [
			'accepted'      => 0,
			'delivered'     => 0,
			'awaiting'      => 0,
			'failed'        => 0,
			'skipped'       => 0,
			'test'          => 0,
			'segments'      => 0,
			'test_segments' => 0,
		];
		$stats  = [
			'totals'  => $totals,
			'days'    => [],
			'kinds'   => [],
			'reasons' => [],
		];
		if ( ! $this->is_storage_ready() ) {
			return $stats;
		}
		$sql = $this->wpdb->prepare(
			'SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS day, status, shipment_state, COALESCE(error_code, %s) AS reason,
			        (message_id IS NOT NULL) AS accepted, COUNT(*) AS sms, COALESCE(SUM(message_segments), 0) AS segments
			 FROM %i WHERE created_at >= %s
			 GROUP BY day, status, shipment_state, reason, accepted',
			$offset,
			'',
			$this->get_table_name(),
			gmdate( 'Y-m-d H:i:s', $since )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read aggregated data from the plugin history table.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$group = self::DASHBOARD_GROUPS[ (string) ( $row['status'] ?? '' ) ] ?? null;
			if ( null === $group ) {
				continue;
			}
			$count                            = (int) ( $row['sms'] ?? 0 );
			$segments                         = (int) ( $row['segments'] ?? 0 );
			$day                              = (string) ( $row['day'] ?? '' );
			$stats['days'][ $day ]          ??= [
				'delivered' => 0,
				'awaiting'  => 0,
				'failed'    => 0,
				'skipped'   => 0,
				'test'      => 0,
			];
			$stats['days'][ $day ][ $group ] += $count;
			$stats['totals'][ $group ]       += $count;
			if ( 'test' !== $group && ! empty( $row['accepted'] ) ) {
				$stats['totals']['accepted'] += $count;
				$stats['totals']['segments'] += $segments;
			}
			if ( 'test' === $group ) {
				$stats['totals']['test_segments'] += $segments;
			}
			if ( 'skipped' === $group ) {
				$reason                      = (string) $row['reason'];
				$stats['reasons'][ $reason ] = ( $stats['reasons'][ $reason ] ?? 0 ) + $count;
			} elseif ( 'test' !== $group ) {
				$kind                    = (string) ( $row['shipment_state'] ?? '' );
				$stats['kinds'][ $kind ] = ( $stats['kinds'][ $kind ] ?? 0 ) + $count;
			}
		}
		ksort( $stats['days'] );
		arsort( $stats['kinds'] );
		arsort( $stats['reasons'] );
		return $stats;
	}

	/**
	 * Summarize Dry-Run rows by day and message kind for the Shadow report.
	 *
	 * Days follow the UTC `created_at` value, which approximates the site time zone.
	 *
	 * @param int|null $since UTC start timestamp, or null for the previous seven days.
	 * @return list<array{day: string, shipment_state: string, anchor_mode: string, count: int, segments: int}>
	 */
	public function shadow_report( ?int $since = null ): array {
		$sql = $this->wpdb->prepare(
			'SELECT DATE(created_at) AS day, shipment_state, anchor_mode, COUNT(*) AS sms, COALESCE(SUM(message_segments), 0) AS segments
			 FROM %i WHERE status = %s AND created_at >= %s
			 GROUP BY DATE(created_at), shipment_state, anchor_mode
			 ORDER BY day DESC, shipment_state ASC, anchor_mode ASC',
			$this->get_table_name(),
			'dry_run',
			gmdate( 'Y-m-d H:i:s', $since ?? time() - ( 7 * DAY_IN_SECONDS ) )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read aggregated data from the plugin history table.
		$rows   = $this->wpdb->get_results( $sql, ARRAY_A );
		$report = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$report[] = [
				'day'            => (string) ( $row['day'] ?? '' ),
				'shipment_state' => (string) ( $row['shipment_state'] ?? '' ),
				'anchor_mode'    => (string) ( $row['anchor_mode'] ?? '' ),
				'count'          => (int) ( $row['sms'] ?? 0 ),
				'segments'       => (int) ( $row['segments'] ?? 0 ),
			];
		}
		return $report;
	}

	/**
	 * Delete only simulation history rows.
	 *
	 * @return int|null Number of deleted rows, or null on database failure.
	 */
	public function clear_test_history(): ?int {
		if ( ! $this->is_storage_ready() ) {
			return null;
		}

		$sql = $this->wpdb->prepare( 'DELETE FROM %i WHERE status = %s', $this->get_table_name(), 'dry_run' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Query prepared directly above; custom table uncached by design.
		$deleted = $this->wpdb->query( $sql );

		return is_int( $deleted ) ? $deleted : null;
	}

	/**
	 * Delete log entries older than the specified retention window in UTC days.
	 *
	 * @param int $days Retention window in days (minimum 1).
	 * @return int Number of deleted rows.
	 */
	public function purge_older_than_days( int $days = 90 ): int {
		if ( ! $this->is_storage_ready() || ! $this->claims->is_available() ) {
			return 0;
		}

		$days   = max( 1, $days );
		$table  = $this->get_table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$sql = $this->wpdb->prepare(
			'DELETE FROM %i WHERE created_at < %s',
			$table,
			$cutoff
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Query prepared directly above; custom table uncached by design.
		$deleted = $this->wpdb->query( $sql );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Normalize and truncate nullable string values cleanly for VARCHAR columns.
	 *
	 * @param mixed $value      Input value.
	 * @param int   $max_length Maximum byte/character length.
	 * @return string|null
	 */
	private function truncate_nullable_string( mixed $value, int $max_length ): ?string {
		if ( null === $value ) {
			return null;
		}

		$str = (string) $value;
		if ( '' === $str ) {
			return null;
		}

		return mb_substr( $str, 0, $max_length, 'UTF-8' );
	}
}
