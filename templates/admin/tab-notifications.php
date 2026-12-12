<?php
/**
 * Status notifications section: one compact row per store status with an inline editor.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

use Ewa\SmsPlusReminder\Config\SettingsRepository;

$ewa_smsplus_status_placeholders = [ 'first_name', 'customer_name', 'order_number', 'order_status', 'items', 'total', 'tracking_number', 'courier_name', 'site_name' ];
$ewa_smsplus_groups              = [
	'standard' => [
		'label' => __( 'Standard statuses', 'smsplus-for-woocommerce' ),
		'rows'  => array_values( array_filter( $notifications, static fn ( array $row ): bool => ! $row['own'] ) ),
	],
	'own'      => [
		'label' => __( 'Your statuses', 'smsplus-for-woocommerce' ),
		'rows'  => array_values( array_filter( $notifications, static fn ( array $row ): bool => $row['own'] ) ),
	],
];
$ewa_smsplus_total               = count( $notifications );
$ewa_smsplus_on                  = count( array_filter( $notifications, static fn ( array $row ): bool => $row['available'] && $row['enabled'] ) );
?>
<?php if ( ! $wizard ) : ?>
<div class="ewa-smsplus-grid ewa-smsplus-notifications-grid">
<?php endif; ?>
<section class="ewa-smsplus-card ewa-smsplus-list-card" aria-labelledby="ewa-smsplus-notifications-title">
	<h2 id="ewa-smsplus-notifications-title" class="screen-reader-text"><?php esc_html_e( 'Notifications when the order status changes', 'smsplus-for-woocommerce' ); ?></h2>
	<div class="ewa-smsplus-toolbar wc-settings-prevent-change-event" data-ewa-toolbar data-ewa-nodirty hidden>
		<input type="search" class="ewa-smsplus-search wc-settings-prevent-change-event" data-ewa-search data-ewa-nodirty placeholder="<?php esc_attr_e( 'Search status', 'smsplus-for-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Search status', 'smsplus-for-woocommerce' ); ?>">
		<div class="ewa-smsplus-seg" role="group" aria-label="<?php esc_attr_e( 'Filter', 'smsplus-for-woocommerce' ); ?>">
			<button type="button" data-ewa-nodirty data-ewa-filter="all" aria-pressed="true"><?php esc_html_e( 'All', 'smsplus-for-woocommerce' ); ?> (<span data-ewa-count="all"><?php echo esc_html( (string) $ewa_smsplus_total ); ?></span>)</button>
			<button type="button" data-ewa-nodirty data-ewa-filter="on" aria-pressed="false"><?php esc_html_e( 'On', 'smsplus-for-woocommerce' ); ?> (<span data-ewa-count="on"><?php echo esc_html( (string) $ewa_smsplus_on ); ?></span>)</button>
			<button type="button" data-ewa-nodirty data-ewa-filter="off" aria-pressed="false"><?php esc_html_e( 'Off', 'smsplus-for-woocommerce' ); ?> (<span data-ewa-count="off"><?php echo esc_html( (string) ( $ewa_smsplus_total - $ewa_smsplus_on ) ); ?></span>)</button>
		</div>
		<span class="ewa-smsplus-spacer"></span>
		<button type="button" class="button button-small" data-ewa-bulk="on"><?php esc_html_e( 'Switch all on', 'smsplus-for-woocommerce' ); ?></button>
		<button type="button" class="button button-small" data-ewa-bulk="off"><?php esc_html_e( 'Switch all off', 'smsplus-for-woocommerce' ); ?></button>
	</div>

	<div class="ewa-smsplus-list">
		<?php foreach ( $ewa_smsplus_groups as $ewa_smsplus_group_key => $ewa_smsplus_group ) : ?>
			<?php if ( [] === $ewa_smsplus_group['rows'] ) : ?>
				<?php continue; ?>
			<?php endif; ?>
			<div class="ewa-smsplus-group" data-ewa-group-head="<?php echo esc_attr( $ewa_smsplus_group_key ); ?>">
				<span><?php echo esc_html( $ewa_smsplus_group['label'] ); ?></span>
				<span data-ewa-group-count><?php echo esc_html( (string) count( $ewa_smsplus_group['rows'] ) ); ?></span>
			</div>
			<?php foreach ( $ewa_smsplus_group['rows'] as $ewa_smsplus_row ) : ?>
				<?php
				$ewa_smsplus_id    = 'ewa_smsplus_notification_' . sanitize_html_class( $ewa_smsplus_row['key'] );
				$ewa_smsplus_name  = $form . '[order_notifications][' . $ewa_smsplus_row['key'] . ']';
				$ewa_smsplus_state = $ewa_smsplus_row['available'] && $ewa_smsplus_row['enabled'] ? '' : ' is-off';
				?>
				<div class="ewa-smsplus-item<?php echo esc_attr( $ewa_smsplus_state ); ?>" data-ewa-item data-ewa-group="<?php echo esc_attr( $ewa_smsplus_group_key ); ?>" data-ewa-name="<?php echo esc_attr( mb_strtolower( $ewa_smsplus_row['label'] ) ); ?>">
					<div class="ewa-smsplus-line">
						<?php if ( $ewa_smsplus_row['available'] ) : ?>
							<label class="ewa-smsplus-switch">
								<input type="hidden" name="<?php echo esc_attr( $ewa_smsplus_name . '[enabled]' ); ?>" value="0">
								<input type="checkbox" role="switch" id="<?php echo esc_attr( $ewa_smsplus_id ); ?>" name="<?php echo esc_attr( $ewa_smsplus_name . '[enabled]' ); ?>" value="1" <?php checked( $ewa_smsplus_row['enabled'] ); ?> data-ewa-item-switch>
								<span class="screen-reader-text"><?php echo esc_html( $ewa_smsplus_row['label'] ); ?></span>
							</label>
						<?php else : ?>
							<span></span>
						<?php endif; ?>
						<div class="ewa-smsplus-name">
							<span class="ewa-smsplus-name-text"><?php echo esc_html( $ewa_smsplus_row['label'] ); ?></span>
							<?php if ( $ewa_smsplus_row['own'] ) : ?>
								<span class="ewa-smsplus-pill"><?php esc_html_e( 'your status', 'smsplus-for-woocommerce' ); ?></span>
							<?php endif; ?>
							<?php if ( SettingsRepository::NEW_ORDER_EVENT === $ewa_smsplus_row['key'] ) : ?>
								<span class="ewa-smsplus-tip">
									<span class="ewa-smsplus-tip-icon" tabindex="0" role="img" aria-label="<?php esc_attr_e( 'Information', 'smsplus-for-woocommerce' ); ?>" aria-describedby="ewa-smsplus-tip-new-order">i</span>
									<span class="ewa-smsplus-tip-text" id="ewa-smsplus-tip-new-order" role="tooltip"><?php esc_html_e( 'together with the WooCommerce "New order" email, so unpaid orders get no SMS', 'smsplus-for-woocommerce' ); ?></span>
								</span>
							<?php endif; ?>
						</div>
						<?php if ( $ewa_smsplus_row['available'] ) : ?>
							<div class="ewa-smsplus-line-preview" data-ewa-item-preview><?php echo esc_html( $ewa_smsplus_row['message'] ); ?></div>
							<div><span class="ewa-smsplus-pill" data-tone="<?php echo esc_attr( $ewa_smsplus_row['segments'] > 1 ? 'warn' : 'ok' ); ?>" data-ewa-item-count><?php echo esc_html( str_replace( '{segments}', (string) $ewa_smsplus_row['segments'], __( '{segments} SMS', 'smsplus-for-woocommerce' ) ) ); ?></span></div>
							<div><button type="button" class="button button-small" data-ewa-nodirty data-ewa-edit aria-expanded="false" aria-controls="<?php echo esc_attr( $ewa_smsplus_id . '_panel' ); ?>" hidden><?php esc_html_e( 'Edit', 'smsplus-for-woocommerce' ); ?></button></div>
						<?php else : ?>
							<div class="ewa-smsplus-line-preview"><span class="description"><?php esc_html_e( 'The status code is too long for notifications.', 'smsplus-for-woocommerce' ); ?></span></div>
							<div></div>
							<div></div>
						<?php endif; ?>
					</div>
					<?php if ( $ewa_smsplus_row['available'] ) : ?>
						<dialog class="ewa-smsplus-panel ewa-smsplus-editor-dialog" id="<?php echo esc_attr( $ewa_smsplus_id . '_panel' ); ?>" data-ewa-panel aria-label="<?php echo esc_attr( $ewa_smsplus_row['label'] ); ?>" open>
							<h3><?php echo esc_html( $ewa_smsplus_row['label'] ); ?></h3>
							<?php
							$ewa_smsplus_editor = [
								'id'           => $ewa_smsplus_id . '_message',
								'name'         => $ewa_smsplus_name . '[message]',
								'label'        => __( 'Message text', 'smsplus-for-woocommerce' ),
								'value'        => $ewa_smsplus_row['message'],
								'preview'      => $ewa_smsplus_row['preview'],
								'summary'      => $ewa_smsplus_row['summary'],
								'segments'     => $ewa_smsplus_row['segments'],
								'order_status' => $ewa_smsplus_row['sms_status'],
								'placeholders' => $ewa_smsplus_status_placeholders,
							];
							require __DIR__ . '/message-editor.php';
							?>
							<div class="ewa-smsplus-panel-actions">
								<button type="button" class="button button-small" data-ewa-nodirty data-ewa-item-cancel hidden><?php esc_html_e( 'Cancel', 'smsplus-for-woocommerce' ); ?></button>
								<button type="button" class="button button-primary button-small" data-ewa-nodirty data-ewa-done hidden><?php esc_html_e( 'Done', 'smsplus-for-woocommerce' ); ?></button>
							</div>
						</dialog>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		<?php endforeach; ?>
	</div>
	<p class="ewa-smsplus-empty" data-ewa-empty hidden><?php esc_html_e( 'No statuses found.', 'smsplus-for-woocommerce' ); ?></p>
	<p class="ewa-smsplus-footnote"><?php esc_html_e( 'Sent once when an order enters the chosen status. Only the store status counts, never the courier. Only status changes after you switch a notification on are sent.', 'smsplus-for-woocommerce' ); ?></p>
</section>
<?php if ( ! $wizard ) : ?>
<section class="ewa-smsplus-card ewa-smsplus-notification-guide">
	<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'How notifications work', 'smsplus-for-woocommerce' ); ?></h2></header>
	<div class="ewa-smsplus-card-body">
		<p><?php esc_html_e( 'When an enabled order status is reached, SMSPlus uses the message template for that status.', 'smsplus-for-woocommerce' ); ?></p>
		<p class="ewa-smsplus-statline"><span><?php esc_html_e( 'Enabled notifications', 'smsplus-for-woocommerce' ); ?></span><strong><span data-ewa-count="on"><?php echo esc_html( number_format_i18n( $ewa_smsplus_on ) ); ?></span> / <?php echo esc_html( number_format_i18n( $ewa_smsplus_total ) ); ?></strong></p>
		<a href="<?php echo esc_url( $section_url( 'connections' ) ); ?>" class="button"><?php esc_html_e( 'Manage integrations', 'smsplus-for-woocommerce' ); ?></a>
	</div>
</section>
</div>
<?php endif; ?>
