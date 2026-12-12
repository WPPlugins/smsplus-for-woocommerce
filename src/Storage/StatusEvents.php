<?php
/**
 * Times at which orders entered their WooCommerce statuses, kept outside the orders.
 *
 * @package Ewa\SmsPlusReminder\Storage
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Storage;

/**
 * One row per order and status. The plugin never writes order data to record these times.
 *
 * A row written by a real status change is a transition. A row written the first time the plugin
 * sees an order already in a status is only an observation and never triggers a notification.
 */
final class StatusEvents {

	/**
	 * Unprefixed table name.
	 */
	public const TABLE_SUFFIX = 'ewa_smsplus_status_events';

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/** Create the table. */
	public function create_table(): void {
		$table           = $this->get_table_name();
		$charset_collate = $this->wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				order_id bigint(20) unsigned NOT NULL,
				status varchar(40) NOT NULL,
				changed_at bigint(20) unsigned NOT NULL,
				transition tinyint(1) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (order_id, status),
				KEY changed_at (changed_at)
			) {$charset_collate};"
		);
	}

	/**
	 * Store the time an order entered a status, replacing an earlier entry into the same status.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $status   Unprefixed WooCommerce status.
	 * @param int    $time     Unix timestamp.
	 * @return bool Whether the database accepted the write.
	 */
	public function record( int $order_id, string $status, int $time ): bool {
		if ( ! self::is_valid( $order_id, $status, $time ) ) {
			return false;
		}
		$sql = $this->wpdb->prepare( 'REPLACE INTO %i (order_id, status, changed_at, transition) VALUES (%d, %s, %d, 1)', $this->get_table_name(), $order_id, $status, $time );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Plugin-owned table, prepared above.
		return false !== $this->wpdb->query( $sql );
	}

	/**
	 * Return when an order entered a status. An unrecorded status counts from this first observation.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $status   Unprefixed WooCommerce status.
	 * @param int    $now      Observation timestamp.
	 * @return int|null Entry time, or null if it cannot be read or stored.
	 */
	public function entered_at( int $order_id, string $status, int $now ): ?int {
		if ( ! self::is_valid( $order_id, $status, $now ) ) {
			return null;
		}
		$time = $this->read( $order_id, $status );
		if ( null !== $time || '' !== $this->wpdb->last_error ) {
			return $time;
		}
		$sql = $this->wpdb->prepare( 'INSERT IGNORE INTO %i (order_id, status, changed_at, transition) VALUES (%d, %s, %d, 0)', $this->get_table_name(), $order_id, $status, $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Plugin-owned table, prepared above.
		if ( false === $this->wpdb->query( $sql ) ) {
			return null;
		}
		return $this->read( $order_id, $status );
	}

	/**
	 * Return status changes that still need an Order Status Notification, oldest first.
	 *
	 * A change counts only if it is a real transition at or after both $not_before and the time its
	 * notification was switched on, and the history has no notification row for it yet.
	 *
	 * @param array<int|string, int> $enabled_at Switch-on time by notification key. Numeric keys arrive as integers.
	 * @param int                    $not_before  Oldest change time to consider.
	 * @param string                 $log_table   Prefixed SMS history table.
	 * @param string                 $state_prefix History state prefix for notifications.
	 * @param int                    $limit       Maximum rows.
	 * @return list<array{order_id: int, status: string, changed_at: int}>|null Null if the query failed.
	 */
	public function due_transitions( array $enabled_at, int $not_before, string $log_table, string $state_prefix, int $limit ): ?array {
		$enabled_at = array_filter( $enabled_at, static fn ( int $time, int|string $status ): bool => $time > 0 && 1 === preg_match( '/\A[a-z0-9_-]{1,40}\z/', (string) $status ), ARRAY_FILTER_USE_BOTH );
		if ( [] === $enabled_at || $limit < 1 ) {
			return [];
		}
		$clauses = [];
		$args    = [ $this->get_table_name(), $log_table, $state_prefix, $not_before ];
		foreach ( $enabled_at as $status => $time ) {
			$clauses[] = '(e.status = %s AND e.changed_at >= %d)';
			$args[]    = (string) $status;
			$args[]    = $time;
		}
		$args[] = $limit;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The OR clause holds only fixed placeholder text; every value is passed to prepare().
		$sql = $this->wpdb->prepare(
			'SELECT e.order_id, e.status, e.changed_at FROM %i e
				LEFT JOIN %i l ON l.order_id = e.order_id AND l.tracking_number = \'\' AND l.shipment_state = CONCAT(%s, e.status)
				WHERE e.transition = 1 AND e.changed_at >= %d AND l.id IS NULL AND (' . implode( ' OR ', $clauses ) . ')
				ORDER BY e.changed_at ASC, e.order_id ASC LIMIT %d',
			...$args
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed OR clauses are concatenated; table names and values are bound by prepare() above.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $this->wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}
		return array_map(
			static fn ( array $row ): array => [
				'order_id'   => (int) $row['order_id'],
				'status'     => (string) $row['status'],
				'changed_at' => (int) $row['changed_at'],
			],
			$rows
		);
	}

	/** Return the prefixed table name. */
	public function get_table_name(): string {
		return $this->wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Read a stored entry time.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $status   Unprefixed WooCommerce status.
	 */
	private function read( int $order_id, string $status ): ?int {
		$sql = $this->wpdb->prepare( 'SELECT changed_at FROM %i WHERE order_id = %d AND status = %s', $this->get_table_name(), $order_id, $status );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Plugin-owned table, prepared above.
		$value = $this->wpdb->get_var( $sql );
		return is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;
	}

	/**
	 * Accept only a real order, a WooCommerce status key and a positive time.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $status   Unprefixed WooCommerce status.
	 * @param int    $time     Unix timestamp.
	 */
	private static function is_valid( int $order_id, string $status, int $time ): bool {
		return $order_id > 0 && $time > 0 && 1 === preg_match( '/\A[a-z0-9_-]{1,40}\z/', $status );
	}
}
