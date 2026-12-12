<?php
/**
 * SMSPlus and Error Web Agency branding.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<div class="ewa-smsplus-partner">
	<a href="https://smsplus.bg/">
		<?php if ( '' !== $logo_url ) : ?>
			<img src="<?php echo esc_url( $logo_url ); ?>" alt="SMSPlus" width="183" height="58">
		<?php else : ?>
			SMSPlus
		<?php endif; ?>
	</a>
	<?php if ( $wizard ) : ?>
		<p><?php esc_html_e( 'Provides the SMS gateway and delivery updates.', 'smsplus-for-woocommerce' ); ?></p>
	<?php endif; ?>
</div>
<div class="ewa-smsplus-partner">
	<a href="https://error.bg/" class="logo logo--footer" aria-label="Error Web Agency">
		<span class="logo__mark">err<span class="logo__dot">.</span>or</span>
		<span class="logo__divider" aria-hidden="true"></span>
		<span class="logo__sub">Web<br>Agency</span>
	</a>
	<?php if ( $wizard ) : ?>
		<p><?php esc_html_e( 'Develops the WooCommerce plugin and courier integrations.', 'smsplus-for-woocommerce' ); ?></p>
	<?php endif; ?>
</div>
