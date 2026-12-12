<?php
/**
 * Test-message card for Integrations.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$ewa_smsplus_test_text = 'Тестово съобщение от SMSPlus for WooCommerce.';
?>
<section class="ewa-smsplus-card ewa-smsplus-test-card wc-settings-prevent-change-event" data-ewa-action="ewa_smsplus_test_sms">
		<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'Test SMS', 'smsplus-for-woocommerce' ); ?></h2></header>
	<div class="ewa-smsplus-card-body">
		<p class="description"><?php esc_html_e( 'Uses the saved key for the selected mode. Test mode simulates the SMS at SMSPlus. Live mode sends it to the number you enter.', 'smsplus-for-woocommerce' ); ?></p>
		<div class="ewa-smsplus-inputs">
			<label for="ewa-smsplus-test-phone">
				<?php esc_html_e( 'Phone number', 'smsplus-for-woocommerce' ); ?>
				<input id="ewa-smsplus-test-phone" class="wc-settings-prevent-change-event" type="tel" inputmode="tel" autocomplete="off" maxlength="24" data-ewa-field="phone">
			</label>
			<label for="ewa-smsplus-test-message">
				<?php esc_html_e( 'Message', 'smsplus-for-woocommerce' ); ?>
				<textarea id="ewa-smsplus-test-message" class="wc-settings-prevent-change-event" rows="4" maxlength="1000" data-ewa-field="message"><?php echo esc_textarea( $transliterate_latin ? \Ewa\SmsPlusReminder\Support\Transliterator::to_latin( $ewa_smsplus_test_text ) : $ewa_smsplus_test_text ); ?></textarea>
			</label>
		</div>
		<button type="button" class="button button-secondary" data-ewa-submit><?php esc_html_e( 'Send test SMS', 'smsplus-for-woocommerce' ); ?></button>
		<p class="ewa-smsplus-result" role="status" data-ewa-result></p>
	</div>
</section>
