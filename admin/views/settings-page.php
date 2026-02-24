<?php
/**
 * SMSPlus Settings Page Template.
 *
 * @package SMSPlus_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$smsplus_statuses = array(
	'processing' => __( 'Processing', 'smsplus-for-woocommerce' ),
	'completed'  => __( 'Completed', 'smsplus-for-woocommerce' ),
	'on-hold'    => __( 'On hold', 'smsplus-for-woocommerce' ),
	'cancelled'  => __( 'Cancelled', 'smsplus-for-woocommerce' ),
	'refunded'   => __( 'Refunded', 'smsplus-for-woocommerce' ),
	'failed'     => __( 'Failed', 'smsplus-for-woocommerce' ),
);
?>

<div class="smsplus-settings-wrap">
	<?php wp_nonce_field( 'smsplus_save_settings', 'smsplus_settings_nonce' ); ?>

	<div class="smsplus-header">
		<img
			src="<?php echo esc_url( plugin_dir_url( dirname( __DIR__ ) ) . 'assets/images/logo.png' ); ?>"
			alt="SMSPlus"
			class="smsplus-logo"
			style="width: 64px"
		/>
		<p class="smsplus-tagline"><?php esc_html_e( 'Send SMS notifications to your customers on order status changes', 'smsplus-for-woocommerce' ); ?></p>
	</div>

	<div class="smsplus-get-api-key">
		<h3><?php esc_html_e( 'Get Your API Key', 'smsplus-for-woocommerce' ); ?></h3>
		<p><?php esc_html_e( 'To start sending SMS notifications, you need an SMSPlus API key.', 'smsplus-for-woocommerce' ); ?></p>
		<a href="https://www.smsplus.bg" target="_blank" rel="noopener noreferrer" class="button button-primary smsplus-get-key-btn">
			<?php esc_html_e( 'Get Your API Key', 'smsplus-for-woocommerce' ); ?>
		</a>
	</div>

	<h2><?php esc_html_e( 'API Configuration', 'smsplus-for-woocommerce' ); ?></h2>

	<table class="form-table">
		<tr>
			<th scope="row">
				<label for="smsplus_api_url"><?php esc_html_e( 'API URL', 'smsplus-for-woocommerce' ); ?></label>
			</th>
			<td>
				<input
					type="url"
					id="smsplus_api_url"
					name="smsplus_api_url"
					value="<?php echo esc_attr( get_option( 'smsplus_api_url', '' ) ); ?>"
					class="regular-text"
					placeholder="https://api.smsplus.bg"
				/>
				<p class="description"><?php esc_html_e( 'The base URL of your SMSPlus API.', 'smsplus-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="smsplus_api_key"><?php esc_html_e( 'API Key', 'smsplus-for-woocommerce' ); ?></label>
			</th>
			<td>
				<input
					type="password"
					id="smsplus_api_key"
					name="smsplus_api_key"
					value="<?php echo esc_attr( get_option( 'smsplus_api_key', '' ) ); ?>"
					class="regular-text"
					placeholder="sk_..."
				/>
				<p class="description"><?php esc_html_e( 'Your SMSPlus API key.', 'smsplus-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Test Connection', 'smsplus-for-woocommerce' ); ?></th>
			<td>
				<button type="button" id="smsplus-test-connection" class="button button-secondary">
					<?php esc_html_e( 'Test Connection', 'smsplus-for-woocommerce' ); ?>
				</button>
				<span id="smsplus-test-result" class="smsplus-test-result"></span>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="smsplus_phone_field"><?php esc_html_e( 'Phone Number Field', 'smsplus-for-woocommerce' ); ?></label>
			</th>
			<td>
				<input
					type="text"
					id="smsplus_phone_field"
					name="smsplus_phone_field"
					value="<?php echo esc_attr( get_option( 'smsplus_phone_field', 'billing_phone' ) ); ?>"
					class="regular-text"
				/>
				<p class="description"><?php esc_html_e( 'The order field to use for the customer phone number. Default: billing_phone', 'smsplus-for-woocommerce' ); ?></p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Notification Settings', 'smsplus-for-woocommerce' ); ?></h2>

	<p class="description smsplus-placeholders-info">
		<?php esc_html_e( 'Available placeholders:', 'smsplus-for-woocommerce' ); ?>
		<code>{order_number}</code>,
		<code>{customer_name}</code>,
		<code>{first_name}</code>,
		<code>{status}</code>,
		<code>{total}</code>,
		<code>{site_name}</code>,
		<code>{items}</code>,
		<code>{tracking_number}</code>
	</p>

	<table class="form-table smsplus-notifications-table">
		<?php foreach ( $smsplus_statuses as $smsplus_slug => $smsplus_label ) : ?>
			<tr>
				<th scope="row"><?php echo esc_html( $smsplus_label ); ?></th>
				<td>
					<label class="smsplus-toggle">
						<input
							type="checkbox"
							name="smsplus_enabled_<?php echo esc_attr( $smsplus_slug ); ?>"
							value="1"
							<?php checked( get_option( 'smsplus_enabled_' . $smsplus_slug, 'no' ), 'yes' ); ?>
						/>
						<?php esc_html_e( 'Enable SMS notification', 'smsplus-for-woocommerce' ); ?>
					</label>
					<br /><br />
					<textarea
						name="smsplus_template_<?php echo esc_attr( $smsplus_slug ); ?>"
						rows="3"
						class="large-text"
						placeholder="<?php esc_attr_e( 'Enter your SMS message template...', 'smsplus-for-woocommerce' ); ?>"
					><?php echo esc_textarea( get_option( 'smsplus_template_' . $smsplus_slug, '' ) ); ?></textarea>
				</td>
			</tr>
		<?php endforeach; ?>
	</table>
</div>
