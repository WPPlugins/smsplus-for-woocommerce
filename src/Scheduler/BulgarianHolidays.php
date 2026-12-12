<?php
/**
 * Bulgarian official non-working days.
 *
 * @package Ewa\SmsPlusReminder\Scheduler
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use DateTimeImmutable;
use DateTimeZone;

/** Computes public holidays, Orthodox Easter and the Labour Code transfer days for any year. */
final class BulgarianHolidays {

	/** Fixed holidays as month-day pairs. */
	private const FIXED = [ '01-01', '03-03', '05-01', '05-06', '05-24', '09-06', '09-22', '12-24', '12-25', '12-26' ];

	/**
	 * Rest days by year, as 'Y-m-d' keys.
	 *
	 * @var array<int, array<string, true>>
	 */
	private array $years = [];

	/**
	 * Tell whether a calendar day is a holiday or a rest day moved by law.
	 *
	 * @param DateTimeImmutable $day Day to check; its own calendar date is used.
	 */
	public function is_holiday( DateTimeImmutable $day ): bool {
		return isset( $this->rest_days( (int) $day->format( 'Y' ) )[ $day->format( 'Y-m-d' ) ] );
	}

	/**
	 * Return the Orthodox Easter Sunday of a year in the Gregorian calendar.
	 *
	 * @param int $year Gregorian year.
	 */
	public static function orthodox_easter( int $year ): DateTimeImmutable {
		$a     = $year % 4;
		$b     = $year % 7;
		$c     = $year % 19;
		$d     = ( 19 * $c + 15 ) % 30;
		$e     = ( 2 * $a + 4 * $b - $d + 34 ) % 7;
		$month = intdiv( $d + $e + 114, 31 );
		$day   = ( ( $d + $e + 114 ) % 31 ) + 1;
		$shift = intdiv( $year, 100 ) - intdiv( $year, 400 ) - 2;
		return ( new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $day ), new DateTimeZone( 'UTC' ) ) )->modify( "+{$shift} days" );
	}

	/**
	 * Build the rest days of a year.
	 *
	 * @param int $year Gregorian year.
	 * @return array<string, true>
	 */
	private function rest_days( int $year ): array {
		if ( isset( $this->years[ $year ] ) ) {
			return $this->years[ $year ];
		}

		$utc   = new DateTimeZone( 'UTC' );
		$rest  = [];
		$fixed = [];
		foreach ( self::FIXED as $month_day ) {
			$fixed[] = new DateTimeImmutable( $year . '-' . $month_day, $utc );
		}
		$easter = self::orthodox_easter( $year );
		foreach ( [ '-2 days', '-1 day', '+0 days', '+1 day' ] as $offset ) {
			$rest[ $easter->modify( $offset )->format( 'Y-m-d' ) ] = true;
		}
		foreach ( $fixed as $date ) {
			$rest[ $date->format( 'Y-m-d' ) ] = true;
		}

		// Labour Code art. 154(2): a holiday on a weekend moves to the next free working day.
		foreach ( $fixed as $date ) {
			if ( (int) $date->format( 'N' ) < 6 ) {
				continue;
			}
			$moved = $date->modify( '+1 day' );
			while ( (int) $moved->format( 'N' ) >= 6 || isset( $rest[ $moved->format( 'Y-m-d' ) ] ) ) {
				$moved = $moved->modify( '+1 day' );
			}
			$rest[ $moved->format( 'Y-m-d' ) ] = true;
		}

		$this->years[ $year ] = $rest;
		return $rest;
	}
}
