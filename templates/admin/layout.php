<?php
/**
 * Main WooCommerce settings area for SMSPlus for WooCommerce.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$ewa_smsplus_nav_icons = [
	'dashboard'     => 'dashicons-chart-bar',
	'notifications' => 'dashicons-email-alt',
	'pickup'        => 'dashicons-clock',
	'connections'   => 'dashicons-admin-links',
	'advanced'      => 'dashicons-admin-generic',
];
$ewa_smsplus_editable  = 'dashboard' !== $section;
if ( $wizard ) {
	require __DIR__ . '/wizard.php';
	return;
}
?>
<div class="ewa-smsplus-admin" data-ewa-transliterate="<?php echo esc_attr( $transliterate_latin ? '1' : '0' ); ?>">
	<header class="ewa-smsplus-header">
		<a href="<?php echo esc_url( $section_url( 'dashboard' ) ); ?>" class="ewa-smsplus-brand">
			<?php if ( '' !== $logo_url ) : ?>
				<img src="<?php echo esc_url( $logo_url ); ?>" alt="SMSPlus" width="183" height="58">
			<?php endif; ?>
			<span><?php esc_html_e( 'for WooCommerce', 'smsplus-for-woocommerce' ); ?></span>
		</a>
		<a href="<?php echo esc_url( $section_url( 'wizard' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Setup Wizard', 'smsplus-for-woocommerce' ); ?></a>
	</header>
	<div class="ewa-smsplus-shell">
		<aside class="ewa-smsplus-sidebar">
			<?php // WooCommerce applies negative margins to every nav element in its settings form. ?>
			<div class="ewa-smsplus-nav" role="navigation" aria-label="<?php esc_attr_e( 'SMSPlus for WooCommerce sections', 'smsplus-for-woocommerce' ); ?>">
				<?php foreach ( $sections as $ewa_smsplus_section_name => $ewa_smsplus_label ) : ?>
					<?php $ewa_smsplus_is_current = $section === $ewa_smsplus_section_name; ?>
					<a href="<?php echo esc_url( $section_url( $ewa_smsplus_section_name ) ); ?>"
						class="nav-tab<?php echo $ewa_smsplus_is_current ? ' nav-tab-active' : ''; ?>"
						<?php if ( $ewa_smsplus_is_current ) : ?>
							aria-current="page"
						<?php endif; ?>
						><span class="dashicons <?php echo esc_attr( $ewa_smsplus_nav_icons[ $ewa_smsplus_section_name ] ); ?>" aria-hidden="true"></span><?php echo esc_html( $ewa_smsplus_label ); ?>
						<?php if ( isset( $badges[ $ewa_smsplus_section_name ] ) ) : ?>
							<span class="ewa-smsplus-count" data-ewa-tab-count="<?php echo esc_attr( $ewa_smsplus_section_name ); ?>"><?php echo esc_html( $badges[ $ewa_smsplus_section_name ] ); ?></span>
						<?php elseif ( 'notifications' === $ewa_smsplus_section_name ) : ?>
							<span class="ewa-smsplus-count" data-ewa-tab-count="notifications" hidden></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</div>
			<a href="<?php echo esc_url( $section_url( 'wizard' ) ); ?>" class="button ewa-smsplus-sidebar-wizard"><?php esc_html_e( 'Setup Wizard', 'smsplus-for-woocommerce' ); ?> <span aria-hidden="true">↗</span></a>
			<div class="ewa-smsplus-partners">
				<h3><?php esc_html_e( 'Our partners', 'smsplus-for-woocommerce' ); ?></h3>
				<?php require __DIR__ . '/partners.php'; ?>
				<a href="https://error.bg/"><?php esc_html_e( 'More modules', 'smsplus-for-woocommerce' ); ?></a>
			</div>

	<?php
	$ewa_smsplus_step_title = sprintf(
		/* translators: 1: number of setup steps that are done, 2: total number of setup steps. */
		__( '%1$s of %2$s done', 'smsplus-for-woocommerce' ),
		number_format_i18n( $setup['done'] ),
		number_format_i18n( $setup['total'] )
	);
	$ewa_smsplus_state_labels = [
		'done'    => __( 'Done:', 'smsplus-for-woocommerce' ),
		'current' => __( 'Next step:', 'smsplus-for-woocommerce' ),
		'todo'    => '',
	];
	ob_start();
	?>
	<ol class="ewa-smsplus-steps">
		<?php foreach ( $setup['steps'] as $ewa_smsplus_step ) : ?>
			<li class="ewa-smsplus-step" data-state="<?php echo esc_attr( $ewa_smsplus_step['state'] ); ?>">
				<a href="<?php echo esc_url( $section_url( $ewa_smsplus_step['section'] ) ); ?>"
					<?php if ( 'current' === $ewa_smsplus_step['state'] ) : ?>
						aria-current="step"
					<?php endif; ?>
					>
					<span class="ewa-smsplus-step-num" aria-hidden="true"><?php echo 'done' === $ewa_smsplus_step['state'] ? '&#10003;' : esc_html( (string) $ewa_smsplus_step['number'] ); ?></span>
					<span class="ewa-smsplus-step-text">
						<strong>
							<?php if ( '' !== $ewa_smsplus_state_labels[ $ewa_smsplus_step['state'] ] ) : ?>
								<span class="screen-reader-text"><?php echo esc_html( $ewa_smsplus_state_labels[ $ewa_smsplus_step['state'] ] ); ?></span>
							<?php endif; ?>
							<?php echo esc_html( $ewa_smsplus_step['label'] ); ?>
						</strong>
						<small><?php echo esc_html( $ewa_smsplus_step['status'] ); ?></small>
					</span>
				</a>
			</li>
		<?php endforeach; ?>
	</ol>
	<?php $ewa_smsplus_step_list = (string) ob_get_clean(); ?>
	<?php if ( $setup['complete'] ) : ?>
		<details class="ewa-smsplus-setup is-complete">
			<summary><span class="ewa-smsplus-step-num" aria-hidden="true">&#10003;</span> <?php esc_html_e( 'All setup steps are done', 'smsplus-for-woocommerce' ); ?></summary>
			<?php echo $ewa_smsplus_step_list; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup built and escaped above. ?>
		</details>
	<?php else : ?>
		<details class="ewa-smsplus-setup">
			<summary><?php esc_html_e( 'Setup steps', 'smsplus-for-woocommerce' ); ?> <span class="ewa-smsplus-muted">&middot; <?php echo esc_html( $ewa_smsplus_step_title ); ?></span></summary>
			<?php echo $ewa_smsplus_step_list; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup built and escaped above. ?>
		</details>
	<?php endif; ?>

		</aside>
		<div class="ewa-smsplus-content">
			<div class="ewa-smsplus-page-head">
			<h2 class="ewa-smsplus-page-title"><?php echo esc_html( $sections[ $section ] ); ?></h2>

	<div class="ewa-smsplus-mode" data-ewa-mode="<?php echo esc_attr( $dry_run ? 'test' : 'live' ); ?>" role="status">
		<svg class="ewa-smsplus-mode-icon" width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M10 2 1.5 17h17L10 2Z" stroke-linejoin="round"/><path d="M10 8v4M10 14.5v.5"/></svg>
		<div class="ewa-smsplus-mode-text">
			<strong class="ewa-smsplus-mode-test"><?php esc_html_e( 'Test mode is ON', 'smsplus-for-woocommerce' ); ?></strong>
			<span class="screen-reader-text ewa-smsplus-mode-test"><?php esc_html_e( 'With a saved test key, SMSPlus simulates messages without delivering them or using credits.', 'smsplus-for-woocommerce' ); ?></span>
			<strong class="ewa-smsplus-mode-live"><?php esc_html_e( 'Sending to customers is ON', 'smsplus-for-woocommerce' ); ?></strong>
			<span class="screen-reader-text ewa-smsplus-mode-live"><?php esc_html_e( 'The messages switched on below are sent through SMSPlus.', 'smsplus-for-woocommerce' ); ?></span>
		</div>
		<?php if ( $ewa_smsplus_editable && 'connections' !== $section ) : ?>
			<?php require __DIR__ . '/mode-switch.php'; ?>
		<?php elseif ( ! $ewa_smsplus_editable ) : ?>
			<a class="button button-secondary" href="<?php echo esc_url( $section_url( 'pickup' ) ); ?>"><?php esc_html_e( 'Change', 'smsplus-for-woocommerce' ); ?></a>
		<?php endif; ?>
	</div>
			</div>
			<?php if ( $wizard_saved ) : ?>
				<div class="notice notice-success inline">
					<p><?php esc_html_e( 'Setup settings saved. Review sending readiness below.', 'smsplus-for-woocommerce' ); ?></p>
				</div>
			<?php endif; ?>
	<?php if ( $official_active ) : ?>
		<div class="notice notice-warning inline ewa-smsplus-official">
			<p><strong><?php esc_html_e( 'The official SMSPlus for WooCommerce plugin is also active.', 'smsplus-for-woocommerce' ); ?></strong>
			<?php esc_html_e( 'If both plugins send messages, customers may receive two SMS for the same order. Turn off the notifications in one of them.', 'smsplus-for-woocommerce' ); ?></p>
		</div>
	<?php endif; ?>


	<?php if ( 'connections' === $section ) : ?>
		<?php require __DIR__ . '/tab-connections.php'; ?>
	<?php elseif ( 'dashboard' === $section ) : ?>
		<?php require __DIR__ . '/tab-dashboard.php'; ?>
	<?php elseif ( 'advanced' === $section ) : ?>
		<?php require __DIR__ . '/tab-advanced.php'; ?>
	<?php elseif ( 'notifications' === $section ) : ?>
		<?php require __DIR__ . '/tab-notifications.php'; ?>
	<?php else : ?>
		<?php require __DIR__ . '/tab-pickup.php'; ?>
	<?php endif; ?>

	<?php if ( $ewa_smsplus_editable ) : ?>
		<div class="ewa-smsplus-savebar submit" data-ewa-savebar>
			<span class="ewa-smsplus-dirty" role="status"><span class="ewa-smsplus-dirty-dot" aria-hidden="true"></span><?php esc_html_e( 'Unsaved changes', 'smsplus-for-woocommerce' ); ?></span>
			<button type="submit" name="save" class="button button-primary woocommerce-save-button" value="<?php esc_attr_e( 'Save changes', 'smsplus-for-woocommerce' ); ?>"><?php esc_html_e( 'Save changes', 'smsplus-for-woocommerce' ); ?></button>
		</div>
	<?php endif; ?>
		</div>
	</div>
</div>
