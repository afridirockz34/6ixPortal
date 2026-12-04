<?php
error_log('6ix Growth Engine v2.0 loaded — abandon-fix build');
/**
 * Six_Growth_Engine — Complete 4-Layer Growth Engine
 * Upload to: /wp-content/themes/6ixClaude/portal/class-growth-engine.php
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * ARCHITECTURE
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Layer 1 — DATA COLLECTION
 *   track_event()        Records every user action with timestamp + metadata
 *   track_step_time()    Records how long a user spends on each step
 *   capture_device()     Stores mobile/desktop signal
 *   capture_utm()        Reads UTM params from user meta (set by onboarding JS)
 *
 * Layer 2 — INTELLIGENCE
 *   calculate_score()    0–100 intent score with 12 signals
 *   classify_lead()      Hot / Warm / Cold based on score + behaviour
 *   get_drop_risk()      Predicts if a lead is about to abandon
 *   funnel_stats()       Drop-off rate per step across all leads
 *
 * Layer 3 — AUTOMATION
 *   on_abandon()         Entry point — schedules timed WP-Cron jobs
 *   ├── (immediate) → Odoo advisor activity + admin FYI email — advisor
 *   │                 always hears about it right away, not after 24h
 *   ├── +30 min → ONE combined email+SMS reach-out (Anastasia)
 *   └── +24 h   → Resume check — if still stuck, escalates the lead to the
 *                 formal "Abandoned" pipeline stage and starts the SAME
 *                 shared 3-touch recovery sequence website-form/Meta leads
 *                 get (see class-lead-pipeline.php)
 *   on_re_engage()       User returns → update score, notify advisor, remove cold
 *   on_high_intent()     Score crosses threshold → urgent advisor activity
 *
 * Layer 4 — ACTION (Advisor)
 *   get_priority_leads()     Hot leads first, with AI rec + contact history
 *   get_lead_timeline()      All events for one lead in chronological order
 *   get_conversion_insights()Per-step drop-off rates + friction report
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * SETUP
 * ═══════════════════════════════════════════════════════════════════════════
 *  Run /wp-admin/?six_growth_setup=1 once to create the events table.
 *  Requires class-odoo.php to be loaded first (it's in the optional_files list).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'Six_Growth_Engine' ) ) :
class Six_Growth_Engine {

    // Score thresholds
    const HOT_THRESHOLD  = 70;
    const WARM_THRESHOLD = 40;

    /**
     * How many times one lead may be chased for abandoning onboarding.
     *
     * There was no cap, and six_stale_lead_cron re-fires on_abandon() daily
     * for everyone who has not finished, so a lead who never came back was
     * messaged every day indefinitely. Three cycles, then the lead sits in
     * Odoo for a human. See the note in on_abandon().
     */
    const MAX_ABANDON_CYCLES = 3;

    // ═════════════════════════════════════════════════════════════════════
    // ─── LAYER 1: DATA COLLECTION ────────────────────────────────────────
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Track any behavioural event.
     * Writes to six_growth_events table AND user meta for fast lookup.
     *
     * $type: 'page_load' | 'step_view' | 'step_complete' | 'step_abandon'
     *        | 'return_visit' | 'field_focus' | 'service_select' | 'budget_select'
     *        | 'goal_select'  | 'google_login' | 'email_submit'  | 'conversion'
     * $meta: any additional key-value data as array
     */
    public static function track_event( $user_id, $type, $meta = array() ) {
        if ( ! $user_id ) return;

        global $wpdb;
        $table = $wpdb->prefix . 'six_growth_events';

        // Insert event row
        $wpdb->insert( $table, array(
            'user_id'    => intval( $user_id ),
            'event_type' => sanitize_key( $type ),
            'step'       => intval( $meta['step'] ?? 0 ),
            'meta'       => wp_json_encode( $meta ),
            'created_at' => current_time( 'mysql' ),
        ), array( '%d', '%s', '%d', '%s', '%s' ) );

        // Fast-lookup user meta
        update_user_meta( $user_id, 'six_last_event',      current_time('mysql') );
        update_user_meta( $user_id, 'six_last_event_type', $type );

        // Track return visits
        if ( $type === 'return_visit' || $type === 'page_load' ) {
            $visits = intval( get_user_meta( $user_id, 'six_total_visits', true ) );
            update_user_meta( $user_id, 'six_total_visits', $visits + 1 );
        }

        // On conversion — mark complete and fire high-intent check
        if ( $type === 'conversion' ) {
            update_user_meta( $user_id, 'six_checkout_completed', 1 );
            self::on_high_intent( $user_id ); // final scoring
        }
    }

    /**
     * Record how long a user spent on a step.
     * Called when they advance OR abandon.
     * $duration_seconds = time JS measured on that step.
     */
    public static function track_step_time( $user_id, $step, $duration_seconds ) {
        if ( ! $user_id ) return;
        $key = 'six_step_time_' . intval( $step );
        update_user_meta( $user_id, $key, intval( $duration_seconds ) );

        // Also log as an event
        self::track_event( $user_id, 'step_timing', array(
            'step'     => $step,
            'duration' => $duration_seconds,
        ) );
    }

    /**
     * Capture device type (mobile / desktop / tablet).
     * Called by onboarding JS on page load.
     */
    public static function capture_device( $user_id, $device_type ) {
        if ( ! $user_id ) return;
        update_user_meta( $user_id, 'six_device_type', sanitize_text_field( $device_type ) );
        if ( class_exists('Six_Odoo') ) {
            Six_Odoo::track_event( $user_id, 'device_type', array( 'device' => $device_type ) );
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── LAYER 2: INTELLIGENCE ───────────────────────────────────────────
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Calculate a 0–100 intent score using 12 behavioural + profile signals.
     * Higher = more likely to convert.
     *
     * Signals:
     *  +20   base (account created)
     *  +5    has phone number
     *  +5    has website
     *  +10   budget entered (and not "not sure")
     *  +10   goal selected
     *  +10   challenge selected
     *  +10   step 1 completed (business profile)
     *  +15   step 2 completed (services selected)
     *  +20   step 3 completed (strategy confirmed)
     *  +30   step 4 completed / payment added
     *  +5    per return visit (max +15)
     *  -10   no activity in 24h after account creation
     *  +5    used Google login (higher trust signal)
     *  +10   high budget ($5000+)
     */
    public static function calculate_score( $user_id ) {
        global $wpdb;
        $score = 20; // base

        $user = get_userdata( $user_id );
        if ( ! $user ) return 0;

        $co = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $user_id
        ) );

        // Phone
        if ( get_user_meta( $user_id, 'billing_phone', true ) ) $score += 5;

        // Website
        if ( $co && $co->website ) $score += 5;

        // Budget
        if ( $co && $co->mktg_budget && $co->mktg_budget !== 'not_sure' ) {
            $score += 10;
            if ( $co->mktg_budget === '5000+' ) $score += 10; // high budget bonus
        }

        // Goal + challenge
        if ( $co && $co->goal )      $score += 10;
        if ( $co && $co->challenge ) $score += 10;

        // Checkout step completion
        $step = intval( get_user_meta( $user_id, 'six_checkout_step', true ) );
        $step_bonuses = array( 1 => 10, 2 => 15, 3 => 20, 4 => 30 );
        $score += $step_bonuses[ min( $step, 4 ) ] ?? 0;

        // Return visits
        $visits = intval( get_user_meta( $user_id, 'six_total_visits', true ) );
        $score += min( $visits * 5, 15 );

        // Inactivity penalty — no activity for 24h+
        $last = get_user_meta( $user_id, 'six_last_event', true );
        if ( $last && ( time() - strtotime( $last ) ) > 86400 ) $score -= 10;

        // Google login signal
        if ( get_user_meta( $user_id, 'six_used_google_login', true ) ) $score += 5;

        return max( 0, min( 100, $score ) );
    }

    /**
     * Classify a lead as Hot / Warm / Cold.
     */
    public static function classify_lead( $score ) {
        if ( $score >= self::HOT_THRESHOLD )  return 'hot';
        if ( $score >= self::WARM_THRESHOLD ) return 'warm';
        return 'cold';
    }

    /**
     * Estimate drop-off risk (0–100, higher = more likely to abandon).
     * Used to pre-emptively intervene before they leave.
     */
    public static function get_drop_risk( $user_id ) {
        $risk = 0;

        $step = intval( get_user_meta( $user_id, 'six_checkout_step', true ) );
        $last = get_user_meta( $user_id, 'six_last_event', true );

        // Time since last event
        $idle_mins = $last ? ( time() - strtotime( $last ) ) / 60 : 999;
        if ( $idle_mins > 5  ) $risk += 20;
        if ( $idle_mins > 10 ) $risk += 20;
        if ( $idle_mins > 20 ) $risk += 20;

        // Step 3 and 4 have higher natural friction
        if ( $step === 3 ) $risk += 10;
        if ( $step === 4 ) $risk += 15; // payment step = highest friction

        // No phone = less invested
        if ( ! get_user_meta( $user_id, 'billing_phone', true ) ) $risk += 10;

        return min( 100, $risk );
    }

    /**
     * Get drop-off rate per step across all leads.
     * Returns array: [ 1 => ['views'=>200,'drops'=>60,'rate'=>30], ... ]
     * Used for the conversion insights dashboard.
     */
    public static function funnel_stats() {
        global $wpdb;
        $table = $wpdb->prefix . 'six_growth_events';

        // Check table exists — if setup hasn't been run yet return empty stats
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table}'") === $table;
        if ( ! $table_exists ) {
            return array(); // Will show "No funnel data yet" in dashboard
        }

        // Count step views and step abandons per step
        $views = $wpdb->get_results(
            "SELECT step, COUNT(DISTINCT user_id) AS cnt
             FROM {$table}
             WHERE event_type = 'step_view' AND step > 0
             GROUP BY step",
            ARRAY_A
        );
        $drops = $wpdb->get_results(
            "SELECT step, COUNT(DISTINCT user_id) AS cnt
             FROM {$table}
             WHERE event_type = 'step_abandon' AND step > 0
             GROUP BY step",
            ARRAY_A
        );

        $view_map = array();
        foreach ( $views as $r ) $view_map[ $r['step'] ] = intval( $r['cnt'] );

        $drop_map = array();
        foreach ( $drops as $r ) $drop_map[ $r['step'] ] = intval( $r['cnt'] );

        $stats = array();
        for ( $s = 0; $s <= 4; $s++ ) {
            $v = $view_map[$s] ?? 0;
            $d = $drop_map[$s] ?? 0;
            $stats[$s] = array(
                'step'     => $s,
                'label'    => self::step_label( $s ),
                'views'    => $v,
                'drops'    => $d,
                'rate'     => $v > 0 ? round( ($d / $v) * 100 ) : 0,
                'avg_time' => self::avg_step_time( $s ),
            );
        }
        return $stats;
    }

    private static function step_label( $step ) {
        $labels = array( 0=>'Your Details', 1=>'Business Profile', 2=>'Services',
                         3=>'Strategy', 4=>'Agreement & Payment' );
        return $labels[$step] ?? "Step {$step}";
    }

    private static function avg_step_time( $step ) {
        global $wpdb;
        $table = $wpdb->prefix . 'six_growth_events';
        if ( $wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table ) return 0;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT AVG(JSON_EXTRACT(meta,'$.duration')) AS avg_sec
             FROM {$table}
             WHERE event_type='step_timing' AND step=%d",
            $step
        ) );
        return $row ? round( floatval( $row->avg_sec ) ) : 0;
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── LAYER 3: AUTOMATION ─────────────────────────────────────────────
    // ═════════════════════════════════════════════════════════════════════

    /**
     * ABANDONMENT FLOW ENTRY POINT.
     * Call this when a user stops progressing through onboarding.
     *
     * Runs the advisor-facing Odoo activity + admin FYI email immediately
     * (below), then schedules 2 timed WP-Cron jobs:
     *   +30 min → ONE combined email+SMS reach-out to the lead
     *   +24 h   → Resume check — escalates to the Abandoned pipeline stage
     *             + shared 3-touch recovery sequence if still stuck
     *             (see cron_abandon_24h_check())
     *
     * Uses a single scheduled hook per user to avoid duplicates.
     * If the user completes before a job fires, a flag prevents execution.
     */
    /**
     * Is this one of ours?
     *
     * Staff walk the onboarding funnel to check it works, and the funnel
     * then chases them for a fortnight. The owner has reported this twice.
     * Nobody on the team is a lead, so nobody on the team is enrolled.
     *
     * Role first, because that is what the portal already knows. The agency
     * domain second, for a staff member who signed up with a personal-ish
     * address that is still on our own domain.
     */
    public static function is_internal( $user_id ) {
        $user = get_userdata( $user_id );
        if ( ! $user ) return false;
        foreach ( array( 'administrator', 'six_advisor', 'six_sales', 'editor' ) as $role ) {
            if ( in_array( $role, (array) $user->roles, true ) ) return true;
        }
        $email = strtolower( (string) $user->user_email );
        $own   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        $own   = preg_replace( '/^www\./', '', $own );
        if ( $own && $email && substr( $email, -( strlen( $own ) + 1 ) ) === '@' . $own ) return true;
        /** Let a site add its own test addresses without editing this file. */
        return (bool) apply_filters( 'six_growth_is_internal', false, $user_id, $user );
    }

    /**
     * Stop every outstanding abandonment message for one person, now.
     *
     * The recovery sequence runs to day eleven, so "it has stopped" was only
     * ever true of the next fifteen minutes. This clears the scheduled
     * events as well as the flags, which is the difference between stopping
     * it and waiting it out.
     */
    public static function stop_abandon_messages( $user_id ) {
        $user_id = (int) $user_id;
        if ( ! $user_id ) return;

        foreach ( array( 'six_abandon_initial_message', 'six_abandon_24h_check',
                         'six_abandon_sms', 'six_abandon_email', 'six_abandon_activity' ) as $hook ) {
            // Args were baked into the schedule, and the initial message's
            // included a score that changed between calls — so there can be
            // several queued copies per hook. Clear the hook outright.
            if ( function_exists( 'wp_unschedule_hook' ) ) wp_unschedule_hook( $hook );
            else {
                while ( $ts = wp_next_scheduled( $hook, array( $user_id ) ) ) {
                    wp_unschedule_event( $ts, $hook, array( $user_id ) );
                }
            }
        }
        update_user_meta( $user_id, 'six_abandon_fired_initial', 1 );
        update_user_meta( $user_id, 'six_abandon_escalated',     1 );
        update_user_meta( $user_id, 'six_recovery_active',       0 );
        delete_user_meta( $user_id, 'six_recovery_next_at' );
        error_log( "6ix on_abandon: messages stopped for uid={$user_id}" );
    }

    public static function on_abandon( $user_id, $step, $score ) {
        if ( ! $user_id ) return;

        error_log("6ix on_abandon: uid={$user_id} step={$step} score={$score}");

        // Staff testing the funnel are not leads. Checked before the
        // cooldown, so a test account never enters the sequence at all
        // rather than entering it and being stopped later.
        if ( self::is_internal( $user_id ) ) {
            error_log("6ix on_abandon: uid={$user_id} is internal — not a lead, nothing sent");
            self::stop_abandon_messages( $user_id );
            return;
        }

        // Cooldown: once per 24 hours per user — prevents repeat sends from multiple crons
        $last = intval( get_user_meta( $user_id, 'six_last_abandon_trigger', true ) );
        if ( $last && ( time() - $last ) < 86400 ) {
            error_log("6ix on_abandon: 24h cooldown active uid={$user_id} last=" . date('H:i:s',$last) . " — skip");
            return;
        }
        update_user_meta( $user_id, 'six_last_abandon_trigger', time() );

        $score = intval($score);
        $step  = intval($step);

        // Store abandonment state
        update_user_meta( $user_id, 'six_abandoned_at_step',       $step );
        update_user_meta( $user_id, 'six_abandoned_score',         $score );
        update_user_meta( $user_id, 'six_abandoned_at',            current_time('mysql') );
        update_user_meta( $user_id, 'six_last_activity',           current_time('mysql') );
        // NOTE: do NOT reset fired_sms/fired_email here.
        // They are set to 0 only when a new session starts (account creation / re-entry).
        // Resetting here would allow infinite re-sends from repeated cron fires.
        //
        // six_abandon_fired_initial / six_abandon_escalated used to be reset
        // here unconditionally, on the reasoning that the 24h cooldown above
        // means this is "genuinely a new abandonment cycle". It is not. The
        // cooldown only proves 24 hours have passed — and six_stale_lead_cron
        // runs every fifteen minutes and calls this function for every lead
        // who has not finished onboarding. So a lead who signed up once and
        // never came back had the flags cleared every single day, which
        // re-armed the +30-minute message and the +24-hour escalation every
        // single day, for ever. That is the "lots of emails and texts,
        // sometimes a lot of them at multiple times" a real person reported.
        //
        // A new cycle needs the client to have actually DONE something since
        // the last one. six_last_event is written on real activity; the two
        // metas this function writes are not usable as the signal, because
        // this function writes them.
        $last_event  = strtotime( (string) get_user_meta( $user_id, 'six_last_event', true ) );
        $came_back   = $last_event && $last && $last_event > $last;
        $cycles      = (int) get_user_meta( $user_id, 'six_abandon_cycles', true );

        // And a cap even when they do come back. Three cycles is a lead who
        // has been messaged three times and has not finished; a fourth is us
        // being a nuisance. The lead stays in Odoo for a human to pick up.
        $new_cycle = ( ! $last || ( $came_back && $cycles < self::MAX_ABANDON_CYCLES ) );

        if ( ! $new_cycle ) {
            // THE WHOLE REST OF THIS FUNCTION IS OUTWARD-FACING, so it stops
            // here. The first version of this fix only reset the two "fired"
            // flags under this condition and let everything below run anyway
            // — so the internal abandonment email, the Odoo lead sync and the
            // Odoo follow-up activity still fired on every single call, which
            // is most of what the owner was actually receiving. A guard that
            // only covers the customer's copy is not a guard.
            error_log( sprintf(
                '6ix on_abandon: uid=%d same abandonment as last time (came_back=%s cycles=%d) — '
                . 'state updated, nothing sent or scheduled',
                $user_id, $came_back ? 'yes' : 'no', $cycles ) );
            return;
        }

        update_user_meta( $user_id, 'six_abandon_fired_initial', 0 );
        update_user_meta( $user_id, 'six_abandon_escalated',     0 );
        update_user_meta( $user_id, 'six_abandon_cycles',        $cycles + 1 );

        self::track_event( $user_id, 'step_abandon', array( 'step' => $step, 'score' => $score ) );

        // ── Odoo: move lead to Abandoned stage ───────────────────────────────
        if ( class_exists('Six_Odoo') ) {
            Six_Odoo::create_or_update_contact( $user_id );
            $lead_id = intval( get_user_meta( $user_id, 'six_odoo_lead_id', true ) );
            $synced  = Six_Odoo::sync_lead( array(
                'user_id' => $user_id,
                'status'  => 'abandoned',
                'score'   => $score,
                'step'    => $step,
            ) );
            $lead_id = $synced ?: $lead_id;
            error_log("6ix on_abandon: lead_id={$lead_id} synced=" . ($synced ? 'YES' : 'NO'));
        }

        // ── Customer message — NOT immediate. One combined email+SMS is
        //    scheduled below to fire at +30 minutes (cron_abandon_initial_
        //    message()) — a single touch, not split across separate email/SMS
        //    sends, per the simplified onboarding-abandonment design. Sending
        //    here synchronously as well caused a second text in the past
        //    (concurrent beforeunload + pagehide requests race past the
        //    fired-flag guard before either sets it); the scheduled path is
        //    deduped, so exactly one message goes out. ──────────────────────

        // ── Odoo activity ─────────────────────────────────────────────────────
        if ( ! empty($lead_id) && class_exists('Six_Odoo') ) {
            try {
                $user        = get_userdata( $user_id );
                $name        = $user ? $user->display_name : "User #{$user_id}";
                $advisor_uid = self::get_advisor_odoo_uid( $user_id );
                $step_labels = array(
                    0 => 'Login / Email entry', 1 => 'Account Creation',
                    2 => 'Service Selection',   3 => 'Questionnaire',
                    4 => 'AI Strategy Review',  5 => 'Agreement & Payment',
                );
                $completed = array();
                for ($i = 1; $i < $step; $i++)
                    $completed[] = "  ✓ Step {$i}: " . ($step_labels[$i] ?? "Step {$i}");

                global $wpdb;
                $co = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $user_id));

                $ctx = array();
                if (!empty($co->business_name)) $ctx[] = "Business: {$co->business_name}";
                if (!empty($co->industry))       $ctx[] = "Industry: {$co->industry}";
                if (!empty($co->goal))           $ctx[] = "Goals: {$co->goal}";
                if (!empty($co->platforms))      $ctx[] = "Services: " . str_replace(',',', ',$co->platforms);
                if (!empty($co->mktg_budget))    $ctx[] = "Budget: \${$co->mktg_budget}/mo";
                if (!empty($co->competitors))    $ctx[] = "Competitors: {$co->competitors}";
                if (!empty($co->ads_keywords))   $ctx[] = "[Google Ads] Keywords: {$co->ads_keywords}";
                if (!empty($co->seo_keywords))   $ctx[] = "[SEO] Keywords: {$co->seo_keywords}";
                if (!empty($co->gbp_name))       $ctx[] = "[GBP] Name: {$co->gbp_name}";
                if (!empty($co->web_goal))       $ctx[] = "[Website] Goal: {$co->web_goal}";

                $phone = get_user_meta($user_id,'billing_phone',true) ?: 'Not provided';
                $email = $user ? $user->user_email : 'Unknown';
                $note  = "ABANDONED ONBOARDING
" . str_repeat('-',40) . "

"
                       . "CONTACT
  Email: {$email}
  Phone: {$phone}

"
                       . "ABANDONED AT
  Step {$step}/5 — " . ($step_labels[$step] ?? "Step {$step}") . "

"
                       . "COMPLETED STEPS
" . (empty($completed) ? '  None' : implode("
",$completed)) . "

"
                       . "DATA COLLECTED
" . (empty($ctx) ? '  None yet' : implode("
",$ctx)) . "

"
                       . "SCORE: {$score}/100

"
                       . "FOLLOW-UP
  Combined email+SMS scheduled for +30 minutes.
  If still not resumed after 24 hours, this lead escalates to the
  Abandoned pipeline stage and the shared 3-touch recovery sequence
  (same one website-form/Meta leads get) begins automatically.

"
                       . "Resume: " . home_url('/get-started/');

                Six_Odoo::create_activity(
                    $lead_id, "Abandoned Onboarding — Follow Up Required",
                    $note, 'Todo', 0, $advisor_uid
                );
                error_log("6ix on_abandon: activity created lead={$lead_id}");
            } catch (\Throwable $e) {
                error_log("6ix on_abandon: activity exception: " . $e->getMessage());
            }
        }

        // Admin notification (musab/faheem) — separate from, and in addition
        // to, the "Anastasia" nurture email/SMS this function already sends
        // to the customer above; this is the internal FYI copy. This is the
        // single live abandonment entry point (six_track_abandoned_checkout()
        // delegates here) — Six_Odoo::handle_abandoned_checkout() is NOT
        // called in production; don't duplicate this logic there.
        if ( function_exists( 'six_send_system_email' ) ) {
            $abandon_user = get_userdata( $user_id );
            if ( $abandon_user ) {
                global $wpdb;
                $abandon_co = $wpdb->get_row( $wpdb->prepare(
                    "SELECT business_name, industry FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $user_id
                ) );
                $step_labels_admin = array( 0=>'Login / Email entry', 1=>'Account Creation', 2=>'Service Selection', 3=>'Questionnaire', 4=>'AI Strategy Review', 5=>'Agreement & Payment' );
                six_send_system_email( 'onboarding_abandoned', array(
                    'client_name'     => $abandon_user->display_name ?: $abandon_user->user_email,
                    'client_email'    => $abandon_user->user_email,
                    'client_phone'    => get_user_meta( $user_id, 'billing_phone', true ) ?: 'not provided',
                    'stopped_at_step' => $step_labels_admin[ $step ] ?? "Step {$step}",
                    'business_name'   => $abandon_co->business_name ?? 'not provided',
                    'industry'        => $abandon_co->industry ?? 'not provided',
                    'submitted_at'    => current_time( 'F j, Y g:i a' ),
                ), array(
                    'send_customer' => false, // the Anastasia nurture email above already covers the customer
                    'dashboard_url' => home_url( '/advisor-portal/?tab=clients&client=' . $user_id ),
                    'odoo_lead_id'  => $lead_id ?? 0,
                ) );
            }
        }

        // Single combined email+SMS at +30 minutes — the onboarding journey's
        // one automated reach-out before the 24h escalation check below.
        //
        // The score is NOT in the event args. It used to be, and the score is
        // recomputed on every call, so the args differed every time and
        // wp_next_scheduled() never matched an existing event — it queued a
        // fresh one on every abandonment ping and the dedupe it looks like it
        // is doing was doing nothing. The handler reads the step and score
        // off user meta, which on_abandon() has just written.
        if ( ! wp_next_scheduled('six_abandon_initial_message', array($user_id)) )
            wp_schedule_single_event(time()+1800, 'six_abandon_initial_message', array($user_id)); // 30 minutes

        // +24h: has this lead resumed at all? If not, escalate to the formal
        // Abandoned pipeline stage and start the shared 3-touch recovery
        // sequence (class-lead-pipeline.php) — the same one website-form/
        // Meta leads get once THEY'RE marked Abandoned. See
        // cron_abandon_24h_check() for the "did they actually resume" logic.
        if ( ! wp_next_scheduled('six_abandon_24h_check', array($user_id)) )
            wp_schedule_single_event(time()+86400, 'six_abandon_24h_check', array($user_id)); // 24 hours

        // Nudge WP-Cron to process anything already overdue right now — e.g.
        // a PREVIOUS abandonment's +30min/+24h event that never got picked
        // up because no one visited the site in the meantime (WP's own
        // pseudo-cron only runs on real page loads). This can't make an
        // event fire before its own due time, but it stops overdue events
        // from silently waiting for the next visitor.
        //
        // BUG (fixed): this used to wp_remote_post() admin-ajax.php with a
        // made-up action=six_run_cron — no such AJAX handler was ever
        // registered anywhere in the codebase, so every call silently did
        // nothing. spawn_cron() is WordPress's own core function for this
        // exact purpose (it's what wp-cron.php's normal page-load trigger
        // calls internally) and already handles the DOING_CRON/
        // ALTERNATE_WP_CRON/DISABLE_WP_CRON edge cases correctly.
        if ( ! defined('DOING_CRON') && function_exists('spawn_cron') ) {
            spawn_cron();
        }
        error_log("6ix on_abandon: complete uid={$user_id}");
    }
    /**
     * RE-ENGAGEMENT FLOW.
     * Call when a user who previously abandoned returns to the onboarding.
     * - Recalculates score (return visit = +5 intent signal)
     * - Updates Odoo lead with new score + stage
     * - Notifies assigned advisor
     * - Removes "cold" tag and re-classifies
     * - Cancels any pending abandon cron jobs (they came back)
     */
    public static function on_re_engage( $user_id ) {
        if ( ! $user_id ) return;

        // Was this user previously abandoned?
        $was_abandoned = get_user_meta( $user_id, 'six_abandoned_at_step', true );
        if ( ! $was_abandoned ) return; // Not previously abandoned — nothing to do

        // Track the return
        $visits = intval( get_user_meta( $user_id, 'six_total_visits', true ) );
        update_user_meta( $user_id, 'six_total_visits', $visits + 1 );
        self::track_event( $user_id, 'return_visit', array( 'from' => 'abandoned' ) );

        // Recalculate score with return visit bonus
        $new_score = self::calculate_score( $user_id );
        $priority  = self::classify_lead( $new_score );

        // Cancel whatever's still queued from the abandonment we're undoing —
        // without this, a lead who comes back before the +30min message or
        // +24h check fires still gets them anyway: WP-Cron has no idea they
        // returned, and simply deleting the "already fired" guard flags
        // below (the old behavior here, despite this docblock's claim)
        // actually makes it WORSE by removing the one thing that would have
        // made the callback skip itself.
        // Both shapes. The schedule now carries only the user id, but an
        // event queued before that change carries the step and score too,
        // and wp_clear_scheduled_hook() matches on the exact args — which is
        // why the old call here cleared almost nothing: the score it rebuilt
        // from meta was rarely the score the event had been queued with.
        $pending_step  = intval( get_user_meta( $user_id, 'six_abandoned_at_step', true ) );
        $pending_score = intval( get_user_meta( $user_id, 'six_abandoned_score',   true ) );
        wp_clear_scheduled_hook( 'six_abandon_initial_message', array( $user_id ) );
        wp_clear_scheduled_hook( 'six_abandon_initial_message', array( $user_id, $pending_step, $pending_score ) );
        wp_clear_scheduled_hook( 'six_abandon_24h_check', array( $user_id ) );

        // Keep abandoned meta — user is still considered abandoned until completion
        // Just reset the cooldown so they can be triggered again if they leave again
        delete_user_meta( $user_id, 'six_last_abandon_odoo' );
        delete_user_meta( $user_id, 'six_abandon_fired_sms' );
        delete_user_meta( $user_id, 'six_abandon_fired_email' );
        delete_user_meta( $user_id, 'six_abandon_fired_initial' );
        delete_user_meta( $user_id, 'six_abandon_escalated' );
        // Reset the recovery sequence too, so a later abandonment restarts
        // cleanly at touch 1 rather than resuming a stale stage/timer.
        delete_user_meta( $user_id, 'six_recovery_active' );
        delete_user_meta( $user_id, 'six_recovery_stage' );
        delete_user_meta( $user_id, 'six_recovery_next_at' );
        delete_user_meta( $user_id, 'six_recovery_nurture' );

        if ( ! class_exists('Six_Odoo') ) return;

        $lead_id = intval( get_user_meta( $user_id, 'six_odoo_lead_id', true ) );
        if ( ! $lead_id ) return;

        // Stage stays Abandoned — do NOT change it here.
        $user        = get_userdata( $user_id );
        $name        = $user ? $user->display_name : "User #{$user_id}";
        $advisor_uid = self::get_advisor_odoo_uid( $user_id );
        $step_back   = intval( get_user_meta( $user_id, 'six_checkout_step', true ) );
        $advisor_url = home_url('/advisor-portal/?tab=clients&client=' . $user_id);

        Six_Odoo::create_activity(
            $lead_id,
            "Re-engaged: {$name} returned to onboarding",
            "Contact: {$name}
"
            . "Email: " . ($user ? $user->user_email : '') . "

"
            . "Returned to step: {$step_back}
"
            . "New score: {$new_score}/100

"
            . "Action required: Follow up — they came back.
"
            . "Advisor profile: {$advisor_url}",
            'Todo', 0, $advisor_uid
        );

        error_log( "6ix Growth: Re-engagement noted for user {$user_id} score {$new_score}" );
    }

    /**
     * HIGH-INTENT FLOW.
     * Triggered when a lead's score crosses HOT_THRESHOLD (70) at any point.
     * Creates an urgent advisor activity in Odoo.
     * Idempotent — won't fire twice for the same score level.
     */
    public static function on_high_intent( $user_id ) {
        $score = self::calculate_score( $user_id );
        if ( $score < self::HOT_THRESHOLD ) return;

        // Don't fire again if already fired at this score level
        $fired_at = intval( get_user_meta( $user_id, 'six_high_intent_fired', true ) );
        if ( $fired_at >= $score ) return;
        update_user_meta( $user_id, 'six_high_intent_fired', $score );

        if ( ! class_exists('Six_Odoo') ) return;

        $lead_id = intval( get_user_meta( $user_id, 'six_odoo_lead_id', true ) );
        if ( ! $lead_id ) return;

        $user  = get_userdata( $user_id );
        $name  = $user ? $user->display_name : "User #{$user_id}";
        $step  = intval( get_user_meta( $user_id, 'six_checkout_step', true ) );
        $advisor_uid = self::get_advisor_odoo_uid( $user_id );

        // Only fire high-intent for users who are still in onboarding (not completed)
        if ( get_user_meta($user_id, 'six_checkout_completed', true) ) return;

        $advisor_url = home_url('/advisor-portal/?tab=clients&client=' . $user_id);
        $hi_note = "Contact: {$name}\n"
            . "Lead score: {$score}/100 — crossed HOT threshold\n"
            . "Current step: {$step}/4\n\n"
            . "Action required:\n"
            . "Contact immediately — high-intent leads convert at 3x the rate when contacted within 1 hour.\n"
            . "Advisor profile: {$advisor_url}";

        Six_Odoo::create_activity(
            $lead_id,
            "High intent lead — action required",
            $hi_note,
            'Todo', 0, $advisor_uid
        );

        Six_Odoo::post_note( $lead_id,
            "Lead score reached {$score}/100 at " . current_time('mysql') . " (step {$step}/4).\n"
            . "Advisor notified."
        );

        error_log( "6ix Growth: High-intent fired for user {$user_id} score {$score}" );
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── LAYER 4: ACTION LAYER (Advisor Dashboard Data) ──────────────────
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Get priority leads for the advisor dashboard.
     * Returns Hot leads first, then Warm, then Cold.
     * Each lead includes score, AI recommendation, last event, contact info.
     */
    public static function get_priority_leads( $advisor_id = 0, $limit = 50 ) {
        global $wpdb;

        // Get all customers who haven't completed — including those with no meta at all
        $users = get_users( array(
            'role__in' => array( 'six_customer' ),
            'number'   => $limit * 3,
            'orderby'  => 'registered',
            'order'    => 'DESC',
        ) );
        // Filter out completed ones in PHP (more reliable than meta_query != )
        $users = array_filter( $users, function( $u ) {
            return ! get_user_meta( $u->ID, 'six_checkout_completed', true );
        } );

        $leads = array();
        foreach ( $users as $u ) {
            // Filter by advisor if specified — matches any assignment role
            // (General or a specific service), not just the General advisor.
            if ( $advisor_id ) {
                $assigned = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}six_assignments WHERE client_id=%d AND advisor_id=%d", $u->ID, $advisor_id
                ) );
                if ( ! $assigned ) continue;
            }

            $score    = self::calculate_score( $u->ID );
            $step     = intval( get_user_meta( $u->ID, 'six_checkout_step', true ) );
            $priority = self::classify_lead( $score );
            $last_ev  = get_user_meta( $u->ID, 'six_last_event', true );
            $abandoned= get_user_meta( $u->ID, 'six_abandoned_at_step', true );

            $co = $wpdb->get_row( $wpdb->prepare(
                "SELECT business_name, goal, challenge, industry, mktg_budget
                 FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $u->ID
            ) );

            $leads[] = array(
                'user_id'    => $u->ID,
                'name'       => $u->display_name ?: $u->user_email,
                'email'      => $u->user_email,
                'phone'      => get_user_meta( $u->ID, 'billing_phone', true ) ?: '',
                'score'      => $score,
                'priority'   => $priority,
                'step'       => $step,
                'abandoned'  => (bool) $abandoned,
                'business'   => $co->business_name ?? '',
                'industry'   => $co->industry ?? '',
                'budget'     => $co->mktg_budget ?? '',
                'goal'       => $co->goal ?? '',
                'last_event' => $last_ev,
                'device'     => get_user_meta( $u->ID, 'six_device_type', true ) ?: 'unknown',
                'utm_source' => get_user_meta( $u->ID, 'six_utm_source', true ) ?: '',
                'ai_rec'     => class_exists('Six_Odoo') ? Six_Odoo::generate_ai_recommendation( array(
                    'score'  => $score,
                    'step'   => $step,
                    'status' => $abandoned ? 'abandoned' : 'in_progress',
                    'name'   => $u->display_name,
                ) ) : 'Review this lead',
                'odoo_lead'  => intval( get_user_meta( $u->ID, 'six_odoo_lead_id', true ) ),
                'drop_risk'  => self::get_drop_risk( $u->ID ),
            );
        }

        // Sort: Hot first, then by score desc
        usort( $leads, function( $a, $b ) {
            $pord = array( 'hot' => 0, 'warm' => 1, 'cold' => 2 );
            $pa = $pord[$a['priority']] ?? 2;
            $pb = $pord[$b['priority']] ?? 2;
            if ( $pa !== $pb ) return $pa - $pb;
            return $b['score'] - $a['score'];
        } );

        return array_slice( $leads, 0, $limit );
    }

    /**
     * Get the full event timeline for one lead.
     * Used in the advisor's client profile view.
     */
    public static function get_lead_timeline( $user_id, $limit = 30 ) {
        global $wpdb;
        $table = $wpdb->prefix . 'six_growth_events';

        $events = $wpdb->get_results( $wpdb->prepare(
            "SELECT event_type, step, meta, created_at
             FROM {$table}
             WHERE user_id=%d
             ORDER BY created_at DESC
             LIMIT %d",
            $user_id, $limit
        ), ARRAY_A );

        $icons = array(
            'step_view'      => '',
            'step_complete'  => '',
            'step_abandon'   => '',
            'return_visit'   => '↩',
            'google_login'   => '',
            'email_submit'   => '',
            'service_select' => '',
            'budget_select'  => '',
            'conversion'     => '',
            'step_timing'    => '',
            'page_load'      => '',
        );

        $labels = array(
            'step_view'      => 'Viewed step',
            'step_complete'  => 'Completed step',
            'step_abandon'   => 'Abandoned at step',
            'return_visit'   => 'Returned to onboarding',
            'google_login'   => 'Signed in with Google',
            'email_submit'   => 'Entered email',
            'service_select' => 'Selected a service',
            'budget_select'  => 'Set budget',
            'conversion'     => 'Completed onboarding',
            'step_timing'    => 'Time on step',
            'page_load'      => 'Opened onboarding',
        );

        $formatted = array();
        foreach ( $events as $e ) {
            $meta   = json_decode( $e['meta'], true ) ?: array();
            $icon   = $icons[$e['event_type']] ?? '•';
            $label  = $labels[$e['event_type']] ?? $e['event_type'];
            $detail = '';
            if ( isset($meta['step']) && $meta['step'] > 0 ) $detail .= ' ' . self::step_label($meta['step']);
            if ( isset($meta['duration']) ) $detail .= ' (' . round($meta['duration']) . 's)';
            if ( isset($meta['score']) )    $detail .= ' — score: ' . $meta['score'];

            $formatted[] = array(
                'icon'   => $icon,
                'label'  => $label . $detail,
                'time'   => $e['created_at'],
                'type'   => $e['event_type'],
                'meta'   => $meta,
            );
        }
        return $formatted;
    }

    /**
     * Get conversion funnel insights for the sales/admin dashboard.
     * Returns per-step drop-off rates + top friction point.
     */
    public static function get_conversion_insights() {
        $stats   = self::funnel_stats(); // empty array if table doesn't exist
        $total_users = get_users( array( 'role' => 'six_customer', 'fields' => 'ID' ) );
        $total   = count( $total_users );
        $done    = count( get_users( array( 'role'=>'six_customer', 'meta_key'=>'six_checkout_completed', 'meta_value'=>'1', 'fields'=>'ID' ) ) );
        $overall = $total > 0 ? round( ($done / $total) * 100 ) : 0;

        // Find highest friction step
        $max_rate = 0;
        $friction_step = null;
        foreach ( $stats as $s ) {
            if ( $s['rate'] > $max_rate ) {
                $max_rate      = $s['rate'];
                $friction_step = $s;
            }
        }

        // AI insight text
        $insight = '';
        if ( $friction_step ) {
            $lbl = $friction_step['label'];
            $rt  = $friction_step['rate'];
            $avg = $friction_step['avg_time'];
            $insight = " Highest friction: \"{$lbl}\" has a {$rt}% drop-off rate."
                     . ( $avg ? " Average time on this step: {$avg}s." : '' )
                     . ( $rt > 50 ? " This step needs immediate UX attention." : " Consider simplifying this step." );
        }

        return array(
            'overall_conversion' => $overall,
            'total_leads'        => intval( $total ),
            'completed'          => $done,
            'funnel'             => array_values( $stats ),
            'top_friction'       => $friction_step,
            'ai_insight'         => $insight,
            'generated_at'       => current_time('mysql'),
        );
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── CRON CALLBACKS (Timed Abandonment Flow) ──────────────────────────
    // ═════════════════════════════════════════════════════════════════════

    /**
     * +30 min: ONE combined email+SMS reach-out — replaces what used to be
     * separate cron_abandon_sms()/cron_abandon_email() sends (kept as
     * historical reference below this function, no longer scheduled). This
     * is the onboarding journey's single automated touch before the +24h
     * resume check (cron_abandon_24h_check()) decides whether the lead needs
     * the full recovery sequence.
     */
    public static function cron_abandon_initial_message( $user_id, $step = null, $score = null ) {
        // Read off meta when the schedule did not carry them. Events queued
        // before the args changed still pass all three, so both shapes work.
        if ( $step === null )  $step  = (int) get_user_meta( $user_id, 'six_abandoned_at_step', true );
        if ( $score === null ) $score = (int) get_user_meta( $user_id, 'six_abandoned_score', true );

        error_log("6ix Abandon Initial Message: START user={$user_id} step={$step}");

        if ( get_user_meta( $user_id, 'six_checkout_completed', true ) ) {
            error_log("6ix Abandon Initial Message: skip — completed"); return;
        }
        if ( self::is_internal( $user_id ) ) {
            error_log("6ix Abandon Initial Message: skip — internal account"); return;
        }
        if ( get_user_meta( $user_id, 'six_abandon_fired_initial', true ) ) {
            error_log("6ix Abandon Initial Message: skip — already fired"); return;
        }
        if ( ! class_exists('Six_Odoo') ) { error_log("6ix Abandon Initial Message: Six_Odoo missing"); return; }

        $user = get_userdata( $user_id );
        if ( ! $user ) { error_log("6ix Abandon Initial Message: user {$user_id} not found"); return; }

        // Mark fired NOW (after all guards pass) to prevent duplicates
        update_user_meta( $user_id, 'six_abandon_fired_initial', 1 );

        // Ensure lead exists
        $lead_id = intval( get_user_meta( $user_id, 'six_odoo_lead_id', true ) );
        if ( ! $lead_id ) {
            Six_Odoo::create_or_update_contact( $user_id );
            $lead_id = Six_Odoo::sync_lead( array(
                'user_id' => $user_id, 'status' => 'abandoned', 'score' => $score, 'step' => $step
            ) );
        }

        $first_name = trim( $user->first_name ?: '' ) ?: 'there';

        // Try billing_phone first, then checkout_progress.phone as fallback
        // (object cache on new users can return empty string for billing_phone)
        $phone = get_user_meta( $user_id, 'billing_phone', true );
        if ( ! $phone ) {
            global $wpdb;
            $phone = $wpdb->get_var( $wpdb->prepare(
                "SELECT phone FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d LIMIT 1",
                $user_id
            ) );
        }
        if ( ! $phone ) {
            // Last resort: re-read directly from DB bypassing object cache
            wp_cache_delete( $user_id, 'user_meta' );
            $phone = get_user_meta( $user_id, 'billing_phone', true );
        }

        // PILOT: this is the one template currently sent through Odoo's own
        // mail server (see Six_Odoo::send_email_threaded()) instead of
        // wp_mail(), so a reply to it threads back onto the lead's chatter
        // automatically — everything else in the recovery/abandonment
        // system is unaffected while this gets validated end-to-end.
        $partner_id = Six_Odoo::get_or_create_partner_id( $user_id );

        // Editable under 6ix Portal → Automation → Emails/SMS ("System:
        // Onboarding Abandoned — 30min Reach-Out") instead of hardcoded here.
        $result = function_exists( 'six_send_system_email' ) ? six_send_system_email( 'onboarding_abandon_initial', array(
            'client_name'  => $first_name,
            'client_email' => $user->user_email,
            'client_phone' => $phone ?: 'not provided',
            'services'     => self::service_names_from_platforms( $user_id ),
            'resume_url'   => home_url( '/get-started/' ),
        ), array(
            'send_admin'          => false, // advisor already got their own copy immediately, at T0, via on_abandon()'s activity + FYI email
            'send_customer'       => true,
            'customer_email'      => $user->user_email,
            'customer_phone'      => $phone,
            'odoo_lead_id'        => $lead_id,
            'send_via_odoo'       => true, // PILOT — see comment above
            'customer_partner_id' => $partner_id,
        ) ) : array( 'customer' => array( 'sent' => false ), 'sms' => array( 'sent' => false ) );

        self::track_event( $user_id, 'abandon_initial_message', array( 'step' => $step, 'score' => $score ) );
        error_log( "6ix Growth: Initial abandon message to user {$user_id} — email:" . ( $result['customer']['sent'] ? 'sent' : 'not sent' ) . " sms:" . ( $result['sms']['sent'] ? 'sent' : 'not sent' ) . ( $phone ? '' : ' (no phone on file)' ) );
    }

    /**
     * +24 h: Has this onboarding lead genuinely progressed since it was
     * flagged abandoned? If they resumed — checkout step moved forward, or
     * they completed — leave them alone, nothing to do. If they're still
     * stuck at the same step, this is a real abandonment: escalate the Odoo
     * lead to the formal "Abandoned" pipeline stage and hand off to the
     * shared 3-touch recovery sequence in class-lead-pipeline.php — the same
     * sequence website-form/Meta leads get once THEY'RE marked abandoned
     * (immediate / +3d / +10d, {scenario_line} tailored for "onboarding").
     */
    public static function cron_abandon_24h_check( $user_id ) {
        error_log("6ix Abandon 24h Check: START user={$user_id}");

        if ( get_user_meta( $user_id, 'six_checkout_completed', true ) ) {
            error_log("6ix Abandon 24h Check: skip — completed"); return;
        }
        if ( get_user_meta( $user_id, 'six_abandon_escalated', true ) ) {
            error_log("6ix Abandon 24h Check: skip — already escalated"); return;
        }
        if ( self::is_internal( $user_id ) ) {
            error_log("6ix Abandon 24h Check: skip — internal account"); return;
        }

        $abandoned_step = intval( get_user_meta( $user_id, 'six_abandoned_at_step', true ) );
        $current_step   = intval( get_user_meta( $user_id, 'six_checkout_step', true ) );

        // They made real progress since the abandonment was recorded — leave them be.
        if ( $current_step > $abandoned_step ) {
            error_log("6ix Abandon 24h Check: user {$user_id} progressed ({$abandoned_step}→{$current_step}) — no escalation");
            return;
        }

        $user = get_userdata( $user_id );
        if ( ! $user || ! class_exists('Six_Odoo') ) return;

        update_user_meta( $user_id, 'six_abandon_escalated', 1 );

        $lead_id = intval( get_user_meta( $user_id, 'six_odoo_lead_id', true ) );
        if ( ! $lead_id ) {
            Six_Odoo::create_or_update_contact( $user_id );
            $lead_id = Six_Odoo::sync_lead( array(
                'user_id' => $user_id, 'status' => 'abandoned',
                'score'   => self::calculate_score( $user_id ), 'step' => $current_step,
            ) );
        }

        // Move to the formal Abandoned pipeline stage.
        if ( $lead_id ) {
            Six_Odoo::update_lead_stage( $lead_id, 'Abandoned' );
        }

        // Hand off to the shared 3-touch recovery sequence — touch 0 fires
        // on class-lead-pipeline.php's next 5-minute sweep tick.
        update_user_meta( $user_id, 'six_recovery_active',   1 );
        update_user_meta( $user_id, 'six_recovery_stage',    0 );
        update_user_meta( $user_id, 'six_recovery_next_at',  current_time('mysql') );

        self::track_event( $user_id, 'abandon_escalated', array( 'step' => $current_step ) );
        error_log( "6ix Growth: user {$user_id} escalated to Abandoned stage + recovery sequence started (24h check)" );
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── RETIRED CRON CALLBACKS (kept for history — nothing schedules
    // these hooks anymore; see cron_abandon_initial_message() and
    // cron_abandon_24h_check() above, which replaced this 4-step cascade
    // with a single +30min touch + a +24h escalation check) ───────────────
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @deprecated Not scheduled since the redesign — kept for reference only.
     */
    public static function cron_abandon_sms( $user_id, $step, $score ) {
        error_log("6ix Abandon SMS: retired — cron_abandon_initial_message() replaced this. Ignoring uid={$user_id}");
    }

    /**
     * @deprecated Not scheduled since the redesign — kept for reference only.
     */
    public static function cron_abandon_email( $user_id, $step, $score ) {
        error_log("6ix Abandon Email: retired — cron_abandon_initial_message() replaced this. Ignoring uid={$user_id}");
    }

    /**
     * @deprecated Not scheduled since the redesign — the advisor activity in
     * on_abandon() now fires immediately (T0) instead of waiting +30min.
     */
    public static function cron_abandon_activity( $user_id, $step, $score ) {
        error_log("6ix Abandon Activity: retired — on_abandon() creates this activity immediately now. Ignoring uid={$user_id}");
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── HELPERS ─────────────────────────────────────────────────────────
    // ═════════════════════════════════════════════════════════════════════

    private static function get_advisor_odoo_uid( $client_user_id ) {
        if ( ! class_exists('Six_Odoo') ) return 0;
        $advisor_wp_id = six_get_client_advisor_id( $client_user_id );
        if ( ! $advisor_wp_id ) return 0;
        $advisor = get_userdata( intval($advisor_wp_id) );
        if ( ! $advisor ) return 0;
        // Look up in Odoo
        $ex = Six_Odoo::execute_public( 'res.users', 'search_read',
            array( array( array('login','=',$advisor->user_email) ) ),
            array( 'fields'=>array('id'), 'limit'=>1 ) );
        return ! empty($ex[0]['id']) ? intval($ex[0]['id']) : 0;
    }

    /** Friendly, comma-joined service names for the {services} merge tag — same slug map ajax-onboarding.php uses when onboarding actually completes. Public: also used by class-lead-pipeline.php's onboarding recovery touches. */
    public static function service_names_from_platforms( $user_id ) {
        global $wpdb;
        $platforms = $wpdb->get_var( $wpdb->prepare(
            "SELECT platforms FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $user_id
        ) );
        if ( ! $platforms ) return 'not selected yet';
        $svc_nm = array(
            'google-ads'   => 'Google Ads',
            'seo'          => 'SEO',
            'social-media' => 'Social Media Marketing',
            'brand-dev'    => 'Brand Development',
            'website'      => 'Website Development',
        );
        $names = array();
        foreach ( array_filter( array_map( 'trim', explode( ',', $platforms ) ) ) as $slug ) {
            $names[] = $svc_nm[ $slug ] ?? ucwords( str_replace( '-', ' ', $slug ) );
        }
        return $names ? implode( ', ', $names ) : 'not selected yet';
    }

    // ═════════════════════════════════════════════════════════════════════
    // ─── DB SETUP ────────────────────────────────────────────────────────
    // ═════════════════════════════════════════════════════════════════════

    public static function create_events_table() {
        global $wpdb;
        $table   = $wpdb->prefix . 'six_growth_events';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id     BIGINT UNSIGNED NOT NULL,
            event_type  VARCHAR(60)     NOT NULL,
            step        TINYINT         NOT NULL DEFAULT 0,
            meta        TEXT,
            created_at  DATETIME        NOT NULL,
            KEY idx_user  (user_id),
            KEY idx_type  (event_type),
            KEY idx_step  (step),
            KEY idx_time  (created_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        update_option( 'six_growth_events_table_v1', 1 );
        return " six_growth_events table ready";
    }
}
endif; // class_exists

// ─────────────────────────────────────────────────────────────────────────────
// STALE-LEAD DETECTOR  
// Runs every 5 minutes. Finds users who were active in onboarding but haven't
// moved in 5+ minutes and haven't completed. Fires abandon for them server-side.
// This is the failsafe when JS beacon/fetch is dropped by the browser or host.
// ─────────────────────────────────────────────────────────────────────────────


// Stale-lead cron removed — JS beacon + 24h cooldown is sufficient


// Three accepted args so an event queued before the score was dropped from
// the schedule still fires correctly; the handler defaults them from meta.
add_action( 'six_abandon_initial_message', function($uid,$step=null,$score=null){ Six_Growth_Engine::cron_abandon_initial_message($uid,$step,$score); }, 10, 3 );
add_action( 'six_abandon_24h_check',       function($uid){ Six_Growth_Engine::cron_abandon_24h_check($uid); }, 10, 1 );
// Retired hooks — nothing schedules these anymore, kept registered only so
// any already-queued event from before this redesign fires into a safe
// no-op instead of an undefined-callback warning.
add_action( 'six_abandon_sms',      function($uid,$step,$score){ Six_Growth_Engine::cron_abandon_sms($uid,$step,$score); }, 10, 3 );
add_action( 'six_abandon_email',    function($uid,$step,$score){ Six_Growth_Engine::cron_abandon_email($uid,$step,$score); }, 10, 3 );
add_action( 'six_abandon_activity', function($uid,$step,$score){ Six_Growth_Engine::cron_abandon_activity($uid,$step,$score); }, 10, 3 );

// =============================================================================
// AJAX ENDPOINTS
// =============================================================================

add_action( 'wp_ajax_six_growth_priority_leads', function() {
    if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'six_nonce' ) ) { wp_send_json_error('Invalid nonce'); return; }
    $roles = (array) wp_get_current_user()->roles;
    if ( ! current_user_can('manage_options') && ! in_array('six_advisor',$roles) && ! in_array('six_sales',$roles) && ! current_user_can('edit_posts') ) { wp_send_json_error('Permission denied'); return; }
    $advisor_id = current_user_can('manage_options') ? 0 : get_current_user_id();
    wp_send_json_success( Six_Growth_Engine::get_priority_leads($advisor_id) );
} );

add_action( 'wp_ajax_six_growth_lead_timeline', function() {
    if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'six_nonce' ) ) { wp_send_json_error('Invalid nonce'); return; }
    $uid = intval( $_POST['user_id'] ?? 0 );
    if ( ! $uid ) { wp_send_json_error('Missing user_id'); return; }
    wp_send_json_success( Six_Growth_Engine::get_lead_timeline($uid) );
} );

add_action( 'wp_ajax_six_growth_funnel_stats', function() {
    if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'six_nonce' ) ) { wp_send_json_error('Invalid nonce'); return; }
    $roles2 = (array) wp_get_current_user()->roles;
    if ( ! current_user_can('manage_options') && ! in_array('six_advisor',$roles2) && ! in_array('six_sales',$roles2) && ! current_user_can('edit_posts') ) { wp_send_json_error('Permission denied'); return; }
    wp_send_json_success( Six_Growth_Engine::get_conversion_insights() );
} );

add_action( 'wp_ajax_nopriv_six_growth_track', 'six_growth_track_ajax' );
add_action( 'wp_ajax_six_growth_track',        'six_growth_track_ajax' );
function six_growth_track_ajax() {
    $uid  = intval( $_POST['user_id'] ?? 0 );
    $type = sanitize_key( $_POST['type'] ?? '' );
    $step = intval( $_POST['step'] ?? 0 );
    $meta = $_POST['meta'] ?? '';
    if ( ! $uid || ! $type ) wp_send_json_error('Missing params');
    Six_Growth_Engine::track_event( $uid, $type, $meta ? (array)json_decode(stripslashes($meta),true) : array() );
    if ( $type === 'page_load' ) Six_Growth_Engine::on_re_engage( $uid );
    update_user_meta( $uid, 'six_last_event', current_time('mysql') );
    wp_send_json_success();
}

// Route six_growth_abandon to six_track_abandoned_checkout
// (consolidated handler — see ajax-onboarding.php)
add_action( 'wp_ajax_nopriv_six_growth_abandon', function() {
    if ( function_exists('six_track_abandoned_checkout') ) six_track_abandoned_checkout();
    else wp_send_json_success();
});
add_action( 'wp_ajax_six_growth_abandon', function() {
    if ( function_exists('six_track_abandoned_checkout') ) six_track_abandoned_checkout();
    else wp_send_json_success();
});

// Keep the old function as a thin wrapper for backward compat
function six_growth_abandon_ajax() {
    // LOG EVERY HIT so we can confirm the request reaches the server
    $raw_uid   = $_POST['user_id'] ?? 'MISSING';
    $raw_email = $_POST['email']   ?? 'MISSING';
    $raw_step  = $_POST['step']    ?? 'MISSING';
    error_log( "6ix Abandon RECEIVED: user_id={$raw_uid} email={$raw_email} step={$raw_step}" );

    $uid   = intval( $_POST['user_id'] ?? 0 );
    $step  = intval( $_POST['step']    ?? 0 );
    $score = intval( $_POST['score']   ?? 0 );
    $email = sanitize_email( $_POST['email'] ?? '' );

    $session_id = sanitize_text_field( $_POST['session_id'] ?? '' );

    // Resolution chain: user_id → email → session_id
    if ( ! $uid && $email ) {
        $u = get_user_by( 'email', $email );
        if ( $u ) { $uid = $u->ID; error_log("6ix Abandon: resolved email={$email} → uid={$uid}"); }
    }
    if ( ! $uid && $session_id ) {
        global $wpdb;
        $sid_uid = $wpdb->get_var( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key='six_session_id' AND meta_value=%s LIMIT 1",
            $session_id
        ) );
        if ( $sid_uid ) { $uid = intval($sid_uid); error_log("6ix Abandon: resolved session={$session_id} → uid={$uid}"); }
    }

    if ( ! $uid ) {
        error_log("6ix Abandon: UNRESOLVED uid={$raw_uid} email={$email} session={$session_id} step={$raw_step}");
        wp_send_json_success( array( 'note' => 'no_user' ) );
        return;
    }

    Six_Growth_Engine::on_abandon( $uid, $step, $score );
    wp_send_json_success();
}

add_action( 'wp_ajax_nopriv_six_growth_device', 'six_growth_device_ajax' );
add_action( 'wp_ajax_six_growth_device',        'six_growth_device_ajax' );
function six_growth_device_ajax() {
    $uid    = intval( $_POST['user_id'] ?? 0 );
    $device = sanitize_text_field( $_POST['device'] ?? 'unknown' );
    if ( ! $uid ) wp_send_json_error('Missing user_id');
    Six_Growth_Engine::capture_device( $uid, $device );
    wp_send_json_success();
}

// =============================================================================
// ONE-TIME SETUP — /wp-admin/?six_growth_setup=1
// =============================================================================
add_action( 'admin_init', function() {
    if ( ! current_user_can('manage_options') || empty($_GET['six_growth_setup']) ) return;
    echo '<div style="font-family:monospace;padding:30px;background:#0d1117;color:#f0f4f8">';
    echo '<h2 style="color:#FF6699">6ix Growth Engine Setup</h2>';
    echo '<ul style="line-height:2">';
    echo '<li>' . Six_Growth_Engine::create_events_table() . '</li>';
    echo '</ul>';
    echo '<p style="color:#56D364">Growth Engine ready.</p>';
    echo '</div>';
    exit;
} );
