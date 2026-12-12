<?php
/**
 * SMS text editor with placeholder buttons, a sample preview and the SMS count.
 *
 * Expects $ewa_smsplus_editor: id, name, label, value, preview, summary, segments, placeholders (list of keys),
 * and optional rows, order_status and attributes (map of extra textarea attributes).
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$ewa_smsplus_placeholder_labels = [
	'first_name'      => __( 'First name', 'smsplus-for-woocommerce' ),
	'customer_name'   => __( 'Full name', 'smsplus-for-woocommerce' ),
	'order_number'    => __( 'Order number', 'smsplus-for-woocommerce' ),
	'order_status'    => __( 'Order status', 'smsplus-for-woocommerce' ),
	'items'           => __( 'Order items', 'smsplus-for-woocommerce' ),
	'total'           => __( 'Total', 'smsplus-for-woocommerce' ),
	'tracking_number' => __( 'Tracking number', 'smsplus-for-woocommerce' ),
	'courier_name'    => __( 'Courier', 'smsplus-for-woocommerce' ),
	'pickup_location' => __( 'Pickup location', 'smsplus-for-woocommerce' ),
	'days_waiting'    => __( 'Days waiting', 'smsplus-for-woocommerce' ),
	'site_name'       => __( 'Store name', 'smsplus-for-woocommerce' ),
];
?>
<div class="ewa-smsplus-message" data-ewa-message data-ewa-order-status="<?php echo esc_attr( (string) ( $ewa_smsplus_editor['order_status'] ?? '' ) ); ?>">
	<div class="ewa-smsplus-editor-bar">
		<label class="ewa-smsplus-label" for="<?php echo esc_attr( $ewa_smsplus_editor['id'] ); ?>"><?php echo esc_html( $ewa_smsplus_editor['label'] ); ?></label>
		<div class="ewa-smsplus-menuwrap" data-ewa-menu-wrap>
			<button type="button" class="button button-small" data-ewa-nodirty data-ewa-menu-button aria-haspopup="true" aria-expanded="false" aria-controls="<?php echo esc_attr( $ewa_smsplus_editor['id'] . '_menu' ); ?>" hidden><?php esc_html_e( 'Insert field', 'smsplus-for-woocommerce' ); ?> <span aria-hidden="true">&#9662;</span></button>
			<div class="ewa-smsplus-menu" data-ewa-nodirty id="<?php echo esc_attr( $ewa_smsplus_editor['id'] . '_menu' ); ?>" role="menu" data-ewa-menu aria-label="<?php esc_attr_e( 'Insert a template placeholder', 'smsplus-for-woocommerce' ); ?>" hidden>
				<?php foreach ( $ewa_smsplus_editor['placeholders'] as $ewa_smsplus_placeholder ) : ?>
					<button type="button" role="menuitem" tabindex="-1" data-ewa-placeholder="<?php echo esc_attr( '{' . $ewa_smsplus_placeholder . '}' ); ?>"><span><?php echo esc_html( $ewa_smsplus_placeholder_labels[ $ewa_smsplus_placeholder ] ?? $ewa_smsplus_placeholder ); ?></span><code><?php echo esc_html( '{' . $ewa_smsplus_placeholder . '}' ); ?></code></button>
				<?php endforeach; ?>
			</div>
		</div>
	</div>
	<textarea id="<?php echo esc_attr( $ewa_smsplus_editor['id'] ); ?>" name="<?php echo esc_attr( $ewa_smsplus_editor['name'] ); ?>" rows="<?php echo esc_attr( (string) ( $ewa_smsplus_editor['rows'] ?? 3 ) ); ?>" maxlength="1000" data-ewa-editor
		<?php foreach ( (array) ( $ewa_smsplus_editor['attributes'] ?? [] ) as $ewa_smsplus_attribute => $ewa_smsplus_attribute_value ) : ?>
			<?php echo esc_attr( (string) $ewa_smsplus_attribute ); ?>="<?php echo esc_attr( (string) $ewa_smsplus_attribute_value ); ?>"
		<?php endforeach; ?>
	><?php echo esc_textarea( $ewa_smsplus_editor['value'] ); ?></textarea>
	<div class="ewa-smsplus-preview-box" aria-live="polite">
		<span class="ewa-smsplus-preview-label"><?php esc_html_e( 'Example:', 'smsplus-for-woocommerce' ); ?></span>
		<span class="ewa-smsplus-preview" data-ewa-preview><?php echo esc_html( $ewa_smsplus_editor['preview'] ); ?></span>
		<span class="ewa-smsplus-pill" data-tone="<?php echo esc_attr( $ewa_smsplus_editor['segments'] > 1 ? 'warn' : 'ok' ); ?>" data-ewa-segments><?php echo esc_html( $ewa_smsplus_editor['summary'] ); ?></span>
	</div>
</div>
