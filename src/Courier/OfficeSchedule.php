<?php
/**
 * Opening days of a courier office or locker.
 *
 * @package Ewa\SmsPlusReminder\Courier
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier;

use DateTimeImmutable;

/** Immutable record of when a courier pickup point is open. */
final class OfficeSchedule {

	/**
	 * Create the schedule.
	 *
	 * @param bool                $is_locker Whether the point is an automatic locker that is always open.
	 * @param array<int, bool>    $weekdays  ISO weekday (1 = Monday to 7 = Sunday) => open. Empty means unknown.
	 * @param array<string, bool> $dates     Date ('Y-m-d') => open. These override the weekdays.
	 */
	public function __construct(
		public readonly bool $is_locker = false,
		public readonly array $weekdays = [],
		public readonly array $dates = []
	) {}

	/**
	 * Tell whether the point is open on a day, in the day's own time zone.
	 *
	 * @param DateTimeImmutable $day Day to check.
	 * @return bool|null Null when the courier data does not cover the day.
	 */
	public function is_open( DateTimeImmutable $day ): ?bool {
		$date = $day->format( 'Y-m-d' );
		if ( isset( $this->dates[ $date ] ) ) {
			return $this->dates[ $date ];
		}
		$weekday = (int) $day->format( 'N' );
		return $this->weekdays[ $weekday ] ?? null;
	}

	/**
	 * Export plain data for a transient.
	 *
	 * @return array{is_locker: bool, weekdays: array<int, bool>, dates: array<string, bool>}
	 */
	public function to_array(): array {
		return [
			'is_locker' => $this->is_locker,
			'weekdays'  => $this->weekdays,
			'dates'     => $this->dates,
		];
	}

	/**
	 * Rebuild a schedule from cached data, ignoring malformed entries.
	 *
	 * @param mixed $data Value produced by to_array().
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$weekdays = [];
		foreach ( is_array( $data['weekdays'] ?? null ) ? $data['weekdays'] : [] as $weekday => $open ) {
			if ( is_int( $weekday ) && $weekday >= 1 && $weekday <= 7 && is_bool( $open ) ) {
				$weekdays[ $weekday ] = $open;
			}
		}
		$dates = [];
		foreach ( is_array( $data['dates'] ?? null ) ? $data['dates'] : [] as $date => $open ) {
			if ( is_string( $date ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $date ) && is_bool( $open ) ) {
				$dates[ $date ] = $open;
			}
		}
		return new self( true === ( $data['is_locker'] ?? false ), $weekdays, $dates );
	}
}
