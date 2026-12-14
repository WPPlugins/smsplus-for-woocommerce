<?php
/**
 * Dashboard: delivery overview, history and workflow controls.
 *
 * @package Ewa\SmsPlusReminder\Admin
 */

declare(strict_types=1);

use Ewa\SmsPlusReminder\Storage\DispatchClaims;
use Ewa\SmsPlusReminder\Storage\LogRepository;

defined( 'ABSPATH' ) || exit;

$ewa_smsplus_courier_names = [
	'speedy'   => 'Speedy',
	'econt'    => 'Econt',
	'boxnow'   => 'BOX NOW',
	'pigeon'   => 'Pigeon Express',
	'fallback' => __( 'WooCommerce', 'smsplus-for-woocommerce' ),
];
$ewa_smsplus_skip_reasons  = [
	'courier_unknown' => __( 'The courier did not answer, so it will be tried again', 'smsplus-for-woocommerce' ),
	'no_phone'        => __( 'There is no valid phone number in the order', 'smsplus-for-woocommerce' ),
	'status_changed'  => __( 'The order changed status', 'smsplus-for-woocommerce' ),
	'empty_message'   => __( 'The message text was empty', 'smsplus-for-woocommerce' ),
	'order_missing'   => __( 'The order no longer exists', 'smsplus-for-woocommerce' ),
];
$ewa_smsplus_actions       = [
	'ewa_smsplus_run_check'          => $dry_run
		? __( 'Check pickup reminders now (test)', 'smsplus-for-woocommerce' )
		: __( 'Send due reminders', 'smsplus-for-woocommerce' ),
	'ewa_smsplus_sync_statuses'      => __( 'Refresh delivery statuses', 'smsplus-for-woocommerce' ),
	'ewa_smsplus_clear_test_history' => __( 'Clear test history', 'smsplus-for-woocommerce' ),
	'ewa_smsplus_purge_logs'         => __( 'Clear records older than 90 days', 'smsplus-for-woocommerce' ),
];
$ewa_smsplus_findings      = [
	'courier_disagrees' => __( 'The courier reports another shipment state', 'smsplus-for-woocommerce' ),
	'store_lags'        => __( 'The courier reports the parcel is awaiting pickup', 'smsplus-for-woocommerce' ),
	'no_waybill'        => __( 'No waybill found', 'smsplus-for-woocommerce' ),
];
// One entry per status group: pill class, label, and the path of a 12px icon.
$ewa_smsplus_groups = [
	'delivered' => [
		'class' => 'del',
		'label' => __( 'Delivered', 'smsplus-for-woocommerce' ),
		'icon'  => 'M2 6.5l2.5 2.5L10 3',
	],
	'awaiting'  => [
		'class' => 'sent',
		'label' => __( 'Awaiting confirmation', 'smsplus-for-woocommerce' ),
		'icon'  => 'M1.5 6a4.5 4.5 0 1 0 9 0a4.5 4.5 0 1 0 -9 0M6 3.5V6l1.8 1.2',
	],
	'failed'    => [
		'class' => 'fail',
		'label' => __( 'Failed', 'smsplus-for-woocommerce' ),
		'icon'  => 'M3 3l6 6M9 3l-6 6',
	],
	'skipped'   => [
		'class' => 'skip',
		'label' => __( 'Not sent', 'smsplus-for-woocommerce' ),
		'icon'  => 'M3 6h6',
	],
	'test'      => [
		'class' => 'test',
		'label' => __( 'Test', 'smsplus-for-woocommerce' ),
		'icon'  => 'M4 2h4M5 2v3L2.5 10h7L7 5V2',
	],
];

$ewa_smsplus_totals       = $stats['totals'];
$ewa_smsplus_period       = (int) $history_view['period'];
$ewa_smsplus_page_count   = max( 1, (int) ceil( $history['total'] / max( 1, $history['per_page'] ) ) );
$ewa_smsplus_history_page = min( $history['page'], $ewa_smsplus_page_count );
$ewa_smsplus_page_url     = static fn ( int $page ): string => $section_url( 'dashboard', $history_view['args'] + ( $page > 1 ? [ 'ewa_smsplus_history_page' => (string) $page ] : [] ) );
$ewa_smsplus_filtered     = '' !== $history_view['order'] || '' !== $history_view['status'] || '' !== $history_view['kind'];
$ewa_smsplus_period_args  = array_diff_key( $history_view['args'], [ 'ewa_smsplus_period' => true ] );
$ewa_smsplus_reset_args   = array_intersect_key( $history_view['args'], [ 'ewa_smsplus_period' => true ] );
$ewa_smsplus_number       = static fn ( float $value ): string => rtrim( rtrim( number_format( $value, 1, '.', '' ), '0' ), '.' );
$ewa_smsplus_percent      = static fn ( int $part, int $whole ): int => $whole > 0 ? (int) round( $part * 100 / $whole ) : 0;
$ewa_smsplus_kind_label   = static function ( string $state ) use ( $statuses ): string {
	if ( str_starts_with( $state, DispatchClaims::NOTICE_PREFIX ) ) {
		$key = substr( $state, strlen( DispatchClaims::NOTICE_PREFIX ) );
		/* translators: %s: store status name, or "New order". */
		return sprintf( __( 'Notification: %s', 'smsplus-for-woocommerce' ), $statuses[ $key ] ?? $key );
	}
	if ( str_starts_with( $state, DispatchClaims::REPEAT_PREFIX ) ) {
		/* translators: %s: reminder number, such as 2 for the second reminder. */
		return sprintf( __( 'Pickup reminder no. %s', 'smsplus-for-woocommerce' ), substr( $state, strlen( DispatchClaims::REPEAT_PREFIX ) ) );
	}
	if ( '' === $state ) {
		/* translators: %s: reminder number, such as 2 for the second reminder. */
		return sprintf( __( 'Pickup reminder no. %s', 'smsplus-for-woocommerce' ), '1' );
	}
	return __( 'Pickup reminder', 'smsplus-for-woocommerce' );
};
// Print a list of horizontal bars; each row is [ label, count ].
$ewa_smsplus_bars = static function ( array $rows, string $series ) use ( $ewa_smsplus_percent ): void {
	$max = max( 1, ...array_column( $rows, 1 ) );
	echo '<ul class="ewa-smsplus-hbars">';
	foreach ( $rows as $row ) {
		?>
		<li>
			<span><?php echo esc_html( $row[0] ); ?></span>
			<span class="ewa-smsplus-hbar-count"><?php echo esc_html( number_format_i18n( $row[1] ) ); ?></span>
			<span class="ewa-smsplus-track"><span class="ewa-smsplus-fill" data-series="<?php echo esc_attr( $series ); ?>" style="width: <?php echo esc_attr( (string) $ewa_smsplus_percent( $row[1], $max ) ); ?>%"></span></span>
		</li>
		<?php
	}
	echo '</ul>';
};

// Keep the longest window readable by grouping three calendar days into each column.
$ewa_smsplus_plot   = [];
$ewa_smsplus_span   = 90 === $ewa_smsplus_period ? 3 : 1;
$ewa_smsplus_cursor = current_datetime()->setTimestamp( (int) $history_view['since'] );
for ( $ewa_smsplus_i = 0; $ewa_smsplus_i < $ewa_smsplus_period; $ewa_smsplus_i++ ) {
	$ewa_smsplus_bucket                                  = intdiv( $ewa_smsplus_i, $ewa_smsplus_span );
	$ewa_smsplus_timestamp                               = $ewa_smsplus_cursor->getTimestamp();
	$ewa_smsplus_plot[ $ewa_smsplus_bucket ]['from']   ??= $ewa_smsplus_timestamp;
	$ewa_smsplus_plot[ $ewa_smsplus_bucket ]['to']       = $ewa_smsplus_timestamp;
	$ewa_smsplus_plot[ $ewa_smsplus_bucket ]['counts'] ??= [];
	foreach ( $stats['days'][ $ewa_smsplus_cursor->format( 'Y-m-d' ) ] ?? [] as $ewa_smsplus_group => $ewa_smsplus_count ) {
		$ewa_smsplus_plot[ $ewa_smsplus_bucket ]['counts'][ $ewa_smsplus_group ] = ( $ewa_smsplus_plot[ $ewa_smsplus_bucket ]['counts'][ $ewa_smsplus_group ] ?? 0 ) + (int) $ewa_smsplus_count;
	}
	$ewa_smsplus_cursor = $ewa_smsplus_cursor->modify( '+1 day' );
}
$ewa_smsplus_peak = 1;
foreach ( $ewa_smsplus_plot as $ewa_smsplus_column ) {
	$ewa_smsplus_peak = max( $ewa_smsplus_peak, array_sum( $ewa_smsplus_column['counts'] ) );
}
// Round the axis up to four equal steps of 1, 2 or 5 times a power of ten.
$ewa_smsplus_step = 1;
foreach ( [ 1, 10, 100, 1000, 10000, 100000 ] as $ewa_smsplus_scale ) {
	foreach ( [ 1, 2, 5 ] as $ewa_smsplus_unit ) {
		if ( $ewa_smsplus_unit * $ewa_smsplus_scale * 4 >= $ewa_smsplus_peak ) {
			$ewa_smsplus_step = $ewa_smsplus_unit * $ewa_smsplus_scale;
			break 2;
		}
	}
	$ewa_smsplus_step = 10 * $ewa_smsplus_scale;
}
$ewa_smsplus_axis_max    = $ewa_smsplus_step * 4;
$ewa_smsplus_series      = [
	'delivered' => $ewa_smsplus_groups['delivered']['label'],
	'awaiting'  => __( 'Sent, awaiting confirmation', 'smsplus-for-woocommerce' ),
	'failed'    => $ewa_smsplus_groups['failed']['label'],
	'skipped'   => $ewa_smsplus_groups['skipped']['label'],
	'test'      => $ewa_smsplus_groups['test']['label'],
];
$ewa_smsplus_day_count   = count( $ewa_smsplus_plot );
$ewa_smsplus_slot        = 604 / max( 1, $ewa_smsplus_day_count );
$ewa_smsplus_bar_width   = max( 1.0, min( $ewa_smsplus_slot - 2, 48.0 ) );
$ewa_smsplus_chart_label = match ( $ewa_smsplus_period ) {
	1 => __( 'SMS messages today, by status', 'smsplus-for-woocommerce' ),
	90 => __( 'SMS messages for the last 90 days, grouped by three days and status', 'smsplus-for-woocommerce' ),
	/* translators: %s: number of days. */
	default => sprintf( __( 'SMS messages per day for the last %s days, by status', 'smsplus-for-woocommerce' ), number_format_i18n( $ewa_smsplus_period ) ),
};
$ewa_smsplus_accepted  = (int) $ewa_smsplus_totals['accepted'];
$ewa_smsplus_kpis      = [
	[
		'series' => 'awaiting',
		'label'  => __( 'Accepted by SMSPlus', 'smsplus-for-woocommerce' ),
		'value'  => $ewa_smsplus_accepted,
		'note'   => '',
	],
	[
		'series' => 'awaiting',
		'label'  => __( 'Awaiting confirmation', 'smsplus-for-woocommerce' ),
		'value'  => (int) $ewa_smsplus_totals['awaiting'],
		'note'   => '',
	],
	[
		'series' => 'delivered',
		'label'  => __( 'Delivered', 'smsplus-for-woocommerce' ),
		'value'  => (int) $ewa_smsplus_totals['delivered'],
		'note'   => $ewa_smsplus_accepted > 0
			/* translators: %s: percentage of sent messages. */
			? sprintf( __( '%s%% of sent', 'smsplus-for-woocommerce' ), number_format_i18n( $ewa_smsplus_percent( (int) $ewa_smsplus_totals['delivered'], $ewa_smsplus_accepted ) ) )
			: '',
	],
	[
		'series' => 'failed',
		'label'  => __( 'Failed', 'smsplus-for-woocommerce' ),
		'value'  => (int) $ewa_smsplus_totals['failed'],
		'note'   => '',
	],
];
$ewa_smsplus_secondary = [
	[
		'series' => 'parts',
		'label'  => __( 'Live SMS segments', 'smsplus-for-woocommerce' ),
		'value'  => (int) $ewa_smsplus_totals['segments'],
		'note'   => '',
	],
	[
		'series' => 'test',
		'label'  => __( 'Simulations', 'smsplus-for-woocommerce' ),
		'value'  => (int) $ewa_smsplus_totals['test'],
		'note'   => sprintf(
			/* translators: %s: number of SMS segments recorded in simulations. */
			__( 'Test SMS segments: %s', 'smsplus-for-woocommerce' ),
			number_format_i18n( (int) $ewa_smsplus_totals['test_segments'] )
		),
	],
];
$ewa_smsplus_kind_rows = [];
foreach ( $stats['kinds'] as $ewa_smsplus_state => $ewa_smsplus_count ) {
	$ewa_smsplus_kind_rows[] = [ $ewa_smsplus_kind_label( (string) $ewa_smsplus_state ), (int) $ewa_smsplus_count ];
}
$ewa_smsplus_reason_rows = [];
foreach ( $stats['reasons'] as $ewa_smsplus_code => $ewa_smsplus_count ) {
	$ewa_smsplus_reason_rows[] = [ $ewa_smsplus_skip_reasons[ (string) $ewa_smsplus_code ] ?? __( 'Another reason', 'smsplus-for-woocommerce' ), (int) $ewa_smsplus_count ];
}
?>
<?php if ( $circuit['tripped'] ) : ?>
	<div class="notice notice-warning is-dismissible ewa-smsplus-pause" data-ewa-action="ewa_smsplus_reset_circuit_breaker">
		<p>
			<strong><?php esc_html_e( 'Sending is paused.', 'smsplus-for-woocommerce' ); ?></strong>
			<?php
			printf(
				/* translators: %d is the SMSPlus HTTP response status. */
				esc_html__( 'SMSPlus returned HTTP %d. Check the API key or available credit before resuming sending.', 'smsplus-for-woocommerce' ),
				(int) $circuit['code']
			);
			?>
		</p>
		<p><button type="button" class="button button-primary" data-ewa-submit><?php esc_html_e( 'Resume automatic sending', 'smsplus-for-woocommerce' ); ?></button></p>
		<p class="ewa-smsplus-result" role="status" data-ewa-result></p>
		<a hidden data-ewa-refresh href="<?php echo esc_url( $section_url( 'dashboard' ) ); ?>"><?php esc_html_e( 'Refresh history', 'smsplus-for-woocommerce' ); ?></a>
	</div>
<?php endif; ?>

<?php
$ewa_smsplus_account = $credits['account'] ?? [];
?>
<div class="ewa-smsplus-credits" data-ewa-credits="<?php echo esc_attr( (string) ( $credits['state'] ?? 'test' ) ); ?>" role="status">
	<?php if ( 'ok' === ( $credits['state'] ?? '' ) ) : ?>
		<span class="ewa-smsplus-credits-label"><?php esc_html_e( 'SMS credits left', 'smsplus-for-woocommerce' ); ?></span>
		<strong class="ewa-smsplus-credits-value"><?php echo esc_html( number_format_i18n( (int) $ewa_smsplus_account['credits'] ) ); ?></strong>
		<span class="ewa-smsplus-muted">
			<?php
			$ewa_smsplus_credit_notes = [];
			if ( null !== $ewa_smsplus_account['monthly_plan'] ) {
				/* translators: %s: number of SMS credits in the monthly plan. */
				$ewa_smsplus_credit_notes[] = sprintf( __( 'Monthly credits: %s', 'smsplus-for-woocommerce' ), number_format_i18n( (int) $ewa_smsplus_account['monthly_plan'] ) );
			}
			if ( null !== $ewa_smsplus_account['credits_reset_date'] ) {
				/* translators: %s: next date credits are reset (YYYY-MM-DD). */
				$ewa_smsplus_credit_notes[] = sprintf( __( 'Next credit reset: %s', 'smsplus-for-woocommerce' ), $ewa_smsplus_account['credits_reset_date'] );
			}
			if ( false === $ewa_smsplus_account['sms_enabled'] ) {
				$ewa_smsplus_credit_notes[] = __( 'Sending is disabled in this SMSPlus account.', 'smsplus-for-woocommerce' );
			}
			echo esc_html( implode( ' · ', $ewa_smsplus_credit_notes ) );
			?>
		</span>
	<?php elseif ( 'error' === ( $credits['state'] ?? '' ) ) : ?>
		<span class="ewa-smsplus-credits-label"><?php esc_html_e( 'SMS credits left', 'smsplus-for-woocommerce' ); ?></span>
		<span>
			<?php
			echo esc_html(
				( $credits['code'] ?? 0 ) > 0
					/* translators: %d: HTTP status code from SMSPlus. */
					? sprintf( __( 'SMSPlus did not return the credit balance (HTTP %d).', 'smsplus-for-woocommerce' ), (int) $credits['code'] )
					: __( 'WordPress could not reach SMSPlus. Try again or check the server connection.', 'smsplus-for-woocommerce' )
			);
			?>
		</span>
	<?php elseif ( 'no_key' === ( $credits['state'] ?? '' ) ) : ?>
		<span class="ewa-smsplus-credits-label"><?php esc_html_e( 'SMS credits left', 'smsplus-for-woocommerce' ); ?></span>
		<a href="<?php echo esc_url( $section_url( 'connections' ) ); ?>"><?php esc_html_e( 'Save the live SMSPlus API key to see your credits.', 'smsplus-for-woocommerce' ); ?></a>
	<?php else : ?>
		<strong class="ewa-smsplus-credits-label"><?php esc_html_e( 'Test mode', 'smsplus-for-woocommerce' ); ?></strong>
		<span><?php esc_html_e( 'Messages are simulated. SMS credits and delivery data are real only with the live API key.', 'smsplus-for-woocommerce' ); ?></span>
	<?php endif; ?>
</div>

<div class="ewa-smsplus-top">
	<p class="ewa-smsplus-top-title">
		<strong><?php esc_html_e( 'What happened to the SMS messages', 'smsplus-for-woocommerce' ); ?></strong>
		<span class="ewa-smsplus-muted">
			<?php
			echo esc_html(
				1 === $ewa_smsplus_period
					? __( 'for today', 'smsplus-for-woocommerce' )
					/* translators: %s: number of days. */
					: sprintf( __( 'for the last %s days', 'smsplus-for-woocommerce' ), number_format_i18n( $ewa_smsplus_period ) )
			);
			?>
		</span>
	</p>
	<label class="ewa-smsplus-period-picker" data-ewa-period-picker hidden>
		<span class="screen-reader-text"><?php esc_html_e( 'Period', 'smsplus-for-woocommerce' ); ?></span>
		<select class="wc-settings-prevent-change-event" data-ewa-period>
			<?php foreach ( $history_view['periods'] as $ewa_smsplus_days => $ewa_smsplus_label ) : ?>
				<option value="<?php echo esc_url( $section_url( 'dashboard', $ewa_smsplus_period_args + ( 30 !== $ewa_smsplus_days ? [ 'ewa_smsplus_period' => (string) $ewa_smsplus_days ] : [] ) ) ); ?>" <?php selected( $ewa_smsplus_days, $ewa_smsplus_period ); ?>><?php echo esc_html( $ewa_smsplus_label ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<div class="ewa-smsplus-seg ewa-smsplus-period" data-ewa-period-fallback role="navigation" aria-label="<?php esc_attr_e( 'Period', 'smsplus-for-woocommerce' ); ?>">
		<?php foreach ( $history_view['periods'] as $ewa_smsplus_days => $ewa_smsplus_label ) : ?>
			<a href="<?php echo esc_url( $section_url( 'dashboard', $ewa_smsplus_period_args + ( 30 !== $ewa_smsplus_days ? [ 'ewa_smsplus_period' => (string) $ewa_smsplus_days ] : [] ) ) ); ?>"<?php echo $ewa_smsplus_days === $ewa_smsplus_period ? ' aria-current="true" aria-pressed="true"' : ' aria-pressed="false"'; ?>><?php echo esc_html( $ewa_smsplus_label ); ?></a>
		<?php endforeach; ?>
	</div>
</div>

<dl class="ewa-smsplus-kpis">
	<?php foreach ( $ewa_smsplus_kpis as $ewa_smsplus_kpi ) : ?>
		<div class="ewa-smsplus-kpi">
			<dt><span class="ewa-smsplus-dot" data-series="<?php echo esc_attr( $ewa_smsplus_kpi['series'] ); ?>"></span><?php echo esc_html( $ewa_smsplus_kpi['label'] ); ?></dt>
			<dd><?php echo esc_html( number_format_i18n( $ewa_smsplus_kpi['value'] ) ); ?></dd>
			<dd class="ewa-smsplus-kpi-strip" aria-hidden="true" style="--ewa-kpi-progress:<?php echo esc_attr( (string) min( 100, $ewa_smsplus_percent( $ewa_smsplus_kpi['value'], $ewa_smsplus_accepted ) ) ); ?>%"></dd>
			<dd class="ewa-smsplus-kpi-note"><?php echo esc_html( $ewa_smsplus_kpi['note'] ); ?></dd>
		</div>
	<?php endforeach; ?>
</dl>

<div class="ewa-smsplus-charts">
	<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-daily-title">
		<header class="ewa-smsplus-card-head">
			<h2 id="ewa-smsplus-daily-title"><?php esc_html_e( 'SMS activity', 'smsplus-for-woocommerce' ); ?></h2>
			<span class="ewa-smsplus-total"><?php esc_html_e( 'hover a bar for exact numbers', 'smsplus-for-woocommerce' ); ?></span>
		</header>
		<div class="ewa-smsplus-card-body">
			<svg class="ewa-smsplus-chart" viewBox="0 0 640 200" width="100%" role="img" aria-label="<?php echo esc_attr( $ewa_smsplus_chart_label ); ?>">
				<defs>
					<pattern id="ewa-chart-pixels" width="1" height="8" patternUnits="userSpaceOnUse">
						<rect width="1" height="8" fill="#fff" opacity="0.35"></rect>
						<rect width="1" height="6.5" fill="#fff"></rect>
					</pattern>
					<mask id="ewa-chart-bars" x="0" y="0" width="640" height="200" maskUnits="userSpaceOnUse">
						<rect width="640" height="200" fill="url(#ewa-chart-pixels)"></rect>
					</mask>
				</defs>
				<g class="ewa-smsplus-chart-grid">
					<?php for ( $ewa_smsplus_tick = 0; $ewa_smsplus_tick <= 4; $ewa_smsplus_tick++ ) : ?>
						<?php $ewa_smsplus_y = 170 - $ewa_smsplus_tick * 37.5; ?>
						<line x1="32" x2="636" y1="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_y ) ); ?>" y2="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_y ) ); ?>"<?php echo 0 === $ewa_smsplus_tick ? ' data-base="true"' : ''; ?> />
						<text x="26" y="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_y + 4 ) ); ?>" text-anchor="end"><?php echo esc_html( number_format_i18n( $ewa_smsplus_tick * $ewa_smsplus_step ) ); ?></text>
					<?php endfor; ?>
				</g>
				<g mask="url(#ewa-chart-bars)">
					<?php
					foreach ( $ewa_smsplus_plot as $ewa_smsplus_index => $ewa_smsplus_column ) :
						$ewa_smsplus_x      = 32 + $ewa_smsplus_index * $ewa_smsplus_slot + ( $ewa_smsplus_slot - $ewa_smsplus_bar_width ) / 2;
						$ewa_smsplus_bottom = 170.0;
						$ewa_smsplus_date   = wp_date( 'j M Y', $ewa_smsplus_column['from'] );
						if ( $ewa_smsplus_column['to'] !== $ewa_smsplus_column['from'] ) {
							$ewa_smsplus_date .= ' – ' . wp_date( 'j M Y', $ewa_smsplus_column['to'] );
						}
						?>
						<rect aria-hidden="true" fill="#dfe2ee" x="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_x ) ); ?>" y="20" width="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_bar_width ) ); ?>" height="150"></rect>
						<?php
						foreach ( $ewa_smsplus_series as $ewa_smsplus_group => $ewa_smsplus_name ) :
							$ewa_smsplus_value = $ewa_smsplus_column['counts'][ $ewa_smsplus_group ] ?? 0;
							if ( $ewa_smsplus_value <= 0 ) {
								continue;
							}
							$ewa_smsplus_height  = $ewa_smsplus_value / $ewa_smsplus_axis_max * 150;
							$ewa_smsplus_bottom -= $ewa_smsplus_height;
							?>
							<rect data-series="<?php echo esc_attr( $ewa_smsplus_group ); ?>" x="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_x ) ); ?>" y="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_bottom ) ); ?>" width="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_bar_width ) ); ?>" height="<?php echo esc_attr( $ewa_smsplus_number( $ewa_smsplus_height ) ); ?>"><title><?php echo esc_html( $ewa_smsplus_date . ': ' . $ewa_smsplus_name . ' ' . number_format_i18n( $ewa_smsplus_value ) ); ?></title></rect>
						<?php endforeach; ?>
					<?php endforeach; ?>
				</g>
				<?php
				foreach ( array_unique( [ 0, (int) floor( ( $ewa_smsplus_day_count - 1 ) / 2 ), $ewa_smsplus_day_count - 1 ] ) as $ewa_smsplus_at ) :
					if ( 1 === $ewa_smsplus_day_count || ( $ewa_smsplus_at > 0 && $ewa_smsplus_at < $ewa_smsplus_day_count - 1 ) ) {
						$ewa_smsplus_anchor  = 'middle';
						$ewa_smsplus_label_x = 32 + $ewa_smsplus_at * $ewa_smsplus_slot + $ewa_smsplus_slot / 2;
					} elseif ( 0 === $ewa_smsplus_at ) {
						$ewa_smsplus_anchor  = 'start';
						$ewa_smsplus_label_x = 32;
					} else {
						$ewa_smsplus_anchor  = 'end';
						$ewa_smsplus_label_x = 636;
					}
					?>
					<text x="<?php echo esc_attr( $ewa_smsplus_number( (float) $ewa_smsplus_label_x ) ); ?>" y="190" text-anchor="<?php echo esc_attr( $ewa_smsplus_anchor ); ?>"><?php echo esc_html( wp_date( 'j M', $ewa_smsplus_plot[ $ewa_smsplus_at ][ $ewa_smsplus_day_count - 1 === $ewa_smsplus_at ? 'to' : 'from' ] ) ); ?></text>
				<?php endforeach; ?>
			</svg>
			<ul class="ewa-smsplus-legend">
				<?php foreach ( $ewa_smsplus_series as $ewa_smsplus_group => $ewa_smsplus_name ) : ?>
					<?php if ( 'test' !== $ewa_smsplus_group || (int) $ewa_smsplus_totals['test'] > 0 ) : ?>
						<li><span class="ewa-smsplus-dot" data-series="<?php echo esc_attr( $ewa_smsplus_group ); ?>"></span><?php echo esc_html( $ewa_smsplus_name ); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		</div>
	</section>

	<div class="ewa-smsplus-charts-side">
		<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-kinds-title">
			<header class="ewa-smsplus-card-head"><h2 id="ewa-smsplus-kinds-title"><?php esc_html_e( 'Live activity by message type', 'smsplus-for-woocommerce' ); ?></h2></header>
			<div class="ewa-smsplus-card-body">
				<?php if ( [] === $ewa_smsplus_kind_rows ) : ?>
					<p class="ewa-smsplus-muted"><?php esc_html_e( 'No messages in this period.', 'smsplus-for-woocommerce' ); ?></p>
				<?php else : ?>
					<?php $ewa_smsplus_bars( $ewa_smsplus_kind_rows, 'awaiting' ); ?>
				<?php endif; ?>
				<?php foreach ( $ewa_smsplus_secondary as $ewa_smsplus_metric ) : ?>
					<p class="ewa-smsplus-statline"><span><?php echo esc_html( $ewa_smsplus_metric['label'] ); ?></span><strong><?php echo esc_html( number_format_i18n( $ewa_smsplus_metric['value'] ) ); ?></strong></p>
					<?php if ( '' !== $ewa_smsplus_metric['note'] ) : ?>
						<p class="description"><?php echo esc_html( $ewa_smsplus_metric['note'] ); ?></p>
					<?php endif; ?>
				<?php endforeach; ?>

			</div>
		</section>
	</div>
</div>

<div class="ewa-smsplus-grid ewa-smsplus-overview-secondary">

		<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-reasons-title">
			<header class="ewa-smsplus-card-head"><h2 id="ewa-smsplus-reasons-title"><?php esc_html_e( 'Why some were not sent', 'smsplus-for-woocommerce' ); ?></h2></header>
			<div class="ewa-smsplus-card-body">
				<p class="ewa-smsplus-statline"><span><?php esc_html_e( 'Not sent', 'smsplus-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $ewa_smsplus_totals['skipped'] ) ); ?></strong></p>
				<?php if ( [] === $ewa_smsplus_reason_rows ) : ?>
					<p class="ewa-smsplus-muted"><?php esc_html_e( 'Nothing was skipped in this period.', 'smsplus-for-woocommerce' ); ?></p>
				<?php else : ?>
					<?php $ewa_smsplus_bars( $ewa_smsplus_reason_rows, 'skipped' ); ?>
				<?php endif; ?>
			</div>
		</section>
	<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-readiness-title">
		<header class="ewa-smsplus-card-head"><h2 id="ewa-smsplus-readiness-title"><?php esc_html_e( 'System readiness', 'smsplus-for-woocommerce' ); ?></h2></header>
		<div class="ewa-smsplus-card-body">
			<p class="ewa-smsplus-statline"><span>SMSPlus API</span><strong><?php echo esc_html( $api_key_saved ? __( 'API key saved', 'smsplus-for-woocommerce' ) : __( 'No API key', 'smsplus-for-woocommerce' ) ); ?></strong></p>
			<p class="ewa-smsplus-statline"><span><?php esc_html_e( 'Connected couriers', 'smsplus-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( count( $connected ) ) ); ?> / 4</strong></p>
			<p class="ewa-smsplus-statline"><span><?php esc_html_e( 'Sending mode', 'smsplus-for-woocommerce' ); ?></span><strong><?php echo esc_html( $dry_run ? __( 'Test mode', 'smsplus-for-woocommerce' ) : __( 'Sending to customers is ON', 'smsplus-for-woocommerce' ) ); ?></strong></p>
			<a href="<?php echo esc_url( $section_url( 'connections' ) ); ?>" class="button"><?php esc_html_e( 'Manage integrations', 'smsplus-for-woocommerce' ); ?></a>
		</div>
	</section>
</div>

<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-history-title">
	<header class="ewa-smsplus-card-head ewa-smsplus-history-head">
		<h2 id="ewa-smsplus-history-title"><?php esc_html_e( 'SMS history', 'smsplus-for-woocommerce' ); ?></h2>
		<span class="ewa-smsplus-total">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: number of history records. */
					_n( '%s record', '%s records', (int) $history['total'], 'smsplus-for-woocommerce' ),
					number_format_i18n( (int) $history['total'] )
				)
			);
			?>
		</span>
		<div class="ewa-smsplus-actions">
			<?php foreach ( $ewa_smsplus_actions as $ewa_smsplus_action => $ewa_smsplus_title ) : ?>
				<?php $ewa_smsplus_clear_test = 'ewa_smsplus_clear_test_history' === $ewa_smsplus_action; ?>
				<?php $ewa_smsplus_confirmation = $ewa_smsplus_clear_test ? __( 'Permanently remove all SMS simulations from the history?', 'smsplus-for-woocommerce' ) : ''; ?>
				<div data-ewa-action="<?php echo esc_attr( $ewa_smsplus_action ); ?>" data-ewa-confirm="<?php echo esc_attr( $ewa_smsplus_confirmation ); ?>">
					<button type="button" class="button button-secondary button-small<?php echo $ewa_smsplus_clear_test || 'ewa_smsplus_purge_logs' === $ewa_smsplus_action ? ' ewa-smsplus-danger' : ''; ?>" data-ewa-submit><?php echo esc_html( $ewa_smsplus_title ); ?></button>
					<p class="ewa-smsplus-result" role="status" data-ewa-result></p>
					<a hidden data-ewa-refresh href="<?php echo esc_url( $section_url( 'dashboard', $history_view['args'] ) ); ?>"><?php esc_html_e( 'Refresh history', 'smsplus-for-woocommerce' ); ?></a>
				</div>
			<?php endforeach; ?>
		</div>
	</header>
	<div class="ewa-smsplus-toolbar ewa-smsplus-filters wc-settings-prevent-change-event" data-ewa-nodirty>
		<?php if ( isset( $history_view['args']['ewa_smsplus_period'] ) ) : ?>
			<input type="hidden" name="ewa_smsplus_period" form="ewa-smsplus-history-form" data-ewa-nodirty data-ewa-history-field value="<?php echo esc_attr( (string) $ewa_smsplus_period ); ?>">
		<?php endif; ?>
		<label class="ewa-smsplus-filter">
			<span><?php esc_html_e( 'Order number', 'smsplus-for-woocommerce' ); ?></span>
			<input type="text" inputmode="numeric" pattern="#?[0-9]*" name="ewa_smsplus_order" form="ewa-smsplus-history-form" data-ewa-nodirty data-ewa-history-field value="<?php echo esc_attr( $history_view['order'] ); ?>" placeholder="#1042" class="ewa-smsplus-filter-order wc-settings-prevent-change-event">
		</label>
		<label class="ewa-smsplus-filter">
			<span><?php esc_html_e( 'Status', 'smsplus-for-woocommerce' ); ?></span>
			<select name="ewa_smsplus_status" class="wc-settings-prevent-change-event" form="ewa-smsplus-history-form" data-ewa-nodirty data-ewa-history-field>
				<option value=""><?php esc_html_e( 'All statuses', 'smsplus-for-woocommerce' ); ?></option>
				<?php foreach ( $history_view['status_options'] as $ewa_smsplus_value => $ewa_smsplus_label ) : ?>
					<option value="<?php echo esc_attr( (string) $ewa_smsplus_value ); ?>" <?php selected( (string) $ewa_smsplus_value, $history_view['status'] ); ?>><?php echo esc_html( $ewa_smsplus_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label class="ewa-smsplus-filter">
			<span><?php esc_html_e( 'Message', 'smsplus-for-woocommerce' ); ?></span>
			<select name="ewa_smsplus_kind" class="wc-settings-prevent-change-event" form="ewa-smsplus-history-form" data-ewa-nodirty data-ewa-history-field>
				<option value=""><?php esc_html_e( 'All messages', 'smsplus-for-woocommerce' ); ?></option>
				<?php foreach ( $history_view['kind_options'] as $ewa_smsplus_value => $ewa_smsplus_label ) : ?>
					<option value="<?php echo esc_attr( (string) $ewa_smsplus_value ); ?>" <?php selected( (string) $ewa_smsplus_value, $history_view['kind'] ); ?>><?php echo esc_html( $ewa_smsplus_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<button type="submit" form="ewa-smsplus-history-form" class="button button-primary button-small" data-ewa-nodirty data-ewa-history-apply><?php esc_html_e( 'Apply', 'smsplus-for-woocommerce' ); ?></button>
		<?php if ( $ewa_smsplus_filtered ) : ?>
			<a class="button button-small" href="<?php echo esc_url( $section_url( 'dashboard', $ewa_smsplus_reset_args ) ); ?>"><?php esc_html_e( 'Reset', 'smsplus-for-woocommerce' ); ?></a>
		<?php endif; ?>
	</div>
	<?php if ( [] === $history['items'] ) : ?>
		<p class="ewa-smsplus-empty">
			<?php echo esc_html( $ewa_smsplus_filtered ? __( 'No records match these filters.', 'smsplus-for-woocommerce' ) : __( 'There are no records on this page.', 'smsplus-for-woocommerce' ) ); ?>
		</p>
	<?php else : ?>
		<div class="ewa-smsplus-table-wrap" role="region" aria-labelledby="ewa-smsplus-history-title" tabindex="0">
			<table class="ewa-smsplus-table ewa-smsplus-history">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'When', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Order', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'What', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'To', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Parts', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Message text', 'smsplus-for-woocommerce' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $history['items'] as $ewa_smsplus_item ) : ?>
					<?php
					$ewa_smsplus_status   = (string) ( $ewa_smsplus_item['status'] ?? '' );
					$ewa_smsplus_group    = LogRepository::DASHBOARD_GROUPS[ $ewa_smsplus_status ] ?? 'skipped';
					$ewa_smsplus_pill     = $ewa_smsplus_groups[ $ewa_smsplus_group ];
					$ewa_smsplus_code     = (string) ( $ewa_smsplus_item['error_code'] ?? '' );
					$ewa_smsplus_phone    = (string) ( $ewa_smsplus_item['phone_masked'] ?? '' );
					$ewa_smsplus_phone    = 1 === preg_match( '/\A\+?[0-9]{0,8}\*{3,}[0-9]{0,4}\z/', $ewa_smsplus_phone ) ? $ewa_smsplus_phone : '—';
					$ewa_smsplus_order    = (int) ( $ewa_smsplus_item['order_id'] ?? 0 );
					$ewa_smsplus_edit_url = '';
					if ( $ewa_smsplus_order > 0 && function_exists( 'wc_get_order' ) ) {
						$ewa_smsplus_found    = wc_get_order( $ewa_smsplus_order );
						$ewa_smsplus_edit_url = $ewa_smsplus_found instanceof WC_Order ? $ewa_smsplus_found->get_edit_order_url() : '';
					}
					$ewa_smsplus_tracking = (string) ( $ewa_smsplus_item['tracking_number'] ?? '' );
					if ( '' === $ewa_smsplus_tracking ) {
						// Notifications keep an empty tracking number as dispatch identity; the waybill is for display.
						$ewa_smsplus_tracking = (string) ( $ewa_smsplus_item['waybill'] ?? '' );
					}
					$ewa_smsplus_courier = $ewa_smsplus_courier_names[ (string) ( $ewa_smsplus_item['courier'] ?? '' ) ] ?? '';
					$ewa_smsplus_detail  = implode( ' · ', array_filter( [ $ewa_smsplus_courier, $ewa_smsplus_tracking ], static fn ( string $part ): bool => '' !== $part ) );
					$ewa_smsplus_stamp   = strtotime( (string) ( $ewa_smsplus_item['created_at'] ?? '' ) . ' UTC' );
					$ewa_smsplus_parts   = (int) ( $ewa_smsplus_item['message_segments'] ?? 0 );
					$ewa_smsplus_text    = (string) ( $ewa_smsplus_item['message_text'] ?? '' );

					if ( 'delivered' === $ewa_smsplus_status ) {
						$ewa_smsplus_note = __( 'received on the phone', 'smsplus-for-woocommerce' );
					} elseif ( 'dispatch_unknown' === $ewa_smsplus_status ) {
						$ewa_smsplus_pill          = [ 'class' => 'warn' ] + $ewa_smsplus_groups['awaiting'];
						$ewa_smsplus_pill['label'] = __( 'Not confirmed', 'smsplus-for-woocommerce' );
						$ewa_smsplus_note          = __( 'the connection dropped; not resent to avoid duplicates', 'smsplus-for-woocommerce' );
					} elseif ( 'awaiting' === $ewa_smsplus_group ) {
						$ewa_smsplus_note = __( 'waiting for the operator\'s confirmation', 'smsplus-for-woocommerce' );
					} elseif ( 'failed' === $ewa_smsplus_group ) {
						if ( 'delivery_failed' === $ewa_smsplus_code ) {
							$ewa_smsplus_note = __( 'the phone was off or the number is wrong', 'smsplus-for-woocommerce' );
						} elseif ( ctype_digit( $ewa_smsplus_code ) && '' !== $ewa_smsplus_code ) {
							$ewa_smsplus_note = __( 'SMSPlus rejected the message', 'smsplus-for-woocommerce' );
						} elseif ( 'retry_ineligible' === $ewa_smsplus_code ) {
							$ewa_smsplus_note = __( 'it could not be sent again automatically', 'smsplus-for-woocommerce' );
						} else {
							$ewa_smsplus_note = __( 'the message did not reach the customer', 'smsplus-for-woocommerce' );
						}
					} elseif ( 'skipped' === $ewa_smsplus_group ) {
						$ewa_smsplus_note = $ewa_smsplus_skip_reasons[ $ewa_smsplus_code ] ?? '';
					} else {
						$ewa_smsplus_note = __( 'test mode, nothing was sent', 'smsplus-for-woocommerce' );
					}
					?>
					<tr>
						<td><?php echo esc_html( false !== $ewa_smsplus_stamp ? wp_date( 'j M, H:i', $ewa_smsplus_stamp ) : '—' ); ?></td>
						<td>
							<?php if ( '' !== $ewa_smsplus_edit_url ) : ?>
								<a href="<?php echo esc_url( $ewa_smsplus_edit_url ); ?>">#<?php echo esc_html( (string) $ewa_smsplus_order ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $ewa_smsplus_order > 0 ? '#' . $ewa_smsplus_order : '—' ); ?>
							<?php endif; ?>
						</td>
						<td>
							<?php echo esc_html( $ewa_smsplus_kind_label( (string) ( $ewa_smsplus_item['shipment_state'] ?? '' ) ) ); ?>
							<?php if ( '' !== $ewa_smsplus_detail ) : ?>
								<span class="ewa-smsplus-sub"><?php echo esc_html( $ewa_smsplus_detail ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $ewa_smsplus_phone ); ?></td>
						<td>
							<span class="ewa-smsplus-pill-status" data-group="<?php echo esc_attr( $ewa_smsplus_pill['class'] ); ?>">
								<svg viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="<?php echo esc_attr( $ewa_smsplus_pill['icon'] ); ?>" /></svg>
								<?php echo esc_html( $ewa_smsplus_pill['label'] ); ?>
							</span>
							<?php if ( '' !== $ewa_smsplus_note ) : ?>
								<span class="ewa-smsplus-sub"><?php echo esc_html( $ewa_smsplus_note ); ?></span>
							<?php endif; ?>
						</td>
						<td class="ewa-smsplus-num"><?php echo esc_html( $ewa_smsplus_parts > 0 ? number_format_i18n( $ewa_smsplus_parts ) : '—' ); ?></td>
						<td>
							<?php if ( '' !== $ewa_smsplus_text ) : ?>
								<details class="ewa-smsplus-text">
									<summary><?php esc_html_e( 'Text', 'smsplus-for-woocommerce' ); ?></summary>
									<p class="ewa-smsplus-sms"><?php echo esc_html( $ewa_smsplus_text ); ?></p>
									<p class="ewa-smsplus-sub">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: number of characters, 2: encoding (GSM-7 or UCS-2), 3: number of SMS segments. */
												__( '%1$s characters · %2$s · %3$s SMS', 'smsplus-for-woocommerce' ),
												number_format_i18n( (int) ( $ewa_smsplus_item['message_length'] ?? 0 ) ),
												(string) ( $ewa_smsplus_item['message_encoding'] ?? '' ),
												number_format_i18n( $ewa_smsplus_parts )
											)
										);
										?>
									</p>
								</details>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>

	<?php if ( $history['total'] > 0 ) : ?>
		<div class="ewa-smsplus-pagination" role="navigation" aria-label="<?php esc_attr_e( 'History pages', 'smsplus-for-woocommerce' ); ?>">
			<?php if ( $ewa_smsplus_history_page > 1 ) : ?>
				<a class="button button-small" href="<?php echo esc_url( $ewa_smsplus_page_url( 1 ) ); ?>" aria-label="<?php esc_attr_e( 'First page', 'smsplus-for-woocommerce' ); ?>">&laquo;</a>
				<a class="button button-small" href="<?php echo esc_url( $ewa_smsplus_page_url( $ewa_smsplus_history_page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'smsplus-for-woocommerce' ); ?></a>
			<?php endif; ?>
			<span>
				<?php
				printf(
					/* translators: %1$s is the current page and %2$s is the total number of pages. */
					esc_html__( 'Page %1$s of %2$s', 'smsplus-for-woocommerce' ),
					esc_html( number_format_i18n( $ewa_smsplus_history_page ) ),
					esc_html( number_format_i18n( $ewa_smsplus_page_count ) )
				);
				?>
			</span>
			<?php if ( $ewa_smsplus_history_page < $ewa_smsplus_page_count ) : ?>
				<a class="button button-small" href="<?php echo esc_url( $ewa_smsplus_page_url( $ewa_smsplus_history_page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'smsplus-for-woocommerce' ); ?></a>
				<a class="button button-small" href="<?php echo esc_url( $ewa_smsplus_page_url( $ewa_smsplus_page_count ) ); ?>" aria-label="<?php esc_attr_e( 'Last page', 'smsplus-for-woocommerce' ); ?>">&raquo;</a>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</section>

<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-guide-title">
	<header class="ewa-smsplus-card-head"><h2 id="ewa-smsplus-guide-title"><?php esc_html_e( 'What the statuses mean', 'smsplus-for-woocommerce' ); ?></h2></header>
	<div class="ewa-smsplus-card-body">
		<dl class="ewa-smsplus-guide">
			<?php
			$ewa_smsplus_guide = [
				'delivered' => __( 'The operator confirmed that the SMS reached the customer\'s phone.', 'smsplus-for-woocommerce' ),
				'awaiting'  => __( 'SMSPlus accepted the message and passed it on. The confirmation usually arrives within a few minutes.', 'smsplus-for-woocommerce' ),
				'failed'    => __( 'It did not reach the customer: a wrong number or a phone that was off. It is not resent automatically.', 'smsplus-for-woocommerce' ),
				'skipped'   => __( 'The plugin deliberately did not send it, for example because there is no phone number. The reason is shown under the status.', 'smsplus-for-woocommerce' ),
				'test'      => __( 'Recorded in test mode. Nothing was sent and nothing was billed.', 'smsplus-for-woocommerce' ),
			];
			foreach ( $ewa_smsplus_guide as $ewa_smsplus_group => $ewa_smsplus_meaning ) :
				?>
				<div>
					<dt><span class="ewa-smsplus-pill-status" data-group="<?php echo esc_attr( $ewa_smsplus_groups[ $ewa_smsplus_group ]['class'] ); ?>"><?php echo esc_html( $ewa_smsplus_groups[ $ewa_smsplus_group ]['label'] ); ?></span></dt>
					<dd><?php echo esc_html( $ewa_smsplus_meaning ); ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
	</div>
</section>

<?php if ( $dry_run || [] !== $shadow ) : ?>
	<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-shadow-title">
		<h2 id="ewa-smsplus-shadow-title"><?php esc_html_e( 'Shadow report', 'smsplus-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Simulated messages in the selected period. Each order and message counts once, on the day it was last checked.', 'smsplus-for-woocommerce' ); ?></p>
		<?php if ( [] === $shadow ) : ?>
			<p><?php esc_html_e( 'No simulations were recorded in the selected period.', 'smsplus-for-woocommerce' ); ?></p>
		<?php else : ?>
			<div class="ewa-smsplus-table-wrap" role="region" aria-labelledby="ewa-smsplus-shadow-title" tabindex="0">
				<table class="widefat striped ewa-smsplus-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Day (UTC)', 'smsplus-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Message', 'smsplus-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'SMS that would be sent', 'smsplus-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'SMS segments', 'smsplus-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $shadow as $ewa_smsplus_row ) : ?>
							<?php
							$ewa_smsplus_state = $ewa_smsplus_row['shipment_state'];
							if ( str_starts_with( $ewa_smsplus_state, DispatchClaims::NOTICE_PREFIX ) || str_starts_with( $ewa_smsplus_state, DispatchClaims::REPEAT_PREFIX ) ) {
								$ewa_smsplus_kind = $ewa_smsplus_kind_label( $ewa_smsplus_state );
							} elseif ( 'courier_arrival' === $ewa_smsplus_row['anchor_mode'] ) {
								$ewa_smsplus_kind = __( 'Pickup reminder via courier', 'smsplus-for-woocommerce' );
							} elseif ( 'store_status' === $ewa_smsplus_row['anchor_mode'] ) {
								$ewa_smsplus_kind = __( 'Pickup reminder via store status', 'smsplus-for-woocommerce' );
							} else {
								$ewa_smsplus_kind = __( 'Pickup reminder', 'smsplus-for-woocommerce' );
							}
							?>
							<tr>
								<td><?php echo esc_html( $ewa_smsplus_row['day'] ); ?></td>
								<td><?php echo esc_html( $ewa_smsplus_kind ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $ewa_smsplus_row['count'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $ewa_smsplus_row['segments'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>
<?php endif; ?>

<section class="ewa-smsplus-card" aria-labelledby="ewa-smsplus-mismatch-title">
	<h2 id="ewa-smsplus-mismatch-title"><?php esc_html_e( 'Status mismatches', 'smsplus-for-woocommerce' ); ?></h2>
	<p><?php esc_html_e( 'Orders whose store status disagrees with the courier at the latest check. The courier comes first, so no pickup reminder is sent while it reports another state. The plugin never changes orders, so review them in WooCommerce.', 'smsplus-for-woocommerce' ); ?></p>
	<?php if ( [] === $mismatches ) : ?>
		<p><?php esc_html_e( 'No mismatches were found.', 'smsplus-for-woocommerce' ); ?></p>
	<?php else : ?>
		<div class="ewa-smsplus-table-wrap" role="region" aria-labelledby="ewa-smsplus-mismatch-title" tabindex="0">
			<table class="widefat striped ewa-smsplus-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Order', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Order status', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Finding', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Courier', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Tracking number', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Shipment state', 'smsplus-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Checked', 'smsplus-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $mismatches as $ewa_smsplus_mismatch ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( $ewa_smsplus_mismatch['edit_url'] ); ?>"><?php echo esc_html( $ewa_smsplus_mismatch['order'] ); ?></a></td>
							<td><?php echo esc_html( $ewa_smsplus_mismatch['order_status'] ); ?></td>
							<td><?php echo esc_html( $ewa_smsplus_findings[ $ewa_smsplus_mismatch['kind'] ] ?? '—' ); ?></td>
							<td><?php echo esc_html( $ewa_smsplus_courier_names[ $ewa_smsplus_mismatch['courier'] ] ?? '—' ); ?></td>
							<td><?php echo esc_html( '' !== $ewa_smsplus_mismatch['tracking_number'] ? $ewa_smsplus_mismatch['tracking_number'] : '—' ); ?></td>
							<td><?php echo esc_html( '' !== $ewa_smsplus_mismatch['shipment_state'] ? $ewa_smsplus_mismatch['shipment_state'] : '—' ); ?></td>
							<td><?php echo esc_html( $ewa_smsplus_mismatch['seen_at'] > 0 ? wp_date( 'Y-m-d H:i', $ewa_smsplus_mismatch['seen_at'] ) : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</section>
