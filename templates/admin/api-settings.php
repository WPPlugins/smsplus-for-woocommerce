<?php
/**
 * SMSPlus credentials and connection check.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<section class="ewa-smsplus-card ewa-smsplus-api-card" aria-labelledby="ewa-smsplus-api-title">
	<header class="ewa-smsplus-card-head">
		<h2 id="ewa-smsplus-api-title"><?php esc_html_e( 'SMSPlus API', 'smsplus-for-woocommerce' ); ?></h2>
		<?php if ( $circuit['tripped'] ) : ?>
			<span class="ewa-smsplus-pill" data-tone="bad"><?php esc_html_e( 'Sending paused', 'smsplus-for-woocommerce' ); ?></span>
		<?php elseif ( $api_key_saved ) : ?>
			<span class="ewa-smsplus-pill" data-tone="ok"><?php esc_html_e( 'API key saved', 'smsplus-for-woocommerce' ); ?></span>
		<?php else : ?>
			<span class="ewa-smsplus-pill"><?php esc_html_e( 'No API key', 'smsplus-for-woocommerce' ); ?></span>
		<?php endif; ?>
	</header>
	<div class="ewa-smsplus-card-body">
	<?php WC_Admin_Settings::output_fields( $fields ); ?>
	<p class="description"><?php esc_html_e( 'Save the keys from your SMSPlus account. Test mode uses the key starting with sk_test_.', 'smsplus-for-woocommerce' ); ?></p>
	<p class="ewa-smsplus-api-help"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><a href="https://smsplus.bg/"><?php esc_html_e( 'Need an API key? Get one from SMSPlus.', 'smsplus-for-woocommerce' ); ?></a></p>
	<?php if ( ! $wizard ) : ?>
		<div class="ewa-smsplus-api-mode"><?php require __DIR__ . '/mode-switch.php'; ?></div>
	<?php endif; ?>

	<div class="ewa-smsplus-test wc-settings-prevent-change-event" data-ewa-action="ewa_smsplus_test_connection">
		<label for="ewa-smsplus-connection-mode"><?php esc_html_e( 'Key to check', 'smsplus-for-woocommerce' ); ?></label>
		<select id="ewa-smsplus-connection-mode" class="wc-settings-prevent-change-event" data-ewa-field="key_mode">
			<option value="test" <?php selected( $dry_run ); ?>><?php esc_html_e( 'Test API key', 'smsplus-for-woocommerce' ); ?></option>
			<option value="live" <?php selected( ! $dry_run ); ?>><?php esc_html_e( 'Live API key', 'smsplus-for-woocommerce' ); ?></option>
		</select>
		<button type="button" class="button button-secondary" data-ewa-submit><?php esc_html_e( 'Test API connection', 'smsplus-for-woocommerce' ); ?></button>
		<p class="ewa-smsplus-result" role="status" data-ewa-result></p>
	</div>

	</div>
</section>
