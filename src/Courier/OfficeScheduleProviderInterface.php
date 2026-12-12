<?php
/**
 * Optional contract for couriers that report office opening days.
 *
 * @package Ewa\SmsPlusReminder\Courier
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier;

/** Reads when a courier office or locker is open, without altering anything. */
interface OfficeScheduleProviderInterface {

	/**
	 * Look up the opening days of a pickup point.
	 *
	 * @param string $pickup_point_id Identifier reported in the tracking result.
	 * @return OfficeSchedule|null Null when the courier has no usable data.
	 */
	public function office_schedule( string $pickup_point_id ): ?OfficeSchedule;
}
