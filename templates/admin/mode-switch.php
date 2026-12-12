<?php
/**
 * Shared test-mode setting control.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<label class="ewa-smsplus-switch">
	<input type="hidden" name="<?php echo esc_attr( $form . '[dry_run]' ); ?>" value="0">
	<input type="checkbox" role="switch" id="ewa_smsplus_dry_run" name="<?php echo esc_attr( $form . '[dry_run]' ); ?>" value="1" <?php checked( $dry_run ); ?>>
	<span class="ewa-smsplus-switch-label"><?php esc_html_e( 'Test mode', 'smsplus-for-woocommerce' ); ?></span>
</label>
