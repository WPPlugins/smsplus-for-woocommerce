<?php
/**
 * Advanced section: sending window, Latin letters, excluded statuses and waybill lookup.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<div class="ewa-smsplus-grid ewa-smsplus-settings-grid">
	<section class="ewa-smsplus-card">
		<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'Sending rules', 'smsplus-for-woocommerce' ); ?></h2></header>
		<div class="ewa-smsplus-card-body">
			<?php WC_Admin_Settings::output_fields( array_values( array_filter( $fields, static fn ( array $field ): bool => 'ewa_smsplus_excluded_statuses' !== ( $field['id'] ?? '' ) ) ) ); ?>
		</div>
	</section>
	<section class="ewa-smsplus-card">
		<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'Excluded statuses', 'smsplus-for-woocommerce' ); ?></h2></header>
		<div class="ewa-smsplus-card-body">
			<?php WC_Admin_Settings::output_fields( array_values( array_filter( $fields, static fn ( array $field ): bool => in_array( $field['type'], [ 'title', 'sectionend' ], true ) || 'ewa_smsplus_excluded_statuses' === ( $field['id'] ?? '' ) ) ) ); ?>
		</div>
	</section>
	<section class="ewa-smsplus-card">
		<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'Working days and holidays', 'smsplus-for-woocommerce' ); ?></h2></header>
		<div class="ewa-smsplus-card-body"><?php require __DIR__ . '/closed-days.php'; ?></div>
	</section>
	<section class="ewa-smsplus-card">
		<header class="ewa-smsplus-card-head"><h2><?php esc_html_e( 'Developer settings', 'smsplus-for-woocommerce' ); ?></h2></header>
		<div class="ewa-smsplus-card-body">
			<details class="ewa-smsplus-disclosure">
				<summary><?php esc_html_e( 'For advanced users', 'smsplus-for-woocommerce' ); ?></summary>
				<?php WC_Admin_Settings::output_fields( $expert_fields ); ?>
			</details>
		</div>
	</section>
</div>
