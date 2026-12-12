<?php
/**
 * Compute eligible parcel waiting time.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Scheduler;

use DateTimeImmutable;

/** Counts local days from an anchor that the processor has already verified. */
final class AgingCalculator {

	/**
	 * Return the elapsed days once the threshold is met.
	 *
	 * A day ends at the anchor's wall time on a subsequent day in the WordPress
	 * timezone. A daylight-saving transition can make the elapsed interval
	 * shorter or longer than 24 hours.
	 *
	 * @param DateTimeImmutable $anchor    Start of the waiting period.
	 * @param int               $threshold Minimum number of days, at least one.
	 * @param DateTimeImmutable $now       Time of evaluation.
	 * @return int|null Elapsed days, or null before the threshold.
	 */
	public function calculateDaysWaiting( DateTimeImmutable $anchor, int $threshold, DateTimeImmutable $now ): ?int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Task 10 public interface.
		if ( $anchor > $now ) {
			return null;
		}

		$timezone = wp_timezone();
		$anchor   = $anchor->setTimezone( $timezone );
		$now      = $now->setTimezone( $timezone );
		$days     = (int) $anchor->setTime( 0, 0 )->diff( $now->setTime( 0, 0 ) )->days;
		if ( $days > 0 && $anchor->modify( "+{$days} days" ) > $now ) {
			--$days;
		}

		return $days < max( 1, $threshold ) ? null : $days;
	}
}
