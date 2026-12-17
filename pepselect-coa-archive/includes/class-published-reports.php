<?php
namespace PepSelect\COAArchive;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Immutable published testing rounds on one physical batch and canonical URL. */
final class Published_Reports {
	const META = '_ps_coa_published_reports';
	private static $view = array();
	private static $raw_reads = false;

	public static function register() {
		add_filter( 'get_post_metadata', array( __CLASS__, 'read_field' ), 20, 4 );
	}

	/** Physical identity and FIFO are deliberately outside the report snapshot. */
	public static function fields() {
		return array_values( array_diff( REST_Write_Endpoint::field_names( Post_Types::COA_TEST ), array(
			'compound_id', 'batch_number', 'is_current', 'is_upcoming', 'claimed_content', 'content_unit',
			'batch_vial_photo', 'batch_identity_photos', 'vial_crimp_color', 'other_vial_crimp_color',
			'vial_cap_color', 'other_vial_cap_color', 'internal_notes',
		) ) );
	}

	public static function state( $id ) {
		$state = get_post_meta( $id, self::META, true );
		return is_array( $state ) && isset( $state['reports'], $state['latest_report_id'] ) ? $state : array( 'latest_report_id' => '', 'reports' => array() );
	}

	/** One atomic metadata row is authoritative; no partially replaced public results. */
	public static function read_field( $value, $id, $key, $single ) {
		if ( self::$raw_reads ) { return $value; }
		if ( ! in_array( $key, self::fields(), true ) ) { return $value; }
		if ( isset( self::$view[ $id ] ) ) { $fields = self::$view[ $id ]; }
		else {
			$state = self::state( $id );
			$fields = isset( $state['reports'][ $state['latest_report_id'] ] ) ? $state['reports'][ $state['latest_report_id'] ]['fields'] : array();
		}
		return array_key_exists( $key, $fields ) ? array( $fields[ $key ] ) : $value;
	}

	/** Serialize publication with legacy updates; release even after an exception. */
	public static function locked( $id, $callback ) {
		global $wpdb;
		$key = 'ps_coa_report_' . md5( $wpdb->prefix . ':' . $id );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $key ) ) ) {
			return self::error( 'busy', 'Another COA update is in progress. Retry this publication.', 409 );
		}
		try { wp_cache_delete( $id, 'post_meta' ); return $callback(); }
		finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); }
	}

	public static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'pepselect_coa_report_' . $code, $message, array( 'status' => $status ) );
	}

	public static function clean( $key, $value ) {
		return in_array( $key, array( 'coa_page_images', 'batch_identity_photos' ), true ) ? COA_Test_Validation::sanitize_gallery( $value ) : COA_Test_Validation::sanitize( $value, $key );
	}

	/** Do not let old reconciliation replace a selected published round. */
	public static function legacy_guard( $id, array $body ) {
		if ( ! self::state( $id )['latest_report_id'] ) { return true; }
		foreach ( $body as $key => $value ) {
			if ( in_array( $key, array( 'id', 'is_current', 'is_upcoming', 'internal_notes' ), true ) ) { continue; }
			if ( 'status' === $key && $value === get_post_status( $id ) ) { continue; }
			if ( 'title' === $key && $value === get_the_title( $id ) ) { continue; }
			if ( in_array( $key, REST_Write_Endpoint::field_names( Post_Types::COA_TEST ), true ) && self::clean( $key, $value ) === self::clean( $key, get_post_meta( $id, $key, true ) ) ) { continue; }
			return self::error( 'publication_required', 'This batch has published report history. Publish a new report to change its evidence.', 409 );
		}
		return true;
	}

	public static function snapshot( $id ) {
		$fields = array();
		foreach ( self::fields() as $name ) { $fields[ $name ] = self::clean( $name, get_post_meta( $id, $name, true ) ); }
		return $fields;
	}

	/** SQL admin filters still use these indexes; public evidence comes from the atomic snapshot. */
	public static function sync_indexes( $id ) {
		$state = self::state( $id );
		if ( ! isset( $state['reports'][ $state['latest_report_id'] ] ) ) { return; }
		self::$raw_reads = true;
		try {
			foreach ( array( 'coa_status', 'workflow_stage', 'test_date' ) as $name ) { update_post_meta( $id, $name, $state['reports'][ $state['latest_report_id'] ]['fields'][ $name ] ); }
		} finally { self::$raw_reads = false; }
	}

	public static function response( $id, $report_id = '', $replayed = false ) {
		$state = self::state( $id );
		$reports = array_values( $state['reports'] );
		foreach ( $reports as &$report ) { unset( $report['request_hash'] ); }
		unset( $report );
		return new \WP_REST_Response( array( 'id' => $id, 'report_id' => $report_id, 'latest_report_id' => $state['latest_report_id'], 'replayed' => $replayed, 'reports' => $reports, 'warnings' => array() ), 200 );
	}

	/** Reuse the existing factual results renderer for previously published rounds. */
	public static function history( $test, $compound, $view_model ) {
		$state = self::state( $test->ID ); $history = array();
		try {
			foreach ( array_reverse( $state['reports'], true ) as $key => $report ) {
				if ( $key === $state['latest_report_id'] ) { continue; }
				self::$view[ $test->ID ] = $report['fields'];
				$model = $view_model->report( $test, $compound );
				$model['published_report_id'] = $key;
				$history[] = $model;
			}
		} finally { unset( self::$view[ $test->ID ] ); }
		return $history;
	}
}
