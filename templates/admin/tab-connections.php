<?php
/**
 * Shared SMSPlus settings panel.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

?>
<div class="ewa-smsplus-grid ewa-smsplus-integrations-primary">
	<?php require __DIR__ . '/api-settings.php'; ?>
	<?php require __DIR__ . '/test-sms.php'; ?>
</div>
<?php require __DIR__ . '/courier-settings.php'; ?>
<section class="ewa-smsplus-card ewa-smsplus-inspector wc-settings-prevent-change-event" data-ewa-action="ewa_smsplus_inspect_order">
	<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'Check an order', 'smsplus-for-woocommerce' ); ?></h2></header>
	<div class="ewa-smsplus-card-body">
	<p class="description"><?php esc_html_e( 'Shows the waybill numbers found in an order and what the connected courier reports. It does not send an SMS.', 'smsplus-for-woocommerce' ); ?></p>
	<div class="ewa-smsplus-inputs">
		<label for="ewa-smsplus-inspector-order">
			<?php esc_html_e( 'Order ID', 'smsplus-for-woocommerce' ); ?>
			<input id="ewa-smsplus-inspector-order" class="wc-settings-prevent-change-event" type="number" inputmode="numeric" min="1" step="1" data-ewa-field="order_id">
		</label>
	</div>
	<button type="button" class="button button-secondary" data-ewa-submit><?php esc_html_e( 'Check order', 'smsplus-for-woocommerce' ); ?></button>
	<p class="ewa-smsplus-result" role="status" data-ewa-result></p>
	</div>
</section>
