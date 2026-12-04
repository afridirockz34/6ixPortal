<?php
/**
 * The questionnaire's scope, and when it goes away.
 *
 * Two things were reported from live use, and they are the same bug seen from
 * two angles:
 *
 *   "the questions are showing up after some time"
 *   "even after filling it fully, after some time it shows a few more
 *    questions, sometimes already answered and empty"
 *
 * The question set was built from whatever services were active *at the
 * moment the page rendered*. An advisor activating a second service three
 * weeks later silently added that service's questions to a form the client
 * had already finished — so a questionnaire that read 100% on Monday was
 * asking four new questions on Friday, and `only_if_svc` could introduce a
 * question whose answer had never been stored under that key, which is why
 * some of them came back blank.
 *
 * A questionnaire is a thing you hand somebody. The scope is frozen when it
 * is issued, so the advisor can see what was asked and what was not.
 *
 * What the frozen scope is NOT is the set of questions the client may
 * answer. Those are the union of the frozen scope and whatever they are
 * paying for now — see six_questionnaire_answerable_slugs(). Treating the
 * frozen list as the answerable one, while the page drew the live one, is
 * what made a questionnaire unsubmittable with no visible blank question.
 * A service added after issue gets its questions asked; a service dropped
 * after issue keeps its questions answerable rather than blocking submit.
 *
 * The third rule: a finished questionnaire clears itself after three days,
 * rather than staying at the top of the client's dashboard for ever.
 *
 *     php tools/tests/test_questionnaire_scope.php
 */
define( 'ABSPATH', '/x/' );
define( 'DAY_IN_SECONDS', 86400 );

$pass = 0; $fail = 0;
function check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "PASS  $name\n"; }
	else { $fail++; echo "FAIL  $name\n" . ( $detail ? "        $detail\n" : '' ); }
}

// ── A very small slice of WordPress ──────────────────────────────────────
$GLOBALS['META'] = array();
$GLOBALS['NOW']  = strtotime( '2026-11-18 10:00:00' );

function get_user_meta( $id, $key, $single = false ) {
	return $GLOBALS['META'][ (int) $id ][ $key ] ?? '';
}
function update_user_meta( $id, $key, $val ) {
	$GLOBALS['META'][ (int) $id ][ $key ] = $val; return true;
}
function delete_user_meta( $id, $key ) {
	unset( $GLOBALS['META'][ (int) $id ][ $key ] ); return true;
}
function current_time( $type ) {
	return $type === 'timestamp' ? $GLOBALS['NOW'] : gmdate( 'Y-m-d H:i:s', $GLOBALS['NOW'] );
}
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s ); }
function wp_json_encode( $d ) { return json_encode( $d ); }
function get_userdata( $id ) { return null; }
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function apply_filters( $tag, $v ) { return $v; }
function do_action( ...$a ) {}
function wp_mail( ...$a ) { return true; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function wp_generate_password( $n = 12, $s = true ) { return str_repeat( 'x', $n ); }
function get_option( $k, $d = '' ) { return $d; }
function update_option( $k, $v ) { return true; }

class Six_Test_QWPDB {
	public $prefix = 'wp_';
	public $slugs = array( 'seo' );
	public function prepare( $q, ...$a ) { return $q; }
	public function get_col( $q, $i = 0 ) { return $this->slugs; }
	public function get_var( $q ) { return null; }
	public function get_results( $q ) { return array(); }
	public function get_row( $q ) { return null; }
}
$GLOBALS['wpdb'] = new Six_Test_QWPDB();

require dirname( __DIR__, 2 ) . '/portal/data-seo-questionnaire.php';

$CLIENT = 42;
function reset_client() {
	global $CLIENT;
	$GLOBALS['META'][ $CLIENT ] = array();
	$GLOBALS['wpdb']->slugs = array( 'seo' );
}

// ── The scope is frozen when the questionnaire is issued ─────────────────
reset_client();
check( 'with nothing issued, the live service list is used',
	six_questionnaire_client_slugs( $CLIENT ) === array( 'seo' ) );

six_issue_strategy_questionnaire( $CLIENT, false );
check( 'issuing records the scope',
	get_user_meta( $CLIENT, SIX_Q_SCOPE_META, true ) === array( 'seo' ),
	var_export( get_user_meta( $CLIENT, SIX_Q_SCOPE_META, true ), true ) );

// The whole bug, reproduced: a second service goes live afterwards.
$GLOBALS['wpdb']->slugs = array( 'seo', 'google-business' );
check( 'activating another service does NOT change what they are asked',
	six_questionnaire_client_slugs( $CLIENT ) === array( 'seo' ),
	'got ' . implode( ',', six_questionnaire_client_slugs( $CLIENT ) )
	. ' — a finished questionnaire would sprout new questions' );
check( 'but the advisor is told the new service was never asked about',
	six_questionnaire_scope_gap( $CLIENT ) === array( 'google-business' ),
	var_export( six_questionnaire_scope_gap( $CLIENT ), true ) );

// Re-issuing is the deliberate act that widens it.
six_issue_strategy_questionnaire( $CLIENT, false );
check( 're-issuing re-freezes the scope to what is live now',
	six_questionnaire_client_slugs( $CLIENT ) === array( 'seo', 'google-business' ),
	implode( ',', six_questionnaire_client_slugs( $CLIENT ) ) );
check( 'and the gap closes', six_questionnaire_scope_gap( $CLIENT ) === array() );

// Re-issuing must not reset the date it was first issued.
reset_client();
six_issue_strategy_questionnaire( $CLIENT, false );
$first_issued = six_strategy_questionnaire_issued_at( $CLIENT );
$GLOBALS['NOW'] += 5 * DAY_IN_SECONDS;
six_issue_strategy_questionnaire( $CLIENT, false );
check( 're-issuing keeps the original issue date',
	six_strategy_questionnaire_issued_at( $CLIENT ) === $first_issued );
$GLOBALS['NOW'] -= 5 * DAY_IN_SECONDS;

// Withdrawing clears all three, or the next issue inherits a stale scope.
six_withdraw_strategy_questionnaire( $CLIENT );
check( 'withdrawing clears the issue date', ! six_strategy_questionnaire_issued( $CLIENT ) );
check( 'and the frozen scope with it',
	get_user_meta( $CLIENT, SIX_Q_SCOPE_META, true ) === '',
	'the next issue would inherit a scope from the wrong engagement' );

// A corrupted or half-written scope falls back rather than asking nothing.
reset_client();
update_user_meta( $CLIENT, SIX_Q_SCOPE_META, 'not-an-array' );
check( 'a scope that is not a list falls back to the live services',
	six_questionnaire_client_slugs( $CLIENT ) === array( 'seo' ) );
update_user_meta( $CLIENT, SIX_Q_SCOPE_META, array() );
check( 'and so does an empty one, rather than asking nothing at all',
	six_questionnaire_client_slugs( $CLIENT ) === array( 'seo' ),
	'an empty scope would render a questionnaire with no questions' );

// ── It clears itself three days after being handed in ────────────────────
reset_client();
six_issue_strategy_questionnaire( $CLIENT, false );

$v = six_questionnaire_visible( $CLIENT );
check( 'an unsubmitted questionnaire is shown', $v['show'] === true );
check( 'and says why it is still there', $v['reason'] === 'not submitted' );

update_user_meta( $CLIENT, SIX_Q_SUBMITTED_META, current_time( 'mysql' ) );
$v = six_questionnaire_visible( $CLIENT );
check( 'the day it is submitted it is still shown, so they can check what they said',
	$v['show'] === true );
check( 'with the date it will clear', $v['clears_on'] === gmdate( 'Y-m-d', $GLOBALS['NOW'] + 3 * DAY_IN_SECONDS ) );

$GLOBALS['NOW'] += 2 * DAY_IN_SECONDS;
check( 'two days later it is still there', six_questionnaire_visible( $CLIENT )['show'] === true );

$GLOBALS['NOW'] += 1 * DAY_IN_SECONDS + 60;
$v = six_questionnaire_visible( $CLIENT );
check( 'three days later it is gone', $v['show'] === false );
check( 'and the reason is that it is finished, not that it broke',
	$v['reason'] === 'completed' );

check( 'three days is stated once, as a constant', SIX_Q_CLEAR_DAYS === 3 );

// An unreadable submission date keeps it on screen. Hiding a questionnaire
// because a timestamp would not parse is the wrong way to fail.
reset_client();
six_issue_strategy_questionnaire( $CLIENT, false );
update_user_meta( $CLIENT, SIX_Q_SUBMITTED_META, 'not a date' );
check( 'an unreadable submission date leaves it visible',
	six_questionnaire_visible( $CLIENT )['show'] === true );

// ── The templates use the frozen scope, not the live list ────────────────
$cust = file_get_contents( dirname( __DIR__, 2 ) . '/portal/templates/customer-dashboard.php' );
check( 'the sidebar badge is built from the frozen scope',
	strpos( $cust, "six_seo_questionnaire_progress(\$user_id, \$q_scope, 'strategy')" ) !== false );
check( 'and the form itself from the same scope',
	strpos( $cust, "six_seo_questionnaire_for_client( \$q_scope, 'strategy' )" ) !== false,
	'a badge counting questions the form never renders is worse than no badge' );
check( 'the sidebar link honours the three-day clear',
	strpos( $cust, 'six_questionnaire_visible' ) !== false );

// ── "Still to answer" only once the list is short enough to be useful ────
// On a fresh questionnaire the list is every question in the form, printed
// above the form that already holds them. That is not help; it reads as a
// backlog, and the client has not been given a chance to start yet.
check( 'nothing outstanding — no list',       six_questionnaire_outstanding_shown( 0 )  === false );
check( 'one left — list it',                  six_questionnaire_outstanding_shown( 1 )  === true );
check( 'nine left — list it',                 six_questionnaire_outstanding_shown( 9 )  === true );
check( 'ten left — not yet',                  six_questionnaire_outstanding_shown( 10 ) === false,
	'ten is the boundary: fewer than ten shows, ten does not' );
check( 'the whole form outstanding — no list', six_questionnaire_outstanding_shown( 58 ) === false );
check( 'the threshold is stated once, as a constant', SIX_Q_OUTSTANDING_MAX === 10 );

// Both renderers have to apply it, and their JavaScript re-renders the same
// list after every autosave — so the rule has to survive into the browser.
// It travels as data-max on the wrapper rather than as a second literal 10.
foreach ( array(
	'customer-dashboard.php' => $cust,
	'questionnaire-page.php' => file_get_contents( dirname( __DIR__, 2 ) . '/portal/questionnaire-page.php' ),
) as $name => $src ) {
	check( "$name: the server applies the threshold",
		strpos( $src, 'six_questionnaire_outstanding_shown' ) !== false );
	check( "$name: the threshold reaches the browser as data-max",
		strpos( $src, 'data-max="<?php echo (int) SIX_Q_OUTSTANDING_MAX; ?>"' ) !== false,
		'a hard-coded 10 in the JS drifts the moment the constant changes' );
	check( "$name: the live re-render honours it too",
		strpos( $src, "getAttribute('data-max')" ) !== false,
		'showProgress() runs after every autosave and would otherwise put the long list straight back' );
}

// ── The form and the submit button must agree ───────────────────────────
/* The bug this prevents, reported by a real client after forty minutes of
 * typing: "it says one question still needs an answer before you can submit,
 * and I can't find any question that has no answer."
 *
 * questionnaire-page.php queried the LIVE services to decide what to draw.
 * six_submit_strategy_questionnaire() used six_questionnaire_client_slugs(),
 * which returns the FROZEN scope. Change a client's services after the
 * questionnaire is issued — adding Google Business Profile to an SEO
 * engagement does it — and the page renders one set of questions while
 * submit demands another. A required question for a frozen-but-not-live
 * service was never drawn, so it could never be answered, so submit refused
 * for ever. The "Still to answer" link pointed at an anchor that did not
 * exist and clicking it did nothing.
 *
 * The invariant: ONE function decides what is answerable, and everything
 * that renders or validates calls it. */
echo "\n-- The form and the submit button agree --\n";
reset_client();
$GLOBALS['wpdb']->slugs = array( 'seo' );
six_issue_strategy_questionnaire( $CLIENT, false );

// Services change after issue: GMB added, which is the common case.
$GLOBALS['wpdb']->slugs = array( 'seo', 'google-business' );
check( 'the frozen scope still remembers what was issued',
	six_questionnaire_client_slugs( $CLIENT ) === array( 'seo' ) );
check( 'but a service added since is answerable',
	in_array( 'google-business', six_questionnaire_answerable_slugs( $CLIENT ), true ),
	implode( ',', six_questionnaire_answerable_slugs( $CLIENT ) )
	. ' — a client paying for GMB whose GMB questions were never asked' );
check( '  and the service they were issued for still is',
	in_array( 'seo', six_questionnaire_answerable_slugs( $CLIENT ), true ) );

// The reverse: a service DROPPED after issue used to block submit for ever,
// because its questions were still required and no longer drawn.
$GLOBALS['wpdb']->slugs = array( 'seo' );
$frozen = array( 'seo', 'google-ads' );
update_user_meta( $CLIENT, SIX_Q_SCOPE_META, $frozen );
$answerable = six_questionnaire_answerable_slugs( $CLIENT );
check( 'a service dropped after issue stays answerable rather than blocking',
	in_array( 'google-ads', $answerable, true ),
	implode( ',', $answerable )
	. ' — its questions are still required, so they still have to be drawn' );

/* The invariant itself, read off the source. A future edit that points one
 * of these at the live or frozen list again reintroduces the bug, and the
 * symptom is a client who cannot submit and cannot see why. */
echo "\n-- One function decides, everywhere --\n";
$root = dirname( __DIR__, 2 );
foreach ( array(
	'portal/questionnaire-page.php'            => 'the public questionnaire page',
	'portal/data-seo-questionnaire.php'        => 'the submit handler',
	'portal/ajax-handlers.php'                 => 'the autosave and progress endpoints',
	'portal/templates/customer-dashboard.php'  => 'the in-portal questionnaire',
) as $rel => $what ) {
	$src = file_get_contents( $root . '/' . $rel );
	check( "$what asks six_questionnaire_answerable_slugs()",
		strpos( $src, 'six_questionnaire_answerable_slugs(' ) !== false, $rel );
}
$page = file_get_contents( $root . '/portal/questionnaire-page.php' );
check( 'the page no longer queries six_client_services itself',
	strpos( $page, 'FROM {$wpdb->prefix}six_client_services' ) === false,
	'that query is what disagreed with the validator' );
check( 'and a jump to a question that is not on the page says so',
	strpos( $page, 'not on this form' ) !== false,
	'a silent return is how "one question needs an answer" became unfindable' );

$data = file_get_contents( $root . '/portal/data-seo-questionnaire.php' );
check( 'the refusal names the questions rather than counting them',
	strpos( $data, '$o[\'label\']' ) !== false
	&& strpos( $data, 'and \' . ( $n - 3 ) . \' more\'' ) !== false,
	'the list was always in $progress; it was just never shown' );

// ── It has to be readable on the screen it is filled in on ───────────────
//
// It takes most people the better part of an hour, and it was a 720px
// ribbon of 12-to-14px type however big the monitor was. The sizes were
// inline on every element, so no stylesheet could scale them — which is the
// only reason they are classes now.
echo "\n── Size on a big screen ─────────────────────────────────────────────\n";

check( 'there is one scale knob rather than forty inline sizes',
	strpos( $page, '--qs:16px' ) !== false
	&& strpos( $page, '@media(min-width:1500px){:root{--qs:18.5px}}' ) !== false );
check( 'the column grows with the viewport',
	strpos( $page, 'max-width:min(1040px,max(720px,62vw))' ) !== false,
	'720px fixed is a ribbon on a 27-inch screen' );
check( 'but stops before a line of body text is too long to track back from',
	strpos( $page, '1040px' ) !== false );

foreach ( array( 'q-label', 'q-help', 'q-inp', 'q-sec', 'q-field', 'q-lede' ) as $cls ) {
	check( "the .$cls rule exists", strpos( $page, '.' . $cls . '{' ) !== false );
}
check( 'the question markup carries the classes',
	strpos( $page, 'class="q-label"' ) !== false
	&& strpos( $page, 'class="q-inp"' ) !== false
	&& strpos( $page, 'class="q-help"' ) !== false );
check( 'and the inline style string they replaced is gone',
	strpos( $page, "\$style = 'width:100%;box-sizing:border-box;padding:11px 13px" ) === false );
check( 'the sizes are in em of the knob, so one value moves all of them',
	strpos( $page, '.q-label{display:block;font-size:.84em' ) !== false );
check( 'the outstanding list rebuilt in JS uses the class, not a copy of it',
	strpos( $page, "a.className='q-out-link'" ) !== false
	&& strpos( $page, "a.style.cssText='font-size:12.5px" ) === false,
	'an inline size there would not scale while the rows beside it did' );

echo "\nPassed: $pass  Failed: $fail\n";
exit( $fail ? 1 : 0 );
