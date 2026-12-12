<?php
/**
 * Transient cache for courier office data.
 *
 * @package Ewa\SmsPlusReminder\Courier
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier;

/** Keeps office data for a day and a failed lookup for an hour, so an outage is not cached long. */
final class OfficeScheduleCache {

	/**
	 * Return cached data, or fetch and cache it.
	 *
	 * @param string   $slug         Courier slug.
	 * @param string   $key_material Public data that identifies the entry, never credentials.
	 * @param callable $fetch        Loader that returns an array, or null on failure.
	 * @phpstan-param callable(): (array<mixed>|null) $fetch
	 * @return array<mixed>|null
	 */
	public static function remember( string $slug, string $key_material, callable $fetch ): ?array {
		$key    = 'ewa_smsplus_office_' . $slug . '_' . hash( 'sha256', $key_material );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return true === ( $cached['failed'] ?? false ) || ! is_array( $cached['data'] ?? null ) ? null : $cached['data'];
		}

		$data = $fetch();
		if ( null === $data ) {
			set_transient( $key, [ 'failed' => true ], HOUR_IN_SECONDS );
			return null;
		}
		set_transient( $key, [ 'data' => $data ], DAY_IN_SECONDS );
		return $data;
	}
}
