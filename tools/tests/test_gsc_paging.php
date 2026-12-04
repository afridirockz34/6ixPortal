<?php
/**
 * Reading Search Console deep enough to answer the question asked.
 *
 *     php tools/tests/test_gsc_paging.php
 *
 * Search Console's API has no orderBy. Every request returns the top
 * `rowLimit` rows **by clicks** and nothing else. So the obvious
 * implementation — ask for 100 rows, sort them by impressions — answers
 * "of your 100 best-clicking queries, which gets the most impressions",
 * which is a different question, and one that systematically excludes
 * exactly the rows worth finding. A query with 40,000 impressions and two
 * clicks is nowhere near the top 100 by clicks.
 *
 * These checks run against the real gsc_query_rows() with the HTTP call
 * stubbed, so they test the paging and ordering rather than Google.
 */
define( 'ABSPATH', '/x/' );

$pass = 0; $fail = 0;
function check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "PASS  $name\n"; }
	else { $fail++; echo "FAIL  $name\n" . ( $detail ? "        $detail\n" : '' ); }
}

// ── A property to page through ───────────────────────────────────────────
//
// 60,000 queries, ordered by clicks the way Google orders them. Impressions
// run the OTHER way on purpose: the rows with the most impressions are the
// ones with the fewest clicks, so any implementation that only looks at the
// first page cannot find them.
$TOTAL = 60000;
$GLOBALS['CALLS'] = array();

function fake_row( $i ) {
	return array(
		'keys'        => array( 'query ' . $i ),
		'clicks'      => $GLOBALS['TOTAL_ROWS'] - $i,   // descending: Google's order
		'impressions' => $i * 10,                        // ascending: the inverse
		'ctr'         => 0.01,
		'position'    => 12.0,
	);
}
$GLOBALS['TOTAL_ROWS'] = $TOTAL;

/**
 * The transport, stubbed. Honours rowLimit and startRow exactly as the API
 * does, including returning a short page at the end of the property.
 */
function six_test_gsc_page( $body ) {
	$GLOBALS['CALLS'][] = array( 'rowLimit' => $body['rowLimit'] ?? null,
	                             'startRow' => $body['startRow'] ?? null );
	if ( empty( $body['dimensions'] ) ) {
		return array( 'rows' => array( array( 'clicks' => 900, 'impressions' => 120000,
		                                      'ctr' => 0.0075, 'position' => 18.2 ) ) );
	}
	$start = (int) ( $body['startRow'] ?? 0 );
	$limit = (int) ( $body['rowLimit'] ?? 1000 );
	$rows  = array();
	for ( $i = $start; $i < min( $start + $limit, $GLOBALS['TOTAL_ROWS'] ); $i++ ) {
		$rows[] = fake_row( $i );
	}
	return array( 'rows' => $rows );
}

/* Six_Analytics is large and pulls in WordPress. Rather than loading it,
   this subclasses the two seams the method uses — the token and the HTTP
   call — on a copy of the class body. Reading the method out of the file
   keeps the test honest: it runs the shipped code, not a paraphrase. */
$src = file_get_contents( dirname( __DIR__, 2 ) . '/portal/class-analytics.php' );
preg_match( '/const GSC_PAGE.*?\n(    public static function gsc_query_rows.*?\n    \})/s', $src, $m );
if ( ! $m ) { echo "FAIL  could not find gsc_query_rows in class-analytics.php\n"; exit( 1 ); }
preg_match( '/const GSC_PAGE\s*=\s*(\d+)/', $src, $pg );
preg_match( '/const GSC_POOL_MAX\s*=\s*(\d+)/', $src, $pm );

eval( '
class GSCTest {
	const GSC_PAGE = ' . (int) $pg[1] . ';
	const GSC_POOL_MAX = ' . (int) $pm[1] . ';
	public static function resolve_gsc_site( $s ) { return array( "site" => $s ); }
	public static function token() { return "tok"; }
	private static function gsc_query( $url, $token, $body ) { return six_test_gsc_page( $body ); }
' . $m[1] . '
}' );

$PAGE = GSCTest::GSC_PAGE;
$POOL = GSCTest::GSC_POOL_MAX;

// ── Ordering by clicks ───────────────────────────────────────────────────
echo "\n── Clicks is Google's own order, so one page is enough ──────────────\n";

$GLOBALS['CALLS'] = array();
$r = GSCTest::gsc_query_rows( 'https://x.ca/', 28, 25, 'clicks' );
check( 'it asks for exactly what was wanted',
	count( $GLOBALS['CALLS'] ) === 1 && $GLOBALS['CALLS'][0]['rowLimit'] === 25,
	json_encode( $GLOBALS['CALLS'] ) );
check( 'and returns that many', count( $r['rows'] ) === 25 );
check( 'in the order Google gave them',
	$r['rows'][0]['query'] === 'query 0' && $r['rows'][24]['query'] === 'query 24' );
check( 'without claiming to have scanned more than it read', $r['scanned'] === 25 );
check( 'and without flagging truncation', $r['truncated'] === false );

// ── Ordering by impressions ──────────────────────────────────────────────
echo "\n── Impressions needs a deep pool, because Google will not sort ──────\n";

$GLOBALS['CALLS'] = array();
$r = GSCTest::gsc_query_rows( 'https://x.ca/', 28, 25, 'impressions' );

check( 'it pages rather than taking one request',
	count( $GLOBALS['CALLS'] ) > 1, count( $GLOBALS['CALLS'] ) . ' request(s)' );
check( 'each page starts where the last one ended',
	$GLOBALS['CALLS'][0]['startRow'] === 0
	&& $GLOBALS['CALLS'][1]['startRow'] === $PAGE,
	json_encode( array_column( $GLOBALS['CALLS'], 'startRow' ) ) );
check( 'no page asks for more than Google allows',
	count( array_filter( $GLOBALS['CALLS'], function ( $c ) use ( $PAGE ) {
		return $c['rowLimit'] > $PAGE; } ) ) === 0 );

check( 'the top row is the one with the most impressions, not the most clicks',
	$r['rows'][0]['query'] === 'query ' . ( $TOTAL - 1 ),
	'got ' . $r['rows'][0]['query'] . ' — this is the whole point of the sort: '
	. 'that row has the FEWEST clicks in the property' );
check( 'and the rows descend by impressions',
	$r['rows'][0]['impressions'] > $r['rows'][1]['impressions']
	&& $r['rows'][1]['impressions'] > $r['rows'][2]['impressions'] );
check( 'the limit still applies after the sort', count( $r['rows'] ) === 25 );
check( 'it reports how deep it actually looked', $r['scanned'] === $TOTAL,
	'scanned ' . $r['scanned'] );
check( 'and this property fits inside the pool, so nothing is flagged lost',
	$r['truncated'] === false );

// ── A property bigger than the pool ──────────────────────────────────────
echo "\n── A property too big to read in full says so ───────────────────────\n";

$GLOBALS['TOTAL_ROWS'] = $POOL + 10000;
$GLOBALS['CALLS'] = array();
$r = GSCTest::gsc_query_rows( 'https://x.ca/', 28, 25, 'impressions' );
check( 'it stops at the ceiling rather than paging for ever',
	$r['scanned'] === $POOL, 'scanned ' . $r['scanned'] . ', ceiling ' . $POOL );
check( 'and says the answer is only true of what it read',
	$r['truncated'] === true,
	'silently returning the top of a partial pool as "the highest impressions" '
	. 'is the invented-measurement failure in another costume' );
$GLOBALS['TOTAL_ROWS'] = $TOTAL;

// ── A property smaller than one page ─────────────────────────────────────
echo "\n── A short property is complete, not truncated ──────────────────────\n";

$GLOBALS['TOTAL_ROWS'] = 40;
$GLOBALS['CALLS'] = array();
$r = GSCTest::gsc_query_rows( 'https://x.ca/', 28, 25, 'impressions' );
check( 'a short page ends the paging',
	count( $GLOBALS['CALLS'] ) === 1,
	'Google returning fewer rows than asked for means there are no more' );
check( 'it scanned the whole property', $r['scanned'] === 40 );
check( 'and reports it as complete', $r['truncated'] === false );
check( 'with the top impressions row first', $r['rows'][0]['query'] === 'query 39' );
$GLOBALS['TOTAL_ROWS'] = $TOTAL;

// ── Failure part-way through ─────────────────────────────────────────────
echo "\n── A failure part-way through is partial, never silently whole ──────\n";

$GLOBALS['FAIL_AFTER'] = 1;
function six_test_gsc_page_failing( $body ) {
	if ( ! empty( $body['dimensions'] ) && (int) ( $body['startRow'] ?? 0 ) > 0 ) {
		return array( 'error' => 'Search Console: rate limited.' );
	}
	return six_test_gsc_page( $body );
}
eval( 'class GSCFail extends GSCTest {
	private static function gsc_query( $url, $token, $body ) { return six_test_gsc_page_failing( $body ); }
' . $m[1] . '
}' );
$r = GSCFail::gsc_query_rows( 'https://x.ca/', 28, 25, 'impressions' );
check( 'a later page failing keeps what was read', ! isset( $r['error'] ) && $r['scanned'] > 0 );
check( 'and marks the result truncated', ! empty( $r['truncated'] ) );

// A failure on the FIRST page is a failure, not an empty list.
$GLOBALS['TOTAL_ROWS'] = 0;
function six_test_gsc_page_dead( $body ) { return array( 'error' => 'Search Console API is not enabled.' ); }
eval( 'class GSCDead extends GSCTest {
	private static function gsc_query( $url, $token, $body ) { return six_test_gsc_page_dead( $body ); }
' . $m[1] . '
}' );
$r = GSCDead::gsc_query_rows( 'https://x.ca/', 28, 25, 'clicks' );
check( 'a failure on the first page is reported as an error',
	isset( $r['error'] ),
	'an empty query list reads as "this site ranks for nothing"' );

echo "\nPassed: $pass  Failed: $fail\n";
exit( $fail ? 1 : 0 );
