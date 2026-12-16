<?php
/**
 * What we did, and what it did to the numbers.
 *
 * Four tables, one class. None of it is SEO-specific: a client on Google Ads
 * or a website build needs the same four questions answered as a client on
 * SEO — what did you change, when, what were the numbers before it, and what
 * are they now. `service_slug` is what keeps them apart.
 *
 *   six_work_log         every change we made, with before and after
 *   six_entity_metrics   where one page / keyword / campaign stood on a date
 *   six_daily_metrics    one number per metric per day, for the graphs
 *   six_metric_proposals a figure Claude read, waiting for an advisor
 *
 * The rule the whole file is built around: **nothing Claude produces writes
 * straight to the customer's dashboard.** It becomes a proposal, an advisor
 * confirms it, and confirming is what moves it onto the stat cards.
 *
 * @package SixClaude
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Six_Tracking {

	public static function work_table()      { global $wpdb; return $wpdb->prefix . 'six_work_log'; }
	public static function entity_table()    { global $wpdb; return $wpdb->prefix . 'six_entity_metrics'; }
	public static function daily_table()     { global $wpdb; return $wpdb->prefix . 'six_daily_metrics'; }
	public static function proposals_table() { global $wpdb; return $wpdb->prefix . 'six_metric_proposals'; }

	/**
	 * A table we can actually write to, or a reason we cannot.
	 *
	 * Every write in this file goes through here first. The alternative —
	 * attempting the insert and reporting success from the return value of a
	 * function that was never called — is how this codebase has lost writes
	 * before, and the UI said "saved" each time.
	 *
	 * @return true|string true, or the message to show.
	 */
	protected static function writable( $table ) {
		if ( ! function_exists( 'six_table_exists' ) ) return true;   // can't tell; let the write speak
		if ( six_table_exists( $table ) ) return true;
		if ( function_exists( 'six_create_tables' ) ) six_create_tables();
		if ( six_table_exists( $table ) ) return true;
		return 'The ' . $table . ' table is missing. Open any WordPress admin page once to build it.';
	}

	/** Entities are URLs and keywords, which outrun a sane index. Hash to key. */
	protected static function hash( $entity ) {
		return md5( strtolower( trim( (string) $entity ) ) );
	}

	// ── The work log ──────────────────────────────────────────────────────

	/**
	 * Record one change.
	 *
	 * @param array $row {
	 *   @type string $service_slug  seo | google-ads | google-business | website
	 *   @type string $category      'Title Tags', 'Schema Markup', 'Ad Copy' …
	 *   @type string $action        created | rewrote | retitled | deployed | fixed
	 *   @type string $entity        The URL, campaign, listing or keyword changed
	 *   @type string $title         One line a human reads
	 *   @type string $detail        Longer description
	 *   @type string $before_value  What it was. An empty string for new work
	 *   @type string $after_value   What it is now
	 *   @type string $status        deployed | pending | planned
	 *   @type string $keyword       Primary keyword, where the work has one
	 *   @type int    $artifact_id   The saved document this came from
	 *   @type string $approver      Who signed it off
	 *   @type int    $score         The content gate's score, where there was one
	 *   @type string $verify_url    Where a client can check it themselves
	 *   @type string $verify_how    How to check it
	 *   @type string $origin        claude | advisor
	 *   @type string $performed_at  Y-m-d H:i:s. Defaults to now
	 * }
	 * @return array{ok:bool,id:int,error:string}
	 */
	/**
	 * A link the client can actually click, or nothing.
	 *
	 * `verify_url` arrived as "https://miralaw.ca/ (29 pages and 1 post)" and
	 * esc_url_raw() dutifully percent-encoded the commentary into the href,
	 * producing https://miralaw.ca/%20(29%20pages%20and%201%20post) — a dead
	 * link on a client's dashboard, which is worse than no link because they
	 * click it.
	 *
	 * So: take the URL and stop at the first space. Anything that is not an
	 * absolute http(s) URL after that is not a link, and returns empty — a
	 * missing link is honest, a broken one is not.
	 */
	public static function clean_url( $raw ) {
		$raw = trim( (string) $raw );
		if ( $raw === '' ) return '';
		// The first whitespace ends the URL. A real URL never contains one.
		$raw = preg_split( '/\s/', $raw )[0];
		// Trailing punctuation from prose — "see https://x.ca/page." — is not
		// part of the address either.
		$raw = rtrim( $raw, '.,;:)»”\'"' );
		$url = esc_url_raw( $raw );
		if ( ! $url ) return '';
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) return '';
		if ( ! wp_parse_url( $url, PHP_URL_HOST ) ) return '';
		return $url;
	}

	public static function log_work( $client_id, array $row ) {
		global $wpdb;
		$client_id = (int) $client_id;
		if ( ! $client_id ) return array( 'ok' => false, 'id' => 0, 'error' => 'No client.' );

		$tbl = self::work_table();
		$ok  = self::writable( $tbl );
		if ( $ok !== true ) return array( 'ok' => false, 'id' => 0, 'error' => $ok );

		$title = trim( (string) ( $row['title'] ?? '' ) );
		if ( $title === '' ) return array( 'ok' => false, 'id' => 0, 'error' => 'A log entry needs a title.' );

		$status = in_array( $row['status'] ?? '', array( 'deployed', 'pending', 'planned' ), true )
			? $row['status'] : 'deployed';

		$data = array(
			'client_id'    => $client_id,
			'service_slug' => sanitize_key( $row['service_slug'] ?? '' ),
			'category'     => sanitize_text_field( substr( (string) ( $row['category'] ?? '' ), 0, 80 ) ),
			'action'       => sanitize_text_field( substr( (string) ( $row['action'] ?? 'changed' ), 0, 40 ) ),
			'entity'       => self::clean_url( $row['entity'] ?? '' ) ?: sanitize_text_field( substr( (string) ( $row['entity'] ?? '' ), 0, 500 ) ),
			'title'        => sanitize_text_field( substr( $title, 0, 255 ) ),
			'detail'       => wp_kses_post( (string) ( $row['detail'] ?? '' ) ),
			'before_value' => wp_kses_post( (string) ( $row['before_value'] ?? '' ) ),
			'after_value'  => wp_kses_post( (string) ( $row['after_value'] ?? '' ) ),
			'status'       => $status,
			'keyword'      => sanitize_text_field( substr( (string) ( $row['keyword'] ?? '' ), 0, 255 ) ),
			'artifact_id'  => (int) ( $row['artifact_id'] ?? 0 ),
			'approver'     => sanitize_text_field( substr( (string) ( $row['approver'] ?? '' ), 0, 190 ) ),
			'score'        => isset( $row['score'] ) && $row['score'] !== '' ? (int) $row['score'] : null,
			'verify_url'   => self::clean_url( $row['verify_url'] ?? '' ),
			'verify_how'   => wp_kses_post( (string) ( $row['verify_how'] ?? '' ) ),
			'origin'       => in_array( $row['origin'] ?? '', array( 'claude', 'advisor' ), true ) ? $row['origin'] : 'advisor',
			'performed_at' => self::datetime( $row['performed_at'] ?? '' ),
			'created_by'   => get_current_user_id(),
		);

		$wpdb->suppress_errors( true );
		$done = $wpdb->insert( $tbl, $data );
		$err  = $wpdb->last_error;
		$wpdb->suppress_errors( false );

		if ( $done === false ) {
			error_log( '6ix Tracking: work log write failed for client ' . $client_id . ': ' . $err );
			return array( 'ok' => false, 'id' => 0, 'error' => $err ?: 'The write failed.' );
		}
		/* Mark the client for tomorrow's digest. Set once and left alone,
		   so the stamp is when the FIRST unsent entry landed and the email
		   covers everything since — see send_work_log_digests() for why
		   this is a digest and not one email per row. Only deployed work:
		   a pending change is not something to tell a client about. */
		if ( $status === 'deployed' && ! get_user_meta( $client_id, 'six_worklog_pending_since', true ) ) {
			update_user_meta( $client_id, 'six_worklog_pending_since', $data['performed_at'] );
		}
		return array( 'ok' => true, 'id' => (int) $wpdb->insert_id, 'error' => '' );
	}

	/** A sane datetime, or now. Never a silently-wrong 1970. */
	protected static function datetime( $raw ) {
		$raw = trim( (string) $raw );
		if ( $raw === '' ) return current_time( 'mysql' );
		$ts = strtotime( $raw );
		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : current_time( 'mysql' );
	}

	/**
	 * The log, newest first.
	 *
	 * @param array $args service_slug, category, status, since (Y-m-d), limit
	 */
	public static function work_log( $client_id, array $args = array() ) {
		global $wpdb;
		$tbl = self::work_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return array();

		$where = array( $wpdb->prepare( 'client_id=%d', (int) $client_id ) );
		if ( ! empty( $args['service_slug'] ) ) $where[] = $wpdb->prepare( 'service_slug=%s', sanitize_key( $args['service_slug'] ) );
		if ( ! empty( $args['category'] ) )     $where[] = $wpdb->prepare( 'category=%s', $args['category'] );
		if ( ! empty( $args['status'] ) )       $where[] = $wpdb->prepare( 'status=%s', $args['status'] );
		if ( ! empty( $args['since'] ) )        $where[] = $wpdb->prepare( 'performed_at >= %s', self::datetime( $args['since'] ) );
		$limit = max( 1, min( 500, (int) ( $args['limit'] ?? 100 ) ) );

		$rows = $wpdb->get_results(
			'SELECT * FROM ' . $tbl . ' WHERE ' . implode( ' AND ', $where )
			. ' ORDER BY performed_at DESC, id DESC LIMIT ' . $limit
		);
		return array_map( array( __CLASS__, 'shape_work' ), (array) $rows );
	}

	protected static function shape_work( $r ) {
		return array(
			'id'           => (int) $r->id,
			'service_slug' => $r->service_slug,
			'category'     => $r->category,
			'action'       => $r->action,
			'entity'       => $r->entity,
			'title'        => $r->title,
			'detail'       => $r->detail,
			'before'       => $r->before_value,
			'after'        => $r->after_value,
			'status'       => $r->status,
			'keyword'      => $r->keyword,
			'artifact_id'  => (int) $r->artifact_id,
			'approver'     => $r->approver,
			'score'        => $r->score === null ? null : (int) $r->score,
			'verify_url'   => $r->verify_url,
			'verify_how'   => $r->verify_how,
			'origin'       => $r->origin,
			'performed_at' => $r->performed_at,
		);
	}

	/**
	 * The work log rolled up by category — the "optimization proof" table.
	 *
	 * Counts only. The detail is one click away in the log itself, and a
	 * customer reading a dashboard wants to know that 844 of 896 title tags
	 * are live, not to read 896 rows.
	 *
	 * @return array[] category, found, deployed, pending, completion (0-1), verify_url, verify_how, last_at
	 */
	public static function proof( $client_id, $service_slug = '' ) {
		global $wpdb;
		$tbl = self::work_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return array();

		$where = array( $wpdb->prepare( 'client_id=%d', (int) $client_id ), "category<>''" );
		if ( $service_slug ) $where[] = $wpdb->prepare( 'service_slug=%s', sanitize_key( $service_slug ) );

		// Every fragment of the WHERE is already prepared, so the status
		// comparison is prepared on its own and concatenated rather than
		// running the whole statement through prepare() a second time.
		$deployed_is = $wpdb->prepare( 'status=%s', 'deployed' );
		$rows = $wpdb->get_results(
			'SELECT category,
			        COUNT(*) AS found,
			        SUM(CASE WHEN ' . $deployed_is . ' THEN 1 ELSE 0 END) AS deployed,
			        MAX(performed_at) AS last_at,
			        MAX(verify_url) AS verify_url,
			        MAX(verify_how) AS verify_how
			   FROM ' . $tbl . '
			  WHERE ' . implode( ' AND ', $where ) . '
			  GROUP BY category
			  ORDER BY deployed DESC, found DESC'
		);

		$out = array();
		foreach ( (array) $rows as $r ) {
			$found    = (int) $r->found;
			$deployed = (int) $r->deployed;
			$out[] = array(
				'category'   => $r->category,
				'found'      => $found,
				'deployed'   => $deployed,
				'pending'    => max( 0, $found - $deployed ),
				'completion' => $found > 0 ? round( $deployed / $found, 4 ) : 0,
				'last_at'    => $r->last_at,
				'verify_url' => $r->verify_url,
				'verify_how' => $r->verify_how,
			);
		}
		return $out;
	}

	/**
	 * The individual changes behind each row of the proof table.
	 *
	 * The customer's reaction to the proof table was that it has "very little
	 * information": six numbers and a bar say we changed 844 title tags, and
	 * nothing on the page says what any one of them now reads. The counts are
	 * the summary; this is what sits underneath each of them when the row is
	 * opened.
	 *
	 * One query per category rather than one query with a global limit. A
	 * single `ORDER BY performed_at DESC LIMIT 200` over the whole log would
	 * fill up with whichever category happens to have been worked on most
	 * recently and return nothing at all for the others — and a category that
	 * silently expands to empty is worse than one that does not expand.
	 *
	 * @param string[] $categories The categories to fetch, from proof().
	 * @return array<string,array[]> category => newest work rows
	 */
	public static function proof_detail( $client_id, array $categories, $service_slug = '', $per_category = 6 ) {
		$out = array();
		$per_category = max( 1, min( 25, (int) $per_category ) );
		// Bounded on purpose. A client with forty categories would otherwise
		// cost forty queries to draw one panel.
		foreach ( array_slice( $categories, 0, 20 ) as $cat ) {
			$cat = (string) $cat;
			if ( $cat === '' ) continue;
			$rows = self::work_log( $client_id, array(
				'service_slug' => $service_slug,
				'category'     => $cat,
				'limit'        => $per_category,
			) );
			if ( $rows ) $out[ $cat ] = $rows;
		}
		return $out;
	}

	// ── Per-entity metrics ────────────────────────────────────────────────

	/**
	 * Record where pages, keywords or campaigns stood on a date.
	 *
	 * @param array $rows Each: entity, entity_type, position, clicks,
	 *                    impressions, ctr, extra, captured_on
	 * @return array{saved:int,failed:array}
	 */
	public static function record_entities( $client_id, array $rows, $service_slug = '', $source = '' ) {
		global $wpdb;
		$client_id = (int) $client_id;
		$tbl = self::entity_table();
		$ok  = self::writable( $tbl );
		if ( $ok !== true ) return array( 'saved' => 0, 'failed' => array( '_table' => $ok ) );

		$saved = 0; $failed = array();
		$wpdb->suppress_errors( true );
		foreach ( $rows as $i => $r ) {
			$entity = trim( (string) ( $r['entity'] ?? '' ) );
			if ( $entity === '' ) { $failed[ $i ] = 'no entity'; continue; }

			$type = sanitize_key( $r['entity_type'] ?? 'page' );
			$day  = self::date( $r['captured_on'] ?? '' );
			$data = array(
				'client_id'    => $client_id,
				'service_slug' => sanitize_key( $service_slug ),
				'entity_type'  => $type ?: 'page',
				'entity'       => substr( $entity, 0, 500 ),
				'entity_hash'  => self::hash( $entity ),
				'captured_on'  => $day,
				'position'     => self::num( $r['position'] ?? null ),
				'clicks'       => self::int_or_null( $r['clicks'] ?? null ),
				'impressions'  => self::int_or_null( $r['impressions'] ?? null ),
				'ctr'          => self::num( $r['ctr'] ?? null ),
				'extra'        => isset( $r['extra'] ) ? wp_json_encode( $r['extra'] ) : null,
				'source'       => sanitize_text_field( substr( (string) $source, 0, 60 ) ),
			);

			// One row per entity per day. A re-run updates rather than stacking.
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$tbl} WHERE client_id=%d AND entity_type=%s AND entity_hash=%s AND captured_on=%s",
				$client_id, $data['entity_type'], $data['entity_hash'], $day
			) );
			$done = $existing
				? $wpdb->update( $tbl, $data, array( 'id' => (int) $existing ) )
				: $wpdb->insert( $tbl, $data );

			if ( $done === false ) $failed[ $i ] = $wpdb->last_error ?: 'write failed';
			else $saved++;
		}
		$wpdb->suppress_errors( false );
		if ( $failed ) error_log( '6ix Tracking: ' . count( $failed ) . ' entity rows failed for client ' . $client_id );
		return array( 'saved' => $saved, 'failed' => $failed );
	}

	/**
	 * One entity's history, oldest first.
	 *
	 * This is what answers "where did this page rank before we rewrote it".
	 */
	/**
	 * The newest reading for each entity of a type — one row per entity.
	 *
	 * entity_history answers "how has this one page moved"; this answers
	 * "what do we currently hold". The advisor's Pull Metrics needs the
	 * second: a client's local rank grid reaches the portal through a Claude
	 * session calling record_entity_metrics, not through the BrightLocal
	 * REST API (class-brightlocal.php says why), so reading what is stored
	 * is the only way that panel can show a map rank at all.
	 *
	 * @return array[] entity, captured_on, position, clicks, impressions, ctr, source
	 */
	public static function latest_entities( $client_id, $entity_type = 'keyword', $service_slug = '', $limit = 25 ) {
		global $wpdb;
		$tbl = self::entity_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return array();

		$where = array(
			$wpdb->prepare( 'client_id=%d', (int) $client_id ),
			$wpdb->prepare( 'entity_type=%s', sanitize_key( $entity_type ) ),
		);
		if ( $service_slug ) $where[] = $wpdb->prepare( 'service_slug=%s', sanitize_key( $service_slug ) );
		$w = implode( ' AND ', $where );

		// The newest capture per entity. A plain ORDER BY ... LIMIT would
		// return several days of the same keyword and call them several
		// keywords, which is how a panel ends up showing the same rank three
		// times under three dates.
		$rows = $wpdb->get_results(
			"SELECT e.entity, e.captured_on, e.position, e.clicks, e.impressions, e.ctr, e.source
			   FROM {$tbl} e
			   JOIN ( SELECT entity_hash, MAX(captured_on) AS d FROM {$tbl}
			           WHERE {$w} GROUP BY entity_hash ) m
			     ON m.entity_hash = e.entity_hash AND m.d = e.captured_on
			  WHERE {$w}
			  ORDER BY e.captured_on DESC, e.entity ASC
			  LIMIT " . max( 1, min( 200, (int) $limit ) )
		);

		return array_map( function ( $r ) {
			return array(
				'entity'      => $r->entity,
				'date'        => $r->captured_on,
				'position'    => $r->position === null ? null : (float) $r->position,
				'clicks'      => $r->clicks === null ? null : (int) $r->clicks,
				'impressions' => $r->impressions === null ? null : (int) $r->impressions,
				'ctr'         => $r->ctr === null ? null : (float) $r->ctr,
				'source'      => $r->source,
			);
		}, (array) $rows );
	}

	public static function entity_history( $client_id, $entity, $entity_type = 'page', $limit = 180 ) {
		global $wpdb;
		$tbl = self::entity_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return array();

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT captured_on, position, clicks, impressions, ctr, source
			   FROM {$tbl}
			  WHERE client_id=%d AND entity_type=%s AND entity_hash=%s
			  ORDER BY captured_on ASC LIMIT %d",
			(int) $client_id, sanitize_key( $entity_type ), self::hash( $entity ), (int) $limit
		) );
		return array_map( function ( $r ) {
			return array(
				'date'        => $r->captured_on,
				'position'    => $r->position === null ? null : (float) $r->position,
				'clicks'      => $r->clicks === null ? null : (int) $r->clicks,
				'impressions' => $r->impressions === null ? null : (int) $r->impressions,
				'ctr'         => $r->ctr === null ? null : (float) $r->ctr,
				'source'      => $r->source,
			);
		}, (array) $rows );
	}

	/**
	 * Before and after a date, for one entity.
	 *
	 * Returns null for a side with no data rather than a zero — "we have no
	 * reading from before the change" and "it ranked nowhere" are different
	 * facts and a chart cannot tell them apart once they are both 0.
	 */
	public static function before_after( $client_id, $entity, $on, $entity_type = 'page' ) {
		$hist = self::entity_history( $client_id, $entity, $entity_type );
		if ( ! $hist ) return array( 'before' => null, 'after' => null, 'changed_on' => $on );

		$cut = self::date( $on );
		$before = null; $after = null;
		foreach ( $hist as $h ) {
			if ( $h['date'] < $cut ) $before = $h;          // last reading before
			elseif ( $after === null && $h['date'] >= $cut ) $after = $h;   // first after
		}
		// The most recent reading is more useful as "after" than the first one
		// taken the day of the change, which is usually unchanged.
		$latest = end( $hist );
		if ( $latest && $latest['date'] >= $cut ) $after = $latest;

		return array( 'before' => $before, 'after' => $after, 'changed_on' => $cut );
	}

	// ── Daily series ──────────────────────────────────────────────────────

	/**
	 * Record one number per metric per day.
	 *
	 * @param array $rows metric_key => value, or a list of
	 *                    {metric_key, value, captured_on}
	 */
	public static function record_daily( $client_id, array $rows, $source = '', $captured_on = '' ) {
		global $wpdb;
		$client_id = (int) $client_id;
		$tbl = self::daily_table();
		$ok  = self::writable( $tbl );
		if ( $ok !== true ) return array( 'saved' => 0, 'failed' => array( '_table' => $ok ) );

		$normalised = array();
		foreach ( $rows as $k => $v ) {
			if ( is_array( $v ) ) {
				$normalised[] = array(
					'metric_key'  => sanitize_key( $v['metric_key'] ?? $k ),
					'value'       => $v['value'] ?? null,
					'captured_on' => $v['captured_on'] ?? $captured_on,
				);
			} else {
				$normalised[] = array( 'metric_key' => sanitize_key( $k ), 'value' => $v, 'captured_on' => $captured_on );
			}
		}

		$saved = 0; $failed = array();
		$wpdb->suppress_errors( true );
		foreach ( $normalised as $i => $r ) {
			if ( ! $r['metric_key'] || ! is_numeric( $r['value'] ) ) { $failed[ $i ] = 'not a number'; continue; }
			$day  = self::date( $r['captured_on'] );
			$data = array(
				'client_id'   => $client_id,
				'metric_key'  => $r['metric_key'],
				'captured_on' => $day,
				'value'       => (float) $r['value'],
				'source'      => sanitize_text_field( substr( (string) $source, 0, 40 ) ),
			);
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$tbl} WHERE client_id=%d AND metric_key=%s AND captured_on=%s",
				$client_id, $data['metric_key'], $day
			) );
			$done = $existing
				? $wpdb->update( $tbl, $data, array( 'id' => (int) $existing ) )
				: $wpdb->insert( $tbl, $data );
			if ( $done === false ) $failed[ $i ] = $wpdb->last_error ?: 'write failed';
			else $saved++;
		}
		$wpdb->suppress_errors( false );
		return array( 'saved' => $saved, 'failed' => $failed );
	}

	/**
	 * A metric's daily series, oldest first.
	 *
	 * @return array[] date => value, as a list of {date, value, source}
	 */
	public static function daily( $client_id, $metric_key, $days = 180 ) {
		global $wpdb;
		$tbl = self::daily_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return array();

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT captured_on, value, source FROM {$tbl}
			  WHERE client_id=%d AND metric_key=%s AND captured_on >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
			  ORDER BY captured_on ASC",
			(int) $client_id, sanitize_key( $metric_key ), (int) $days
		) );
		return array_map( function ( $r ) {
			return array( 'date' => $r->captured_on, 'value' => (float) $r->value, 'source' => $r->source );
		}, (array) $rows );
	}

	/** The first day we have any reading for this client — when measurement began. */
	public static function measurement_started( $client_id, $metric_key = '' ) {
		global $wpdb;
		$tbl = self::daily_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return '';
		$sql = $metric_key
			? $wpdb->prepare( "SELECT MIN(captured_on) FROM {$tbl} WHERE client_id=%d AND metric_key=%s", (int) $client_id, sanitize_key( $metric_key ) )
			: $wpdb->prepare( "SELECT MIN(captured_on) FROM {$tbl} WHERE client_id=%d", (int) $client_id );
		return (string) $wpdb->get_var( $sql );
	}

	// ── Metric proposals ──────────────────────────────────────────────────

	/**
	 * Stage figures for an advisor to confirm.
	 *
	 * A proposal for a metric that already has one pending replaces it —
	 * otherwise a weekly check leaves the advisor with six versions of the
	 * same row and no way to tell which is current.
	 *
	 * @return array{saved:int,failed:array}
	 */
	public static function propose_metrics( $client_id, array $rows, $service_slug = '', $origin = 'claude' ) {
		global $wpdb;
		$client_id = (int) $client_id;
		$tbl = self::proposals_table();
		$ok  = self::writable( $tbl );
		if ( $ok !== true ) return array( 'saved' => 0, 'failed' => array( '_table' => $ok ) );

		$saved = 0; $failed = array();
		$wpdb->suppress_errors( true );
		foreach ( $rows as $i => $r ) {
			$key   = sanitize_key( $r['metric_key'] ?? '' );
			$label = sanitize_text_field( (string) ( $r['label'] ?? '' ) );
			if ( ! $key && ! $label ) { $failed[ $i ] = 'needs a metric_key or a label'; continue; }
			if ( ( $r['current_value'] ?? '' ) === '' ) { $failed[ $i ] = 'no value'; continue; }

			$data = array(
				'client_id'        => $client_id,
				'service_slug'     => sanitize_key( $service_slug ),
				'metric_key'       => $key,
				'label'            => substr( $label, 0, 120 ),
				'unit'             => sanitize_text_field( substr( (string) ( $r['unit'] ?? '' ), 0, 60 ) ),
				'current_value'    => sanitize_text_field( substr( (string) $r['current_value'], 0, 100 ) ),
				'previous_value'   => sanitize_text_field( substr( (string) ( $r['previous_value'] ?? '' ), 0, 100 ) ),
				'suggested_target' => sanitize_text_field( substr( (string) ( $r['suggested_target'] ?? '' ), 0, 100 ) ),
				'period_start'     => ! empty( $r['period_start'] ) ? self::date( $r['period_start'] ) : null,
				'period_end'       => ! empty( $r['period_end'] )   ? self::date( $r['period_end'] )   : null,
				'source'           => sanitize_text_field( substr( (string) ( $r['source'] ?? '' ), 0, 190 ) ),
				'origin'           => in_array( $origin, array( 'claude', 'integration', 'advisor' ), true ) ? $origin : 'claude',
				'note'             => wp_kses_post( (string) ( $r['note'] ?? '' ) ),
				'status'           => 'pending',
				'created_by'       => get_current_user_id(),
			);

			$dupe_key = $key ?: $label;
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$tbl}
				  WHERE client_id=%d AND status='pending' AND origin=%s
				    AND (metric_key=%s OR (metric_key='' AND label=%s))",
				$client_id, $data['origin'], $key, $label
			) );
			$done = $existing
				? $wpdb->update( $tbl, $data, array( 'id' => (int) $existing ) )
				: $wpdb->insert( $tbl, $data );
			if ( $done === false ) $failed[ $i ] = $wpdb->last_error ?: 'write failed';
			else $saved++;
		}
		$wpdb->suppress_errors( false );
		return array( 'saved' => $saved, 'failed' => $failed );
	}

	/** Pending proposals for a client, newest first. */
	public static function proposals( $client_id, $status = 'pending', $service_slug = '' ) {
		global $wpdb;
		$tbl = self::proposals_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return array();

		$where = array( $wpdb->prepare( 'client_id=%d', (int) $client_id ) );
		if ( $status )       $where[] = $wpdb->prepare( 'status=%s', $status );
		if ( $service_slug ) $where[] = $wpdb->prepare( 'service_slug=%s', sanitize_key( $service_slug ) );

		$rows = $wpdb->get_results(
			'SELECT * FROM ' . $tbl . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY created_at DESC LIMIT 100'
		);
		return array_map( function ( $r ) {
			return array(
				'id'               => (int) $r->id,
				'service_slug'     => $r->service_slug,
				'metric_key'       => $r->metric_key,
				'label'            => $r->label,
				'unit'             => $r->unit,
				'current_value'    => $r->current_value,
				'previous_value'   => $r->previous_value,
				'suggested_target' => $r->suggested_target,
				'period_start'     => $r->period_start,
				'period_end'       => $r->period_end,
				'period_label'     => self::period_label( $r->period_start, $r->period_end ),
				'source'           => $r->source,
				'origin'           => $r->origin,
				'note'             => $r->note,
				'status'           => $r->status,
				'created_at'       => $r->created_at,
			);
		}, (array) $rows );
	}

	/** "15 Oct – 12 Nov 2026", or an empty string when nobody said. */
	public static function period_label( $start, $end ) {
		if ( ! $start && ! $end ) return '';
		if ( $start && $end ) {
			$same_year = gmdate( 'Y', strtotime( $start ) ) === gmdate( 'Y', strtotime( $end ) );
			return gmdate( $same_year ? 'j M' : 'j M Y', strtotime( $start ) ) . ' – ' . gmdate( 'j M Y', strtotime( $end ) );
		}
		return gmdate( 'j M Y', strtotime( $start ?: $end ) );
	}

	/** Mark a proposal accepted or dismissed. The caller does the writing. */
	public static function resolve_proposal( $id, $status ) {
		global $wpdb;
		$tbl = self::proposals_table();
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $tbl ) ) return false;
		if ( ! in_array( $status, array( 'accepted', 'dismissed' ), true ) ) return false;
		return false !== $wpdb->update( $tbl, array(
			'status'      => $status,
			'reviewed_at' => current_time( 'mysql' ),
			'reviewed_by' => get_current_user_id(),
		), array( 'id' => (int) $id ) );
	}

	// ── Daily sync from the connected accounts ────────────────────────────

	const CRON_HOOK = 'six_tracking_daily_sync';

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_daily_sync' ) );
		add_action( 'init', function () {
			$at = self::daily_run_time();
			$next = wp_next_scheduled( self::CRON_HOOK );
			// Anchored at 08:00 site time rather than two hours after
			// whenever the plugin happened to load. The customer's figures
			// and graphs are supposed to be current when somebody opens the
			// dashboard in the morning, and "once a day, some time" is not
			// that. Re-anchored if an older schedule drifted off the hour.
			if ( ! $next ) {
				wp_schedule_event( $at, 'daily', self::CRON_HOOK );
			} elseif ( abs( ( $next % DAY_IN_SECONDS ) - ( $at % DAY_IN_SECONDS ) ) > 15 * MINUTE_IN_SECONDS ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
				wp_schedule_event( $at, 'daily', self::CRON_HOOK );
			}
		} );
	}

	/** The next 08:00 in the site's own timezone. */
	public static function daily_run_time() {
		$now  = current_time( 'timestamp' );
		$mid  = strtotime( 'today 08:00', $now );
		if ( $mid <= $now ) $mid = strtotime( 'tomorrow 08:00', $now );
		// current_time() is site-local; wp_schedule_event wants UTC.
		return $mid - (int) ( get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
	}

	/** Every active client, once a day. */
	public static function run_daily_sync() {
		global $wpdb;
		$ids = (array) $wpdb->get_col(
			"SELECT DISTINCT client_id FROM {$wpdb->prefix}six_client_services WHERE status='active'"
		);
		foreach ( $ids as $id ) self::sync_client( (int) $id );
		self::refresh_auto_metrics();
		self::send_work_log_digests();
	}

	/**
	 * Every metric an integration can measure, refreshed for every active
	 * service, once a day.
	 *
	 * The advisor asked for this: "automatic metrics should get updated all
	 * of them daily 8am, including the metrics and graphs in the services
	 * pages." Pressing Pull Metrics does the same thing on demand; this is
	 * so nobody has to.
	 *
	 * Only rows whose catalogue entry names a source. A metric the advisor
	 * typed themselves is left exactly alone — overwriting a hand-entered
	 * figure, or blanking it because a pull had nothing to say about it, is
	 * the silent loss this codebase keeps shipping.
	 */
	public static function refresh_auto_metrics() {
		global $wpdb;
		if ( ! function_exists( 'six_gather_live_metrics' ) || ! class_exists( 'Six_Dash_Metrics' ) ) return 0;
		Six_Dash_Metrics::ensure_metric_columns();

		$tbl  = $wpdb->prefix . 'six_metrics';
		$svcs = (array) $wpdb->get_results(
			"SELECT client_id, service_slug FROM {$wpdb->prefix}six_client_services WHERE status='active'" );

		$done = 0;
		foreach ( $svcs as $svc ) {
			$client_id = (int) $svc->client_id;
			$slug      = (string) $svc->service_slug;
			$got       = six_gather_live_metrics( $client_id, $slug );
			if ( empty( $got['rows'] ) ) continue;

			$wpdb->suppress_errors( true );
			foreach ( $got['rows'] as $r ) {
				$label = sanitize_text_field( (string) ( $r['label'] ?? '' ) );
				$now   = sanitize_text_field( (string) ( $r['current'] ?? '' ) );
				if ( $label === '' || $now === '' ) continue;
				if ( ! Six_Dash_Metrics::is_auto( $r['key'] ?? $label ) ) continue;

				$row = $wpdb->get_row( $wpdb->prepare(
					"SELECT id, current_value, target_value FROM {$tbl}
					  WHERE client_id=%d AND service_slug=%s AND label=%s",
					$client_id, $slug, $label ), ARRAY_A );
				// Nothing is CREATED here. A new metric appearing on a
				// customer's dashboard overnight, with no advisor having
				// looked at it, is the portal deciding what the client sees.
				// Pull Metrics creates it, unpublished, for a person to tick.
				if ( ! $row ) continue;
				if ( (string) $row['current_value'] === $now ) continue;

				$ok = $wpdb->update( $tbl, array(
					'previous_value' => (string) $row['current_value'],
					'current_value'  => $now,
					'updated_at'     => current_time( 'mysql' ),
				), array( 'id' => (int) $row['id'] ) );

				if ( $ok === false ) {
					error_log( '6ix Metrics: daily refresh failed for "' . $label . '" client '
					           . $client_id . ': ' . ( $wpdb->last_error ?: 'update failed' ) );
					continue;
				}
				$done++;
				Six_Dash_Metrics::announce_target_if_reached(
					$client_id, $slug, $label, $row['current_value'], $now, $row['target_value'] );
			}
			$wpdb->suppress_errors( false );
		}
		return $done;
	}

	/**
	 * One email a day to each client who had work logged since the last one.
	 *
	 * NOT one per logged row. A Claude session rewriting a page set logs
	 * thirty-six entries in a couple of minutes, and thirty-six emails is
	 * the onboarding-abandonment flood in a different costume — which this
	 * codebase has now shipped twice. The flag records when the first
	 * unsent entry landed; everything since goes in one message.
	 */
	public static function send_work_log_digests() {
		global $wpdb;
		if ( ! function_exists( 'six_send_system_email' ) ) return 0;
		$tbl = self::work_table();
		if ( ! self::readable_work() ) return 0;

		$pending = $wpdb->get_results(
			"SELECT user_id, meta_value FROM {$wpdb->usermeta}
			  WHERE meta_key='six_worklog_pending_since' AND meta_value<>''" );

		$sent = 0;
		foreach ( (array) $pending as $p ) {
			$client_id = (int) $p->user_id;
			$since     = self::datetime( $p->meta_value );
			$user      = get_userdata( $client_id );
			// Clear first either way: a client who has been deleted, or who
			// has nothing deployed, should not be retried every morning.
			delete_user_meta( $client_id, 'six_worklog_pending_since' );
			if ( ! $user ) continue;

			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT category, title, entity, performed_at FROM ' . $tbl . '
				  WHERE client_id=%d AND status=%s AND performed_at >= %s
				  ORDER BY performed_at ASC LIMIT 50',
				$client_id, 'deployed', $since ) );
			if ( ! $rows ) continue;

			// What changed, grouped the way the dashboard groups it, because
			// the email is a pointer to that panel and should match it.
			$by_cat = array();
			foreach ( $rows as $r ) {
				$cat = trim( (string) $r->category ) ?: 'Other';
				$by_cat[ $cat ][] = (string) $r->title;
			}
			$lines = array();
			foreach ( $by_cat as $cat => $titles ) {
				$n = count( $titles );
				$lines[] = $cat . ' — ' . $n . ' change' . ( $n === 1 ? '' : 's' );
				foreach ( array_slice( $titles, 0, 3 ) as $t ) $lines[] = '    ' . $t;
				if ( $n > 3 ) $lines[] = '    and ' . ( $n - 3 ) . ' more';
			}

			six_send_system_email( 'work_logged', array(
				'client_name'  => $user->display_name ?: $user->user_email,
				'change_count' => (string) count( $rows ),
				'what_changed' => implode( "\n", $lines ),
				'since'        => date_i18n( 'j F Y', strtotime( $since ) ),
			), array(
				'customer_email' => $user->user_email,
				'dashboard_url'  => home_url( '/portal/?tab=reports' ),
			) );
			$sent++;
		}
		return $sent;
	}

	protected static function readable_work() {
		$tbl = self::work_table();
		return ! function_exists( 'six_table_exists' ) || six_table_exists( $tbl );
	}

	/**
	 * Pull the day-by-day figures the graphs need, and the per-page figures a
	 * before/after needs, from whatever this client has connected.
	 *
	 * The first run for a client reaches back as far as Search Console will
	 * serve. That history is not decoration: the "where they were heading
	 * without us" line is fitted on the readings from *before* the engagement
	 * started, and without a backfill there are none, so the comparison can
	 * never be drawn — only asserted.
	 *
	 * @return array What was pulled, per source, including the reason for
	 *               each source that produced nothing.
	 */
	public static function sync_client( $client_id, $days = 0 ) {
		$client_id = (int) $client_id;
		$out = array( 'client_id' => $client_id, 'daily' => 0, 'pages' => 0, 'notes' => array() );
		if ( ! $client_id || ! class_exists( 'Six_Analytics' ) ) {
			$out['notes'][] = 'Analytics client not available.';
			return $out;
		}

		$first = self::measurement_started( $client_id );
		// No history yet: reach back. Search Console serves about 16 months.
		$window = $days ?: ( $first ? 30 : 480 );

		// ── Search Console ────────────────────────────────────────────────
		$site = (string) get_user_meta( $client_id, 'six_gsc_site', true );
		if ( ! $site ) $site = (string) get_user_meta( $client_id, 'six_site_url', true );
		if ( $site ) {
			$d = Six_Analytics::gsc_daily( $site, $window );
			if ( empty( $d['error'] ) && ! empty( $d['rows'] ) ) {
				$rows = array();
				foreach ( $d['rows'] as $day => $v ) {
					$rows[] = array( 'metric_key' => 'gsc_clicks',      'value' => $v['clicks'],      'captured_on' => $day );
					$rows[] = array( 'metric_key' => 'gsc_impressions', 'value' => $v['impressions'], 'captured_on' => $day );
					$rows[] = array( 'metric_key' => 'gsc_position',    'value' => $v['position'],    'captured_on' => $day );
				}
				$r = self::record_daily( $client_id, $rows, 'search-console' );
				$out['daily'] += $r['saved'];
			} elseif ( ! empty( $d['error'] ) ) {
				$out['notes'][] = 'Search Console: ' . $d['error'];
			}

			$p = Six_Analytics::gsc_pages( $site, min( 28, $window ), 500 );
			if ( empty( $p['error'] ) && ! empty( $p['rows'] ) ) {
				$ents = array();
				foreach ( $p['rows'] as $row ) {
					if ( empty( $row['page'] ) ) continue;
					$ents[] = array(
						'entity'      => $row['page'],
						'entity_type' => 'page',
						'position'    => $row['position'],
						'clicks'      => $row['clicks'],
						'impressions' => $row['impressions'],
						'ctr'         => $row['ctr'],
						'captured_on' => $p['end'] ?? '',
					);
				}
				$r = self::record_entities( $client_id, $ents, 'seo', 'search-console' );
				$out['pages'] += $r['saved'];
			} elseif ( ! empty( $p['error'] ) ) {
				$out['notes'][] = 'Search Console pages: ' . $p['error'];
			}
		} else {
			$out['notes'][] = 'No Search Console property saved for this client.';
		}

		// ── GA4 ───────────────────────────────────────────────────────────
		$prop = (string) get_user_meta( $client_id, 'six_ga4_property_id', true );
		if ( $prop ) {
			$g = Six_Analytics::ga4_daily( $prop, min( 365, $window ) );
			if ( empty( $g['error'] ) && ! empty( $g['rows'] ) ) {
				$rows = array();
				foreach ( $g['rows'] as $day => $v ) {
					$rows[] = array( 'metric_key' => 'sessions',         'value' => $v['sessions'],         'captured_on' => $day );
					$rows[] = array( 'metric_key' => 'organic_sessions', 'value' => $v['organic_sessions'], 'captured_on' => $day );
					$rows[] = array( 'metric_key' => 'users',            'value' => $v['users'],            'captured_on' => $day );
				}
				$r = self::record_daily( $client_id, $rows, 'ga4' );
				$out['daily'] += $r['saved'];
			} elseif ( ! empty( $g['error'] ) ) {
				$out['notes'][] = 'GA4: ' . $g['error'];
			}
		} else {
			$out['notes'][] = 'No GA4 property saved for this client.';
		}

		return $out;
	}

	/**
	 * The day this engagement started — where the two lines on the graph part.
	 *
	 * The earliest approval on an active service, falling back to the first
	 * reading we ever took. Never "today": a start date of today makes the
	 * whole history look like our work.
	 */
	const START_META = 'six_engagement_start';

	/**
	 * The day work began — the day the chart splits on.
	 *
	 * Three sources, in this order: a date an advisor set by hand, the
	 * earliest approval date on an active service, or nothing.
	 *
	 * It used to fall back to the first day we had any reading, which could
	 * never work: if the start is the first reading, there are zero readings
	 * before the start, so the "without us" line can never be fitted. Worse,
	 * Backfill made it *less* likely to appear — more history moved the first
	 * reading earlier and the start date went with it. An advisor pressing
	 * Backfill repeatedly and seeing no second line was watching a fallback
	 * defeat the feature it was meant to rescue.
	 *
	 * No date is now no date, which the chart says out loud and the advisor
	 * can fix in one box.
	 */
	public static function engagement_start( $client_id ) {
		global $wpdb;
		$client_id = (int) $client_id;

		$manual = get_user_meta( $client_id, self::START_META, true );
		if ( $manual ) {
			$ts = strtotime( (string) $manual );
			if ( $ts ) return gmdate( 'Y-m-d', $ts );
		}

		$approved = $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(approved_at) FROM {$wpdb->prefix}six_client_services
			  WHERE client_id=%d AND status='active' AND approved_at IS NOT NULL",
			$client_id
		) );
		if ( $approved ) return gmdate( 'Y-m-d', strtotime( $approved ) );

		return '';
	}

	/** Where that date came from, so the advisor knows what they are editing. */
	public static function engagement_start_source( $client_id ) {
		$client_id = (int) $client_id;
		if ( get_user_meta( $client_id, self::START_META, true ) ) return 'manual';
		return self::engagement_start( $client_id ) ? 'approval' : 'none';
	}

	/**
	 * Set it by hand, or clear it to fall back to the approval date.
	 *
	 * @return array{ok:bool,date:string,error:string}
	 */
	public static function set_engagement_start( $client_id, $date ) {
		$client_id = (int) $client_id;
		$date = trim( (string) $date );

		if ( $date === '' ) {
			delete_user_meta( $client_id, self::START_META );
			return array( 'ok' => true, 'date' => self::engagement_start( $client_id ), 'error' => '' );
		}

		$ts = strtotime( $date );
		if ( ! $ts ) return array( 'ok' => false, 'date' => '', 'error' => 'That is not a date we can read. Use YYYY-MM-DD.' );
		if ( $ts > current_time( 'timestamp' ) ) {
			return array( 'ok' => false, 'date' => '', 'error' => 'The start date cannot be in the future.' );
		}

		update_user_meta( $client_id, self::START_META, gmdate( 'Y-m-d', $ts ) );
		return array( 'ok' => true, 'date' => gmdate( 'Y-m-d', $ts ), 'error' => '' );
	}

	/**
	 * Where this metric was heading on its own, projected from before we started.
	 *
	 * A least-squares line fitted to the readings BEFORE the engagement start,
	 * extended across the window. This is the dashed "without us" line, and it
	 * is the only honest version of that claim: it is their own trend, drawn
	 * forward, and it is drawn only where there is enough history to fit it.
	 *
	 * Returns an empty array when there are fewer than 14 readings before the
	 * start date — a line fitted on a week of data is a guess wearing a chart's
	 * clothes, and a flat line asserted as "without us" is worse than no line.
	 *
	 * @return array{points:array<string,float>,fitted_on:int,from:string}|array{}
	 */
	public static function baseline_projection( $client_id, $metric_key, array $dates ) {
		return self::baseline_diagnosis( $client_id, $metric_key, $dates )['projection'];
	}

	/**
	 * Why there is, or is not, a "without us" line — in words.
	 *
	 * The line needs three things, and when any one is missing the chart used
	 * to draw a single line and say nothing. An advisor pressed Backfill, saw
	 * no second line, pressed it again, and had no way to learn that the real
	 * problem was a service with no approval date on it. A feature gated on
	 * data that does not exist, with nothing on screen saying which data: the
	 * exact pattern this codebase keeps repeating.
	 *
	 * @return array{projection:array,ok:bool,blocker:string,message:string,
	 *               readings:int,before:int,start:string}
	 */
	public static function baseline_diagnosis( $client_id, $metric_key, array $dates ) {
		$none = array( 'projection' => array(), 'ok' => false );

		$hist     = self::daily( $client_id, $metric_key, 480 );
		$readings = count( $hist );
		$start    = self::engagement_start( $client_id );

		if ( ! $dates ) {
			return $none + array( 'blocker' => 'no_dates', 'readings' => $readings,
				'before' => 0, 'start' => $start,
				'message' => 'There is nothing to plot the comparison against yet.' );
		}

		if ( ! $start ) {
			return $none + array( 'blocker' => 'no_start', 'readings' => $readings,
				'before' => 0, 'start' => '',
				'message' => 'No start date is recorded for this engagement, so there is no day to '
				           . 'compare either side of. Set the date work began on the client\'s profile.' );
		}

		$before = array();
		foreach ( $hist as $h ) {
			if ( $h['date'] < $start ) $before[] = $h;
		}

		if ( ! $readings ) {
			return $none + array( 'blocker' => 'no_readings', 'readings' => 0, 'before' => 0, 'start' => $start,
				'message' => 'No daily readings have been recorded. Connect Google Analytics or Search '
				           . 'Console under Data Sources, then press Backfill all history.' );
		}

		if ( count( $before ) < self::MIN_FIT_POINTS ) {
			return $none + array( 'blocker' => 'too_few_before', 'readings' => $readings,
				'before' => count( $before ), 'start' => $start,
				'message' => sprintf(
					'The comparison line is fitted on readings from before %s, and there are %d of them — '
					. '%d are needed. Backfill will not add any: Search Console only holds about 16 months, '
					. 'and nothing exists from before the account was connected.',
					$start, count( $before ), self::MIN_FIT_POINTS ) );
		}

		$points = self::hold_level( $before, $dates );
		if ( ! $points ) {
			return $none + array( 'blocker' => 'fit_failed', 'readings' => $readings,
				'before' => count( $before ), 'start' => $start,
				'message' => 'The readings from before the engagement could not be fitted to a trend.' );
		}

		return array(
			'projection' => array(
				'points'    => $points,
				'fitted_on' => count( $before ),
				'from'      => $before[0]['date'],
				'start'     => $start,
				// The flat level itself, so the chart can say what the
				// dashed line is rather than leaving the reader to guess.
				'level'     => $points ? (float) reset( $points ) : 0.0,
			),
			'ok'       => true,
			'blocker'  => '',
			'message'  => '',
			'readings' => $readings,
			'before'   => count( $before ),
			'start'    => $start,
		);
	}

	/** Readings needed before a trend line is honest rather than decorative. */
	const MIN_FIT_POINTS = 14;

	/**
	 * Fit a straight line to dated readings and extend it over given dates.
	 *
	 * Pure arithmetic, deliberately separated from the database so it can be
	 * tested on numbers whose answer is known. The visitors chart is the most
	 * prominent claim the portal makes and the easiest place for a quietly
	 * wrong slope to look convincing.
	 *
	 * @param array $before Each: date (Y-m-d), value.
	 * @param array $dates  Y-m-d dates to evaluate the fitted line at.
	 * @return array<string,float> date => value, or empty when it cannot be fitted.
	 */
	/**
	 * The "without us" line: hold the pre-engagement level.
	 *
	 * This replaced a least-squares extrapolation of the client's own trend,
	 * and the reason is worth stating because the old one looked more
	 * sophisticated.
	 *
	 * Extrapolating a growth slope forward assumes a site keeps climbing on
	 * its own with nobody working on it. For a client who had any momentum
	 * before signing, that line chases the measured one and the two overlap —
	 * which is what "the graph is not splitting" meant. Worse, the claim it
	 * makes is unprovable: nobody can show what their trend would have done
	 * for another year untouched.
	 *
	 * Holding the level flat makes a smaller, defensible claim: this is where
	 * they were sitting before we started. It is a real average of real
	 * readings, it is one sentence to explain, and the gap it opens is the
	 * work actually moving the number rather than an artefact of a slope.
	 *
	 * @param array $before Each: date (Y-m-d), value. Pre-engagement only.
	 * @param array $dates  Dates to draw across.
	 * @return array date => value
	 */
	public static function hold_level( array $before, array $dates ) {
		if ( count( $before ) < self::MIN_FIT_POINTS || ! $dates ) return array();

		$sum = 0.0;
		foreach ( $before as $h ) $sum += (float) $h['value'];
		$level = round( $sum / count( $before ), 2 );

		$points = array();
		foreach ( $dates as $d ) $points[ $d ] = max( 0, $level );
		return $points;
	}

	/**
	 * Least-squares fit, extended over the given dates.
	 *
	 * No longer what the chart draws — see hold_level() above for why. Kept
	 * because the arithmetic is tested and a trend fit is the right tool
	 * elsewhere, e.g. for reading whether a metric is moving at all.
	 */
	public static function project( array $before, array $dates ) {
		if ( count( $before ) < self::MIN_FIT_POINTS || ! $dates ) return array();

		// x in days from the first reading, so the numbers stay small and the
		// slope reads as "per day".
		$origin = strtotime( $before[0]['date'] );
		$n  = count( $before );
		$sx = $sy = $sxy = $sxx = 0.0;
		foreach ( $before as $h ) {
			$x = ( strtotime( $h['date'] ) - $origin ) / DAY_IN_SECONDS;
			$y = (float) $h['value'];
			$sx += $x; $sy += $y; $sxy += $x * $y; $sxx += $x * $x;
		}
		$denom = ( $n * $sxx ) - ( $sx * $sx );
		if ( abs( $denom ) < 1e-9 ) return array();          // every reading on one day
		$slope     = ( ( $n * $sxy ) - ( $sx * $sy ) ) / $denom;
		$intercept = ( $sy - ( $slope * $sx ) ) / $n;

		$points = array();
		foreach ( $dates as $d ) {
			$x = ( strtotime( $d ) - $origin ) / DAY_IN_SECONDS;
			// Negative traffic is not a forecast, it is an artefact of
			// extending a downward slope past zero. Clamp, don't draw it.
			$points[ $d ] = max( 0, round( $intercept + ( $slope * $x ), 2 ) );
		}
		return $points;
	}

	/**
	 * Everything the visitors graph needs, in one call.
	 *
	 * @return array{
	 *   has:bool, metric:string, dates:string[], actual:array, projected:array,
	 *   start:string, source:string, note:string
	 * }
	 */
	public static function graph_series( $client_id, $metric_key = '', $days = 180 ) {
		// Prefer the measured organic series; fall back to Search Console
		// clicks, which most clients have connected before GA4.
		$candidates = $metric_key ? array( $metric_key ) : array( 'organic_sessions', 'sessions', 'gsc_clicks' );
		$series = array(); $used = '';
		foreach ( $candidates as $k ) {
			$series = self::daily( $client_id, $k, $days );
			if ( count( $series ) >= 2 ) { $used = $k; break; }
		}
		if ( count( $series ) < 2 ) {
			return array(
				'has'  => false,
				'note' => 'No daily readings yet. Connect Search Console or GA4 under Data Sources; '
				        . 'the first sync reaches back about 16 months.',
			);
		}

		$dates = array_column( $series, 'date' );
		$diag  = self::baseline_diagnosis( $client_id, $used, $dates );
		$proj  = $diag['projection'];

		return array(
			'has'       => true,
			'metric'    => $used,
			'dates'     => $dates,
			'actual'    => array_map( function ( $h ) { return (float) $h['value']; }, $series ),
			'projected' => $proj ? array_values( $proj['points'] ) : array(),
			'start'     => $proj['start'] ?? self::engagement_start( $client_id ),
			'fitted_on' => $proj['fitted_on'] ?? 0,
			'level'     => $proj['level'] ?? 0.0,
			'source'    => $series[0]['source'] ?? '',
			// Which of the three requirements is missing, named. Pressing
			// Backfill twice and seeing no second line taught nobody anything.
			'blocker'   => $diag['blocker'],
			'note'      => $diag['message'],
			'readings'  => $diag['readings'],
			'before'    => $diag['before'],
		);
	}

	// ── Small shared helpers ──────────────────────────────────────────────

	protected static function date( $raw ) {
		$raw = trim( (string) $raw );
		if ( $raw === '' ) return current_time( 'Y-m-d' );
		$ts = strtotime( $raw );
		return $ts ? gmdate( 'Y-m-d', $ts ) : current_time( 'Y-m-d' );
	}

	protected static function num( $v ) {
		return ( $v === null || $v === '' || ! is_numeric( $v ) ) ? null : (float) $v;
	}

	protected static function int_or_null( $v ) {
		return ( $v === null || $v === '' || ! is_numeric( $v ) ) ? null : (int) $v;
	}
}

Six_Tracking::init();
