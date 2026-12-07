<?php
// 0.7.30: the COA name never comes from the storefront title (filtered display copy).
namespace PepSelect\COAArchive { define( 'ABSPATH', '/' ); final class Post_Types { const COA_TEST = 'ps_coa_test'; const COMPOUND = 'ps_compound'; } }
namespace {
	$META = array(); $TITLES = array( 864 => 'GLP-3 R', 547 => '1G-SM 20' ); $FILTERED = array( 864 => 'Retatrutide (GLP-3 RT)', 547 => 'Semaglutide (GLP-1 S)' );
	function __( $s ) { return $s; } function absint( $v ) { return abs( (int) $v ); } function sanitize_text_field( $v ) { return trim( (string) $v ); }
	function add_filter() {} function add_action() {} function apply_filters( $hook, $value ) { return $value; }
	function get_post_meta( $id, $key, $single = false ) { global $META; return $META[ $id ][ $key ] ?? ''; }
	function get_post_field( $field, $id, $context = 'display' ) { global $TITLES; return 'post_title' === $field ? ( $TITLES[ $id ] ?? '' ) : ''; }
	function get_the_title( $id ) { global $FILTERED; return $FILTERED[ $id ] ?? ''; }
	require dirname( __DIR__ ) . '/includes/class-product-matching.php';
	$m = ( new ReflectionClass( PepSelect\COAArchive\Product_Matching::class ) )->newInstanceWithoutConstructor();
	$fail = static function ( $msg ) { fwrite( STDERR, "FAIL: $msg\n" ); exit( 1 ); };
	$r = $m->coa_name( 864 );
	if ( empty( $r['requires_review'] ) || 'GLP-3 R' !== $r['value'] ) { $fail( 'Title without override must need review and must not map to Retatrutide.' ); }
	$r = $m->coa_name( 547 );
	if ( empty( $r['requires_review'] ) || 'Semaglutide (GLP-1 S)' === $r['value'] ) { $fail( 'Filtered storefront title must not seed the COA name.' ); }
	$META[547][ PepSelect\COAArchive\Product_Matching::DISPLAY_NAME_META ] = 'Semaglutide (GLP-1 S)';
	$r = $m->coa_name( 547 );
	if ( ! empty( $r['requires_review'] ) || 'Semaglutide (GLP-1 S)' !== $r['value'] || 'override' !== $r['source'] ) { $fail( 'Override meta must be used as is.' ); }
	echo "COA name contract: OK\n";
}
