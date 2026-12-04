<?php
/**
 * The advisor's "Pull Metrics" on a Google Business Profile service.
 *
 *     php tools/tests/test_gmb_metrics.php
 *
 * It read nothing, for months, and said nothing about why. The cause was a
 * path: the handler called
 *
 *     /local-search-grid/v1/reports/latest-run?location-id=…
 *
 * which is not an endpoint. Every click was a 404 and the panel stayed
 * blank, which is this codebase's recurring failure — a call that fails
 * while reporting nothing — in its other form.
 *
 * api.brightlocal.com distinguishes the two cases on an unauthenticated
 * request, which is how the real paths were established rather than
 * guessed:
 *
 *     a real route            → 401 {"message":"Unauthorized."}
 *     a route that is not     → 404 {"error":{"code":404,…}}
 *
 * So `curl -o /dev/null -w '%{http_code}' https://api.brightlocal.com/<path>`
 * settles any future question here. These checks hold the conclusions.
 */
define( 'ABSPATH', '/x/' );

$pass = 0; $fail = 0;
function check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "PASS  $name\n"; }
	else { $fail++; echo "FAIL  $name\n" . ( $detail ? "        $detail\n" : '' ); }
}

$root = dirname( __DIR__, 2 );
$bl   = file_get_contents( $root . '/portal/class-brightlocal.php' );
$ajx  = file_get_contents( $root . '/portal/ajax-handlers.php' );
$trk  = file_get_contents( $root . '/portal/class-tracking.php' );

// ── The paths ────────────────────────────────────────────────────────────
echo "\n── The endpoints that exist, and the ones that do not ───────────────\n";

check( 'the namespace that does not exist is gone',
	strpos( $ajx, '/local-search-grid/' ) === false
	&& strpos( $bl, "get( '/local-search-grid" ) === false,
	'every request to it 404s, which is why the panel was blank' );
check( 'and so is the other invented namespace',
	strpos( $ajx, '/reputation-manager/v1' ) === false
	&& strpos( $bl, "get( '/reputation-manager/v1" ) === false );

check( 'the grid report is read from the real path',
	strpos( $bl, "'/manage/v1/lsg/reports'" ) !== false );
check( 'the reputation report list too',
	strpos( $bl, "'/manage/v1/rm/reports'" ) !== false );
check( 'and a single reputation report by id',
	strpos( $bl, "'/manage/v1/rm/reports/' . (int) \$report_id" ) !== false );

check( 'the 401-vs-404 oracle is written down where the next person will look',
	strpos( $bl, '401 {"message":"Unauthorized."}' ) !== false
	&& stripos( $bl, 'READ THIS BEFORE CHANGING A PATH' ) !== false,
	'otherwise the next person guesses a path and ships another blank panel' );
check( 'and the dead paths are listed so they are not reintroduced',
	stripos( $bl, 'Confirmed NOT real' ) !== false );

// ── What the branch now reads ────────────────────────────────────────────
echo "\n── Reviews and rating, which BrightLocal does serve ─────────────────\n";

$gmb = substr( $ajx, strpos( $ajx, "if ( \$slug === 'google-business' ) {" ) );
$gmb = substr( $gmb, 0, strpos( $gmb, "// ── Anything with a site" ) );

check( 'the review count is a metric now', strpos( $gmb, "'gmb_new_reviews'" ) !== false );
check( 'and the rating across them', strpos( $gmb, "'gmb_new_review_rating'" ) !== false );
check( 'both name where they were read from',
	substr_count( $gmb, 'BrightLocal Reputation Manager' ) >= 2 );
check( 'a missing reputation report is named, not silently skipped',
	strpos( $gmb, 'No BrightLocal Reputation Manager report exists' ) !== false );

// reviews_count is what BrightLocal has COLLECTED since the report was
// created, not the lifetime total on the profile. A firm with ~300 reviews
// on Google read 15 here, and the advisor reasonably concluded the panel
// was showing another account. It was not — the profile, address, phone and
// CID all matched. The number was right and the label was wrong, which is
// worse: a figure nobody can tell apart from a real one is exactly what
// this portal is not allowed to print.
check( 'the count is not labelled as the profile total',
	strpos( $gmb, "'label' => 'Reviews'" ) === false
	&& strpos( $gmb, "'label' => 'New Reviews'" ) !== false );
check( 'and its unit says what window it covers',
	strpos( $gmb, "'reviews collected' . \$window" ) !== false );
check( 'the window is the date the report was created',
	strpos( $gmb, "\$since = \$full['created_at']" ) !== false
	&& strpos( $gmb, "' since ' . \$from" ) !== false );
check( 'the rating is the average of those reviews, not the profile rating',
	strpos( $gmb, "not the profile" ) !== false
	&& strpos( $gmb, "displayed rating" ) !== false );
check( 'and a rating with no reviews behind it is not reported at all',
	strpos( $gmb, "is_numeric( \$rating ) && is_numeric( \$count ) && (int) \$count > 0" ) !== false,
	'an average of nothing is 0 stars, which reads as a catastrophe' );
check( 'the advisor is told in words where the lifetime figure lives',
	strpos( $gmb, 'NOT the lifetime total on the Google profile' ) !== false );

echo "\n── The rank grid, which it does not serve ───────────────────────────\n";

check( 'the summary fields that never existed are gone',
	strpos( $gmb, "'found_in'" ) === false && strpos( $gmb, "'total_points'" ) === false,
	'the run payload has num_points and num_high_ranking_points; '
	. 'found_in and total_points were invented, so Map Coverage could never appear' );
check( 'and so is the ran_at that was never in the payload',
	strpos( $gmb, "'ran_at'" ) === false );

check( 'the grid report is looked up to confirm the link is live',
	strpos( $gmb, 'lsg_report_for_location' ) !== false );
check( 'a missing grid report is named',
	strpos( $gmb, 'No BrightLocal Local Search Grid report exists' ) !== false );
check( 'the stored grid readings are read back',
	strpos( $gmb, "latest_entities( \$client_id, 'keyword', 'google-business'" ) !== false );
check( 'and when there are none, the route that fills them is named',
	strpos( $gmb, 'record_entity_metrics' ) !== false,
	'"nothing here" with no next step is what an advisor reads as broken' );
check( 'the average is BrightLocal\'s own, not recomputed from the points',
	strpos( $gmb, 'not recomputed from the points' ) !== false,
	'rank 0 means did not appear; averaging raw values scores the invisible '
	. 'points as the best ones' );

check( 'the three figures nothing can read are still named',
	strpos( $gmb, 'Map views, calls from Maps and direction requests' ) !== false );

// ── Reading back what a session recorded ─────────────────────────────────
echo "\n── latest_entities ──────────────────────────────────────────────────\n";

check( 'it exists', strpos( $trk, 'function latest_entities(' ) !== false );
check( 'it returns one row per entity, not one per capture',
	strpos( $trk, 'MAX(captured_on) AS d FROM' ) !== false
	&& strpos( $trk, 'GROUP BY entity_hash' ) !== false,
	'a plain ORDER BY LIMIT returns three days of one keyword and calls them '
	. 'three keywords' );
check( 'and it is bounded', strpos( $trk, 'min( 200, (int) $limit )' ) !== false );

echo "\nPassed: $pass  Failed: $fail\n";
exit( $fail ? 1 : 0 );
