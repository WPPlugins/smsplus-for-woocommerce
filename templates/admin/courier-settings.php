<?php
/**
 * Shared courier cards and configuration fields.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<section class="ewa-smsplus-couriers" aria-labelledby="ewa-smsplus-couriers-title">
	<h2 id="ewa-smsplus-couriers-title" class="ewa-smsplus-section-title"><?php esc_html_e( 'Courier integrations', 'smsplus-for-woocommerce' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Connect a courier so that the plugin can see by itself when a parcel waits at an office or locker. The plugin only reads shipment status and never creates shipments. If your courier is missing, use a store status in the pickup reminder.', 'smsplus-for-woocommerce' ); ?></p>
	<div class="ewa-smsplus-courier-grid">
		<?php foreach ( $courier_groups as $ewa_smsplus_group ) : ?>
			<div class="ewa-smsplus-card ewa-smsplus-courier" data-ewa-connected="<?php echo esc_attr( $ewa_smsplus_group['configured'] ? '1' : '0' ); ?>" data-ewa-courier>
				<div class="ewa-smsplus-courier-head">
					<h3><?php echo esc_html( $ewa_smsplus_group['name'] ); ?></h3>
					<label class="ewa-smsplus-switch">
						<input type="hidden" name="<?php echo esc_attr( $ewa_smsplus_group['switch_key'] ); ?>" value="0">
						<input type="checkbox" role="switch" id="<?php echo esc_attr( $ewa_smsplus_group['switch_id'] ); ?>" name="<?php echo esc_attr( $ewa_smsplus_group['switch_key'] ); ?>" value="1" <?php checked( $ewa_smsplus_group['enabled'] ); ?>>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: courier name. */
							echo esc_html( sprintf( __( 'Track parcels with %s', 'smsplus-for-woocommerce' ), $ewa_smsplus_group['name'] ) );
							?>
						</span>
					</label>
					<span class="ewa-smsplus-pill ewa-smsplus-courier-off"><?php esc_html_e( 'Switched off', 'smsplus-for-woocommerce' ); ?></span>
					<?php if ( $ewa_smsplus_group['configured'] ) : ?>
						<span class="ewa-smsplus-pill ewa-smsplus-courier-on" data-tone="ok"><?php esc_html_e( 'Connected', 'smsplus-for-woocommerce' ); ?></span>
					<?php else : ?>
						<span class="ewa-smsplus-pill ewa-smsplus-courier-on" data-tone="warn"><?php esc_html_e( 'Not connected', 'smsplus-for-woocommerce' ); ?></span>
					<?php endif; ?>
					<button type="button" class="button" data-ewa-nodirty data-ewa-courier-toggle aria-haspopup="dialog" aria-expanded="true" hidden><?php esc_html_e( 'Configure', 'smsplus-for-woocommerce' ); ?> <span aria-hidden="true">→</span></button>
				</div>
				<dialog class="ewa-smsplus-courier-fields" data-ewa-courier-fields aria-label="<?php echo esc_attr( $ewa_smsplus_group['name'] ); ?>" open>
					<h3><?php echo esc_html( $ewa_smsplus_group['name'] ); ?></h3>
					<?php WC_Admin_Settings::output_fields( $ewa_smsplus_group['fields'] ); ?>
					<div class="ewa-smsplus-dialog-actions">
						<button type="button" class="button" data-ewa-courier-cancel><?php esc_html_e( 'Cancel', 'smsplus-for-woocommerce' ); ?></button>
						<button type="button" class="button button-primary" data-ewa-courier-done><?php esc_html_e( 'Apply', 'smsplus-for-woocommerce' ); ?></button>
					</div>
				</dialog>
			</div>
		<?php endforeach; ?>
	</div>
</section>

