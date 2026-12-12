<?php
/**
 * Pickup reminder section: five numbered steps from detection to switching on.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<div class="ewa-smsplus-pickup-steps">
<h2 class="screen-reader-text" id="ewa-smsplus-pickup-title"><?php esc_html_e( 'Pickup reminder', 'smsplus-for-woocommerce' ); ?></h2>

<section class="ewa-smsplus-card ewa-smsplus-step-card" aria-labelledby="ewa-smsplus-step-1-title">
	<header class="ewa-smsplus-card-head">
		<h2 id="ewa-smsplus-step-1-title"><span class="ewa-smsplus-step-num" aria-hidden="true">1</span><?php esc_html_e( 'Activation and pickup sources', 'smsplus-for-woocommerce' ); ?></h2>
	</header>
	<div class="ewa-smsplus-step-body">
		<label class="ewa-smsplus-switch ewa-smsplus-go">
			<input type="hidden" name="<?php echo esc_attr( $form . '[standard_reminders_enabled]' ); ?>" value="0">
			<input type="checkbox" role="switch" id="ewa_smsplus_standard_reminders_enabled" name="<?php echo esc_attr( $form . '[standard_reminders_enabled]' ); ?>" value="1" <?php checked( $pickup['enabled'] ); ?>>
			<span>
				<span class="ewa-smsplus-switch-label"><?php esc_html_e( 'Send pickup reminders', 'smsplus-for-woocommerce' ); ?></span>
				<span class="description"><?php esc_html_e( 'Switch off to stop only these reminders. Status notifications are not affected.', 'smsplus-for-woocommerce' ); ?></span>
			</span>
		</label>
		<div class="ewa-smsplus-setting">
			<label class="ewa-smsplus-switch">
				<input type="hidden" name="<?php echo esc_attr( $form . '[pickup_use_courier]' ); ?>" value="0">
				<input type="checkbox" role="switch" id="ewa_smsplus_pickup_use_courier" name="<?php echo esc_attr( $form . '[pickup_use_courier]' ); ?>" value="1" <?php checked( $pickup['use_courier'] ); ?>>
				<span class="screen-reader-text"><?php esc_html_e( 'Ask the courier', 'smsplus-for-woocommerce' ); ?></span>
			</label>
			<div class="ewa-smsplus-setting-text">
				<strong class="ewa-smsplus-label"><?php esc_html_e( 'Ask the courier', 'smsplus-for-woocommerce' ); ?></strong>
				<?php if ( [] !== $pickup['connected'] ) : ?>
					<span class="ewa-smsplus-pill" data-tone="ok">
						<?php
						/* translators: %s: names of the connected couriers. */
						echo esc_html( sprintf( __( 'Connected: %s', 'smsplus-for-woocommerce' ), implode( ', ', $pickup['connected'] ) ) );
						?>
					</span>
				<?php elseif ( ! $wizard ) : ?>
					<a class="ewa-smsplus-pill" data-tone="link" href="<?php echo esc_url( $section_url( 'connections' ) ); ?>"><?php esc_html_e( 'No courier connected', 'smsplus-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'The plugin asks the courier whether the parcel waits at an office or locker. If the courier reports anything else, such as delivered, nothing is sent.', 'smsplus-for-woocommerce' ); ?></p>
			</div>
		</div>

		<div class="ewa-smsplus-setting">
			<label class="ewa-smsplus-switch">
				<input type="hidden" name="<?php echo esc_attr( $form . '[pickup_use_store_status]' ); ?>" value="0">
				<input type="checkbox" role="switch" id="ewa_smsplus_pickup_use_store_status" name="<?php echo esc_attr( $form . '[pickup_use_store_status]' ); ?>" value="1" <?php checked( $pickup['use_store_status'] ); ?>>
				<span class="screen-reader-text"><?php esc_html_e( 'Use a store status:', 'smsplus-for-woocommerce' ); ?></span>
			</label>
			<div class="ewa-smsplus-setting-text">
				<div class="ewa-smsplus-inline">
					<strong class="ewa-smsplus-label"><?php esc_html_e( 'Use a store status:', 'smsplus-for-woocommerce' ); ?></strong>
					<select id="ewa_smsplus_store_pickup_status" name="<?php echo esc_attr( $form . '[store_pickup_status]' ); ?>" aria-label="<?php esc_attr_e( 'Store status for awaiting pickup', 'smsplus-for-woocommerce' ); ?>">
						<option value="" <?php selected( '', $pickup['store_status'] ); ?>><?php esc_html_e( 'Choose a status', 'smsplus-for-woocommerce' ); ?></option>
						<?php foreach ( $pickup['statuses'] as $ewa_smsplus_status_key => $ewa_smsplus_status_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ewa_smsplus_status_key ); ?>" <?php selected( (string) $ewa_smsplus_status_key, $pickup['store_status'] ); ?>><?php echo esc_html( (string) $ewa_smsplus_status_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<p class="description"><?php esc_html_e( 'For orders the courier has no data for. Choose a status that means "waiting at the office", not "handed to the courier". Days count from when the order entered this status.', 'smsplus-for-woocommerce' ); ?></p>
			</div>
		</div>
		<p class="ewa-smsplus-note"><?php esc_html_e( 'With both on, the courier comes first. The store status is used only when the courier has no data for the order.', 'smsplus-for-woocommerce' ); ?></p>
	</div>
</section>

<section class="ewa-smsplus-card ewa-smsplus-step-card" aria-labelledby="ewa-smsplus-step-2-title">
	<header class="ewa-smsplus-card-head">
		<h2 id="ewa-smsplus-step-2-title"><span class="ewa-smsplus-step-num" aria-hidden="true">2</span><?php esc_html_e( 'When to send', 'smsplus-for-woocommerce' ); ?></h2>
	</header>
	<div class="ewa-smsplus-step-body">
		<div class="ewa-smsplus-setting">
			<div class="ewa-smsplus-setting-text">
				<label class="ewa-smsplus-label" for="ewa_smsplus_days_threshold"><?php esc_html_e( 'Send after', 'smsplus-for-woocommerce' ); ?></label>
				<p class="description"><?php esc_html_e( 'The first reminder is sent when a parcel has waited at a courier office or locker for this many days.', 'smsplus-for-woocommerce' ); ?></p>
			</div>
			<div class="ewa-smsplus-inline">
				<input type="number" id="ewa_smsplus_days_threshold" name="<?php echo esc_attr( $form . '[days_threshold]' ); ?>" value="<?php echo esc_attr( (string) $pickup['days'] ); ?>" min="1" max="30" step="1" class="small-text">
				<span><?php esc_html_e( 'days of waiting', 'smsplus-for-woocommerce' ); ?></span>
			</div>
		</div>

		<div class="ewa-smsplus-setting ewa-smsplus-window">
			<div class="ewa-smsplus-setting-text">
				<strong class="ewa-smsplus-label">
					<?php
					/* translators: 1: sending window start time, 2: sending window end time. */
					echo esc_html( sprintf( __( 'Sending from %1$s to %2$s', 'smsplus-for-woocommerce' ), $pickup['window_start'], $pickup['window_end'] ) );
					?>
				</strong>
				<p class="description"><?php esc_html_e( 'Times use the store timezone.', 'smsplus-for-woocommerce' ); ?></p>
			</div>
			<?php if ( ! $wizard ) : ?>
				<a href="<?php echo esc_url( $section_url( 'advanced' ) ); ?>"><?php esc_html_e( 'Change', 'smsplus-for-woocommerce' ); ?></a>
			<?php endif; ?>
		</div>

		<?php if ( $wizard ) : ?>
			<?php require __DIR__ . '/closed-days.php'; ?>
		<?php endif; ?>
	</div>
</section>

<section class="ewa-smsplus-card ewa-smsplus-step-card" aria-labelledby="ewa-smsplus-step-3-title">
	<header class="ewa-smsplus-card-head">
		<h2 id="ewa-smsplus-step-3-title"><span class="ewa-smsplus-step-num" aria-hidden="true">3</span><?php esc_html_e( 'Message text', 'smsplus-for-woocommerce' ); ?></h2>
	</header>
	<div class="ewa-smsplus-step-body">
		<?php
		$ewa_smsplus_editor = [
			'id'           => 'ewa_smsplus_message_template',
			'name'         => $form . '[message_template]',
			'label'        => __( 'Message text', 'smsplus-for-woocommerce' ),
			'value'        => $pickup['message'],
			'preview'      => $pickup['preview'],
			'summary'      => $pickup['summary'],
			'segments'     => $pickup['segments'],
			'rows'         => 5,
			'placeholders' => [ 'first_name', 'order_number', 'tracking_number', 'courier_name', 'pickup_location', 'days_waiting', 'site_name' ],
		];
		require __DIR__ . '/message-editor.php';
		?>
	</div>
</section>

<section class="ewa-smsplus-card ewa-smsplus-step-card" aria-labelledby="ewa-smsplus-step-4-title">
	<header class="ewa-smsplus-card-head">
		<h2 id="ewa-smsplus-step-4-title"><span class="ewa-smsplus-step-num" aria-hidden="true">4</span><?php esc_html_e( 'Repeat reminders', 'smsplus-for-woocommerce' ); ?> <span class="ewa-smsplus-optional"><?php esc_html_e( 'optional', 'smsplus-for-woocommerce' ); ?></span></h2>
	</header>
	<div class="ewa-smsplus-step-body">
		<p class="description"><?php esc_html_e( 'Sent only while the parcel still waits, and only after the previous reminder reached the customer. They stop as soon as the parcel is collected or the order leaves the pickup status.', 'smsplus-for-woocommerce' ); ?></p>
		<?php foreach ( $pickup['repeats'] as $ewa_smsplus_index => $ewa_smsplus_repeat ) : ?>
			<?php $ewa_smsplus_base = $form . '[pickup_repeats][' . $ewa_smsplus_index . ']'; ?>
			<details class="ewa-smsplus-repeat" data-ewa-repeat<?php echo $ewa_smsplus_repeat['enabled'] ? ' open' : ''; ?>>
				<summary>
					<label class="ewa-smsplus-switch" data-ewa-repeat-switch>
						<input type="hidden" name="<?php echo esc_attr( $ewa_smsplus_base . '[enabled]' ); ?>" value="0">
						<input type="checkbox" role="switch" id="<?php echo esc_attr( 'ewa_smsplus_repeat_' . $ewa_smsplus_index . '_enabled' ); ?>" name="<?php echo esc_attr( $ewa_smsplus_base . '[enabled]' ); ?>" value="1" <?php checked( $ewa_smsplus_repeat['enabled'] ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Switch on', 'smsplus-for-woocommerce' ); ?></span>
					</label>
					<span class="ewa-smsplus-repeat-title">
						<strong class="ewa-smsplus-label">
							<?php
							/* translators: %s: reminder number, such as 2 for the second reminder. */
							echo esc_html( sprintf( __( 'Pickup reminder no. %s', 'smsplus-for-woocommerce' ), number_format_i18n( $ewa_smsplus_repeat['number'] ) ) );
							?>
						</strong>
						<span class="description"><?php echo esc_html( $ewa_smsplus_repeat['when'] ); ?> &middot; <span data-ewa-repeat-meta><?php echo esc_html( $ewa_smsplus_repeat['meta'] ); ?></span></span>
					</span>
					<span class="ewa-smsplus-repeat-chevron" aria-hidden="true"></span>
				</summary>
				<div class="ewa-smsplus-repeat-body">
					<div class="ewa-smsplus-inline">
						<label for="<?php echo esc_attr( 'ewa_smsplus_repeat_' . $ewa_smsplus_index . '_days' ); ?>"><?php esc_html_e( 'Send after', 'smsplus-for-woocommerce' ); ?></label>
						<input type="number" id="<?php echo esc_attr( 'ewa_smsplus_repeat_' . $ewa_smsplus_index . '_days' ); ?>" name="<?php echo esc_attr( $ewa_smsplus_base . '[days]' ); ?>" value="<?php echo esc_attr( (string) $ewa_smsplus_repeat['days'] ); ?>" min="1" max="30" step="1" class="small-text">
						<span><?php esc_html_e( 'days after the previous reminder', 'smsplus-for-woocommerce' ); ?></span>
					</div>
					<?php
					$ewa_smsplus_editor = [
						'id'           => 'ewa_smsplus_repeat_' . $ewa_smsplus_index . '_message',
						'name'         => $ewa_smsplus_base . '[message]',
						'label'        => __( 'Message text', 'smsplus-for-woocommerce' ),
						'value'        => $ewa_smsplus_repeat['message'],
						'preview'      => $ewa_smsplus_repeat['preview'],
						'summary'      => $ewa_smsplus_repeat['summary'],
						'segments'     => $ewa_smsplus_repeat['segments'],
						'rows'         => 3,
						'placeholders' => [ 'first_name', 'order_number', 'tracking_number', 'courier_name', 'pickup_location', 'days_waiting', 'site_name' ],
					];
					require __DIR__ . '/message-editor.php';
					?>
				</div>
			</details>
		<?php endforeach; ?>
	</div>
</section>

<section class="ewa-smsplus-card ewa-smsplus-step-card" aria-labelledby="ewa-smsplus-step-5-title">
	<header class="ewa-smsplus-card-head">
		<h2 id="ewa-smsplus-step-5-title"><?php esc_html_e( 'Reminder sequence', 'smsplus-for-woocommerce' ); ?></h2>
	</header>
	<div class="ewa-smsplus-step-body">
		<div class="ewa-smsplus-overview">
			<strong><?php esc_html_e( 'What will happen', 'smsplus-for-woocommerce' ); ?></strong>
			<ul>
				<?php foreach ( $pickup['overview'] as $ewa_smsplus_line ) : ?>
					<li><?php echo esc_html( $ewa_smsplus_line ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<p class="ewa-smsplus-note"><?php esc_html_e( 'The summary shows the saved settings. Save your changes to update it.', 'smsplus-for-woocommerce' ); ?></p>
	</div>
</section>
</div>
