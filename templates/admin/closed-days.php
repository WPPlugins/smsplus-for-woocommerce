<?php
/**
 * Working days used for pickup reminders.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<div class="ewa-smsplus-setting">
	<label class="ewa-smsplus-switch">
		<input type="hidden" name="<?php echo esc_attr( $form . '[skip_closed_days]' ); ?>" value="0">
		<input type="checkbox" role="switch" id="ewa_smsplus_skip_closed_days" name="<?php echo esc_attr( $form . '[skip_closed_days]' ); ?>" value="1" data-ewa-skip-toggle aria-controls="ewa_smsplus_closed_days_panel" <?php checked( $pickup['skip_closed'] ); ?>>
		<span class="screen-reader-text"><?php esc_html_e( 'Skip non-working days', 'smsplus-for-woocommerce' ); ?></span>
	</label>
	<div class="ewa-smsplus-setting-text">
		<strong class="ewa-smsplus-label"><?php esc_html_e( 'Skip non-working days', 'smsplus-for-woocommerce' ); ?></strong>
		<span class="ewa-smsplus-optional"><?php esc_html_e( 'optional', 'smsplus-for-woocommerce' ); ?></span>
		<p class="description"><?php esc_html_e( 'Parcels in an office: weekends, public holidays and days the office is closed are not counted and no reminder is sent on them. Parcels in a locker can be collected any day.', 'smsplus-for-woocommerce' ); ?></p>
		<div class="ewa-smsplus-subpanel" id="ewa_smsplus_closed_days_panel" data-ewa-skip-panel>
			<strong class="ewa-smsplus-label"><?php esc_html_e( 'Working days', 'smsplus-for-woocommerce' ); ?></strong>
			<p class="description"><?php esc_html_e( 'Used when the courier does not report the office hours.', 'smsplus-for-woocommerce' ); ?></p>
			<div class="ewa-smsplus-inline ewa-smsplus-weekdays">
				<?php foreach ( $pickup['weekdays'] as $ewa_smsplus_weekday => $ewa_smsplus_weekday_label ) : ?>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $form . '[working_days][]' ); ?>" value="<?php echo esc_attr( (string) $ewa_smsplus_weekday ); ?>" <?php checked( in_array( $ewa_smsplus_weekday, $pickup['working_days'], true ) ); ?>>
						<?php echo esc_html( (string) $ewa_smsplus_weekday_label ); ?>
					</label>
				<?php endforeach; ?>
			</div>
			<label class="ewa-smsplus-label ewa-smsplus-subpanel-label" for="ewa_smsplus_extra_closed_dates"><?php esc_html_e( 'Extra closed dates', 'smsplus-for-woocommerce' ); ?></label>
			<p class="description"><?php esc_html_e( 'One date per line, for example 31.12.2026. Official Bulgarian holidays, including Easter and the days moved by law, are already included.', 'smsplus-for-woocommerce' ); ?></p>
			<textarea id="ewa_smsplus_extra_closed_dates" name="<?php echo esc_attr( $form . '[extra_closed_dates]' ); ?>" rows="3" class="large-text"><?php echo esc_textarea( $pickup['closed_dates'] ); ?></textarea>
		</div>
	</div>
</div>
