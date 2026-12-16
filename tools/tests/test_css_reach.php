<?php
/**
 * Every class the markup uses is styled on the page that uses it.
 *
 *     php tools/tests/test_css_reach.php
 *
 * The fault this guards against has shipped once and cost a release. The
 * target graphs and the Performance/Reporting switch were styled inside the
 * Overview tab's own <style> block — `if($active_tab==='overview')` — and the
 * only page that used any of it was a service page. So none of it loaded: the
 * graphs stacked one per row, the switch rendered as two lines of loose text.
 * Nothing errored. Nothing logged. It just looked broken, which is the worst
 * kind of failure this codebase has, because there is nothing to search for.
 *
 * test_metric_math.php pinned the three rules from that incident by name.
 * This is the general form: for every `six-*` class the markup uses, if the
 * only place it is styled is a <style> block inside a tab's branch, and the
 * markup uses it somewhere that branch does not cover, the class arrives
 * unstyled.
 *
 * It found one on its first run, in code that had been live for months:
 * `.six-greeting-row` was styled inside `if($active_tab==='overview')` and
 * the Questionnaire tab uses the same row, so on that page the heading and
 * the progress figure beside it lost their flex and stacked.
 *
 * WHAT THIS DELIBERATELY DOES NOT CHECK: whether a class is styled at all.
 * Forty-three of them are not, and every one is correct — `six-log-work`,
 * `six-add-task` and the rest are querySelector hooks with no appearance of
 * their own, and `six-sr-only` carries its clip inline. A gate that failed
 * those would fire on correct work on its first run and be switched off by
 * its second, which is the trap documented in CLAUDE.md.
 *
 * NOR does it check every RULE for a class, only that the class has at least
 * one reachable home. A base rule in portal.css with a tab-specific override
 * inside that tab's own block is correct and common, and flagging the pair
 * would mean flagging most of the stylesheet. The cost is that a class whose
 * layout is trapped while its colour is global reads as fine here. The
 * greeting row was caught because BOTH of its rules were in the same trapped
 * block; had one been global, this would have missed it.
 */

// Runs from any working directory: run_all.sh is invoked from the repo root
// and from tools/tests both.
$root = realpath( dirname( __FILE__ ) . '/../..' );

$passed = 0;
$failed = 0;

function check( $name, $ok, $detail = '' ) {
	global $passed, $failed;
	if ( $ok ) {
		$passed++;
		echo "PASS  $name\n";
	} else {
		$failed++;
		echo "FAIL  $name\n";
		if ( $detail !== '' ) {
			echo "        $detail\n";
		}
	}
}

/**
 * Returns every class in $src that is styled only inside a tab branch and
 * used outside it, as "class (used where N branches are open, styled where M
 * are)" strings.
 *
 * $always is CSS that is loaded on every page — a class defined there can
 * never be trapped, whatever a template does with it.
 */
function six_trapped_classes( $src, $always ) {
	// The <style> blocks, and how many tab branches are open at each.
	$blocks = array();
	$off    = 0;
	while ( ( $s = strpos( $src, '<style', $off ) ) !== false ) {
		$e = strpos( $src, '</style>', $s );
		if ( $e === false ) {
			break;
		}
		$blocks[] = array(
			'start' => $s,
			'end'   => $e,
			'text'  => substr( $src, $s, $e - $s ),
			'span'  => six_branch_span( $src, $s ),
		);
		$off = $e;
	}

	// Classes used in markup, with the depth of their first use. A class
	// inside a <style> block is part of a selector, not a use.
	$used = array();
	if ( preg_match_all( '/class=["\']([^"\']*)["\']/', $src, $m, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $m[1] as $i => $hit ) {
			$at = $m[0][ $i ][1];
			foreach ( $blocks as $b ) {
				if ( $at > $b['start'] && $at < $b['end'] ) {
					continue 2;
				}
			}
			foreach ( preg_split( '/\s+/', $hit[0] ) as $cls ) {
				// A class assembled in PHP is not a literal and cannot be
				// resolved from the source.
				if ( $cls === '' || strpos( $cls, '<?php' ) !== false
					|| strpos( $cls, 'six-' ) !== 0 ) {
					continue;
				}
				$used[ $cls ][] = $at;
			}
		}
	}

	$trapped = array();
	foreach ( $used as $cls => $positions ) {
		if ( six_css_defines( $always, $cls ) ) {
			continue;
		}
		$spans = array();
		foreach ( $blocks as $b ) {
			if ( six_css_defines( $b['text'], $cls ) ) {
				$spans[] = $b['span'];
			}
		}
		if ( ! $spans ) {
			continue;  // styled nowhere: a JS hook or inline-styled. Not ours.
		}
		// Reachable from a use if any block that styles it is unconditional,
		// or if the use sits inside that block's own branch.
		foreach ( $positions as $at ) {
			$reached = false;
			foreach ( $spans as $span ) {
				if ( $span === null || ( $at >= $span[0] && $at <= $span[1] ) ) {
					$reached = true;
					break;
				}
			}
			if ( ! $reached ) {
				$trapped[] = sprintf(
					'%s is used at byte %d, outside the only tab branch that styles it',
					$cls, $at );
				break;
			}
		}
	}
	sort( $trapped );
	return $trapped;
}

/**
 * The byte range of the `$active_tab` branch enclosing $pos, or null when
 * $pos is not inside one.
 *
 * A first version of this took "the nearest `if ( $active_tab …)` before
 * $pos" as the enclosing branch. That is wrong, and wrong in the direction
 * that invents failures: customer-dashboard.php closes the Overview branch
 * and THEN emits the always-loaded <style> block, so every target-graph rule
 * in it was reported as trapped in a branch it sits after. A check that
 * fails correct work gets switched off, so this matches the branches
 * properly instead.
 *
 * PHP's alternative syntax is what these templates use — `<?php if (…): ?>`
 * … `<?php endif; ?>` — which pairs cleanly enough to walk with a stack.
 * `foreach`, `for`, `while` and `switch` are tracked only because they
 * consume an `end…` of their own, and miscounting those would shift every
 * `endif` onto the wrong frame.
 */
function six_branch_span( $src, $pos ) {
	static $cache = array();
	$key = md5( $src );
	if ( ! isset( $cache[ $key ] ) ) {
		$cache[ $key ] = six_branch_spans( $src );
	}
	foreach ( $cache[ $key ] as $span ) {
		if ( $pos >= $span[0] && $pos <= $span[1] ) {
			return $span;
		}
	}
	return null;
}

/** Every `$active_tab` branch in $src, as [start, end] byte ranges. */
function six_branch_spans( $src ) {
	$open  = '/\b(if|elseif|foreach|for|while|switch)\s*\((?:[^()]|\([^()]*\))*\)\s*:'
		. '|\belse\s*:|\bend(if|foreach|for|while|switch)\b/';
	preg_match_all( $open, $src, $m, PREG_OFFSET_CAPTURE );

	$stack = array();
	$spans = array();
	foreach ( $m[0] as $hit ) {
		$tok = $hit[0];
		$at  = $hit[1];
		if ( strpos( $tok, 'end' ) === 0 ) {
			$frame = array_pop( $stack );
			if ( $frame && $frame['tab'] ) {
				$spans[] = array( $frame['at'], $at + strlen( $tok ) );
			}
			continue;
		}
		// `else:` / `elseif(…):` end the branch above them and start another
		// at the same depth, so the frame is replaced rather than nested.
		if ( strpos( $tok, 'else' ) === 0 ) {
			$frame = array_pop( $stack );
			if ( $frame && $frame['tab'] ) {
				$spans[] = array( $frame['at'], $at );
			}
			$stack[] = array( 'at' => $at, 'tab' => strpos( $tok, '$active_tab' ) !== false );
			continue;
		}
		$stack[] = array( 'at' => $at, 'tab' => strpos( $tok, '$active_tab' ) !== false );
	}
	// An unclosed branch runs to the end of the file. Reporting it as open is
	// the conservative reading: it means more of the file counts as inside
	// the branch, so fewer uses look like they escaped it.
	foreach ( $stack as $frame ) {
		if ( $frame['tab'] ) {
			$spans[] = array( $frame['at'], strlen( $src ) );
		}
	}
	return $spans;
}

/** True when $css carries a rule for `.$cls` — not for `.$cls-something`. */
function six_css_defines( $css, $cls ) {
	return (bool) preg_match( '/\.' . preg_quote( $cls, '/' ) . '(?![\w-])/', $css );
}

echo "-- The detector finds a rule trapped in one tab's branch --\n";

// A tab branch that styles a class the next tab uses. This is the shape of
// the real incident, reduced to the two lines that caused it.
$bad = <<<'PHP'
<?php if ( $active_tab === 'overview' ) : ?>
  <style>.six-target-grid{display:grid;grid-template-columns:1fr 1fr}</style>
<?php endif; ?>
<?php if ( $active_tab === 'service' ) : ?>
  <div class="six-target-grid"><span class="six-note">x</span></div>
<?php endif; ?>
PHP;
$hits = six_trapped_classes( $bad, '' );
check( 'a class styled in one tab and used in another is caught',
	count( $hits ) === 1 && strpos( $hits[0], 'six-target-grid' ) === 0,
	'got: ' . implode( ', ', $hits ) );
check( '  and the class with no styling anywhere is not reported',
	strpos( implode( ' ', $hits ), 'six-note' ) === false,
	'a querySelector hook has no appearance to lose' );

// The same markup, with the rule in the stylesheet that is always emitted.
check( 'the same class is fine once the rule is in the always-loaded CSS',
	six_trapped_classes( $bad, '.six-target-grid{display:grid}' ) === array() );

// An unconditional <style> block reaches every tab.
$ok = <<<'PHP'
<style>.six-target-grid{display:grid}</style>
<?php if ( $active_tab === 'service' ) : ?>
  <div class="six-target-grid">x</div>
<?php endif; ?>
PHP;
check( 'a rule outside every branch reaches the tab that uses it',
	six_trapped_classes( $ok, '' ) === array() );

// A prefix is not a definition: `.six-target-grid-wide` does not style
// `.six-target-grid`. This is why the pattern has a trailing boundary.
check( 'a longer class name does not count as styling a shorter one',
	! six_css_defines( '.six-target-grid-wide{display:flex}', 'six-target-grid' ) );
check( '  and the exact rule still does',
	six_css_defines( '.six-target-grid{display:grid}', 'six-target-grid' ) );

echo "\n-- The templates the clients and advisors actually load --\n";

$always = file_get_contents( $root . '/portal/assets/portal.css' );
check( 'the always-loaded stylesheet is there', $always !== false && strlen( $always ) > 1000 );

foreach ( array(
	'customer-dashboard.php',
	'advisor-dashboard.php',
	'sales-dashboard.php',
	'onboarding.php',
) as $tpl ) {
	$path = $root . '/portal/templates/' . $tpl;
	if ( ! file_exists( $path ) ) {
		continue;
	}
	$hits = six_trapped_classes( file_get_contents( $path ), $always );
	check( "$tpl styles every class on the tab that uses it",
		$hits === array(),
		implode( "\n        ", $hits ) );
}

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
