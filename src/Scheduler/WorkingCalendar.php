<?php
/**
 * Decide which days count towards a Pickup Reminder.
 *
 * @package Ewa\SmsPlusReminder\Scheduler
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use DateTimeImmutable;
use Ewa\SmsPlusReminder\Courier\CourierTrackingResult;
use Ewa\SmsPlusReminder\Courier\OfficeSchedule;

/** Applies the owner's non-working-day settings, courier opening days and Bulgarian holidays. */
final class WorkingCalendar {

	/** Upper bound for the day-counting loop. */
	private const MAX_DAYS = 400;

	/**
	 * Create the calendar.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 * @param BulgarianHolidays    $holidays Official holiday calendar.
	 */
	public function __construct(
		private readonly array $settings,
		private readonly BulgarianHolidays $holidays = new BulgarianHolidays()
	) {}

	/** Whether the owner switched non-working-day handling on. */
	public function is_enabled(): bool {
		return ! empty( $this->settings['skip_closed_days'] );
	}

	/**
	 * Tell whether a customer can collect a parcel on a day.
	 *
	 * @param DateTimeImmutable          $day      Day to check, evaluated in the site time zone.
	 * @param CourierTrackingResult|null $tracking Courier result, if any.
	 * @param OfficeSchedule|null        $schedule Courier opening days, if known.
	 */
	public function is_pickup_day( DateTimeImmutable $day, ?CourierTrackingResult $tracking, ?OfficeSchedule $schedule ): bool {
		if ( ! $this->is_enabled() || self::is_locker( $tracking, $schedule ) ) {
			return true;
		}

		$day = $day->setTimezone( wp_timezone() );
		if ( $this->holidays->is_holiday( $day ) || in_array( $day->format( 'Y-m-d' ), (array) ( $this->settings['extra_closed_dates'] ?? [] ), true ) ) {
			return false;
		}
		$open = $schedule?->is_open( $day );
		if ( null !== $open ) {
			return $open;
		}
		return in_array( (int) $day->format( 'N' ), (array) ( $this->settings['working_days'] ?? [] ), true );
	}

	/**
	 * Tell whether the courier's opening days decide a day, rather than the local settings.
	 *
	 * @param DateTimeImmutable          $day      Day to check.
	 * @param CourierTrackingResult|null $tracking Courier result, if any.
	 * @param OfficeSchedule|null        $schedule Courier opening days, if known.
	 */
	public function uses_courier_hours( DateTimeImmutable $day, ?CourierTrackingResult $tracking, ?OfficeSchedule $schedule ): bool {
		return $this->is_enabled() && ! self::is_locker( $tracking, $schedule ) && null !== $schedule?->is_open( $day->setTimezone( wp_timezone() ) );
	}

	/**
	 * Count the pickup days after the start day, up to and including the end day.
	 *
	 * The start day itself never counts; the end day does.
	 *
	 * @param DateTimeImmutable          $from     Arrival or previous reminder time.
	 * @param DateTimeImmutable          $to       Time of evaluation.
	 * @param CourierTrackingResult|null $tracking Courier result, if any.
	 * @param OfficeSchedule|null        $schedule Courier opening days, if known.
	 */
	public function count_pickup_days( DateTimeImmutable $from, DateTimeImmutable $to, ?CourierTrackingResult $tracking, ?OfficeSchedule $schedule ): int {
		$timezone = wp_timezone();
		$first    = $from->setTimezone( $timezone );
		$last     = $to->setTimezone( $timezone );
		$cursor   = new DateTimeImmutable( $first->format( 'Y-m-d' ) . ' 12:00:00', $timezone );
		$end      = $last->format( 'Y-m-d' );
		$count    = 0;
		for ( $step = 0; $step < self::MAX_DAYS; $step++ ) {
			$cursor = $cursor->modify( '+1 day' );
			if ( $cursor->format( 'Y-m-d' ) > $end ) {
				break;
			}
			if ( $this->is_pickup_day( $cursor, $tracking, $schedule ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Tell whether the parcel waits in an always-open locker.
	 *
	 * @param CourierTrackingResult|null $tracking Courier result, if any.
	 * @param OfficeSchedule|null        $schedule Courier opening days, if known.
	 */
	public static function is_locker( ?CourierTrackingResult $tracking, ?OfficeSchedule $schedule ): bool {
		return 'locker' === $tracking?->pickup_point_type || true === $schedule?->is_locker;
	}
}
