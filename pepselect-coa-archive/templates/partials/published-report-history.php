<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$published_history = isset( $ps_context['published_report_history'] ) ? $ps_context['published_report_history'] : array();
if ( ! $published_history ) { return; }
$latest_test = $test;
?>
<section class="ps-coa-report-panel" aria-labelledby="ps-published-history">
	<h2 id="ps-published-history"><?php esc_html_e( 'Previous published reports', 'pepselect-coa-archive' ); ?></h2>
	<?php foreach ( $published_history as $test ) : ?>
	<details class="ps-coa-lab-details">
		<summary><?php echo esc_html( $test['test_date_label'] . ' · ' . $test['laboratory'] ); ?></summary>
		<?php if ( $test['coa_number'] ) : ?><p><?php echo esc_html( $test['coa_number'] ); ?></p><?php endif; ?>
		<?php if ( $test['has_summary_metrics'] ) { include pepselect_coa_template_path( 'partials/report-summary-metrics.php' ); } ?>
		<?php include pepselect_coa_template_path( 'partials/full-qc-results-table.php' ); ?>
		<?php if ( 'failed' === $test['coa_status'] && $test['release_decision_note'] ) : ?><p><?php echo esc_html( $test['release_decision_note'] ); ?></p><?php endif; ?>
		<?php foreach ( array_unique( array_filter( array( $test['public_notes'], $test['report_notes'] ) ) ) as $published_note ) { echo wp_kses_post( $published_note ); } ?>
		<div class="ps-coa-actions">
		<?php if ( $test['pdf_url'] ) : ?><a class="ps-coa-button" data-coa-action="pdf" href="<?php echo esc_url( $test['pdf_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Original PDF', 'pepselect-coa-archive' ); ?></a><?php endif; ?>
		<?php if ( $test['lab_report_url'] ) : ?><a class="ps-coa-button" data-coa-action="laboratory" href="<?php echo esc_url( $test['lab_report_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View lab report', 'pepselect-coa-archive' ); ?></a><?php endif; ?>
		<?php foreach ( $test['page_images'] as $page ) : ?><a class="ps-coa-button" href="<?php echo esc_url( $page['full_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Certificate page', 'pepselect-coa-archive' ); ?></a><?php endforeach; ?>
		</div>
	</details>
	<?php endforeach; $test = $latest_test; ?>
</section>
