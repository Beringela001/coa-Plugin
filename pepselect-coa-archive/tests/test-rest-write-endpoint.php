<?php
/** Validated REST write endpoint, merge semantics, side effects, and wp/v2 guard. */
class PepSelect_COA_Archive_REST_Write_Endpoint_Test extends WP_UnitTestCase {
	private $endpoint;
	private $test_validation;
	private $compound_validation;
	private $administrator;

	public function set_up() {
		parent::set_up();
		do_action( 'init' );
		( new PepSelect\COAArchive\COA_Test_Fields( new PepSelect\COAArchive\Dependencies() ) )->register_rest_meta();
		$this->test_validation     = new PepSelect\COAArchive\COA_Test_Validation();
		$this->compound_validation = new PepSelect\COAArchive\Compound_Validation();
		$this->endpoint            = new PepSelect\COAArchive\REST_Write_Endpoint( $this->test_validation, $this->compound_validation, new PepSelect\COAArchive\COA_Test_Service() );
		// Grant before the user object is built: WP_User caches allcaps on creation.
		PepSelect\COAArchive\Capabilities::grant_to_administrators();
		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		// Routes must be declared ON the action, not before it: registering early
		// trips WordPress's _doing_it_wrong notice, which fails every test in the
		// class regardless of its assertions.
		$this->endpoint->register();
		PepSelect\COAArchive\REST_Write_Guard::register_hooks();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		unset( $_POST['acf'], $_POST['post_status'], $_POST['post_ID'] );
		PepSelect\COAArchive\COA_Test_Validation::flush_legacy_photo_exempt_cache();
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/* ---------------------------------------------------------------- M1 */

	public function test_set_context_replaces_post_and_clear_context_restores_it() {
		$_POST['acf'] = array( 'field_ps_coa_test_workflow_stage' => 'in-testing', 'field_ps_coa_test_status' => 'failed', 'field_ps_coa_test_release_decision_note' => '' );
		// A final outcome before completion is invalid; injected context must replace it.
		$this->assertNotTrue( $this->test_validation->validate_approval( true, 'failed', array(), '' ) );
		$this->test_validation->set_context( array( 'workflow_stage' => 'complete', 'coa_status' => 'failed', 'release_decision_note' => 'Rejected after review.', 'is_current' => 0 ), 0, 'publish' );
		$this->assertTrue( $this->test_validation->validate_approval( true, 'failed', array(), '' ) );
		$this->test_validation->clear_context();
		$this->assertNotTrue( $this->test_validation->validate_approval( true, 'failed', array(), '' ) );
	}

	public function test_admin_acf_path_is_unchanged_when_no_context_is_set() {
		$this->assertFalse( $this->test_validation->has_context() );
		$_POST['acf'] = array( 'field_ps_coa_test_workflow_stage' => 'complete', 'field_ps_coa_test_status' => 'failed', 'field_ps_coa_test_release_decision_note' => 'Rejected.', 'field_ps_coa_test_is_current' => '0' );
		$this->assertTrue( $this->test_validation->validate_approval( true, 'failed', array(), '' ) );
	}

	/* ---------------------- M1 parity: constraints that were ACF-only */

	public function test_acf_only_constraints_are_now_enforced_by_validate() {
		$gif = $this->attachment( 'image/gif', '2026/08/vial.gif' );
		$this->test_validation->set_context( array( 'workflow_stage' => 'complete' ), 0, 'publish' );
		$this->assertNotTrue( $this->test_validation->validate( true, '0', array( 'name' => 'vials_tested' ), '' ), 'vials_tested below 1 must be rejected' );
		$this->assertNotTrue( $this->test_validation->validate( true, $gif, array( 'name' => 'batch_vial_photo' ), '' ), 'GIF vial photo must be rejected' );
		// A blank Fentanyl Screen status means "no screen recorded" and stays valid;
		// allow_null=0 on the ACF select must not become a required-value rule.
		$this->assertTrue( $this->test_validation->validate( true, '', array( 'name' => 'fentanyl_status' ), '' ), 'blank fentanyl_status must remain valid' );
		$this->test_validation->clear_context();

		$post = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$this->compound_validation->set_context( array(), 0 );
		$this->assertNotTrue( $this->compound_validation->validate( true, $post, array( 'name' => 'compound_image_id' ), '' ), 'non-image compound image must be rejected' );
		$this->compound_validation->clear_context();
	}

	/* ---------------------------------------------------------------- M2 */

	public function test_metadata_only_stage_update_notifies_page_cache_after_values_land() {
		$id = $this->stored_test( $this->compound(), 'CACHE-STAGE', array( 'workflow_stage' => 'waiting-on-vendor', 'coa_status' => 'pending', 'testing_lab' => 'janoshik', 'expected_coa_date' => '2026-09-25' ) );
		$observed = array();
		$observer = function ( $post_id ) use ( $id, &$observed ) {
			if ( $id === $post_id ) { $observed[] = get_post_meta( $id, 'workflow_stage', true ); }
		};
		add_action( 'wp_insert_post', $observer );
		try {
			$updated = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'workflow_stage' => 'in-testing' ) );
			$this->assertSame( 200, $updated->get_status(), $this->explain( $updated ) );
			$this->assertContains( 'in-testing', $observed, 'Page cache must observe the completed metadata update.' );
			$this->assertSame( 'publish', get_post_status( $id ) );
			$observed = array();
			$repeat = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'workflow_stage' => 'in-testing' ) );
			$this->assertSame( 200, $repeat->get_status(), $this->explain( $repeat ) );
			$this->assertSame( array(), $observed, 'Unchanged metadata must not invalidate the page cache again.' );
		} finally {
			remove_action( 'wp_insert_post', $observer );
		}
	}

	public function test_pending_create_preserves_missing_vial_count_on_later_refresh() {
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test', array( 'compound_id' => $this->compound(), 'batch_number' => 'PENDING-NO-COUNT', 'workflow_stage' => 'waiting-on-vendor' ) );
		$this->assertSame( 201, $response->get_status(), $this->explain( $response ) );
		$id = $response->get_data()['id'];
		$this->assertSame( '', get_post_meta( $id, 'vials_tested', true ) );
		$refresh = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'workflow_stage' => 'waiting-on-vendor' ) );
		$this->assertSame( 200, $refresh->get_status(), $this->explain( $refresh ) );
	}

	public function test_legacy_pending_zero_count_is_repaired_but_explicit_zero_is_rejected() {
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test', array( 'compound_id' => $this->compound(), 'batch_number' => 'PENDING-LEGACY-COUNT', 'workflow_stage' => 'waiting-on-vendor' ) );
		$this->assertSame( 201, $response->get_status(), $this->explain( $response ) );
		$id = $response->get_data()['id'];
		update_post_meta( $id, 'vials_tested', 0 );
		$refresh = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'workflow_stage' => 'waiting-on-vendor' ) );
		$this->assertSame( 200, $refresh->get_status(), $this->explain( $refresh ) );
		$this->assertSame( '', get_post_meta( $id, 'vials_tested', true ) );
		$invalid = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'vials_tested' => 0 ) );
		$this->assertSame( 400, $invalid->get_status(), $this->explain( $invalid ) );
	}

	public function test_partial_patch_never_fails_a_record_against_its_own_stored_data() {
		$compound = $this->compound();
		$test     = $this->failed_test( $compound, 'B-1001', 'Rejected after review.' );
		// Sends one unrelated field. Every cross-field rule must read stored values.
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'public_notes' => 'Updated copy.' ) );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertSame( 'Rejected after review.', get_post_meta( $test, 'release_decision_note', true ) );
		$this->assertSame( 'Updated copy.', get_post_meta( $test, 'public_notes', true ) );
	}

	public function test_owner_can_clear_a_published_failure_note() {
		$compound = $this->compound();
		$test     = $this->failed_test( $compound, 'B-1002', 'Rejected after review.' );
		// Wording is independently editable, including intentional deletion.
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'release_decision_note' => '' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', get_post_meta( $test, 'release_decision_note', true ) );
		$this->assertSame( 'failed', get_post_meta( $test, 'coa_status', true ) );
	}

	public function test_note_correction_is_not_blocked_by_historical_evidence() {
		$test = $this->failed_test( $this->compound(), 'B-NOTE-97', 'Minimum 95.0%.' );
		update_post_meta( $test, 'vials_tested', 0 );
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'release_decision_note' => 'Minimum 97.0%.' ) );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertSame( 'Minimum 97.0%.', get_post_meta( $test, 'release_decision_note', true ) );
		$this->assertSame( 'failed', get_post_meta( $test, 'coa_status', true ) );
	}

	public function test_create_applies_the_same_defaults_the_admin_form_would() {
		$compound = $this->compound();
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test', array( 'compound_id' => $compound ) );
		$this->assertSame( 201, $response->get_status(), $this->explain( $response ) );
		$id = $response->get_data()['id'];
		$this->assertSame( 'vendor-vetting', get_post_meta( $id, 'workflow_stage', true ) );
		$this->assertSame( 'pending', get_post_meta( $id, 'coa_status', true ) );
		$this->assertSame( 'not-tested', get_post_meta( $id, 'fentanyl_status', true ) );
		$this->assertSame( 'mg', get_post_meta( $id, 'content_unit', true ) );
	}

	/* ---------------------------------------------------------------- M3 */

	public function test_validation_failure_returns_400_with_field_and_plugin_message() {
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test', array( 'compound_id' => 99999999 ) );
		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'pepselect_coa_invalid_record', $data['code'] );
		$this->assertArrayHasKey( 'errors', $data['data'] );
		$fields = wp_list_pluck( $data['data']['errors'], 'field' );
		$this->assertContains( 'compound_id', $fields );
		foreach ( $data['data']['errors'] as $error ) {
			$this->assertArrayHasKey( 'field', $error );
			$this->assertArrayHasKey( 'message', $error );
			$this->assertNotSame( '', $error['message'] );
		}
	}

	public function test_unknown_field_is_rejected_rather_than_silently_dropped() {
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test', array( 'compound_id' => $this->compound(), 'failure_reason' => 'nope' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertContains( 'failure_reason', wp_list_pluck( $response->get_data()['data']['errors'], 'field' ) );
	}

	/* ---------------------------------------------------------------- M4 */

	public function test_write_applies_the_acf_save_post_side_effects() {
		$compound = $this->compound();
		$first    = $this->approved_test( $compound, 'B-2001' );
		update_post_meta( $first, 'is_current', 1 );
		$second   = $this->approved_test( $compound, 'B-2002' );

		// ILS approvals additionally require a passing fentanyl screen, so send it.
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $second, array( 'is_current' => 1, 'testing_lab' => 'ils-labs', 'fentanyl_status' => 'pass', 'fentanyl_result' => 'Not detected' ) );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		// clear_other_current_tests
		$this->assertSame( '0', (string) get_post_meta( $first, 'is_current', true ) );
		// apply_ils_verification_default
		$this->assertSame( 'https://lab.ils-lab.com', get_post_meta( $second, 'lab_verification_url', true ) );
		// synchronize_title
		$this->assertStringContainsString( 'Batch B-2002', get_post( $second )->post_title );
	}

	public function test_compound_create_backfills_title_so_the_slug_is_not_the_post_id() {
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/compound', array( 'display_name' => 'GHK-Cu 50 mg', 'compound_name' => 'GHK-Cu', 'strength_value' => 50, 'strength_unit' => 'mg' ) );
		$this->assertSame( 201, $response->get_status(), $this->explain( $response ) );
		$id = $response->get_data()['id'];
		$this->assertSame( 'GHK-Cu 50 mg', get_post( $id )->post_title );
		$this->assertNotSame( (string) $id, get_post( $id )->post_name, 'an empty title would make WordPress fall back to the post ID' );
	}

	public function test_advisory_guidance_is_returned_as_warnings_and_never_a_400() {
		$compound = $this->compound();
		$future   = gmdate( 'Y-m-d', time() + ( 10 * DAY_IN_SECONDS ) );
		$test     = $this->failed_test( $compound, 'B-3001', 'Rejected after review.' );
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'test_date' => $future ) );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'warnings', $data );
		$codes = wp_list_pluck( $data['warnings'], 'code' );
		$this->assertContains( 'future_test_date', $codes );
	}

	/* ---------------------------------------------------------------- M6 */

	public function test_core_rest_writes_are_blocked_but_reads_stay_open() {
		$compound = $this->compound();
		$create   = new WP_REST_Request( 'POST', '/wp/v2/ps_coa_test' );
		$create->set_body_params( array( 'title' => 'Direct write', 'status' => 'publish' ) );
		$blocked = rest_get_server()->dispatch( $create );
		$this->assertSame( 403, $blocked->get_status() );
		$this->assertSame( 'pepselect_coa_write_route_required', $blocked->get_data()['code'] );

		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/ps_compound/' . $compound ) );
		$this->assertSame( 200, $read->get_status(), 'ops must still be able to read records back' );
	}

	public function test_core_rest_write_block_can_be_reopened_for_migrations() {
		add_filter( 'pepselect_coa_allow_core_rest_write', '__return_true' );
		$create = new WP_REST_Request( 'POST', '/wp/v2/ps_coa_test' );
		$create->set_body_params( array( 'title' => 'Migration write', 'status' => 'publish' ) );
		$response = rest_get_server()->dispatch( $create );
		remove_filter( 'pepselect_coa_allow_core_rest_write', '__return_true' );
		$this->assertNotSame( 403, $response->get_status() );
	}

	/* ------------------------------------------- legacy photo allowlist */

	public function test_note_only_update_does_not_require_a_legacy_photo_exemption() {
		$compound = $this->compound();
		$test     = $this->failed_test( $compound, 'B-4001', 'Rejected after review.' );
		delete_post_meta( $test, 'batch_vial_photo' );

		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'public_notes' => 'x' ) );
		$this->assertSame( 200, $response->get_status(), 'wording corrections do not require unrelated historical photos' );
		$this->assertSame( '', get_post_meta( $test, 'batch_vial_photo', true ) );

		$allow = static function () use ( $test ) { return array( $test ); };
		add_filter( 'pepselect_coa_legacy_photo_exempt_ids', $allow );
		PepSelect\COAArchive\COA_Test_Validation::flush_legacy_photo_exempt_cache();
		$allowed = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'public_notes' => 'x' ) );
		remove_filter( 'pepselect_coa_legacy_photo_exempt_ids', $allow );
		$this->assertSame( 200, $allowed->get_status(), $this->explain( $allowed ) );
	}

	public function test_shipped_legacy_batches_resolve_by_batch_number() {
		$compound = $this->compound();
		foreach ( PepSelect\COAArchive\COA_Test_Validation::LEGACY_PHOTO_EXEMPT_BATCHES as $batch ) {
			$test = $this->failed_test( $compound, $batch, 'Rejected after review.' );
			delete_post_meta( $test, 'batch_vial_photo' );
			PepSelect\COAArchive\COA_Test_Validation::flush_legacy_photo_exempt_cache();
			$this->assertContains( $test, PepSelect\COAArchive\COA_Test_Validation::legacy_photo_exempt_ids(), $batch . ' must resolve to its post ID' );
			$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $test, array( 'public_notes' => 'x' ) );
			$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		}
	}


	public function test_upcoming_round_trip_and_legacy_promotion_clear_the_flag() {
		$id = $this->approved_test( $this->compound(), 'UPCOMING-REST' );
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'is_upcoming' => 1 ) );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertTrue( PepSelect\COAArchive\COA_Workflow::is_upcoming( $id ) );
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'is_current' => 1 ) );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertSame( '0', (string) get_post_meta( $id, 'is_upcoming', true ) );
		$this->assertSame( '1', (string) get_post_meta( $id, 'is_current', true ) );
	}

	public function test_upcoming_rejects_current_and_failed_records() {
		$id = $this->approved_test( $this->compound(), 'UPCOMING-INVALID' );
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'is_upcoming' => 1, 'is_current' => 1 ) );
		$this->assertSame( 400, $response->get_status() );
		$id = $this->failed_test( $this->compound(), 'UPCOMING-FAILED', 'Rejected.' );
		$response = $this->dispatch( 'PATCH', '/pepselect-coa/v1/coa-test/' . $id, array( 'is_upcoming' => 1 ) );
		$this->assertSame( 400, $response->get_status() );
	}

	/* -------------------------------------------------------- helpers */
	public function test_retest_publication_preserves_url_identity_and_original_evidence() {
		$compound = $this->compound(); $id = $this->approved_test( $compound, 'RETEST-STABLE' );
		update_post_meta( $id, 'purity_percentage', 98.5 );
		update_post_meta( $id, 'is_current', 1 );
		$vm = new PepSelect\COAArchive\Frontend_View_Model();
		$url = $vm->test_url( get_post( $compound ), get_post( $id ) );
		$old_pdf = get_post_meta( $id, 'coa_pdf_id', true );
		$body = $this->retest_body();
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test/' . $id . '/reports', $body );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertSame( $url, $vm->test_url( get_post( $compound ), get_post( $id ) ) );
		$this->assertSame( 'RETEST-STABLE', get_post_meta( $id, 'batch_number', true ) );
		$this->assertSame( '1', get_post_meta( $id, 'is_current', true ) );
		$this->assertSame( 99.8, get_post_meta( $id, 'purity_percentage', true ) );
		$this->assertSame( $body['fields']['coa_pdf_id'], get_post_meta( $id, 'coa_pdf_id', true ) );
		$this->assertSame( $body['fields']['coa_page_images'], get_post_meta( $id, 'coa_page_images', true ) );
		$this->assertSame( array( $body['fields']['coa_page_images'] ), get_post_meta( $id, 'coa_page_images', false ) );
		$reports = $response->get_data()['reports'];
		$this->assertCount( 2, $reports );
		$this->assertSame( (int) $old_pdf, $reports[0]['fields']['coa_pdf_id'] );
		$this->assertSame( 98.5, $reports[0]['fields']['purity_percentage'] );
		$this->assertArrayNotHasKey( 'request_hash', $reports[1] );
		$history = PepSelect\COAArchive\Published_Reports::history( get_post( $id ), get_post( $compound ), $vm );
		$this->assertCount( 1, $history );
		$this->assertSame( '98.5', $history[0]['purity_percentage_display'] );
		$this->assertSame( 99.8, get_post_meta( $id, 'purity_percentage', true ), 'History rendering must restore the latest round.' );
		$read = $this->dispatch( 'GET', '/wp/v2/ps_coa_test/' . $id, array() );
		$this->assertSame( 99.8, (float) $read->get_data()['meta']['purity_percentage'] );
		$visibility = new PepSelect\COAArchive\Frontend_Visibility();
		$router = new PepSelect\COAArchive\Frontend_Router( new PepSelect\COAArchive\Frontend_Query(), new PepSelect\COAArchive\Compound_Repository( $visibility ), new PepSelect\COAArchive\COA_Test_Repository( $visibility ), $vm );
		$ps_context = $router->build_report_by_ids( $compound, $id ); $ps_embedded = true;
		$this->assertSame( $url, $ps_context['canonical'] );
		ob_start(); include PEPSELECT_COA_ARCHIVE_DIR . 'templates/single-coa-report.php'; $html = ob_get_clean();
		$this->assertStringContainsString( 'Previous published reports', $html );
		$this->assertStringContainsString( esc_url( wp_get_attachment_url( $old_pdf ) ), $html );
		$this->assertStringContainsString( esc_url( wp_get_attachment_url( $body['fields']['coa_pdf_id'] ) ), $html );
		$this->assertStringContainsString( '98.5', $html );
		$this->assertStringContainsString( '99.8', $html );
		if ( getenv( 'COA_PREVIEW_DIR' ) ) {
			$dir = getenv( 'COA_PREVIEW_DIR' ); wp_mkdir_p( $dir );
			$css = file_get_contents( PEPSELECT_COA_ARCHIVE_DIR . 'assets/css/pepselect-coa-frontend.css' ) . PepSelect\COAArchive\Design_Settings::inline_css();
			file_put_contents( $dir . '/retest-report.html', '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Retest report — fictional review fixture</title><style>' . $css . '</style><body>' . $html . '</body></html>' );
		}
	}

	public function test_retest_retry_is_idempotent_and_cannot_reselect_an_older_round() {
		$id = $this->approved_test( $this->compound(), 'RETEST-RETRY' ); $body = $this->retest_body();
		$route = '/pepselect-coa/v1/coa-test/' . $id . '/reports';
		$this->assertSame( 200, $this->dispatch( 'POST', $route, $body )->get_status() );
		$repeat = $this->dispatch( 'POST', $route, $body );
		$this->assertTrue( $repeat->get_data()['replayed'] );
		$this->assertCount( 2, $repeat->get_data()['reports'] );
		$next = $body; $next['report_id'] = 'round-3'; $next['fields']['test_date'] = '2026-12-16';
		$this->assertSame( 200, $this->dispatch( 'POST', $route, $next )->get_status() );
		$this->assertSame( 'round-3', $this->dispatch( 'POST', $route, $body )->get_data()['latest_report_id'] );
		$body['fields']['purity_percentage'] = 95;
		$this->assertSame( 409, $this->dispatch( 'POST', $route, $body )->get_status() );
		$this->assertSame( '2026-12-16', get_post_meta( $id, 'test_date', true ) );
	}

	public function test_retest_legacy_reconcile_is_blocked_but_fifo_promotion_still_works() {
		$id = $this->approved_test( $this->compound(), 'RETEST-FIFO' ); update_post_meta( $id, 'is_upcoming', 1 );
		$route = '/pepselect-coa/v1/coa-test/' . $id;
		$this->assertSame( 200, $this->dispatch( 'POST', $route . '/reports', $this->retest_body() )->get_status() );
		$this->assertTrue( PepSelect\COAArchive\COA_Workflow::is_upcoming( $id ) );
		$this->assertSame( 409, $this->dispatch( 'PATCH', $route, array( 'purity_percentage' => 50, 'test_date' => '2026-01-15' ) )->get_status() );
		$this->assertSame( 409, $this->dispatch( 'PATCH', $route, array( 'public_notes' => 'Private draft' ) )->get_status() );
		$this->assertSame( 200, $this->dispatch( 'PATCH', $route, array( 'is_current' => 1 ) )->get_status() );
		$this->assertSame( '1', get_post_meta( $id, 'is_current', true ) );
		$this->assertSame( '0', get_post_meta( $id, 'is_upcoming', true ) );
		$this->assertSame( 99.8, get_post_meta( $id, 'purity_percentage', true ) );
		$body = $this->retest_body(); $body['report_id'] = 'failed-round'; $body['fields']['coa_status'] = 'failed';
		$this->assertSame( 400, $this->dispatch( 'POST', $route . '/reports', $body )->get_status() );
		$this->assertCount( 2, PepSelect\COAArchive\Published_Reports::state( $id )['reports'] );
	}

	public function test_retest_omitted_evidence_is_cleared_and_never_borrowed_from_old_lab() {
		$id = $this->approved_test( $this->compound(), 'RETEST-REPLACE' );
		update_post_meta( $id, 'sterility_result', 'Old lab result' ); update_post_meta( $id, 'report_notes', 'Old public note' );
		$body = $this->retest_body(); unset( $body['fields']['coa_page_images'] );
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test/' . $id . '/reports', $body );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertSame( '', get_post_meta( $id, 'sterility_result', true ) );
		$this->assertSame( '', get_post_meta( $id, 'report_notes', true ) );
		$this->assertSame( array(), get_post_meta( $id, 'coa_page_images', true ) );
		$this->assertSame( '', get_post_meta( $id, 'lab_report_url', true ) );
	}

	public function test_retest_invalid_and_private_requests_leave_public_evidence_unchanged() {
		$id = $this->approved_test( $this->compound(), 'RETEST-PRIVATE' ); $body = $this->retest_body();
		$route = '/pepselect-coa/v1/coa-test/' . $id . '/reports';
		$before = PepSelect\COAArchive\Published_Reports::snapshot( $id );
		foreach ( array( array( 'workflow_stage' => 'in-testing' ), array( 'is_current' => 1 ), array( 'batch_number' => 'NEW-BATCH' ), array( 'coa_pdf_id' => 99999999 ), array( 'test_date' => 'invalid' ), array( 'internal_notes' => 'SECRET' ) ) as $invalid ) {
			$bad = $body; $bad['fields'] = array_merge( $bad['fields'], $invalid );
			$this->assertSame( 400, $this->dispatch( 'POST', $route, $bad )->get_status() );
		}
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->dispatch( 'POST', $route, $body )->get_status() );
		$this->assertSame( 401, $this->dispatch( 'GET', $route, array() )->get_status() );
		$this->assertSame( $before, PepSelect\COAArchive\Published_Reports::snapshot( $id ) );
		$this->assertSame( array(), PepSelect\COAArchive\Published_Reports::state( $id )['reports'] );
	}

	private function retest_body() {
		return array( 'report_id' => 'round-2', 'fields' => array( 'test_date' => '2026-12-15', 'workflow_stage' => 'complete', 'coa_status' => 'approved', 'testing_lab' => 'janoshik', 'coa_pdf_id' => $this->pdf(), 'coa_page_images' => array( $this->image(), $this->image() ), 'purity_status' => 'pass', 'purity_percentage' => 99.8, 'vials_tested' => 2, 'coa_number' => 'RETEST-2' ) );
	}

	public function test_retest_first_publication_does_not_publish_private_original_or_empty_history() {
		foreach ( array( 'publish', 'draft' ) as $post_status ) {
			$compound = $this->compound();
			$id = $this->stored_test( $compound, 'RETEST-FIRST-' . $post_status, array( 'workflow_stage' => 'in-testing', 'coa_status' => 'pending', 'content_unit' => '', 'purity_percentage' => 10, 'report_notes' => 'UNPUBLISHED ORIGINAL', 'testing_lab' => 'ils-labs' ) );
			wp_update_post( array( 'ID' => $id, 'post_status' => $post_status ) );
			$body = $this->retest_body(); $body['fields']['content_unit'] = 'mg';
			$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test/' . $id . '/reports', $body );
			$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
			$this->assertCount( 1, $response->get_data()['reports'] );
			$this->assertStringNotContainsString( 'UNPUBLISHED ORIGINAL', wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'publish', get_post_status( $id ) );
			$this->assertSame( 'complete', PepSelect\COAArchive\COA_Workflow::stage( $id ) );
			$this->assertSame( 'approved', PepSelect\COAArchive\COA_Workflow::outcome( $id ) );
			$this->assertSame( 'mg', get_post_meta( $id, 'content_unit', true ) );
			$indexed = get_posts( array( 'post_type' => 'ps_coa_test', 'fields' => 'ids', 'meta_query' => array( array( 'key' => 'compound_id', 'value' => $compound ), array( 'key' => 'coa_status', 'value' => 'approved' ), array( 'key' => 'workflow_stage', 'value' => 'complete' ), array( 'key' => 'test_date', 'value' => '2026-12-15' ) ) ) );
			$this->assertSame( array( $id ), $indexed, 'WordPress SQL filters must see the selected public report.' );
			$repo = new PepSelect\COAArchive\COA_Test_Repository( new PepSelect\COAArchive\Frontend_Visibility() );
			$this->assertCount( 1, $repo->all_for_compound( $compound ) );
		}
	}

	public function test_retest_failed_baseline_becomes_approved_without_losing_failed_history() {
		$compound = $this->compound(); $id = $this->failed_test( $compound, 'RETEST-FAILED', 'Original rejected outcome' );
		update_post_meta( $id, 'test_date', '2026-01-01' );
		$body = $this->retest_body();
		$response = $this->dispatch( 'POST', '/pepselect-coa/v1/coa-test/' . $id . '/reports', $body );
		$this->assertSame( 200, $response->get_status(), $this->explain( $response ) );
		$this->assertSame( 'failed', $response->get_data()['reports'][0]['fields']['coa_status'] );
		$this->assertSame( 'Original rejected outcome', $response->get_data()['reports'][0]['fields']['release_decision_note'] );
		$indexed = get_posts( array( 'post_type' => 'ps_coa_test', 'fields' => 'ids', 'meta_query' => array( array( 'key' => 'compound_id', 'value' => $compound ), array( 'key' => 'coa_status', 'value' => 'approved' ) ) ) );
		$this->assertSame( array( $id ), $indexed );
		$this->assertFalse( (bool) get_post_meta( $id, 'is_current', true ) );
	}

	private function dispatch( $method, $route, array $body ) {
		$request = new WP_REST_Request( $method, $route );
		$request->add_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	private function explain( $response ) {
		$data = $response->get_data();
		return isset( $data['data']['errors'] ) ? wp_json_encode( $data['data']['errors'] ) : wp_json_encode( $data );
	}

	private function compound() {
		$id = self::factory()->post->create( array( 'post_type' => 'ps_compound', 'post_status' => 'publish', 'post_title' => 'Retatrutide 10 mg' ) );
		foreach ( array( 'display_name' => 'Retatrutide 10 mg', 'compound_name' => 'Retatrutide', 'strength_value' => 10, 'strength_unit' => 'mg', 'is_active' => 1 ) as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return $id;
	}

	/**
	 * wp_attachment_is_image() requires an attached FILE, not just a MIME type —
	 * a bare factory attachment fails valid_image() and the vial-photo rule.
	 */
	private function attachment( $mime, $file ) {
		$id = self::factory()->post->create( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => $mime ) );
		update_post_meta( $id, '_wp_attached_file', $file );
		return $id;
	}

	private function image() { return $this->attachment( 'image/jpeg', '2026/08/vial-' . wp_rand( 1000, 9999 ) . '.jpg' ); }

	private function pdf() { return $this->attachment( 'application/pdf', '2026/08/coa-' . wp_rand( 1000, 9999 ) . '.pdf' ); }

	/** A stored record that is complete + failed and passes every rule. */
	private function failed_test( $compound, $batch, $note ) {
		return $this->stored_test( $compound, $batch, array( 'coa_status' => 'failed', 'release_decision_note' => $note, 'is_current' => 0 ) );
	}

	/** A stored record that is complete + approved and passes every rule. */
	private function approved_test( $compound, $batch ) {
		$pdf = $this->pdf();
		return $this->stored_test(
			$compound,
			$batch,
			array(
				'coa_status'      => 'approved',
				'test_date'       => '2026-01-15',
				'testing_lab'     => 'janoshik',
				'vials_tested'    => 3,
				'coa_pdf_id'      => $pdf,
				'coa_page_images' => array( $this->image() ),
				// wp_http_validate_url() resolves non-local hosts with gethostbyname()
				// and rejects anything that does not resolve, so an invented domain
				// makes the fixture depend on DNS. The site's own host short-circuits
				// that check entirely.
				'lab_report_url'  => home_url( '/lab-report' ),
				'is_current'      => 0,
			)
		);
	}

	private function stored_test( $compound, $batch, array $overrides ) {
		$id   = self::factory()->post->create( array( 'post_type' => 'ps_coa_test', 'post_status' => 'publish', 'post_title' => $batch ) );
		$meta = array_merge(
			array(
				'compound_id'            => $compound,
				'batch_number'           => $batch,
				'workflow_stage'         => 'complete',
				'vial_cap_color'         => 'silver',
				'vial_crimp_color'       => 'blue',
				'batch_vial_photo'       => $this->image(),
				'content_unit'           => 'mg',
				'fentanyl_status'        => 'not-tested',
				'fentanyl_result'        => '',
				'fentanyl_method'        => 'Immunoassay',
				'fentanyl_specification' => 'Immunoassay, 50 ng/mL cutoff',
			),
			$overrides
		);
		foreach ( $meta as $key => $value ) { update_post_meta( $id, $key, $value ); }
		return $id;
	}
}
