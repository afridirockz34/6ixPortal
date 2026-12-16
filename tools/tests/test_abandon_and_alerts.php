<?php
/**
 * Who we message, and when we stop.
 *
 *     php tools/tests/test_abandon_and_alerts.php
 *
 * The owner has reported the same thing twice: he walked his own onboarding
 * funnel to check it worked and the funnel chased him for a fortnight.
 *
 * The first fix capped the re-arming of two "fired" flags. It was not
 * enough, and the reason is worth keeping: everything else in on_abandon()
 * — the internal abandonment email, the Odoo lead sync, the Odoo follow-up
 * activity, both scheduled events — ran unconditionally underneath that
 * guard. A guard that covers only the customer's copy is not a guard.
 *
 * Two further holes were in the same function:
 *
 *   - the +30-minute event was scheduled with the score in its arguments,
 *     and the score is recomputed on every call, so wp_next_scheduled()
 *     never matched an existing event and the dedupe it looks like it is
 *     doing was doing nothing;
 *   - nothing excluded staff, so the person who built the funnel was
 *     enrolled in it as a lead.
 *
 * And the recovery sequence itself runs touches at +0, +3 days and +10
 * days, so "it has stopped" was only ever true of the next quarter of an
 * hour.
 */
define( 'ABSPATH', '/x/' );

$pass = 0; $fail = 0;
function check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "PASS  $name\n"; }
	else { $fail++; echo "FAIL  $name\n" . ( $detail ? "        $detail\n" : '' ); }
}

$root = dirname( __DIR__, 2 );
$ge   = file_get_contents( $root . '/portal/class-growth-engine.php' );
$lp   = file_get_contents( $root . '/portal/class-lead-pipeline.php' );
$dm   = file_get_contents( $root . '/portal/class-dashboard-metrics.php' );
$ajx  = file_get_contents( $root . '/portal/ajax-handlers.php' );
$seed = file_get_contents( $root . '/portal/data-forms-seed.php' );
$trk  = file_get_contents( $root . '/portal/class-tracking.php' );
$mcp  = file_get_contents( $root . '/portal/class-mcp-server.php' );
$cust = file_get_contents( $root . '/portal/templates/customer-dashboard.php' );

// ── Staff are not leads ──────────────────────────────────────────────────
echo "\n── Nobody on the team gets chased by our own funnel ─────────────────\n";

check( 'there is a test for an internal account', strpos( $ge, 'function is_internal(' ) !== false );
check( 'it covers every staff role',
	strpos( $ge, "'administrator', 'six_advisor', 'six_sales', 'editor'" ) !== false );
check( 'and an address on our own domain',
	strpos( $ge, "=== '@' . \$own" ) !== false );
check( 'a site can add its own test addresses without editing the file',
	strpos( $ge, "apply_filters( 'six_growth_is_internal'" ) !== false );

check( 'on_abandon checks it before anything else',
	strpos( $ge, 'if ( self::is_internal( $user_id ) ) {' ) !== false
	&& strpos( $ge, 'is_internal' ) < strpos( $ge, 'six_last_abandon_trigger' ),
	'checked after the cooldown, a test account enters the sequence and is '
	. 'only stopped on the next pass' );
check( 'the +30 minute message checks it too',
	substr_count( $ge, 'skip — internal account' ) >= 2 );
check( 'and the recovery sweep skips and clears them',
	strpos( $lp, 'Six_Growth_Engine::is_internal( $user->ID )' ) !== false
	&& strpos( $lp, 'Six_Growth_Engine::stop_abandon_messages( $user->ID )' ) !== false,
	'an account enrolled before this check existed is still due touches' );

// ── Stopping means stopping ──────────────────────────────────────────────
echo "\n── Stopping clears the queue, not just the next tick ────────────────\n";

check( 'there is one place that stops everything',
	strpos( $ge, 'function stop_abandon_messages(' ) !== false );
check( 'it unschedules the events as well as setting the flags',
	strpos( $ge, 'wp_unschedule_hook( $hook )' ) !== false,
	'the sequence runs to day eleven; flags alone only stop the next send' );
check( 'it clears the recovery sequence too',
	strpos( $ge, "'six_recovery_active',       0" ) !== false );

// ── The guard covers everything, not just the customer copy ──────────────
echo "\n── A repeat call sends nothing at all ───────────────────────────────\n";

check( 'a repeat abandonment returns before anything outward-facing',
	strpos( $ge, 'state updated, nothing sent or scheduled' ) !== false
	&& strpos( $ge, '$new_cycle = (' ) !== false );
check( 'and the return is above the Odoo sync',
	strpos( $ge, 'nothing sent or scheduled' ) < strpos( $ge, "'status'  => 'abandoned'," ),
	'the lead sync re-stamped the record daily, which is enough on its own '
	. 'to re-trigger an automation on the Odoo side' );
check( 'above the internal FYI email',
	strpos( $ge, 'nothing sent or scheduled' ) < strpos( $ge, "six_send_system_email( 'onboarding_abandoned'" ) );
check( 'and above the follow-up activity',
	strpos( $ge, 'nothing sent or scheduled' ) < strpos( $ge, 'Abandoned Onboarding — Follow Up Required' ) );
check( 'the cap on cycles is still there',
	strpos( $ge, 'MAX_ABANDON_CYCLES' ) !== false );

// ── The dedupe that was not deduping ─────────────────────────────────────
echo "\n── The +30 minute event dedupes on arguments that do not change ─────\n";

check( 'the score is out of the schedule',
	strpos( $ge, "wp_schedule_single_event(time()+1800, 'six_abandon_initial_message', array(\$user_id))" ) !== false
	&& strpos( $ge, "'six_abandon_initial_message', array(\$user_id,\$step,\$score)" ) === false );
check( 'the handler reads them off meta instead',
	strpos( $ge, "\$step  = (int) get_user_meta( \$user_id, 'six_abandoned_at_step', true )" ) !== false );
check( 'an event queued under the old shape still fires',
	strpos( $ge, 'function($uid,$step=null,$score=null)' ) !== false
	&& strpos( $ge, 'cron_abandon_initial_message( $user_id, $step = null, $score = null )' ) !== false );
check( 'and coming back cancels both shapes',
	substr_count( $ge, "wp_clear_scheduled_hook( 'six_abandon_initial_message'" ) === 2,
	'clear matches on exact args, and the old call rebuilt a score that was '
	. 'rarely the one the event had been queued with' );

// ── Target reached ───────────────────────────────────────────────────────
echo "\n── A target the advisor set, reached, tells the client ──────────────\n";

check( 'there is one place that decides', strpos( $dm, 'function announce_target_if_reached(' ) !== false );
check( 'it uses the metric\'s own direction',
	strpos( $dm, '$lower = self::lower_is_better( $label );' ) !== false,
	'an average position falling from 18 to 9 against a target of 10 has '
	. 'been reached, not missed' );
check( 'it does not fire for a figure that was already past the target',
	strpos( $dm, '$was = self::progress( $before_current, $target, $lower );' ) !== false );
check( 'and it does not fire twice for the same target',
	strpos( $dm, "\$key  = 'six_target_hit_'" ) !== false );
check( 'raising the target lets it fire again',
	strpos( $dm, 'if ( $seen !== \'\' && self::number( $seen ) === $t ) return false;' ) !== false );
check( 'the flag is written before the send, not after',
	strpos( $dm, 'update_user_meta( $client_id, $key, (string) $t );' )
		< strpos( $dm, "six_send_system_email( 'metric_target_reached'" ),
	'a mail server that times out should not leave them able to get it again' );

check( 'every write path calls it',
	substr_count( $ajx, 'announce_target_if_reached' ) === 3,
	'the advisor types a figure, the advisor accepts a proposed one, and Pull '
	. 'Metrics writes one — a figure that crosses its target by being pulled '
	. 'has still crossed it' );
check( 'and the daily refresh does too',
	strpos( file_get_contents( $root . '/portal/class-tracking.php' ),
	        'announce_target_if_reached' ) !== false,
	'most targets will be crossed overnight, not while an advisor is looking' );
check( 'each reads the old value before writing the new one',
	strpos( $ajx, 'SELECT current_value, service_slug, label FROM' ) !== false
	&& strpos( $ajx, 'SELECT id, current_value FROM' ) !== false,
	'read after the write and the comparison is the new value against itself' );

check( 'the email template exists', strpos( $seed, "'key'             => 'metric_target_reached'" ) !== false );
check( 'the customer copy is on by default',
	strpos( $seed, "'customer_subject'=> 'You have hit your {metric} target'" ) !== false );
check( 'it states the target and the figure side by side',
	strpos( $seed, 'The target was {target}. You are now at {current}.' ) !== false,
	'the client can open the dashboard and check both' );
check( 'and it does not read as the end of the engagement',
	strpos( $seed, 'not the end of the plan' ) !== false );

// ── The proof section's writing ──────────────────────────────────────────
echo "\n── Optimization proof: what changed, not how it was done ────────────\n";

check( 'the detail field bans the method',
	strpos( $mcp, 'NEVER how the work was done' ) !== false
	&& strpos( $mcp, 'no call or batch counts' ) !== false );
check( 'and bans the essay',
	strpos( $mcp, 'NEVER a paragraph' ) !== false
	&& strpos( $mcp, 'ONE OR TWO SENTENCES' ) !== false );
check( 'and internal scheduling',
	strpos( $mcp, 'scheduled for removal in month 2' ) !== false );

check( 'a verify_url with a note attached becomes no link',
	strpos( $trk, 'function clean_url(' ) !== false
	&& strpos( $trk, "preg_split( '/\\s/', \$raw )[0]" ) !== false,
	'esc_url_raw percent-encoded the commentary into the href' );
check( 'and only http(s) counts as a link',
	strpos( $trk, "in_array( \$scheme, array( 'http', 'https' ), true )" ) !== false );
check( 'both url columns go through it',
	substr_count( $trk, 'self::clean_url(' ) === 2 );
check( 'the renderer cleans them again on the way out',
	strpos( $cust, 'Six_Tracking::clean_url( $w[\'verify_url\'] )' ) !== false,
	'rows written before the fix are still in the table' );
check( 'the MCP field says a bare URL and nothing else',
	strpos( $mcp, 'A BARE URL and nothing else' ) !== false );

check( 'the fold says See details',
	strpos( $cust, 'See details' ) !== false
	&& strpos( $cust, "'the change' : 'the changes'" ) === false );
check( 'before and after are labelled',
	strpos( $cust, '<span class="six-ba-tag">Before</span>' ) !== false
	&& strpos( $cust, '<span class="six-ba-tag">After</span>' ) !== false );
// Scoped to the proof panel. The file uses var(--danger) for error
// messages in half a dozen unrelated places, and an assertion over the
// whole file failed on those — the rule the client gave is about this
// panel, not about the dashboard.
$proof_fn  = substr( $cust, strpos( $cust, '$six_proof_table = function' ) );
$proof_fn  = substr( $proof_fn, 0, strpos( $proof_fn, 'endforeach;' ) );
$proof_css = substr( $cust, strpos( $cust, '/* ── The proof rows ──' ) );
$proof_css = substr( $proof_css, 0, strpos( $proof_css, '@media(max-width:620px){' ) );
check( 'no red anywhere in the proof markup',
	strpos( $proof_fn, 'var(--danger)' ) === false,
	'red means "this is what it used to say" on this panel and nothing else' );
check( 'the only green in it is the completion bar at 90 per cent and up',
	substr_count( $proof_fn, 'var(--success)' ) === 1
	&& strpos( $proof_fn, "\$pct >= 90 ? 'var(--success)'" ) !== false,
	'a full bar reading green is not a before/after claim' );
check( 'red and green appear on the before and after rows only',
	substr_count( $proof_css, 'var(--danger)' ) === 1
	&& substr_count( $proof_css, 'var(--success)' ) === 1
	&& strpos( $proof_css, '.six-ba-before .six-ba-tag{color:var(--danger)}' ) !== false
	&& strpos( $proof_css, '.six-ba-after .six-ba-tag{color:var(--success)}' ) !== false,
	'the note and the check line are neutral — those two colours mean one '
	. 'thing on this panel' );
check( 'the check-it-yourself line survived',
	strpos( $cust, 'Check it yourself' ) !== false,
	'the client said this is the part of the proof he values' );
check( 'each change is its own bordered card',
	strpos( $cust, '.six-change{margin-top:12px;padding:12px 14px;border:1px solid var(--border)' ) !== false,
	'a column of them with nothing between reads as one long paragraph' );
check( 'and the type went up',
	strpos( $cust, '.six-change-note{font-size:13px' ) !== false
	&& strpos( $cust, '.six-proof-cat{width:190px;flex-shrink:0;font-size:13.5px' ) !== false );

// ── GMB Products ─────────────────────────────────────────────────────────
echo "\n── Products on the profile ──────────────────────────────────────────\n";

$gmbref = file_get_contents( $root . '/.claude/skills/seo-strategy-builder/references/local-and-gmb.md' );
$asm    = file_get_contents( $root . '/.claude/skills/seo-strategy-builder/references/document-assembly.md' );
check( 'the Products section is documented',
	strpos( $gmbref, '### Products: the field most agencies leave empty' ) !== false );
check( 'it says why a service business skips it',
	strpos( $gmbref, 'It is called Products, so a service business looks at it once' ) !== false );
check( 'one card per service page, linked to that page',
	strpos( $gmbref, 'One card per service page, and the link goes to that page' ) !== false );
check( 'no price on a professional service',
	strpos( $gmbref, 'No price on a professional service' ) !== false );
check( 'and it lands in month one of the worked plan',
	strpos( $asm, 'Build the Products section, 8 service cards' ) !== false );

echo "\nPassed: $pass  Failed: $fail\n";
exit( $fail ? 1 : 0 );
