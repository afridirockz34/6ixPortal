<?php
/**
 * What the dashboards show when a client or an advisor opens them.
 *
 *     php tools/tests/test_dashboard_detail.php
 *
 * Four complaints, all of the same kind: the page showed a number and could
 * not show what was behind it.
 *
 *   - "Optimization proof section has very little information." Six counts
 *     and a bar said we changed 844 title tags, and nothing on the page said
 *     what any one of them now reads. Each row opens onto the real before
 *     and after.
 *   - "Remove verify from the column." A column holding a link for the one
 *     category that happened to carry a verify_url, and a date for the rest.
 *   - "Make months expandable and closed as page load." Twelve months of
 *     tasks is three screens of scrolling before anything else on the page.
 *   - "Instead of showing the health of the clients to advisor, show to do
 *     tasks in that month." A health score built from logins and service
 *     count is a number an advisor can read and still not know what to do
 *     about before the month ends.
 *
 * These read the templates. There is no clicking: a panel that quietly stops
 * being emitted is invisible until somebody opens the page, and in this
 * codebase that has meant a customer opening it.
 */
define( 'ABSPATH', '/x/' );

$pass = 0; $fail = 0;
function check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "PASS  $name\n"; }
	else { $fail++; echo "FAIL  $name\n" . ( $detail ? "        $detail\n" : '' ); }
}

$root = dirname( __DIR__, 2 );
$cust = file_get_contents( $root . '/portal/templates/customer-dashboard.php' );
$adv  = file_get_contents( $root . '/portal/templates/advisor-dashboard.php' );
$trk  = file_get_contents( $root . '/portal/class-tracking.php' );
$ajx  = file_get_contents( $root . '/portal/ajax-handlers.php' );
$tsk  = file_get_contents( $root . '/portal/class-tasks.php' );

// ── Optimization proof ───────────────────────────────────────────────────
echo "\n── The proof opens onto the actual changes ──────────────────────────\n";

check( 'Six_Tracking can fetch the work behind each category',
	strpos( $trk, 'function proof_detail(' ) !== false );
check( 'and it queries per category rather than taking the newest N overall',
	strpos( $trk, "'category'     => \$cat," ) !== false,
	'one global LIMIT fills up with whichever category was worked on last '
	. 'and returns nothing for the others' );
check( 'it is bounded, so forty categories is not forty queries on one panel',
	strpos( $trk, 'array_slice( $categories, 0, 20 )' ) !== false );

check( 'the dashboard asks for that detail',
	strpos( $cust, 'Six_Tracking::proof_detail(' ) !== false );
check( 'a category with work behind it renders as a fold',
	strpos( $cust, '$tag  = $logs ? \'details\' : \'div\';' ) !== false );
check( 'and a category with none does not pretend to open',
	strpos( $cust, '$head = $logs ? \'summary\' : \'div\';' ) !== false,
	'a row that expands to nothing is worse than one that does not expand' );
check( 'the fold shows the before and the after',
	strpos( $cust, "\$w['before'] !== '' || \$w['after'] !== ''" ) !== false );
check( 'it says when it is showing a subset',
	strpos( $cust, 'The <?php echo count( $logs ); ?> most recent of' ) !== false,
	'"6 live" over three rows has to say the three are the newest three' );

check( 'the Verify column is gone',
	strpos( $cust, 'Verify &rarr;' ) === false
	&& strpos( $cust, 'Verify →' ) === false );
check( 'and the single "see the last 5 changes" fold went with it',
	strpos( $cust, 'changes in detail' ) === false,
	'it showed the five newest changes across every category, so it could '
	. 'not answer "what did you do to my title tags"' );

check( 'both proof panels draw from one renderer',
	substr_count( $cust, '$six_proof_table(' ) === 2
	&& substr_count( $cust, '$six_proof_table = function' ) === 1,
	'the panel shown with metrics and the one shown without had drifted apart' );
check( 'a details row is laid out as the table row it replaced',
	strpos( $cust, '.six-proof-row > summary{list-style:none}' ) !== false,
	'the default marker forces list-item display and shifts every column right' );

// ── The plan's months ────────────────────────────────────────────────────
echo "\n── Plan months are folds ────────────────────────────────────────────\n";

check( 'each month is a details element',
	strpos( $cust, '<details class="six-plan-month">' ) !== false );
check( 'none of them is open on load',
	strpos( $cust, 'class="six-plan-month" open' ) === false );
check( 'a closed month still reports its own progress',
	strpos( $cust, "' of '.count(\$pms).' done'" ) !== false );
check( 'and still flags what is waiting on the client',
	strpos( $cust, 'waiting on you' ) !== false );
check( 'the summary marker is suppressed the same way',
	strpos( $cust, '.six-plan-month > summary{list-style:none}' ) !== false );

// ── The service graphs ───────────────────────────────────────────────────
echo "\n── Target graphs: hover, and the target being reached ───────────────\n";

check( 'the plot box is a containing block for the hover label',
	strpos( $cust, '.six-target-plot{height:112px;margin:2px -2px 0;position:relative}' ) !== false,
	'the label is positioned against the box by the drawing code' );
check( 'there is a hover readout at all',
	strpos( $cust, 'six-target-tip' ) !== false );
check( 'it reads the nearest point rather than interpolating one',
	strpos( $cust, 'var d = Math.abs(xs[k] - cx);' ) !== false,
	'a value between two readings is a value nobody measured' );
check( 'it corrects for the SVG being scaled into its column',
	strpos( $cust, 'cx = cx * (W / (r.width || W));' ) !== false,
	'this is the bug the overview graph had: the hover read 20% to the left' );
check( 'touch gets the readout too',
	strpos( $cust, "svg.addEventListener('touchmove', show" ) !== false,
	'most of these dashboards are read on a phone' );

check( 'the target is drawn as a line across the plot',
	strpos( $cust, 'x1: PAD_L, y1: ty, x2: W - PAD_R, y2: ty' ) !== false,
	'without it there is nothing for the measured line to be seen hitting' );
check( 'the run to the target is solid once it is met, dashed while it is not',
	strpos( $cust, "'stroke-dasharray': data.met ? null : '3 4'" ) !== false,
	'a dashed line is a projection; once it is reached it is not one' );
check( 'the graph says so in words',
	strpos( $cust, "badge.textContent = 'Target achieved';" ) !== false );
check( 'and so does the card heading',
	strpos( $cust, 'Target achieved</span>' ) !== false );
check( 'reaching it is green whatever the service accent is',
	strpos( $cust, "var tcol = data.met ? '#1a9d5c' : accent;" ) !== false,
	'"we got there" should not need the reader to know which colour means what' );

// ── The advisor's month ──────────────────────────────────────────────────
echo "\n── The advisor sees this month's work, not a health score ───────────\n";

check( 'Six_Tasks can report a month as done over total',
	strpos( $tsk, 'function month_progress(' ) !== false );
check( 'it counts in SQL rather than walking all()',
	strpos( $tsk, 'SUM(CASE WHEN status=%s THEN 1 ELSE 0 END) AS done' ) !== false,
	"all()'s LIMIT would quietly cap a busy month and under-report the plan" );
check( 'it counts only published tasks',
	strpos( $tsk, 'AND month_no=%d AND published=1' ) !== false,
	'a draft plan is not work the client has been shown' );
check( 'no plan for this month is null, not nought per cent',
	strpos( $tsk, "\$out['pct'] = \$out['total'] > 0" ) !== false,
	'a zero would sort every client without a plan to the top of the list' );

check( 'the stat card is the month\'s tasks',
	strpos( $adv, "This Month's Tasks" ) !== false );
check( 'and Avg Health Score is off the overview',
	strpos( $adv, 'Avg Health Score' ) === false );
check( 'the done figure is the green one',
	strpos( $adv, 'style="color:var(--success)"><?php echo number_format($month_done);?>' ) !== false,
	'the client asked for "20/100, 20 in green"' );
check( 'the client table column is the month too',
	strpos( $adv, "<th>This month's tasks</th>" ) !== false
	&& strpos( $adv, '<th>Health</th><th>Services</th><th>MRR</th><th>Action</th>' ) === false );
check( 'a client with no plan this month says so',
	strpos( $adv, 'No plan this month' ) !== false,
	'rather than reading as a client who has done none of it' );
check( 'the list sorts by least finished, with no-plan last',
	strpos( $adv, 'if ($pa === null) return 1;' ) !== false );
check( 'the Review button follows the column beside it',
	strpos( $adv, 'if($mpct!==null && $mpct<50):' ) !== false,
	'driven by health it would flag a client at 20 of 20 and not one at 2 of 20' );

// ── The advisor's metric panel: the foundation ───────────────────────────
//
// The advisor's words: "I have to pull data each time and then set the
// before value to the one that I added before as now. It is a manual work."
//
// It was manual because nothing in the portal recorded WHICH metrics an
// integration can measure. Every row looked the same, so every row was
// treated as hand-entered. These are the pieces the panel is built on.
echo "\n── Every metric says where it comes from ────────────────────────────\n";

$dm_src = file_get_contents( $root . '/portal/class-dashboard-metrics.php' );

check( 'the catalogue declares a source per metric',
	substr_count( $dm_src, "'source' =>" ) >= 20,
	'the panel cannot tell auto from manual without it' );
check( 'the sources are named for a human',
	strpos( $dm_src, "function sources()" ) !== false
	&& strpos( $dm_src, "'label' => 'Entered by hand'" ) !== false );
check( 'and each says whether anything refreshes it',
	strpos( $dm_src, "'auto' => false" ) !== false
	&& strpos( $dm_src, "function is_auto(" ) !== false );
check( 'an Ahrefs figure is marked an estimate',
	strpos( $dm_src, "'ahrefs'       => array( 'label' => 'Ahrefs',           'auto' => true, 'estimate' => true )" ) !== false,
	'a measurement and an estimate must not become indistinguishable' );
check( 'a metric the advisor invented reads as custom',
	strpos( $dm_src, 'function is_custom(' ) !== false );
check( 'and an uncatalogued metric defaults to manual, not to auto',
	strpos( $dm_src, "return 'manual';" ) !== false
	&& strpos( $dm_src, 'a stale custom' ) !== false,
	'a stale custom figure beside six live ones is the worst row on the page' );

check( 'the panel can list what COULD be measured, not just what is saved',
	strpos( $dm_src, 'function measurable(' ) !== false );
check( '  including metrics with no row yet',
	strpos( $dm_src, 'is the thing the advisor needs to' ) !== false,
	'"we could measure this and nobody turned it on" is invisible in a list '
	. 'built from saved rows' );

echo "\n── The GMB metrics that were asked for ──────────────────────────────\n";

foreach ( array( 'gmb_top3_points', 'gmb_top3_pct', 'gmb_new_reviews',
                 'gmb_new_review_rating', 'gmb_review_reply_rate', 'gmb_photos' ) as $k ) {
	check( "$k is in the catalogue", strpos( $dm_src, "'$k'" ) !== false );
}
check( 'top-three grid points is explained as the one to lead on',
	strpos( file_get_contents( $root . '/.claude/skills/seo-strategy-builder/references/performance-tracking.md' ),
	        'the local metric worth leading on' ) !== false );
check( 'and new reviews carries its warning',
	strpos( file_get_contents( $root . '/.claude/skills/seo-strategy-builder/references/performance-tracking.md' ),
	        'NOT the profile\'s lifetime review count' ) !== false );

echo "\n── The two columns, added the way this codebase has to add them ─────\n";

check( 'published and source are the columns',
	strpos( $dm_src, 'function metric_columns()' ) !== false
	&& strpos( $dm_src, "'published' => \"TINYINT(1) NOT NULL DEFAULT 1\"" ) !== false );
check( 'existing rows stay visible',
	strpos( $dm_src, 'DEFAULT 1' ) !== false
	&& strpos( $dm_src, 'would be a worse bug than the one' ) !== false,
	'a migration that hid live metrics is worse than the gap it closes' );
check( 'they are added by an explicit ALTER, not by dbDelta',
	strpos( $dm_src, 'ADD COLUMN' ) !== false
	&& strpos( $dm_src, 'CLAUDE.md spells out why' ) !== false,
	'dbDelta does not ALTER when the statement says CREATE TABLE IF NOT EXISTS' );
check( 'a failed ALTER is not recorded as done',
	strpos( $dm_src, "if ( ! \$out['failed'] ) {" ) !== false
	&& strpos( $dm_src, 'would never be retried' ) !== false,
	'MySQL strict mode fails the whole UPDATE on a column that is not there' );
check( 'a fresh install does not record the signature either',
	strpos( $dm_src, 'Do NOT record the' ) !== false );
check( 'the migration runs on both hooks',
	substr_count( $dm_src, "'Six_Dash_Metrics', 'ensure_metric_columns'" ) === 2 );
check( 'and is guarded for the test harness',
	strpos( $dm_src, "if ( function_exists( 'add_action' ) ) {" ) !== false,
	'the suite loads this class with no WordPress around it' );

// ── The panel itself ─────────────────────────────────────────────────────
echo "\n── One box per measurable metric, not per saved row ─────────────────\n";

check( 'the panel merges the catalogue with the saved rows',
	strpos( $adv, 'Six_Dash_Metrics::measurable($slug)' ) !== false
	&& strpos( $adv, '$svc_boxes' ) !== false );
check( 'a metric with no figure yet still gets a box',
	strpos( $adv, 'Not pulled yet' ) !== false,
	'"we can measure this and nobody turned it on" was invisible in a list '
	. 'built from saved rows' );
check( 'and it says how to fill it',
	strpos( $adv, 'Press Pull Metrics to read it from' ) !== false );
check( 'a row the advisor invented is kept, not dropped for being uncatalogued',
	strpos( $adv, "'custom' => class_exists('Six_Dash_Metrics')" ) !== false );
check( 'an auto metric is badged auto with its source',
	strpos( $adv, '>Auto</span>' ) !== false );
check( 'a manual one is badged manual',
	strpos( $adv, '>Manual</span>' ) !== false
	&& strpos( $adv, 'update by hand' ) !== false,
	'the client asked for custom metrics to be visually distinct, because they '
	. 'are the ones that go stale silently' );
check( 'a custom row says it is the advisor\'s own',
	strpos( $adv, 'Your own metric' ) !== false );

echo "\n── The checkbox decides what the customer sees ──────────────────────\n";

check( 'every saved box carries a publish checkbox',
	strpos( $adv, 'class="six-metric-pub"' ) !== false
	&& strpos( $adv, "Show on the customer's dashboard" ) !== false );
check( 'a missing column reads as published, not hidden',
	strpos( $adv, "!isset(\$met->published) || (int)\$met->published === 1" ) !== false,
	'a migration that hid live metrics is worse than the gap it closes' );
check( 'the toggle reverts itself when the write fails',
	strpos( $adv, 'self.checked=!on;' ) !== false,
	'a tick that stays ticked while the write failed is an advisor believing '
	. 'a metric is live when the customer cannot see it' );
check( 'the endpoint exists and reports a refused write',
	strpos( $ajx, "wp_ajax_six_set_metric_published" ) !== false
	&& strpos( $ajx, "if ( \$ok === false ) {" ) !== false );
check( 'matched-but-unchanged is not read as a failure',
	strpos( $ajx, 'returns 0 for "matched but unchanged"' ) !== false,
	'$wpdb->update returns 0 when the value was already what you set' );
check( 'the customer only sees published rows',
	strpos( $cust, "(int) \$m->published === 1" ) !== false );
// A fragment that sits inside one line. Flattening is not enough on its
// own here: the comment is a /* */ block, so collapsing whitespace leaves
// the leading "*" of each continuation line in the middle of the sentence.
check( '  filtered in PHP so a missing column cannot blank the dashboard',
	strpos( $cust, 'fail the whole query on an unknown column' ) !== false );

echo "\n── Pull Metrics writes, and rotates before/now ──────────────────────\n";

check( 'there is one gatherer, shared by both callers',
	strpos( $ajx, 'function six_gather_live_metrics(' ) !== false
	&& substr_count( $ajx, 'six_gather_live_metrics(' ) >= 3,
	'a second copy would drift, and the half that drifted would be the one '
	. 'nobody was looking at' );
check( 'the pull endpoint exists',
	strpos( $ajx, 'wp_ajax_six_pull_service_metrics' ) !== false );
check( 'THE ROTATION: the old now becomes before',
	strpos( $ajx, "'previous_value' => \$row ? (string) \$row['current_value']" ) !== false,
	'this is the hand work the endpoint exists to remove' );
check( 'targets are never touched by a pull',
	strpos( $ajx, 'It comes from the strategy, never from a pull' ) !== false );
check( 'a metric nothing can measure is left completely alone',
	strpos( $ajx, 'A metric the catalogue has no source for is left completely alone' ) !== false,
	'overwriting a hand-entered figure with a blank is silent loss' );
check( 'a brand new metric is created unpublished',
	strpos( $ajx, "\$data['published'] = 0;" ) !== false,
	'a pull that silently put six new figures on a dashboard would be the '
	. 'portal deciding what the client sees' );
check( 'the write is suppressed so the JSON is not corrupted',
	strpos( $ajx, "\$wpdb->suppress_errors( true );" ) !== false );
check( 'and a failed write is named in the response',
	strpos( $ajx, "'failed'   => \$failed," ) !== false
	&& strpos( $ajx, 'Reported, never swallowed' ) !== false );

echo "\n── Daily at 8am, without anybody pressing anything ──────────────────\n";

check( 'the daily sync refreshes the auto metrics',
	strpos( $trk, 'function refresh_auto_metrics()' ) !== false
	&& strpos( $trk, 'self::refresh_auto_metrics();' ) !== false );
check( 'it skips anything manual',
	strpos( $trk, 'Six_Dash_Metrics::is_auto(' ) !== false );
check( 'it creates nothing overnight',
	strpos( $trk, 'Nothing is CREATED here' ) !== false,
	'a new metric appearing on a dashboard with no advisor having looked at '
	. 'it is the portal deciding' );
check( 'an unchanged figure is not rewritten',
	strpos( $trk, "=== \$now ) continue;" ) !== false,
	'rotating before/now on an identical pull would erase the real previous' );
check( 'a failed row is logged and the rest carry on',
	strpos( $trk, 'daily refresh failed for' ) !== false );
check( 'the sync runs at 08:00 site time',
	strpos( $trk, "strtotime( 'today 08:00', \$now )" ) !== false );

echo "\nPassed: $pass  Failed: $fail\n";
exit( $fail ? 1 : 0 );
