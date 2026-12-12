<?php
/**
 * Five-step setup inside WooCommerce's settings form.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$ewa_smsplus_wizard_steps = [
	__( 'Welcome', 'smsplus-for-woocommerce' ),
	__( 'API access', 'smsplus-for-woocommerce' ),
	__( 'Notifications', 'smsplus-for-woocommerce' ),
	__( 'Reminders and couriers', 'smsplus-for-woocommerce' ),
	__( 'Review and finish', 'smsplus-for-woocommerce' ),
];
?>
<div class="ewa-smsplus-admin ewa-smsplus-wizard" data-ewa-wizard data-ewa-wizard-key="<?php echo esc_attr( $dry_run ? 'test_api_key' : 'api_key' ); ?>">
	<header class="ewa-smsplus-header">
		<h2><?php esc_html_e( 'Setup Wizard', 'smsplus-for-woocommerce' ); ?></h2>
		<button type="submit" class="button" name="save" value="ewa_smsplus_wizard_skip" formnovalidate><?php esc_html_e( 'Skip and open Overview', 'smsplus-for-woocommerce' ); ?></button>
	</header>
	<div class="ewa-smsplus-shell">
		<div class="ewa-smsplus-sidebar">
			<h3><?php esc_html_e( 'Your progress', 'smsplus-for-woocommerce' ); ?></h3>
			<progress class="ewa-smsplus-wizard-meter" data-ewa-wizard-meter max="5" value="1" aria-label="<?php esc_attr_e( 'Your progress', 'smsplus-for-woocommerce' ); ?>"></progress>
			<ol class="ewa-smsplus-wizard-progress">
				<?php foreach ( $ewa_smsplus_wizard_steps as $ewa_smsplus_index => $ewa_smsplus_label ) : ?>
					<li><button type="button" class="button" data-ewa-wizard-progress disabled><span aria-hidden="true"><?php echo esc_html( str_pad( (string) ( $ewa_smsplus_index + 1 ), 2, '0', STR_PAD_LEFT ) ); ?></span><?php echo esc_html( $ewa_smsplus_label ); ?></button></li>
				<?php endforeach; ?>
			</ol>
		</div>
		<div class="ewa-smsplus-content">
			<section class="ewa-smsplus-card" data-ewa-wizard-step aria-labelledby="ewa-wizard-welcome">
				<h3 id="ewa-wizard-welcome" tabindex="-1"><?php esc_html_e( 'Welcome to SMSPlus for WooCommerce', 'smsplus-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'WooCommerce provides the order information. SMSPlus delivers notifications and pickup reminders to your customers.', 'smsplus-for-woocommerce' ); ?></p>
				<div class="ewa-smsplus-partners">
					<?php require __DIR__ . '/partners.php'; ?>
				</div>
				<ol class="ewa-smsplus-flow" aria-label="<?php esc_attr_e( 'Message flow', 'smsplus-for-woocommerce' ); ?>">
					<li><span class="dashicons dashicons-cart" aria-hidden="true"></span>WooCommerce</li>
					<li><span class="dashicons dashicons-email-alt" aria-hidden="true"></span>SMSPlus</li>
					<li><span class="dashicons dashicons-smartphone" aria-hidden="true"></span><?php esc_html_e( 'Customer', 'smsplus-for-woocommerce' ); ?></li>
				</ol>
			</section>
			<section data-ewa-wizard-step aria-labelledby="ewa-wizard-api">
				<h3 id="ewa-wizard-api" tabindex="-1"><?php echo esc_html( $ewa_smsplus_wizard_steps[1] ); ?></h3>
				<span class="ewa-smsplus-pill" data-tone="<?php echo esc_attr( $dry_run ? 'warn' : 'ok' ); ?>"><?php echo esc_html( $dry_run ? __( 'Test mode is ON', 'smsplus-for-woocommerce' ) : __( 'Sending to customers is ON', 'smsplus-for-woocommerce' ) ); ?></span>
				<p><?php esc_html_e( 'You can leave the keys blank and set them up later. This wizard keeps your current sending mode.', 'smsplus-for-woocommerce' ); ?></p>
				<?php require __DIR__ . '/api-settings.php'; ?>
			</section>
			<section data-ewa-wizard-step aria-labelledby="ewa-wizard-notices">
				<h3 id="ewa-wizard-notices" tabindex="-1"><?php echo esc_html( $ewa_smsplus_wizard_steps[2] ); ?></h3>
				<?php require __DIR__ . '/tab-notifications.php'; ?>
			</section>
			<section data-ewa-wizard-step aria-labelledby="ewa-wizard-reminders">
				<h3 id="ewa-wizard-reminders" tabindex="-1"><?php echo esc_html( $ewa_smsplus_wizard_steps[3] ); ?></h3>
				<?php require __DIR__ . '/tab-pickup.php'; ?>
				<?php require __DIR__ . '/courier-settings.php'; ?>
			</section>
			<section class="ewa-smsplus-card" data-ewa-wizard-step aria-labelledby="ewa-wizard-review">
				<h3 id="ewa-wizard-review" tabindex="-1"><?php echo esc_html( $ewa_smsplus_wizard_steps[4] ); ?></h3>
				<dl class="ewa-smsplus-review">
					<dt><?php esc_html_e( 'Live API key', 'smsplus-for-woocommerce' ); ?></dt>
					<dd data-ewa-review-key="api_key" data-ewa-saved="<?php echo esc_attr( $live_key_saved ? '1' : '0' ); ?>"></dd>
					<dt><?php esc_html_e( 'Test API key', 'smsplus-for-woocommerce' ); ?></dt>
					<dd data-ewa-review-key="test_api_key" data-ewa-saved="<?php echo esc_attr( $test_key_saved ? '1' : '0' ); ?>"></dd>
					<dt><?php esc_html_e( 'Enabled notifications', 'smsplus-for-woocommerce' ); ?></dt>
					<dd data-ewa-review-notifications></dd>
					<dt><?php esc_html_e( 'Enabled couriers', 'smsplus-for-woocommerce' ); ?></dt>
					<dd data-ewa-review-couriers></dd>
					<dt><?php esc_html_e( 'Pickup reminder', 'smsplus-for-woocommerce' ); ?></dt>
					<dd data-ewa-review-pickup></dd>
					<dt><?php esc_html_e( 'Sending mode', 'smsplus-for-woocommerce' ); ?></dt>
					<dd><?php echo esc_html( $dry_run ? __( 'Test mode is ON', 'smsplus-for-woocommerce' ) : __( 'Sending to customers is ON', 'smsplus-for-woocommerce' ) ); ?></dd>
				</dl>
				<p><?php esc_html_e( 'Saving settings does not verify a connection or change the sending mode. Check connections in Integrations before enabling live sending.', 'smsplus-for-woocommerce' ); ?></p>
			</section>
			<div class="ewa-smsplus-savebar submit" data-ewa-savebar>
				<span class="ewa-smsplus-dirty" role="status"><?php esc_html_e( 'Unsaved changes', 'smsplus-for-woocommerce' ); ?></span>
				<button type="button" class="button" data-ewa-wizard-back hidden><?php esc_html_e( 'Back', 'smsplus-for-woocommerce' ); ?></button>
				<button type="button" class="button" data-ewa-wizard-later hidden><?php esc_html_e( 'Set up later', 'smsplus-for-woocommerce' ); ?></button>
				<button type="button" class="button button-primary" data-ewa-wizard-next hidden><?php esc_html_e( 'Continue', 'smsplus-for-woocommerce' ); ?></button>
				<button type="submit" class="button button-primary" data-ewa-wizard-finish name="save" value="ewa_smsplus_wizard_finish"><?php esc_html_e( 'Save settings and open Overview', 'smsplus-for-woocommerce' ); ?></button>
			</div>
		</div>
	</div>
</div>
