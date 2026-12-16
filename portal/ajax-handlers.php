<?php
/**
 * 6ix Portal — ajax-handlers.php (v3)
 * ONLY wp_ajax_ hooks. Zero class definitions — those live in class-missing.php.
 * Upload to: /wp-content/themes/6ixClaude/portal/ajax-handlers.php
 */
if ( ! defined( 'ABSPATH' ) ) exit;

// ─────────────────────────────────────────────────────────────────────────────
// MESSAGING
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_send_message', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $sender   = get_current_user_id();
    $receiver = intval( $_POST['receiver_id'] ?? 0 );
    $message  = sanitize_textarea_field( $_POST['message'] ?? '' );
    if ( ! $receiver || ! $message ) wp_send_json_error( 'Invalid data' );
    $id   = Six_Messaging::send( $sender, $receiver, $message );
    $user = get_userdata( $sender );
    wp_send_json_success( array( 'id' => $id, 'sender_name' => $user->display_name, 'message' => $message, 'time' => date( 'g:i A' ) ) );
} );

add_action( 'wp_ajax_six_get_messages', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $user_id  = get_current_user_id();
    $other_id = intval( $_POST['other_user'] ?? 0 );
    if ( ! $other_id ) wp_send_json_error();
    wp_send_json_success( Six_Messaging::get_conversation( $user_id, $other_id ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// NOTIFICATIONS
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_mark_notif_read', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    Six_Notifications::mark_read( intval( $_POST['notif_id'] ?? 0 ), get_current_user_id() );
    wp_send_json_success();
} );

add_action( 'wp_ajax_six_mark_all_notifications_read', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    Six_Notifications::mark_all_read( get_current_user_id() );
    wp_send_json_success();
} );

// Live toast polling — returns the current user's notifications newer than
// since_id (newest first, capped) plus the unread count. The dashboard polls
// this every ~30s while its tab is visible and pops new ones as toasts.
add_action( 'wp_ajax_six_poll_notifications', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $uid = get_current_user_id();
    if ( ! $uid ) wp_send_json_error( 'Not logged in' );
    global $wpdb;
    $t     = $wpdb->prefix . 'six_notifications';
    $since = intval( $_POST['since_id'] ?? 0 );
    $rows  = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, type, title, message, is_read, created_at FROM {$t} WHERE user_id=%d AND id > %d ORDER BY id DESC LIMIT 8",
        $uid, $since ), ARRAY_A );
    $unread = intval( $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$t} WHERE user_id=%d AND is_read=0", $uid ) ) );
    wp_send_json_success( array( 'items' => $rows ?: array(), 'unread' => $unread ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// PROFILE SAVE
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_save_profile', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $user_id = get_current_user_id();
    global $wpdb;

    // ── Update WP user name ───────────────────────────────────────────────
    $user_data = array( 'ID' => $user_id );
    if ( ! empty( $_POST['first_name'] ) ) $user_data['first_name'] = sanitize_text_field( $_POST['first_name'] );
    if ( ! empty( $_POST['last_name'] ) )  $user_data['last_name']  = sanitize_text_field( $_POST['last_name'] );
    if ( count( $user_data ) > 1 ) {
        $user_data['display_name'] = trim( ( $user_data['first_name'] ?? '' ) . ' ' . ( $user_data['last_name'] ?? '' ) );
        wp_update_user( $user_data );
    }
    if ( isset( $_POST['phone'] ) ) {
        update_user_meta( $user_id, 'billing_phone', sanitize_text_field( $_POST['phone'] ) );
    }

    // ── Update six_checkout_progress with all business + marketing fields ─
    // This is the single source of truth used by AI insights, competitor
    // intelligence, and the scoring engine.
    $table  = $wpdb->prefix . 'six_checkout_progress';
    $fields = array(
        'business_name'   => sanitize_text_field( $_POST['business_name']   ?? '' ),
        'website'         => esc_url_raw(          $_POST['website']         ?? '' ),
        'industry'        => sanitize_text_field( $_POST['industry']        ?? '' ),
        'location'        => sanitize_text_field( $_POST['location']        ?? '' ),
        'employees'       => sanitize_text_field( $_POST['employees']       ?? '' ),
        'monthly_revenue' => sanitize_text_field( $_POST['monthly_revenue'] ?? '' ),
        'goal'            => sanitize_text_field( $_POST['goal']            ?? '' ),
        'challenge'       => sanitize_text_field( $_POST['challenge']       ?? '' ),
        'mktg_budget'     => sanitize_text_field( $_POST['mktg_budget']     ?? '' ),
        'competitors'     => sanitize_text_field( $_POST['competitors']     ?? '' ),
        'updated_at'      => current_time('mysql'),
    );

    $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id=%d", $user_id ) );

    if ( $existing ) {
        $result = $wpdb->update( $table, $fields, array( 'user_id' => $user_id ) );
    } else {
        // Create a new row if checkout was never started (e.g. admin-created user)
        $fields['user_id']    = $user_id;
        $fields['created_at'] = current_time('mysql');
        $result = $wpdb->insert( $table, $fields );
    }

    // If DB error (often missing column), run migration and retry
    if ( $result === false && $wpdb->last_error ) {
        // Force migration to add missing columns
        if ( function_exists('six_onboarding_db_upgrade') ) {
            delete_option('six_onboarding_db_v4'); // reset so it re-runs
            six_onboarding_db_upgrade();
        }
        // Retry — remove any fields that still don't exist
        $live_cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
        $safe_fields = array_intersect_key( $fields, array_flip( $live_cols ) );
        if ( $existing ) {
            $wpdb->update( $table, $safe_fields, array( 'user_id' => $user_id ) );
        } else {
            $wpdb->insert( $table, $safe_fields );
        }
    }

    // Sync updated contact to Odoo if connected
    if ( class_exists('Six_Odoo') ) {
        Six_Odoo::create_or_update_contact( $user_id );
    }

    wp_send_json_success( array( 'message' => 'Profile saved.' ) );
} );

// NOTE: six_save_checkout_step is handled by six_ajax_save_checkout_step()
// in ajax-onboarding.php. A second registration here used to run on the same
// hook and write conflicting step values — removed.

// ─────────────────────────────────────────────────────────────────────────────
// DATA SOURCES — customer connects analytics/ad accounts so live numbers can
// replace the post-onboarding projection. Stores the (non-secret) account
// identifier and notifies the advisor to complete the access grant.
// ─────────────────────────────────────────────────────────────────────────────
function six_data_source_meta_map() {
    return array(
        'ga4'   => array( 'meta' => 'six_ga4_property_id',     'label' => 'Google Analytics 4' ),
        'gads'  => array( 'meta' => 'six_gads_customer_id',    'label' => 'Google Ads' ),
        'meta'  => array( 'meta' => 'six_meta_ad_account_id',  'label' => 'Meta Ads' ),
        'gbp'   => array( 'meta' => 'six_gbp_location_id',     'label' => 'GMB' ),
        'gsc'   => array( 'meta' => 'six_gsc_site',            'label' => 'Google Search Console' ),
        // Which BrightLocal location is this client's. Without it there is
        // no way to pull their local rank grid, which is the only part of a
        // Google Business Profile that BrightLocal can actually report.
        'bl'    => array( 'meta' => 'six_bl_location_id',      'label' => 'BrightLocal location' ),
    );
}

add_action( 'wp_ajax_six_save_data_source', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $user_id = get_current_user_id();
    if ( ! $user_id ) wp_send_json_error( 'Not logged in.' );

    $map    = six_data_source_meta_map();
    $source = sanitize_key( $_POST['source'] ?? '' );
    if ( ! isset( $map[ $source ] ) ) wp_send_json_error( 'Unknown data source.' );

    $value = sanitize_text_field( $_POST['value'] ?? '' );
    if ( $value === '' ) wp_send_json_error( 'Please enter your account ID.' );

    update_user_meta( $user_id, $map[ $source ]['meta'], $value );
    update_user_meta( $user_id, 'six_ds_' . $source . '_at', current_time('mysql') );

    // Notify the assigned advisor to complete the access grant.
    $advisor_id = six_get_client_advisor_id( $user_id );
    if ( $advisor_id && class_exists('Six_Notifications') ) {
        $u = get_userdata( $user_id );
        Six_Notifications::create( array(
            'user_id'    => $advisor_id,
            'type'       => 'data_source_connected',
            'title'      => 'Client connected a data source',
            'message'    => ( $u->display_name ?: $u->user_email ) . ' provided their ' . $map[$source]['label'] . ' ID (' . $value . '). Complete the access grant to pull live data.',
            'action_url' => admin_url('admin.php?page=six-clients'),
        ) );
    }

    // Compute new completeness for the UI.
    $connected = 0;
    foreach ( $map as $s ) { if ( get_user_meta( $user_id, $s['meta'], true ) ) $connected++; }

    wp_send_json_success( array(
        'message'    => 'Connected. Your advisor will finish linking it.',
        'connected'  => $connected,
        'total'      => count( $map ),
        'source'     => $source,
    ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// SERVICES
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_request_service', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    global $wpdb;
    $client_id = get_current_user_id();
    $service   = sanitize_text_field( $_POST['service'] ?? '' );
    if ( ! $service ) wp_send_json_error( 'Invalid service' );
    $names = array(
        'google-ads' => 'Google Ads', 'seo' => 'SEO',
        'social-media' => 'Social Media Marketing', 'brand-dev' => 'Brand Development',
    );
    $existing = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND service_slug=%s", $client_id, $service
    ) );
    if ( $existing ) wp_send_json_error( 'Already requested' );
    $wpdb->insert( $wpdb->prefix . 'six_client_services', array(
        'client_id' => $client_id, 'service_slug' => $service,
        'service_name' => $names[ $service ] ?? ucwords( str_replace( '-', ' ', $service ) ),
        'status' => 'pending', 'budget' => 0,
    ) );
    $client      = get_userdata( $client_id );
    $service_nm  = $names[ $service ] ?? ucwords( str_replace( '-', ' ', $service ) );

    // Prefer that service's dedicated advisor (if one is assigned), else the
    // client's General advisor.
    $role_map   = array( 'google-ads' => 'google-ads', 'seo' => 'seo', 'social-media' => 'smm' );
    $advisor_id = six_get_client_advisor_id( $client_id, $role_map[ $service ] ?? '' );
    if ( $advisor_id ) {
        Six_Notifications::create( array(
            'user_id' => $advisor_id, 'type' => 'service_request',
            'title' => 'New Service Request',
            'message' => $client->display_name . ' requested ' . $service_nm,
        ) );
    }

    if ( function_exists( 'six_send_system_email' ) && $client ) {
        six_send_system_email( 'service_added', array(
            'client_name'  => $client->display_name,
            'client_email' => $client->user_email,
            'service_name' => $service_nm,
            'submitted_at' => current_time( 'F j, Y g:i a' ),
        ), array(
            'customer_email' => $client->user_email,
            'dashboard_url'  => home_url( '/advisor-portal/?tab=clients&client=' . $client_id ),
            'odoo_lead_id'   => intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) ),
        ) );
    }

    wp_send_json_success( array( 'status' => 'pending' ) );
} );

// ── Advisor: add service to client ──────────────────────────────────────────
add_action('wp_ajax_six_adv_add_client_service','six_adv_add_client_service');
function six_adv_add_client_service(){
    check_ajax_referer('six_nonce','nonce');
    $is_allowed = (class_exists('Six_Roles') && Six_Roles::is_advisor())
                  || current_user_can('manage_options')
                  || current_user_can('six_advisor');
    if(!$is_allowed) wp_send_json_error('Permission denied');
    global $wpdb;
    $client_id = intval($_POST['client_id']  ?? 0);
    $slug      = sanitize_text_field($_POST['service_slug'] ?? '');
    $budget    = floatval($_POST['budget'] ?? 0);
    if(!$client_id || !$slug) wp_send_json_error('Missing required fields');
    $names = array(
        'google-ads'     => 'Google Ads',
        'seo'            => 'SEO',
        'google-business'=> 'GMB',
        'website'        => 'Website Development',
    );
    // Check if already exists (any status)
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND service_slug=%s",
        $client_id, $slug
    ));
    if($existing){
        // Update budget and set active rather than duplicating
        $wpdb->update(
            "{$wpdb->prefix}six_client_services",
            array('status'=>'active','budget'=>$budget,'advisor_id'=>get_current_user_id()),
            array('id'=>$existing)
        );
        wp_send_json_success(array('message'=>'Service activated','updated'=>true));
    }
    $wpdb->insert("{$wpdb->prefix}six_client_services", array(
        'client_id'    => $client_id,
        'service_slug' => $slug,
        'service_name' => $names[$slug] ?? ucwords(str_replace('-',' ',$slug)),
        'status'       => 'active',
        'budget'       => $budget,
        'advisor_id'   => get_current_user_id(),
    ));
    wp_send_json_success(array('message'=>'Service added','id'=>$wpdb->insert_id));
}


// ── Approve service request ──────────────────────────────────────────────
add_action('wp_ajax_six_approve_service','six_approve_service');
function six_approve_service(){
    // Verify nonce — send descriptive error if it fails
    $nonce_ok = isset($_POST['nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'six_nonce');
    if ( ! $nonce_ok ) {
        wp_send_json_error('Nonce verification failed — please refresh the page and try again');
        return;
    }
    // Allow advisors, admins, and users with six_advisor role
    $uid = get_current_user_id();
    $is_allowed = $uid && (
        ( class_exists('Six_Roles') && Six_Roles::is_advisor() )
        || current_user_can('manage_options')
        || current_user_can('six_advisor')
        || in_array('six_advisor', (array)(wp_get_current_user()->roles ?? []))
        || in_array('administrator', (array)(wp_get_current_user()->roles ?? []))
    );
    if ( ! $is_allowed ) {
        wp_send_json_error('Permission denied — user #'.$uid.' is not an advisor. Role: '.implode(',', wp_get_current_user()->roles ?? []));
        return;
    }
    global $wpdb;
    $svc_id   = intval($_POST['service_id'] ?? $_POST['id'] ?? 0);
    $client_id= intval($_POST['client_id']  ?? 0);
    if(!$svc_id) wp_send_json_error('No service ID');
    $svc = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_client_services WHERE id=%d", $svc_id));
    if(!$svc) wp_send_json_error('Service not found');
    if ( ! $client_id ) $client_id = intval( $svc->client_id ?? 0 ); // authoritative fallback — the row always knows its own client
    // Write ONLY columns that exist. The v7 migration adds advisor_id +
    // updated_at to this table for exactly this handler; approved_by/approved_at
    // were never created, so writing them made the whole update fail and the
    // status never changed ("Approve" appeared to do nothing). Guard each
    // optional column by what the live table actually has.
    $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}six_client_services", 0 );
    $data = array( 'status' => 'active' );
    if ( in_array( 'advisor_id', $cols, true ) ) $data['advisor_id'] = get_current_user_id();
    if ( in_array( 'updated_at', $cols, true ) ) $data['updated_at'] = current_time( 'mysql' );
    if ( in_array( 'approved_by', $cols, true ) ) $data['approved_by'] = get_current_user_id();
    if ( in_array( 'approved_at', $cols, true ) ) $data['approved_at'] = current_time( 'mysql' );
    $updated = $wpdb->update( "{$wpdb->prefix}six_client_services", $data, array( 'id' => $svc_id ) );
    if ( $updated === false ) {
        wp_send_json_error('Database error: '.$wpdb->last_error);
        return;
    }
    // Move Odoo lead to Customer stage
    if ($client_id && class_exists('Six_Odoo')) {
        $lead_id = intval(get_user_meta($client_id,'six_odoo_lead_id',true));
        if ($lead_id) Six_Odoo::update_lead_stage($lead_id,'Customer');
    }

    if ( $client_id && function_exists( 'six_send_system_email' ) ) {
        $client = get_userdata( $client_id );
        $activator = wp_get_current_user();
        if ( $client ) {
            six_send_system_email( 'service_activated', array(
                'client_name'  => $client->display_name,
                'client_email' => $client->user_email,
                'service_name' => $svc->service_name,
                'budget'       => number_format( floatval( $svc->budget ), 0 ),
                'activated_by' => $activator ? $activator->display_name : '',
                'activated_at' => current_time( 'F j, Y g:i a' ),
            ), array(
                'customer_email' => $client->user_email,
                'dashboard_url'  => home_url( '/advisor-portal/?tab=clients&client=' . $client_id ),
                'odoo_lead_id'   => intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) ),
            ) );
        }
    }

    wp_send_json_success(array('message'=>'Service approved.','service_name'=>$svc->service_name));
}

// ── Log a call (advisor dashboard "Log Call" button) ────────────────────────
// The manual half of the communication-history request: there's no
// telephony integration to auto-detect calls, so an advisor/sales rep
// records what happened and it's posted straight to the client's Odoo
// chatter via Six_Odoo::log_communication() — the same unified log every
// email and portal message already goes through.
add_action( 'wp_ajax_six_log_call', 'six_log_call' );
function six_log_call() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $is_allowed = ( class_exists( 'Six_Roles' ) && ( Six_Roles::is_advisor() || Six_Roles::is_sales() ) ) || current_user_can( 'manage_options' );
    if ( ! $is_allowed ) wp_send_json_error( 'Permission denied' );

    $client_id = intval( $_POST['client_id'] ?? 0 );
    if ( ! $client_id ) wp_send_json_error( 'Missing client' );
    $client = get_userdata( $client_id );
    if ( ! $client ) wp_send_json_error( 'Client not found' );

    $direction = sanitize_text_field( wp_unslash( $_POST['direction'] ?? 'Made' ) );
    if ( ! in_array( $direction, array( 'Made', 'Received', 'Missed' ), true ) ) $direction = 'Made';
    $outcome = sanitize_text_field( wp_unslash( $_POST['outcome'] ?? '' ) );
    $notes   = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );

    $lead_id = intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) );
    if ( ! $lead_id ) wp_send_json_error( 'This client has no Odoo lead yet — nothing to log the call against.' );

    $logger = wp_get_current_user();
    $detail = 'Logged by: ' . ( $logger ? $logger->display_name : 'unknown' );
    if ( $notes !== '' ) $detail .= "\nNotes: " . $notes;

    if ( class_exists( 'Six_Odoo' ) ) {
        Six_Odoo::log_communication( $lead_id, 'Call', $direction, $outcome ?: $direction, $detail );
    }

    wp_send_json_success( array( 'message' => 'Call logged.' ) );
}

// ─────────────────────────────────────────────────────────────────────────────
// BUDGET CHANGE REQUESTS
// ─────────────────────────────────────────────────────────────────────────────

// Customer submits budget change request
add_action( 'wp_ajax_six_request_budget_change', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    global $wpdb;
    $client_id  = get_current_user_id();
    $service_id = intval( $_POST['service_id'] ?? 0 );
    $new_budget = floatval( $_POST['new_budget'] ?? 0 );
    if ( ! $service_id || $new_budget <= 0 ) wp_send_json_error( 'Invalid data' );

    $service = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_client_services WHERE id=%d AND client_id=%d", $service_id, $client_id
    ) );
    if ( ! $service ) wp_send_json_error( 'Service not found' );

    // Store pending request as user meta
    update_user_meta( $client_id, 'six_budget_req_' . $service_id, array(
        'requested_budget' => $new_budget,
        'requested_at'     => current_time( 'mysql' ),
        'status'           => 'pending',
    ) );

    // Notify advisor
    $advisor_id = six_get_client_advisor_id( $client_id );
    if ( $advisor_id ) {
        $client  = get_userdata( $client_id );
        $advisor = get_userdata( $advisor_id );
        Six_Notifications::create( array(
            'user_id'    => $advisor_id,
            'type'       => 'budget_change',
            'title'      => 'Budget Change Request',
            'message'    => $client->display_name . ' is requesting a budget change for ' . $service->service_name . ' to $' . number_format( $new_budget, 0 ) . '/mo.',
            'action_url' => home_url( '/advisor-portal/?tab=approvals' ),
        ) );
        // Email
        $subject = '[6ix Developers] Budget Change Request from ' . $client->display_name;
        $body    = '<p>Hi ' . esc_html( $advisor->first_name ) . ',</p>'
                 . '<p><strong>' . esc_html( $client->display_name ) . '</strong> submitted a budget change request:</p>'
                 . '<ul><li><strong>Service:</strong> ' . esc_html( $service->service_name ) . '</li>'
                 . '<li><strong>Current:</strong> $' . number_format( floatval( $service->budget ), 0 ) . '/mo</li>'
                 . '<li><strong>Requested:</strong> $' . number_format( $new_budget, 0 ) . '/mo</li></ul>'
                 . '<p><a href="' . home_url( '/advisor-portal/?tab=approvals' ) . '">Review in Portal →</a></p>';
        wp_mail( $advisor->user_email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
    }

    if ( function_exists( 'six_send_system_email' ) ) {
        $client = $client ?? get_userdata( $client_id );
        six_send_system_email( 'budget_change', array(
            'client_name'      => $client->display_name,
            'client_email'     => $client->user_email,
            'service_name'     => $service->service_name,
            'current_budget'   => number_format( floatval( $service->budget ), 0 ),
            'requested_budget' => number_format( $new_budget, 0 ),
            'submitted_at'     => current_time( 'F j, Y g:i a' ),
        ), array(
            'send_customer' => false, // customer copy of this template is sent on approval instead, once the change is actually live
            'dashboard_url' => home_url( '/advisor-portal/?tab=approvals' ),
        ) );
    }

    wp_send_json_success( array( 'message' => 'Budget change request sent to your advisor for approval.' ) );
} );

// Advisor approves budget change
add_action( 'wp_ajax_six_approve_budget_change', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $client_id    = intval( $_POST['client_id']  ?? 0 );
    $service_id   = intval( $_POST['service_id'] ?? 0 );
    $final_budget = floatval( $_POST['budget']   ?? 0 );
    if ( ! $client_id || ! $service_id || $final_budget <= 0 ) wp_send_json_error( 'Invalid data' );
    $wpdb->update( $wpdb->prefix . 'six_client_services', array( 'budget' => $final_budget ),
        array( 'id' => $service_id, 'client_id' => $client_id ) );
    delete_user_meta( $client_id, 'six_budget_req_' . $service_id );
    $service = $wpdb->get_row( $wpdb->prepare( "SELECT service_name FROM {$wpdb->prefix}six_client_services WHERE id=%d", $service_id ) );
    Six_Notifications::create( array(
        'user_id' => $client_id, 'type' => 'budget_approved',
        'title'   => 'Budget Updated',
        'message' => ( $service->service_name ?? 'Service' ) . ' budget set to $' . number_format( $final_budget, 0 ) . '/mo.',
    ) );
    // Log to Odoo
    if ( class_exists('Six_Odoo') ) {
        $lead_id = intval( get_user_meta($client_id, 'six_odoo_lead_id', true) );
        if ( $lead_id ) {
            $client_user = get_userdata($client_id);
            $client_name = $client_user ? $client_user->display_name : "Client #{$client_id}";
            $svc_name    = $service->service_name ?? "Service #{$service_id}";
            $advisor_uid = Six_Odoo::get_advisor_odoo_uid_public($client_id);
            Six_Odoo::create_activity(
                $lead_id,
                'Customer update request',
                "Budget change approved\n"
                . "Client: {$client_name}\n"
                . "Service: {$svc_name}\n"
                . "New budget: $" . number_format($final_budget,0) . "/mo\n"
                . "Approved at: " . current_time('mysql'),
                'Todo', 0, $advisor_uid
            );
            Six_Odoo::post_note($lead_id,
                "Budget updated: {$svc_name} to $" . number_format($final_budget,0) . "/mo\n"
                . "Approved at: " . current_time('mysql')
            );
        }
    }

    if ( function_exists( 'six_send_system_email' ) ) {
        $client_user = $client_user ?? get_userdata( $client_id );
        if ( $client_user ) {
            six_send_system_email( 'budget_change', array(
                'client_name' => $client_user->display_name,
                'service_name'=> $service->service_name ?? 'Service',
                'new_budget'  => number_format( $final_budget, 0 ),
            ), array(
                'send_admin'     => false, // admin already got the request-time copy above
                'customer_email' => $client_user->user_email,
                'dashboard_url'  => home_url( '/advisor-portal/?tab=clients&client=' . $client_id ),
                'odoo_lead_id'   => intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) ),
            ) );
        }
    }

    wp_send_json_success( array( 'budget' => $final_budget ) );
} );

// Advisor declines budget change
add_action( 'wp_ajax_six_decline_budget_change', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    $client_id  = intval( $_POST['client_id']  ?? 0 );
    $service_id = intval( $_POST['service_id'] ?? 0 );
    delete_user_meta( $client_id, 'six_budget_req_' . $service_id );
    Six_Notifications::create( array(
        'user_id' => $client_id, 'type' => 'budget_declined',
        'title'   => 'Budget Request Declined',
        'message' => 'Your budget change request was reviewed. Contact your advisor to discuss.',
    ) );
    wp_send_json_success();
} );

// ─────────────────────────────────────────────────────────────────────────────
// METRICS — with edit + delete
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_add_metric', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $label     = sanitize_text_field( $_POST['label']     ?? '' );
    // Accept both param spellings — the dashboard JS sends service_slug /
    // *_value, older callers send service / previous|current|target. A mismatch
    // here previously saved metrics with an empty service_slug and empty values,
    // so they never matched the customer's service page.
    $service   = sanitize_text_field( $_POST['service_slug'] ?? $_POST['service'] ?? '' );
    $metric_id = intval( $_POST['metric_id']              ?? 0 );
    if ( ! $client_id || ! $label ) wp_send_json_error( 'Missing fields' );

    $data = array(
        'previous_value' => sanitize_text_field( $_POST['previous_value'] ?? $_POST['previous'] ?? '' ),
        'current_value'  => sanitize_text_field( $_POST['current_value']  ?? $_POST['current']  ?? '' ),
        'target_value'   => sanitize_text_field( $_POST['target_value']   ?? $_POST['target']   ?? '' ),
        'unit'           => sanitize_text_field( $_POST['unit']     ?? '' ),
        'updated_at'     => current_time( 'mysql' ),
    );

    /* What the figure was before this save, so reaching the target can be
       told apart from already being past it. Read before the write, or the
       comparison is the new value against itself. */
    $prev_row = $metric_id
        ? $wpdb->get_row( $wpdb->prepare(
            "SELECT current_value, service_slug, label FROM {$wpdb->prefix}six_metrics WHERE id=%d AND client_id=%d",
            $metric_id, $client_id ), ARRAY_A )
        : $wpdb->get_row( $wpdb->prepare(
            "SELECT current_value, service_slug, label FROM {$wpdb->prefix}six_metrics WHERE client_id=%d AND service_slug=%s AND label=%s",
            $client_id, $service, $label ), ARRAY_A );
    $was = $prev_row['current_value'] ?? null;

    $announce = function () use ( $client_id, $service, $label, $was, $data, $prev_row ) {
        if ( ! class_exists( 'Six_Dash_Metrics' ) ) return;
        Six_Dash_Metrics::announce_target_if_reached(
            $client_id,
            $prev_row['service_slug'] ?? $service,
            $prev_row['label'] ?? $label,
            $was, $data['current_value'], $data['target_value']
        );
    };

    // Edit existing metric
    if ( $metric_id ) {
        $wpdb->update( $wpdb->prefix . 'six_metrics', $data, array( 'id' => $metric_id, 'client_id' => $client_id ) );
        $announce();
        wp_send_json_success( array( 'id' => $metric_id, 'updated' => true ) );
    }

    // Insert new (upsert by label+service)
    $existing = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}six_metrics WHERE client_id=%d AND service_slug=%s AND label=%s",
        $client_id, $service, $label
    ) );
    if ( $existing ) {
        $wpdb->update( $wpdb->prefix . 'six_metrics', $data, array( 'id' => $existing ) );
        $announce();
        wp_send_json_success( array( 'id' => $existing, 'updated' => true ) );
    }
    $data['client_id'] = $client_id; $data['service_slug'] = $service; $data['label'] = $label;
    $wpdb->insert( $wpdb->prefix . 'six_metrics', $data );
    $announce();
    wp_send_json_success( array( 'id' => $wpdb->insert_id, 'updated' => false ) );
} );

// Service-activation wizard — read saved setup (config + connected account IDs
// + existing metrics) so the advisor can review/edit before activating.
add_action( 'wp_ajax_six_get_service_setup', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $slug      = sanitize_key( $_POST['service_slug'] ?? '' );
    if ( ! $client_id || ! $slug ) wp_send_json_error( 'Missing client or service.' );
    global $wpdb;
    $config = get_user_meta( $client_id, 'six_svc_config_' . $slug, true );
    if ( ! is_array( $config ) ) $config = array();
    // Pull any already-connected data-source account IDs as sensible defaults.
    $map = function_exists( 'six_data_source_meta_map' ) ? six_data_source_meta_map() : array();
    foreach ( $map as $src => $m ) {
        $v = get_user_meta( $client_id, $m['meta'], true );
        if ( $v !== '' && $v !== false ) $config += array( $m['meta'] => $v );
    }
    $metrics = $wpdb->get_results( $wpdb->prepare(
        "SELECT id,label,unit,previous_value AS previous,current_value AS current,target_value AS target
         FROM {$wpdb->prefix}six_metrics WHERE client_id=%d AND service_slug=%s ORDER BY id", $client_id, $slug ), ARRAY_A );

    // Everything the client already told us at onboarding, so the wizard can
    // prefill instead of asking again. Being asked for your own target
    // keywords and competitors a second time, by the agency you just gave
    // them to, reads as nobody having looked at your answers.
    $row = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $client_id ) );
    $answered = array();
    if ( $row ) {
        $from_profile = array(
            'website_url'     => $row->website        ?? '',
            'target_keywords' => $row->seo_keywords   ?? '',
            'target_cities'   => $row->seo_locations  ?? '',
            'competitors'     => $row->competitors    ?? '',
            'target_locations'=> $row->ads_locations  ?? ( $row->seo_locations ?? '' ),
            'objective'       => $row->goal           ?? '',
            'primary_category'=> $row->gbp_category   ?? '',
            'service_areas'   => $row->seo_locations  ?? '',
            'domain'          => $row->website        ?? '',
        );
        foreach ( $from_profile as $k => $v ) {
            $v = trim( (string) $v );
            if ( $v !== '' ) $answered[ $k ] = $v;
        }
    }
    // The saved config wins over the profile: an advisor who has already
    // corrected a value must not see it reverted on the next open.
    foreach ( $answered as $k => $v ) {
        if ( ! isset( $config[ $k ] ) || $config[ $k ] === '' ) $config[ $k ] = $v;
    }

    // The metrics this service's customer cards are actually built from, with
    // the figure the advisor has already confirmed for each. Without this the
    // wizard asked for free-text metric rows that landed in six_metrics and
    // were never read by the dashboard, so an advisor could fill the step in
    // completely and the customer would still see industry benchmarks.
    $catalog = array(); $kpis = array();
    if ( class_exists( 'Six_Dash_Metrics' ) ) {
        foreach ( Six_Dash_Metrics::editable_metrics( array( $slug ), false ) as $key => $m ) {
            // Which way the metric improves, so the wizard can say "lower is
            // better" beside the ones where a smaller number is the goal.
            $m['lower_better'] = Six_Dash_Metrics::lower_is_better( $key );
            $catalog[] = $m;
        }
        $ktbl = $wpdb->prefix . 'six_client_kpis';
        if ( ! function_exists( 'six_table_exists' ) || six_table_exists( $ktbl ) ) {
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT kpi_key, kpi_value, kpi_prev FROM {$ktbl} WHERE client_id=%d", $client_id ) ) as $r ) {
                $kpis[ $r->kpi_key ] = array( 'current' => $r->kpi_value, 'previous' => $r->kpi_prev, 'target' => '' );
            }
        }
        // The target is not in the KPI table; it lives on the service's detail
        // row. Load it so re-opening the wizard shows the target already set
        // rather than an empty box that silently wipes it on save.
        $mtbl_c = $wpdb->prefix . 'six_metrics';
        if ( ! function_exists( 'six_table_exists' ) || six_table_exists( $mtbl_c ) ) {
            $by_label = array();
            foreach ( $catalog as $cm ) $by_label[ strtolower( trim( $cm['label'] ) ) ] = $cm['key'];
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT label, target_value FROM {$mtbl_c} WHERE client_id=%d AND service_slug=%s", $client_id, $slug ) ) as $r ) {
                $k = $by_label[ strtolower( trim( $r->label ) ) ] ?? '';
                if ( $k && $r->target_value !== '' ) {
                    if ( ! isset( $kpis[ $k ] ) ) $kpis[ $k ] = array( 'current' => '', 'previous' => '' );
                    $kpis[ $k ]['target'] = $r->target_value;
                }
            }
        }
    }

    // The service's monthly budget, so the advisor can correct what the client
    // guessed at signup at the moment they activate it.
    $svc_row = $wpdb->get_row( $wpdb->prepare(
        "SELECT id, budget, status FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND service_slug=%s",
        $client_id, $slug ) );

    wp_send_json_success( array(
        'config'   => (object) $config,
        'metrics'  => $metrics ?: array(),
        'catalog'  => $catalog,
        'kpis'     => (object) $kpis,
        'budget'   => $svc_row ? (float) $svc_row->budget : 0,
        // Which keys came from the client's own answers, so the UI can label
        // them as already known rather than presenting them as fresh questions.
        'answered' => array_keys( $answered ),
    ) );
} );

// Service-activation wizard — save advisor-entered service info + metrics, and
// optionally activate the service. Account-ID fields are mirrored into the
// canonical data-source meta keys so live data connects automatically.
add_action( 'wp_ajax_six_save_service_setup', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    global $wpdb;
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $svc_id    = intval( $_POST['service_id'] ?? 0 );
    $slug      = sanitize_key( $_POST['service_slug'] ?? '' );
    $activate  = ! empty( $_POST['activate'] );
    if ( ! $client_id || ! $slug ) wp_send_json_error( 'Missing client or service.' );

    // Config (arbitrary advisor-entered fields).
    $config_raw = json_decode( wp_unslash( $_POST['config'] ?? '{}' ), true );
    if ( ! is_array( $config_raw ) ) $config_raw = array();
    $config = array();
    foreach ( $config_raw as $k => $v ) { $config[ sanitize_key( $k ) ] = sanitize_textarea_field( (string) $v ); }
    update_user_meta( $client_id, 'six_svc_config_' . $slug, $config );

    // Mirror connected account IDs into the canonical data-source meta keys.
    $map = function_exists( 'six_data_source_meta_map' ) ? six_data_source_meta_map() : array();
    foreach ( $map as $src => $m ) {
        if ( ! empty( $config[ $m['meta'] ] ) ) {
            update_user_meta( $client_id, $m['meta'], $config[ $m['meta'] ] );
            update_user_meta( $client_id, 'six_ds_' . $src . '_at', current_time( 'mysql' ) );
        }
    }

    // The figures the customer's stat cards are built from. These go to
    // six_client_kpis, which is what Six_Dash_Metrics::cards() actually reads
    // — six_metrics below feeds the service's detail table and nothing else.
    // Filling in the wizard used to write only the latter, so every number an
    // advisor entered stopped at the advisor's own screen.
    $kpi_failed = array();
    $kpi_saved  = 0;
    // Labels the catalog rows own. The sweep at the end of this handler
    // deletes detail rows the advisor removed, and it must not reach these —
    // they are managed by the loop below, which has its own delete.
    $kpi_labels = array();
    $kpis = json_decode( wp_unslash( $_POST['kpis'] ?? '{}' ), true );
    if ( is_array( $kpis ) && $kpis ) {
        $ktbl = $wpdb->prefix . 'six_client_kpis';
        if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $ktbl ) ) {
            $kpi_failed['_table'] = 'The KPI table is missing — open any WordPress admin page once to build it.';
        } else {
            $mtbl_k = $wpdb->prefix . 'six_metrics';
            foreach ( $kpis as $key => $vals ) {
                $key = sanitize_key( $key );
                if ( ! six_kpi_key_allowed( $key ) ) continue;
                $value  = sanitize_text_field( $vals['current'] ?? '' );
                $prev   = sanitize_text_field( $vals['previous'] ?? '' );
                $target = sanitize_text_field( $vals['target'] ?? '' );
                $label  = function_exists( 'six_kpi_label' ) ? six_kpi_label( $key ) : $key;
                $kpi_labels[] = $label;

                // An advisor clearing every box means "stop showing this",
                // and it used to mean nothing at all: the loop skipped the row
                // and the old figure stayed on the customer's dashboard with
                // no way to remove it.
                if ( $value === '' && $prev === '' && $target === '' ) {
                    $wpdb->delete( $ktbl, array( 'client_id' => $client_id, 'kpi_key' => $key ) );
                    $wpdb->delete( $mtbl_k, array( 'client_id' => $client_id, 'label' => $label ) );
                    continue;
                }

                $written = $wpdb->replace( $ktbl, array(
                    'client_id'  => $client_id,
                    'kpi_key'    => $key,
                    'kpi_value'  => $value,
                    'kpi_prev'   => $prev,
                    'updated_at' => current_time( 'mysql' ),
                ) );
                if ( $written === false ) {
                    $kpi_failed[ $key ] = $wpdb->last_error ?: 'the database refused the write';
                    error_log( '6ix KPI: wizard could not save ' . $key . ' for client ' . $client_id . ' — ' . $wpdb->last_error );
                } else {
                    $kpi_saved++;
                }

                // The KPI table has no target column — the target lives on the
                // service's detail row. Without this the wizard could collect a
                // target and silently drop it, which is how a card ends up
                // reading "No target set" however often somebody set one.
                if ( ! function_exists( 'six_table_exists' ) || six_table_exists( $mtbl_k ) ) {
                    $m_row = array(
                        'client_id'      => $client_id,
                        'service_slug'   => $slug,
                        'label'          => $label,
                        'previous_value' => $prev,
                        'current_value'  => $value,
                        'target_value'   => $target,
                        'unit'           => class_exists( 'Six_Dash_Metrics' ) ? Six_Dash_Metrics::unit_for( $key ) : '',
                        'updated_at'     => current_time( 'mysql' ),
                    );
                    $m_id = $wpdb->get_var( $wpdb->prepare(
                        "SELECT id FROM {$mtbl_k} WHERE client_id=%d AND service_slug=%s AND label=%s",
                        $client_id, $slug, $label
                    ) );
                    if ( $m_id ) $wpdb->update( $mtbl_k, $m_row, array( 'id' => (int) $m_id ) );
                    else         $wpdb->insert( $mtbl_k, $m_row );
                }
            }
        }
    }

    // Metrics (upsert by label within this service).
    $metrics = json_decode( wp_unslash( $_POST['metrics'] ?? '[]' ), true );
    if ( ! is_array( $metrics ) ) $metrics = array();
    $saved = 0;
    $kept  = array();
    foreach ( $metrics as $mm ) {
        $label = sanitize_text_field( $mm['label'] ?? '' );
        if ( $label === '' ) continue;
        $row = array(
            'previous_value' => sanitize_text_field( $mm['previous'] ?? '' ),
            'current_value'  => sanitize_text_field( $mm['current']  ?? '' ),
            'target_value'   => sanitize_text_field( $mm['target']   ?? '' ),
            'unit'           => sanitize_text_field( $mm['unit']     ?? '' ),
            'updated_at'     => current_time( 'mysql' ),
        );
        $ex_row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, current_value FROM {$wpdb->prefix}six_metrics WHERE client_id=%d AND service_slug=%s AND label=%s",
            $client_id, $slug, $label ), ARRAY_A );
        $ex  = $ex_row['id'] ?? 0;
        $was = $ex_row['current_value'] ?? null;
        if ( $ex ) {
            $wpdb->update( "{$wpdb->prefix}six_metrics", $row, array( 'id' => $ex ) );
        } else {
            $row['client_id'] = $client_id; $row['service_slug'] = $slug; $row['label'] = $label;
            $wpdb->insert( "{$wpdb->prefix}six_metrics", $row );
        }
        // The other half of the same rule as six_add_metric: a target the
        // advisor set, reached for the first time, tells the client.
        if ( class_exists( 'Six_Dash_Metrics' ) ) {
            Six_Dash_Metrics::announce_target_if_reached(
                $client_id, $slug, $label, $was, $row['current_value'], $row['target_value'] );
        }
        $kept[] = $label;
        $saved++;
    }

    /* Rows the advisor took off the list.
     *
     * This handler only ever upserted. The × beside a metric row removed it
     * from the page and the row was then simply absent from the payload —
     * which the handler read as "nothing to say about it" and left exactly
     * where it was. The advisor watched it disappear, saved, and found it
     * still on the customer's dashboard.
     *
     * So: anything under this service that was neither submitted nor owned by
     * the catalog loop above has been removed on purpose, and goes.
     */
    $removed = 0;
    $mt = $wpdb->prefix . 'six_metrics';
    if ( ! function_exists( 'six_table_exists' ) || six_table_exists( $mt ) ) {
        $keep = array_values( array_unique( array_filter( array_merge( $kept, $kpi_labels ) ) ) );
        $wpdb->suppress_errors( true );
        if ( $keep ) {
            $ph  = implode( ',', array_fill( 0, count( $keep ), '%s' ) );
            $sql = $wpdb->prepare(
                "DELETE FROM {$mt} WHERE client_id=%d AND service_slug=%s AND label NOT IN ($ph)",
                array_merge( array( $client_id, $slug ), $keep )
            );
        } else {
            $sql = $wpdb->prepare(
                "DELETE FROM {$mt} WHERE client_id=%d AND service_slug=%s", $client_id, $slug );
        }
        $gone = $wpdb->query( $sql );
        $err  = $wpdb->last_error;
        $wpdb->suppress_errors( false );
        if ( $gone === false ) {
            error_log( '6ix setup: could not remove deleted metrics for client ' . $client_id . ' — ' . $err );
            $kpi_failed['_removed'] = 'Rows you removed could not be deleted: ' . ( $err ?: 'the database refused it' );
        } else {
            $removed = (int) $gone;
        }
    }

    // Activate the service if requested.
    $activated = false;
    $budget_changed = null;
    if ( $activate && $svc_id ) {
        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}six_client_services", 0 );
        $d = array( 'status' => 'active' );
        if ( in_array( 'advisor_id', $cols, true ) ) $d['advisor_id'] = get_current_user_id();
        if ( in_array( 'updated_at', $cols, true ) ) $d['updated_at'] = current_time( 'mysql' );
        // The budget the ADVISOR sets, which is the one that counts. What the
        // client picked at signup was a guess made before anyone had looked at
        // their site; the advisor quotes the real figure when they activate.
        if ( isset( $_POST['budget'] ) && $_POST['budget'] !== '' ) {
            $new_budget = round( max( 0, floatval( $_POST['budget'] ) ), 2 );
            $before = $wpdb->get_row( $wpdb->prepare(
                "SELECT budget, service_name FROM {$wpdb->prefix}six_client_services WHERE id=%d", $svc_id ) );
            $old_budget = $before ? (float) $before->budget : 0.0;
            if ( abs( $new_budget - $old_budget ) > 0.004 ) {
                $d['budget'] = $new_budget;
                $budget_changed = array(
                    'from' => $old_budget,
                    'to'   => $new_budget,
                    'name' => $before->service_name ?? $slug,
                );
            }
        }
        if ( $wpdb->update( "{$wpdb->prefix}six_client_services", $d, array( 'id' => $svc_id ) ) !== false ) {
            $activated = true;
            if ( class_exists( 'Six_Odoo' ) ) {
                $lead = intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) );
                if ( $lead ) {
                    Six_Odoo::update_lead_stage( $lead, 'Customer' );
                    if ( $budget_changed ) {
                        Six_Odoo::post_note( $lead, sprintf(
                            'Advisor set the %s budget to $%s/mo on activation (the client had selected $%s/mo).',
                            $budget_changed['name'], number_format( $budget_changed['to'], 2 ), number_format( $budget_changed['from'], 2 ) ) );
                    }
                }
            }
            // A price change the client did not make is one they have to be
            // told about — in writing, not only on a dashboard they may not
            // open.
            if ( $budget_changed && function_exists( 'six_send_system_email' ) ) {
                $cu = get_userdata( $client_id );
                if ( $cu ) {
                    six_send_system_email( 'budget_change', array(
                        'client_name'  => trim( $cu->first_name . ' ' . $cu->last_name ) ?: $cu->display_name,
                        'service_name' => $budget_changed['name'],
                        'old_budget'   => number_format( $budget_changed['from'], 0 ),
                        'new_budget'   => number_format( $budget_changed['to'], 0 ),
                        'changed_by'   => wp_get_current_user()->display_name ?: 'your advisor',
                    ), array(
                        'customer_email' => $cu->user_email,
                        'dashboard_url'  => home_url( '/advisor-portal/?tab=clients&client=' . $client_id ),
                        'odoo_lead_id'   => intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) ),
                    ) );
                }
            }
        }
    }

    // Two things that have to happen the moment a service goes live, and
    // which were previously left to somebody remembering.
    $baseline = null;
    $questionnaire_url = '';
    if ( $activated ) {

        // 1. The baseline snapshot. Every later "are we where we said we'd
        //    be" comparison measures against the first snapshot on record, so
        //    it has to be taken now — on the day the work starts — not
        //    whenever a scheduled capture happens to run next.
        if ( class_exists( 'Six_Performance' ) ) {
            $snap = Six_Performance::capture( $client_id, 'service_activated' );
            if ( $snap ) {
                $baseline = array(
                    'captured_at' => $snap['captured_at'],
                    'metrics'     => count( $snap['metrics']['values'] ?? array() ),
                );
            }
        }

        // 2. The strategy questionnaire. SEO cannot be built without it, and
        //    the client has no way of knowing it is their turn unless we say
        //    so. Issuing it emails them the link and returns it here too, so
        //    the advisor can resend it if the email goes astray.
        if ( $slug === 'seo' && function_exists( 'six_issue_strategy_questionnaire' ) ) {
            six_issue_strategy_questionnaire( $client_id );
            if ( function_exists( 'six_questionnaire_link' ) ) {
                $questionnaire_url = (string) six_questionnaire_link( $client_id );
            }
        }
    }

    wp_send_json_success( array(
        'metrics_saved'     => $saved,
        'metrics_removed'   => $removed,
        'kpis_saved'        => $kpi_saved,
        // Named rather than swallowed: a figure that did not reach the table
        // the customer's cards read must not be reported as saved.
        'kpis_failed'       => $kpi_failed,
        'activated'         => $activated,
        'budget_changed'    => $budget_changed,
        'baseline'          => $baseline,
        'questionnaire_url' => $questionnaire_url,
    ) );
} );

/**
 * Current metrics for a service, read from the client's connected sources.
 *
 * This is deliberately a *measurement*, not a suggestion. Whatever the
 * advisor accepts here becomes the client's starting figure and the baseline
 * every future report compares against, so a plausible-looking invented
 * number would quietly corrupt months of reporting. Each row therefore says
 * where it came from, and a metric nothing can measure is returned with an
 * empty value for the advisor to fill in by hand rather than guessed at.
 */
/**
 * Read every figure the connected accounts can give for one service.
 *
 * Extracted from the Pull Metrics handler so two callers share one path:
 * the advisor pressing Pull Metrics, which writes the figures straight into
 * the metric rows, and the older review flow, which shows them first. A
 * second copy of this would drift, and the half that drifted would be the
 * one nobody was looking at.
 *
 * Returns rows, the sources it reached, and whether anything answered —
 * never a bare false, so a caller cannot read a failure as an empty result.
 *
 * @return array{rows:array[],sources:string[],has_live:bool,error:string}
 */
function six_gather_live_metrics( $client_id, $slug ) {
    $client_id = (int) $client_id;
    $slug      = sanitize_key( $slug );
    if ( ! $client_id || ! $slug ) {
        return array( 'rows' => array(), 'sources' => array(), 'has_live' => false,
                      'error' => 'Missing client or service.' );
    }
    @set_time_limit( 90 );

    $rows    = array();
    $sources = array();
    $live    = false;   // did any connected account actually answer?

    // ── GA4 first, for every service ──────────────────────────────────────
    // This is the client's own analytics, so it is measurement rather than
    // estimate, and it is the same truth whatever they are paying us for.
    // It runs before the SEO block on purpose: where GA4 can report organic
    // sessions, that figure replaces the Ahrefs estimate below rather than
    // sitting next to it, because the two are different claims and the client
    // can check one of them.
    $ga4_organic = null;
    if ( class_exists( 'Six_Analytics' ) ) {
        $prop = get_user_meta( $client_id, 'six_ga4_property_id', true ) ?: get_option( 'six_ga4_property_id', '' );
        if ( $prop ) {
            $now  = Six_Analytics::ga4_summary( $prop, 30 );
            if ( empty( $now['error'] ) ) {
                $live      = true;
                $sources[] = 'Google Analytics 4 — last 30 days, property ' . $now['property_id'];

                // The period before this one, so the advisor gets a previous
                // column that is real rather than a blank to fill in.
                //
                // 61, not 60. GA4 reads "30daysAgo..today" as 31 days, so
                // asking for 60 and subtracting leaves a 30-day prior period
                // against a 31-day current one — an unequal comparison, and
                // unequal in the direction that makes every client look like
                // they grew. 61daysAgo..today is 62 days; minus the same 31
                // gives 31 days, like for like.
                $prev   = Six_Analytics::ga4_summary( $prop, 61 );
                $p_tot  = ( empty( $prev['error'] ) && isset( $prev['totals'] ) ) ? $prev['totals'] : null;
                $p_sess = $p_tot ? max( 0, intval( $p_tot['sessions'] ) - intval( $now['totals']['sessions'] ) ) : '';

                $rows[] = array(
                    'key' => 'total_visitors', 'label' => 'Total Visitors',
                    'unit' => 'sessions per month, all sources',
                    'previous' => (string) $p_sess,
                    'current'  => (string) intval( $now['totals']['sessions'] ),
                    'target' => '', 'source' => 'GA4 — measured',
                );

                // Organic only, by GA4's own channel grouping.
                $organic = 0; $has_organic = false;
                foreach ( (array) ( $now['by_channel'] ?? array() ) as $ch ) {
                    if ( stripos( (string) $ch['channel'], 'organic search' ) !== false ) {
                        $organic += intval( $ch['sessions'] ); $has_organic = true;
                    }
                }
                if ( $has_organic ) {
                    $p_org = '';
                    if ( ! empty( $prev['by_channel'] ) ) {
                        $po = 0;
                        foreach ( $prev['by_channel'] as $ch ) {
                            if ( stripos( (string) $ch['channel'], 'organic search' ) !== false ) $po += intval( $ch['sessions'] );
                        }
                        $p_org = (string) max( 0, $po - $organic );
                    }
                    $ga4_organic = $organic;
                    $rows[] = array(
                        'key' => 'organic_visitors', 'label' => 'Organic Visitors',
                        'unit' => 'visitors per month',
                        'previous' => $p_org, 'current' => (string) $organic,
                        'target' => '', 'source' => 'GA4 — measured, organic search channel',
                    );
                }
            } else {
                $sources[] = 'GA4 unavailable: ' . $now['error'];
            }
        }
    }

    // ── Search Console: the client's own ranking, not a third party's ─────
    if ( class_exists( 'Six_Analytics' ) && in_array( $slug, array( 'seo', 'website' ), true ) ) {
        $site = get_user_meta( $client_id, 'six_gsc_site', true );
        if ( $site ) {
            $g = Six_Analytics::gsc_summary( $site, 28 );
            if ( empty( $g['error'] ) ) {
                $live      = true;
                $sources[] = 'Search Console — ' . $g['period'];
                if ( ! empty( $g['totals']['avg_position'] ) ) {
                    $rows[] = array(
                        'key' => 'seo_avg_position', 'label' => 'Avg Position',
                        'unit' => 'average rank across tracked keywords',
                        'previous' => '', 'current' => (string) $g['totals']['avg_position'],
                        'target' => '', 'source' => 'Search Console — measured',
                    );
                }
            } else {
                $sources[] = 'Search Console unavailable: ' . $g['error'];
            }
        }
    }

    // ── SEO: Ahrefs for organic reality, Search Console where linked ──────
    if ( $slug === 'seo' ) {
        $seo    = function_exists( 'six_seo_provider' ) ? six_seo_provider() : '';
        $domain = class_exists( 'Six_AI_Strategist' ) ? Six_AI_Strategist::client_domain( $client_id ) : '';
        $loc    = class_exists( 'Six_AI_Strategist' ) ? Six_AI_Strategist::target_location( $client_id ) : '';

        if ( $seo && $domain && method_exists( $seo, 'site_metrics' ) ) {
            $m = $seo::site_metrics( $domain, $loc );
            if ( empty( $m['error'] ) ) {
                $live      = true;
                $sources[] = ( $seo === 'Six_Ahrefs' ? 'Ahrefs' : 'DataForSEO' ) . ' (' . $domain . ')';
                // Only when GA4 could not say. Ahrefs estimates visits from the
                // keywords it happens to track, which is a different claim from
                // the client's own sessions and one they can check against their
                // analytics — so a measured figure always wins.
                if ( $ga4_organic === null ) {
                    $rows[] = array( 'key' => 'organic_visitors', 'label' => 'Organic Visitors',
                                     'unit' => 'visitors per month', 'previous' => '',
                                     'current' => (string) $m['organic_traffic'], 'target' => '',
                                     'source' => 'Ahrefs ESTIMATE — not their analytics. Connect GA4 for the measured figure.' );
                }
                $rows[] = array( 'key' => 'keywords_page1', 'label' => 'Keywords on Page 1', 'previous' => '', 'current' => (string) $m['keywords_top3'],
                                 'target' => '', 'source' => 'Ahrefs — top 3' );
                $rows[] = array( 'key' => 'keywords_tracked', 'label' => 'Keywords Tracked', 'previous' => '', 'current' => (string) $m['organic_keywords'],
                                 'target' => '', 'source' => 'Ahrefs — total ranked' );
            } else {
                $sources[] = 'Ahrefs unavailable: ' . $m['error'];
            }
        } elseif ( ! $seo ) {
            $sources[] = 'No SEO data provider configured — add the Ahrefs API token in 6ix Portal → Integrations.';
        } elseif ( ! $domain ) {
            $sources[] = 'No website saved for this client, so organic figures cannot be measured.';
        }
    }

    // ── Google Ads: the account's own last-30-day numbers ─────────────────
    if ( $slug === 'google-ads' && class_exists( 'Six_Google_Ads' ) ) {
        $m = Six_Google_Ads::get_campaign_metrics_for_client( $client_id, 'LAST_30_DAYS' );
        if ( is_array( $m ) && $m ) {
            $live      = true;
            $sources[] = 'Google Ads (last 30 days)';
            if ( isset( $m['clicks'] ) )      $rows[] = array( 'key' => 'paid_clicks', 'label' => 'Ad Clicks',      'previous' => '', 'current' => (string) intval( $m['clicks'] ),      'target' => '', 'source' => 'Google Ads' );
            if ( isset( $m['impressions'] ) ) $rows[] = array( 'key' => 'ads_impressions', 'label' => 'Impressions',    'previous' => '', 'current' => (string) intval( $m['impressions'] ), 'target' => '', 'source' => 'Google Ads' );
            if ( isset( $m['conversions'] ) ) $rows[] = array( 'key' => 'ads_leads', 'label' => 'Leads from Ads', 'previous' => '', 'current' => (string) intval( $m['conversions'] ), 'target' => '', 'source' => 'Google Ads' );
            if ( isset( $m['cpc'] ) )         $rows[] = array( 'key' => 'ads_cpc', 'label' => 'Avg Cost / Click','previous' => '', 'current' => (string) round( (float) $m['cpc'], 2 ), 'target' => '', 'source' => 'Google Ads' );
        } else {
            $sources[] = 'Google Ads is not returning data for this client yet.';
        }
    }

    /* ── Google Business Profile: what BrightLocal can actually report ────
     *
     * This service had no branch at all, so "Read current figures" on a GMB
     * setup returned nothing and said nothing — which reads as broken.
     *
     * The honest division matters here. BrightLocal tracks where the profile
     * ranks across a geographic grid, and it tracks reviews. It does not
     * report map views, calls from Maps or direction requests: those come
     * from the Google Business Profile itself, and we do not hold an
     * authenticated connection to it. So this returns what we can measure
     * and names what we cannot, rather than leaving an advisor to guess
     * whether the silence means zero or means broken.
     *
     * summary.avg_rank is quoted, never recomputed. A grid's `rank: 0` means
     * "did not appear", so averaging the raw values scores the invisible
     * points as the best ones — BrightLocal has already accounted for that.
     */
    if ( $slug === 'google-business' ) {
        $bl_loc = trim( (string) get_user_meta( $client_id, 'six_bl_location_id', true ) );

        if ( ! class_exists( 'Six_BrightLocal' ) || ! Six_BrightLocal::configured() ) {
            $sources[] = 'BrightLocal is not configured — add the API key under 6ix Portal → Integrations.';
        } elseif ( ! $bl_loc ) {
            $sources[] = 'No BrightLocal location is linked to this client, so their local rankings cannot be read. '
                       . 'Add it under Data Sources.';
        } else {
            /* Reviews and rating, live. This is the half BrightLocal's REST
               API does report, and the panel showed none of it. */
            $rm = Six_BrightLocal::rm_report_for_location( $bl_loc );
            if ( ! empty( $rm['error'] ) ) {
                $sources[] = 'BrightLocal reviews unavailable: ' . $rm['error'];
            } elseif ( empty( $rm['report_id'] ) ) {
                $sources[] = 'No BrightLocal Reputation Manager report exists for this location, '
                           . 'so the review count and rating cannot be read. Create one in BrightLocal.';
            } else {
                $full = Six_BrightLocal::rm_report( (int) $rm['report_id'] );
                if ( ! empty( $full['error'] ) ) {
                    $sources[] = 'BrightLocal reviews unavailable: ' . $full['error'];
                } else {
                    /* reviews_count IS NOT THE PROFILE'S LIFETIME TOTAL.
                     *
                     * It is what BrightLocal has collected since that report
                     * was created, and nothing in the payload says so. A
                     * firm with roughly 300 reviews on Google showed 15 here
                     * — the 15 published since monitoring began — and the
                     * advisor reasonably read that as the panel reading the
                     * wrong account. It was not: the profile, address, phone
                     * and CID all matched. The number was right and the
                     * label was wrong, which is worse, because a figure
                     * nobody can tell apart from a real one is the thing
                     * this portal is not allowed to print.
                     *
                     * So both rows name the window, and a line underneath
                     * says where the lifetime figure actually comes from.
                     */
                    $since = $full['created_at'] ?? ( $rm['created_at'] ?? '' );
                    $seen  = $full['last_update'] ?? ( $rm['last_update'] ?? '' );
                    $from  = $since ? gmdate( 'j M Y', strtotime( $since ) ) : '';
                    $when  = $seen ? ' — read ' . gmdate( 'j M Y', strtotime( $seen ) ) : '';
                    $window = $from ? ' since ' . $from : ' since monitoring began';
                    $rating = $full['rating'] ?? null;
                    $count  = $full['reviews_count'] ?? null;

                    if ( is_numeric( $count ) ) {
                        $live      = true;
                        $sources[] = 'BrightLocal Reputation Manager' . $when
                                   . '. Its review figures count what it has collected' . $window
                                   . ', NOT the lifetime total on the Google profile — a firm with 300 '
                                   . 'reviews shows the handful published since the report was set up. '
                                   . 'The lifetime count and the profile rating are on the Business '
                                   . 'Profile itself; enter those by hand.';
                        $rows[] = array(
                            'key' => 'gmb_new_reviews', 'label' => 'New Reviews',
                            'unit' => 'reviews collected' . $window . ', not the profile total',
                            'previous' => '', 'current' => (string) (int) $count,
                            'target' => '',
                            'source' => 'BrightLocal Reputation Manager — reviews found' . $window
                                      . '. This is review velocity, not the profile\'s lifetime count.',
                        );
                    }
                    if ( is_numeric( $rating ) && is_numeric( $count ) && (int) $count > 0 ) {
                        $live   = true;
                        $rows[] = array(
                            'key' => 'gmb_new_review_rating', 'label' => 'Rating on New Reviews',
                            'unit' => 'stars across the ' . (int) $count . ' reviews collected' . $window,
                            'previous' => '', 'current' => (string) round( (float) $rating, 1 ),
                            'target' => '',
                            'source' => 'BrightLocal Reputation Manager — the average of those '
                                      . (int) $count . ' reviews, not the profile\'s displayed rating.',
                        );
                    }
                }
            }

            /* The rank grid. BrightLocal's REST API does not expose the per-
               keyword run that carries summary.avg_rank — see the path notes
               in class-brightlocal.php — so what the portal holds is what a
               Claude session recorded through record_entity_metrics. Read
               that, and where there is none, say which route is missing
               rather than leaving the panel blank. */
            $report = Six_BrightLocal::lsg_report_for_location( $bl_loc );
            $kw_ct  = ( ! empty( $report['keywords'] ) && is_array( $report['keywords'] ) )
                ? count( $report['keywords'] ) : 0;
            if ( ! empty( $report['error'] ) ) {
                $sources[] = 'BrightLocal rank grid unavailable: ' . $report['error'];
            } elseif ( empty( $report['report_id'] ) ) {
                $sources[] = 'No BrightLocal Local Search Grid report exists for this location, '
                           . 'so there is nothing to read their map rankings from. Create one in BrightLocal.';
            } else {
                $sources[] = 'BrightLocal grid report ' . (int) $report['report_id']
                           . ( $kw_ct ? ', ' . $kw_ct . ' keyword' . ( $kw_ct === 1 ? '' : 's' ) : '' )
                           . ( ! empty( $report['grid_size'] ) ? ', ' . $report['grid_size'] . ' grid' : '' ) . '.';
            }

            $grid = class_exists( 'Six_Tracking' )
                ? Six_Tracking::latest_entities( $client_id, 'keyword', 'google-business', 25 )
                : array();
            $ranked = array_values( array_filter( $grid, function ( $g ) { return $g['position'] !== null; } ) );
            if ( $ranked ) {
                $live  = true;
                $avg   = array_sum( array_column( $ranked, 'position' ) ) / count( $ranked );
                $taken = $ranked[0]['date'] ? ' — recorded ' . gmdate( 'j M Y', strtotime( $ranked[0]['date'] ) ) : '';
                $rows[] = array(
                    'key' => 'gmb_avg_rank', 'label' => 'Average Map Rank',
                    'unit' => 'across ' . count( $ranked ) . ' tracked phrase' . ( count( $ranked ) === 1 ? '' : 's' ),
                    'previous' => '', 'current' => (string) round( $avg, 1 ),
                    'target' => '',
                    'source' => 'Rank grid recorded in the portal' . $taken
                              . ' — BrightLocal\'s own average per phrase, not recomputed from the points.',
                );
            } elseif ( ! empty( $report['report_id'] ) ) {
                $sources[] = 'No grid readings are stored for this client yet. A Claude session reads the grid '
                           . 'from BrightLocal and writes it in with record_entity_metrics; the REST API does not '
                           . 'serve the per-keyword run.';
            }
        }

        // Said once, whatever happened above: these three are on the client's
        // own profile and nothing we hold can read them.
        $sources[] = 'Map views, calls from Maps and direction requests come from the GMB itself, '
                   . 'which BrightLocal does not report — enter those by hand from the client\'s profile insights.';
    }

    // ── Anything with a site: the page itself, measured directly ──────────
    if ( in_array( $slug, array( 'seo', 'website' ), true ) && class_exists( 'Six_Ahrefs' ) ) {
        $url = (string) get_user_meta( $client_id, 'six_site_url', true );
        if ( ! $url ) {
            global $wpdb;
            $url = (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT website FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $client_id ) );
        }
        if ( $url ) {
            $p = Six_Ahrefs::onpage( $url );
            if ( empty( $p['error'] ) ) {
                $live      = true;
                $sources[] = 'Live page check of ' . $p['url'];
                // These carry keys so the advisor's saved figure reaches
                // six_client_kpis and can hold a target. Without a key the
                // wizard has nothing to write against, which is why On-page
                // Issues showed "Target: –" however often anybody set one.
                $rows[] = array( 'key' => 'page_load_ms', 'label' => 'Page Load (ms)', 'unit' => 'milliseconds to first render', 'previous' => '', 'current' => (string) $p['load_time_ms'], 'target' => '', 'source' => 'Measured now', 'lower_better' => true );
                $rows[] = array( 'key' => 'onpage_issues', 'label' => 'On-page Issues', 'unit' => 'issues outstanding', 'previous' => '', 'current' => (string) count( $p['issues'] ), 'target' => '', 'source' => 'Measured now', 'lower_better' => true );
            }
        }
    }

    if ( ! $rows ) {
        return array( 'rows' => array(), 'sources' => $sources, 'has_live' => false,
            'error' => $sources
                ? implode( ' ', $sources )
                : 'Nothing is connected yet for this service, so there are no real figures to read. '
                  . 'Connect GA4 or the service account under Data Sources, or enter the metrics by hand.' );
    }

    // De-duplicate on key, keeping the first — which, because GA4 and Search
    // Console run first, means a measured figure is never overwritten by an
    // estimate further down.
    $seen = array(); $unique = array();
    foreach ( $rows as $r ) {
        $k = $r['key'] ?? '';
        if ( $k && isset( $seen[ $k ] ) ) continue;
        if ( $k ) $seen[ $k ] = true;
        $unique[] = $r;
    }

    // Every row says what window it covers.
    //
    // "3,390" on its own is not a checkable figure, and the advisor entering
    // it is the person who most needs to know whether it is a month, 28 days
    // or a reading taken just now. Each source has its own window — Search
    // Console lags two days and reports 28; GA4 reports 30; a live page check
    // is a single moment — and the panel was showing all of them in a column
    // headed "current".
    $window = function ( $days, $lag = 0 ) {
        $end   = strtotime( "-{$lag} days" );
        $start = strtotime( '-' . ( $days + $lag ) . ' days' );
        return array(
            'start' => gmdate( 'Y-m-d', $start ),
            'end'   => gmdate( 'Y-m-d', $end ),
            'label' => gmdate( 'j M', $start ) . ' – ' . gmdate( 'j M', $end ),
            'days'  => $days,
        );
    };
    $at_a_moment = array(
        'start' => gmdate( 'Y-m-d' ), 'end' => gmdate( 'Y-m-d' ),
        'label' => 'as at ' . gmdate( 'j M' ), 'days' => 0,
    );
    foreach ( $unique as $i => $r ) {
        $src = strtolower( (string) ( $r['source'] ?? '' ) );
        if ( strpos( $src, 'search console' ) !== false )      $w = $window( 28, 2 );
        elseif ( strpos( $src, 'ga4' ) !== false )             $w = $window( 30 );
        elseif ( strpos( $src, 'google ads' ) !== false )      $w = $window( 30 );
        elseif ( strpos( $src, 'meta' ) !== false )            $w = $window( 30 );
        else                                                   $w = $at_a_moment;   // Ahrefs, live page check
        $unique[ $i ]['period']       = $w['label'];
        $unique[ $i ]['period_start'] = $w['start'];
        $unique[ $i ]['period_end']   = $w['end'];
        // The previous column is the equal-length window immediately before.
        $unique[ $i ]['previous_period'] = $w['days']
            ? gmdate( 'j M', strtotime( '-' . ( $w['days'] * 2 + 2 ) . ' days' ) ) . ' – ' . gmdate( 'j M', strtotime( '-' . ( $w['days'] + 2 ) . ' days' ) )
            : '';
        if ( ! isset( $unique[ $i ]['lower_better'] ) && class_exists( 'Six_Dash_Metrics' ) ) {
            $unique[ $i ]['lower_better'] = Six_Dash_Metrics::lower_is_better( $r['key'] ?? $r['label'] ?? '' );
        }
    }

    return array( 'rows' => $unique, 'sources' => $sources, 'has_live' => $live, 'error' => '' );
}

add_action( 'wp_ajax_six_suggest_metrics', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    $got = six_gather_live_metrics( intval( $_POST['client_id'] ?? 0 ),
                                    sanitize_key( $_POST['service_slug'] ?? '' ) );
    if ( $got['error'] ) wp_send_json_error( $got['error'] );
    wp_send_json_success( array(
        'metrics'  => $got['rows'],
        'sources'  => $got['sources'],
        'has_live' => $got['has_live'],
        'note'     => 'These are current measured values, read from the connected accounts listed above. '
                    . 'Targets are left blank on purpose — set them from the strategy, not from a guess.',
    ) );
} );

/**
 * Pull Metrics, as the advisor asked for it.
 *
 * His words: "I have to pull data each time and then set the before value to
 * the one that I added before as now, now will be now and target will stay
 * the same. It is a manual work."
 *
 * So this does that rotation itself, for every metric an integration can
 * measure, in one press:
 *
 *   before  <-  whatever "now" said before this pull
 *   now     <-  the figure just read
 *   target  <-  untouched. It comes from the strategy, never from a pull.
 *
 * A metric the catalogue has no source for is left completely alone. Nothing
 * refreshes it, and overwriting a hand-entered figure with a blank because a
 * pull had nothing to say about it is the kind of silent loss this codebase
 * has shipped before.
 *
 * Rows that did not exist yet are created, which is the other half of the
 * ask: "if there is any new metric it will create a new box for it."
 */
add_action( 'wp_ajax_six_pull_service_metrics', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    global $wpdb;

    $client_id = intval( $_POST['client_id'] ?? 0 );
    $slug      = sanitize_key( $_POST['service_slug'] ?? '' );
    if ( ! $client_id || ! $slug ) wp_send_json_error( 'Missing client or service.' );

    $got = six_gather_live_metrics( $client_id, $slug );
    if ( $got['error'] && ! $got['rows'] ) wp_send_json_error( $got['error'] );

    $tbl = $wpdb->prefix . 'six_metrics';
    $has_cols = class_exists( 'Six_Dash_Metrics' );
    if ( $has_cols ) Six_Dash_Metrics::ensure_metric_columns();

    $updated = array(); $created = array(); $failed = array();

    // Suppressed: an unsuppressed print_error writes HTML into the response
    // body and corrupts the JSON this panel reads.
    $wpdb->suppress_errors( true );

    foreach ( $got['rows'] as $r ) {
        $label = sanitize_text_field( (string) ( $r['label'] ?? '' ) );
        $now   = sanitize_text_field( (string) ( $r['current'] ?? '' ) );
        if ( $label === '' || $now === '' ) continue;

        $key    = (string) ( $r['key'] ?? '' );
        $source = $has_cols ? Six_Dash_Metrics::source_for( $key ?: $label ) : '';

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, current_value FROM {$tbl} WHERE client_id=%d AND service_slug=%s AND label=%s",
            $client_id, $slug, $label ), ARRAY_A );

        $data = array(
            // THE ROTATION. The old "now" becomes "before", which is the hand
            // work this endpoint exists to remove. A pull that reads the same
            // figure twice would otherwise set before and now to the same
            // number and report no change where there was none to report.
            'previous_value' => $row ? (string) $row['current_value'] : sanitize_text_field( (string) ( $r['previous'] ?? '' ) ),
            'current_value'  => $now,
            'unit'           => sanitize_text_field( (string) ( $r['unit'] ?? '' ) ),
            'updated_at'     => current_time( 'mysql' ),
        );
        if ( $has_cols ) $data['source'] = $source;

        if ( $row ) {
            $was = (string) $row['current_value'];
            $ok  = $wpdb->update( $tbl, $data, array( 'id' => (int) $row['id'] ) );
            if ( $ok === false ) { $failed[ $label ] = $wpdb->last_error ?: 'update failed'; continue; }
            $updated[] = $label;
            if ( class_exists( 'Six_Dash_Metrics' ) ) {
                $tgt = (string) $wpdb->get_var( $wpdb->prepare(
                    "SELECT target_value FROM {$tbl} WHERE id=%d", (int) $row['id'] ) );
                Six_Dash_Metrics::announce_target_if_reached( $client_id, $slug, $label, $was, $now, $tgt );
            }
        } else {
            $data['client_id']    = $client_id;
            $data['service_slug'] = $slug;
            $data['label']        = $label;
            $data['target_value'] = '';
            // A metric nobody has seen before arrives UNPUBLISHED. The advisor
            // decides what the customer sees; a pull that silently put six new
            // figures on a customer's dashboard would be the portal deciding.
            if ( $has_cols ) $data['published'] = 0;
            $ok = $wpdb->insert( $tbl, $data );
            if ( $ok === false ) { $failed[ $label ] = $wpdb->last_error ?: 'insert failed'; continue; }
            $created[] = $label;
        }
    }
    $wpdb->suppress_errors( false );

    if ( $failed ) {
        error_log( '6ix Metrics: pull failed for ' . count( $failed ) . ' row(s), client '
                   . $client_id . ': ' . implode( '; ', $failed ) );
    }

    // Reported, never swallowed. A write that failed while the panel said
    // "updated" is the mistake this codebase keeps making.
    wp_send_json_success( array(
        'updated'  => $updated,
        'created'  => $created,
        'failed'   => $failed,
        'sources'  => $got['sources'],
        'message'  => sprintf(
            '%d updated, %d new%s. Before was moved on for each one; targets untouched.',
            count( $updated ), count( $created ),
            $failed ? ', ' . count( $failed ) . ' could not be written' : '' ),
    ) );
} );

/** The checkbox: does the customer see this metric? */
add_action( 'wp_ajax_six_set_metric_published', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    global $wpdb;

    $id  = intval( $_POST['metric_id'] ?? 0 );
    $on  = ! empty( $_POST['published'] ) && $_POST['published'] !== '0' ? 1 : 0;
    if ( ! $id ) wp_send_json_error( 'Missing metric.' );
    if ( ! class_exists( 'Six_Dash_Metrics' ) ) wp_send_json_error( 'Metrics class unavailable.' );

    $cols = Six_Dash_Metrics::ensure_metric_columns();
    if ( ! empty( $cols['failed'] ) ) {
        wp_send_json_error( 'The published column could not be added: '
            . implode( '; ', $cols['failed'] ) . '. Nothing was changed.' );
    }

    $tbl = $wpdb->prefix . 'six_metrics';
    $wpdb->suppress_errors( true );
    $ok  = $wpdb->update( $tbl, array( 'published' => $on ), array( 'id' => $id ) );
    $err = $wpdb->last_error;
    $wpdb->suppress_errors( false );

    // $wpdb->update returns 0 for "matched but unchanged", which is a success.
    // Only false is a failure, and it is reported as one.
    if ( $ok === false ) {
        error_log( '6ix Metrics: publish toggle failed for metric ' . $id . ': ' . $err );
        wp_send_json_error( $err ?: 'The change could not be saved.' );
    }
    wp_send_json_success( array( 'id' => $id, 'published' => $on ) );
} );

add_action( 'wp_ajax_six_delete_metric', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );
    global $wpdb;

    $id = intval( $_POST['metric_id'] ?? 0 );
    if ( ! $id ) wp_send_json_error( 'Missing metric.' );

    $mtbl = $wpdb->prefix . 'six_metrics';
    $row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$mtbl} WHERE id=%d", $id ) );
    if ( ! $row ) wp_send_json_error( 'That metric no longer exists.' );

    $wpdb->suppress_errors( true );
    $gone = $wpdb->delete( $mtbl, array( 'id' => $id ) );
    $err  = $wpdb->last_error;

    // The detail row and the stat card are two tables. Deleting only the first
    // leaves the customer's card showing a figure the advisor believes they
    // just removed — which is the same class of bug as a write that reports
    // success without landing, in the other direction.
    $also = 0;
    if ( $gone !== false && class_exists( 'Six_Dash_Metrics' ) ) {
        $ktbl = $wpdb->prefix . 'six_client_kpis';
        if ( ! function_exists( 'six_table_exists' ) || six_table_exists( $ktbl ) ) {
            foreach ( Six_Dash_Metrics::editable_metrics( array_keys( Six_Dash_Metrics::catalog() ), true ) as $key => $m ) {
                if ( strcasecmp( trim( $m['label'] ), trim( $row->label ) ) === 0 ) {
                    $also = (int) $wpdb->delete( $ktbl, array( 'client_id' => (int) $row->client_id, 'kpi_key' => $key ) );
                    break;
                }
            }
        }
    }
    $wpdb->suppress_errors( false );

    if ( $gone === false ) {
        error_log( '6ix: metric delete failed for ' . $id . ': ' . $err );
        wp_send_json_error( $err ?: 'The delete failed and nothing was changed.' );
    }
    wp_send_json_success( array(
        'deleted'      => (int) $gone,
        'card_cleared' => $also,
        'message'      => $also ? 'Deleted, and cleared from the customer\'s stat cards.' : 'Deleted.',
    ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// RECOMMENDATIONS — with edit + delete + customer approve/dismiss
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_add_recommendation', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $rec_id    = intval( $_POST['rec_id']    ?? 0 );
    if ( ! $client_id ) wp_send_json_error( 'Missing client' );
    $data = array(
        'title'        => sanitize_text_field( $_POST['title']        ?? '' ),
        'description'  => sanitize_textarea_field( $_POST['description']  ?? '' ),
        'action_label' => sanitize_text_field( $_POST['action_label'] ?? '' ),
        'action_type'  => 'info',
    );
    if ( $rec_id ) {
        $wpdb->update( $wpdb->prefix . 'six_recommendations', $data,
            array( 'id' => $rec_id, 'advisor_id' => get_current_user_id() ) );
        wp_send_json_success( array( 'id' => $rec_id, 'updated' => true ) );
    }
    $data['client_id'] = $client_id; $data['advisor_id'] = get_current_user_id(); $data['status'] = 'active';
    $wpdb->insert( $wpdb->prefix . 'six_recommendations', $data );
    Six_Notifications::create( array(
        'user_id' => $client_id, 'type' => 'recommendation',
        'title'   => 'New Recommendation from your Advisor',
        'message' => sanitize_text_field( $_POST['title'] ?? '' ),
    ) );
    wp_send_json_success( array( 'id' => $wpdb->insert_id, 'updated' => false ) );
} );

add_action( 'wp_ajax_six_delete_recommendation', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $wpdb->delete( $wpdb->prefix . 'six_recommendations',
        array( 'id' => intval( $_POST['rec_id'] ?? 0 ), 'advisor_id' => get_current_user_id() ) );
    wp_send_json_success();
} );

// Customer approves recommendation
add_action( 'wp_ajax_six_approve_recommendation', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    global $wpdb;
    $client_id = get_current_user_id();
    $rec_id    = intval( $_POST['rec_id'] ?? 0 );
    $rec       = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE id=%d AND client_id=%d", $rec_id, $client_id
    ) );
    if ( ! $rec ) wp_send_json_error( 'Not found' );
    $wpdb->update( $wpdb->prefix . 'six_recommendations', array( 'status' => 'approved' ), array( 'id' => $rec_id ) );
    $client = get_userdata( $client_id );
    Six_Notifications::create( array(
        'user_id' => $rec->advisor_id, 'type' => 'recommendation_approved',
        'title'   => 'Recommendation Approved',
        'message' => $client->display_name . ' approved: "' . $rec->title . '"',
    ) );
    wp_send_json_success();
} );

// Customer dismisses recommendation
add_action( 'wp_ajax_six_dismiss_recommendation', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    global $wpdb;
    $wpdb->update( $wpdb->prefix . 'six_recommendations',
        array( 'status' => 'dismissed' ),
        array( 'id' => intval( $_POST['rec_id'] ?? 0 ), 'client_id' => get_current_user_id() )
    );
    wp_send_json_success();
} );

// ─────────────────────────────────────────────────────────────────────────────
// REPORTS — file upload OR url
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_upload_report', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $title     = sanitize_text_field( $_POST['title']  ?? '' );
    if ( ! $client_id || ! $title ) wp_send_json_error( 'Missing fields' );

    $file_url  = '';
    $file_size = '';

    if ( ! empty( $_FILES['report_file']['name'] ) ) {
        if ( ! function_exists( 'wp_handle_upload' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
        $upload = wp_handle_upload( $_FILES['report_file'], array( 'test_form' => false ) );
        if ( isset( $upload['error'] ) ) wp_send_json_error( $upload['error'] );
        $file_url  = $upload['url'];
        $file_size = size_format( filesize( $upload['file'] ) );
    } elseif ( ! empty( $_POST['url'] ) ) {
        $file_url = esc_url_raw( $_POST['url'] );
    }

    if ( ! $file_url ) wp_send_json_error( 'No file or URL provided' );

    /* What the report is, not just what it is called.
     *
     * A client opening Reports saw a row of filenames and a date. "March 2026
     * Performance Report" tells them nothing about which service it covers,
     * what period it measures, or whether it is worth opening before the
     * call. Four fields fix that, and the kind is a controlled list so the
     * list can be grouped rather than sorted by whatever got typed.
     */
    $kinds = array( 'audit', 'strategy', 'monthly', 'implementation', 'other' );
    $kind  = sanitize_key( $_POST['kind'] ?? 'monthly' );
    if ( ! in_array( $kind, $kinds, true ) ) $kind = 'monthly';

    $row = array(
        'client_id'  => $client_id,
        'advisor_id' => get_current_user_id(),
        'title'      => $title,
        'type'       => $kind,
        'file_url'   => $file_url,
        'file_size'  => $file_size,
        'period'     => sanitize_text_field( $_POST['period'] ?? '' ),
    );

    // Only if the columns are actually there. A write naming a column that
    // does not exist fails the whole statement under MySQL strict mode, so
    // the report would be lost rather than filed without its summary.
    if ( function_exists( 'six_reports_ensure_columns' ) ) six_reports_ensure_columns();
    $cols = array_map( 'strtolower', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}six_reports", 0 ) );
    if ( in_array( 'service_slug', $cols, true ) ) $row['service_slug'] = sanitize_key( $_POST['service_slug'] ?? '' );
    if ( in_array( 'summary', $cols, true ) )      $row['summary']      = sanitize_textarea_field( wp_unslash( $_POST['summary'] ?? '' ) );
    foreach ( array( 'period_start', 'period_end' ) as $d ) {
        if ( ! in_array( $d, $cols, true ) ) continue;
        $raw = sanitize_text_field( $_POST[ $d ] ?? '' );
        $ts  = $raw ? strtotime( $raw ) : false;
        if ( $ts ) $row[ $d ] = gmdate( 'Y-m-d', $ts );
    }

    $wpdb->suppress_errors( true );
    $ok  = $wpdb->insert( $wpdb->prefix . 'six_reports', $row );
    $err = $wpdb->last_error;
    $wpdb->suppress_errors( false );
    if ( $ok === false ) {
        error_log( '6ix reports: upload failed for client ' . $client_id . ' — ' . $err );
        wp_send_json_error( 'The report was uploaded but could not be filed: ' . ( $err ?: 'the database refused it' ) );
    }
    Six_Notifications::create( array(
        'user_id'    => $client_id, 'type' => 'report_uploaded',
        'title'      => 'New Report Available',
        'message'    => $title . ' has been uploaded.',
        'action_url' => home_url( '/portal/?tab=reports' ),
    ) );
    wp_send_json_success( array( 'id' => $wpdb->insert_id, 'url' => $file_url ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// BOOKING
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_book_meeting', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $client_id = get_current_user_id();
    if ( ! $client_id ) wp_send_json_error( 'Not logged in.' );
    if ( ! class_exists( 'Six_Appointments' ) ) wp_send_json_error( 'Booking unavailable.' );

    // Unified path: persists the appointment, creates a Google Calendar event +
    // Meet link (when the advisor has connected their calendar), and emails BOTH
    // the customer and the advisor.
    $result = Six_Appointments::create( array(
        'client_id' => $client_id,
        'start'     => sanitize_text_field( $_POST['start'] ?? '' ),
        'duration'  => intval( $_POST['duration'] ?? 30 ),
        'notes'     => sanitize_textarea_field( $_POST['notes'] ?? '' ),
        'source'    => 'booking',
    ) );
    if ( ! empty( $result['success'] ) ) wp_send_json_success( $result );
    wp_send_json_error( $result['error'] ?? 'Could not book meeting.' );
} );

// Advisor books a meeting WITH a client from the client profile. Same unified
// path as the customer booking (persists, creates the Google Calendar event +
// Meet link, emails both parties) — just with the client and advisor supplied.
add_action( 'wp_ajax_six_adv_book_meeting', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    if ( ! class_exists( 'Six_Appointments' ) ) wp_send_json_error( 'Booking unavailable.' );
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $start     = sanitize_text_field( $_POST['start'] ?? '' );
    if ( ! $client_id ) wp_send_json_error( 'Missing client.' );
    if ( ! $start )     wp_send_json_error( 'Please pick a time.' );
    $result = Six_Appointments::create( array(
        'client_id'  => $client_id,
        'advisor_id' => get_current_user_id(),
        'start'      => $start,
        'duration'   => intval( $_POST['duration'] ?? 30 ),
        'notes'      => sanitize_textarea_field( $_POST['notes'] ?? '' ),
        'source'     => 'advisor',
    ) );
    if ( ! empty( $result['success'] ) ) wp_send_json_success( $result );
    wp_send_json_error( $result['error'] ?? 'Could not book meeting.' );
} );

// ─────────────────────────────────────────────────────────────────────────────
// GOOGLE ADS — MCC / Manager Account
// ─────────────────────────────────────────────────────────────────────────────

// Admin: save global MCC credentials (done once)
add_action( 'wp_ajax_six_save_mcc_credentials', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    $mask = str_repeat( '•', 12 );
    $fields = array(
        'six_gads_developer_token', 'six_gads_manager_id',
        'six_gads_client_id', 'six_gads_client_secret', 'six_gads_refresh_token',
    );
    foreach ( $fields as $f ) {
        if ( isset( $_POST[ $f ] ) && $_POST[ $f ] !== $mask && $_POST[ $f ] !== '' ) {
            update_option( $f, sanitize_text_field( $_POST[ $f ] ) );
        }
    }
    // Clear cached token to force fresh fetch
    delete_option( 'six_gads_access_token' );
    delete_option( 'six_gads_token_expires' );

    $token = Six_Google_Ads::get_mcc_access_token( true );
    if ( $token ) {
        wp_send_json_success( array( 'message' => 'MCC credentials saved and connection verified ✓' ) );
    } else {
        wp_send_json_error( 'Credentials saved but token verification failed: ' . Six_Google_Ads::get_last_error() );
    }
} );

// Advisor: save Customer ID for a specific client
add_action( 'wp_ajax_six_save_client_gads', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $client_id   = intval( $_POST['client_id'] ?? 0 );
    $customer_id = sanitize_text_field( $_POST['six_gads_customer_id'] ?? '' );
    if ( ! $client_id ) wp_send_json_error( 'Invalid client' );
    if ( ! current_user_can( 'manage_options' ) ) {
        $ok = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}six_assignments WHERE client_id=%d AND advisor_id=%d",
            $client_id, get_current_user_id()
        ) );
        if ( ! $ok ) wp_send_json_error( 'Not your client' );
    }
    $clean = preg_replace( '/[^0-9]/', '', $customer_id );
    update_user_meta( $client_id, 'six_gads_customer_id',         $clean );
    update_user_meta( $client_id, 'six_gads_customer_id_display', $customer_id );
    wp_send_json_success( array( 'message' => 'Customer ID saved.' ) );
} );

// Advisor: manually trigger sync for one client.
// Accepts an optional date_range (THIS_MONTH default, LAST_MONTH, ALL_TIME,
// rolling windows, or "YYYY-MM-DD:YYYY-MM-DD") and a force flag that bypasses
// the 6-hour cache — used by the advisor's "Refresh now" button and the
// date-range selector on the client profile.
add_action( 'wp_ajax_six_sync_client_gads', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    $client_id   = intval( $_POST['client_id'] ?? 0 );
    $customer_id = get_user_meta( $client_id, 'six_gads_customer_id', true );
    if ( ! $customer_id ) wp_send_json_error( 'No Google Ads Customer ID set for this client.' );

    $range = sanitize_text_field( $_POST['date_range'] ?? 'THIS_MONTH' );
    // Whitelist tokens; allow the "YYYY-MM-DD:YYYY-MM-DD" custom form through.
    $allowed = array( 'THIS_MONTH', 'LAST_MONTH', 'ALL_TIME', 'LAST_7_DAYS', 'LAST_14_DAYS', 'LAST_30_DAYS', 'YESTERDAY', 'TODAY' );
    if ( ! in_array( strtoupper( $range ), $allowed, true )
         && ! preg_match( '/^\d{4}-\d{2}-\d{2}:\d{4}-\d{2}-\d{2}$/', $range ) ) {
        $range = 'THIS_MONTH';
    }
    $force = ! empty( $_POST['force'] );

    $metrics = Six_Google_Ads::get_campaign_metrics_for_client( $client_id, $range, $force );
    if ( $metrics !== false ) {
        wp_send_json_success( array(
            'metrics'    => $metrics,
            'date_range' => strtoupper( $range ),
            'empty'      => empty( $metrics['campaigns'] ),
        ) );
    } else {
        wp_send_json_error( Six_Google_Ads::get_last_error() ?: 'Sync failed.' );
    }
} );

// Advisor: toggle "Auto-from-source" for a service's metrics. When enabled for
// a live-source service (Google Ads today), immediately pull the current month
// and persist it to six_metrics so the customer dashboard reflects live data.
add_action( 'wp_ajax_six_toggle_metric_auto', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $slug      = sanitize_key( $_POST['service_slug'] ?? '' );
    $enabled   = ! empty( $_POST['enabled'] );
    if ( ! $client_id || ! $slug ) wp_send_json_error( 'Invalid request' );

    // Ownership check for non-admin advisors
    if ( ! current_user_can( 'manage_options' ) ) {
        $ok = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}six_assignments WHERE client_id=%d AND advisor_id=%d",
            $client_id, get_current_user_id()
        ) );
        if ( ! $ok ) wp_send_json_error( 'Not your client' );
    }

    // Which slugs can auto-pull from a live source
    $live_sources = array( 'google-ads' => 'Google Ads' );

    if ( ! $enabled ) {
        delete_user_meta( $client_id, 'six_metric_auto_' . $slug );
        wp_send_json_success( array( 'message' => 'Manual entry', 'enabled' => false ) );
    }

    update_user_meta( $client_id, 'six_metric_auto_' . $slug, '1' );

    // Enabling: pull live data right now for supported sources.
    if ( $slug === 'google-ads' && class_exists( 'Six_Google_Ads' ) ) {
        $m = Six_Google_Ads::get_campaign_metrics_for_client( $client_id, 'THIS_MONTH', true );
        if ( $m === false ) {
            // Keep the preference on, but tell the advisor why nothing pulled.
            wp_send_json_success( array(
                'message' => 'On — but no data yet: ' . ( Six_Google_Ads::get_last_error() ?: 'check the Customer ID.' ),
                'enabled' => true,
            ) );
        }
        wp_send_json_success( array(
            'message' => 'On — Google Ads metrics pulled ✓',
            'enabled' => true,
            'metrics' => $m,
        ) );
    }

    wp_send_json_success( array( 'message' => 'On', 'enabled' => true ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// STRIPE
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_stripe_setup', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! class_exists( 'Six_Stripe' ) ) wp_send_json_error( 'Stripe not configured' );
    $pk = get_option( 'six_stripe_publishable_key', '' );
    if ( ! $pk ) wp_send_json_error( 'Stripe publishable key not set. Ask your advisor to finish setup.' );
    $secret = Six_Stripe::create_setup_intent( get_current_user_id() );
    if ( $secret ) wp_send_json_success( array( 'client_secret' => $secret, 'pk' => $pk ) );
    else wp_send_json_error( 'Could not start card setup (check the Stripe secret key).' );
} );

// Customer saves their confirmed card (after Stripe.js confirmCardSetup).
add_action( 'wp_ajax_six_save_card', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! class_exists( 'Six_Stripe' ) ) wp_send_json_error( 'Stripe not configured' );
    $pm = sanitize_text_field( wp_unslash( $_POST['payment_method_id'] ?? '' ) );
    if ( ! $pm ) wp_send_json_error( 'Missing card.' );
    Six_Stripe::save_payment_method( get_current_user_id(), $pm );
    $d    = Six_Stripe::get_payment_method_details( $pm );
    $card = ( is_array( $d ) && ! empty( $d['card'] ) ) ? $d['card'] : array();
    wp_send_json_success( array( 'brand' => ucfirst( $card['brand'] ?? 'Card' ), 'last4' => $card['last4'] ?? '••••' ) );
} );

// Advisor starts a card setup FOR a client (e.g. after a phone consultation).
add_action( 'wp_ajax_six_admin_stripe_setup', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    if ( ! class_exists( 'Six_Stripe' ) ) wp_send_json_error( 'Stripe not configured' );
    $client_id = intval( $_POST['client_id'] ?? 0 );
    if ( ! $client_id ) wp_send_json_error( 'No client specified.' );
    $pk = get_option( 'six_stripe_publishable_key', '' );
    if ( ! $pk ) wp_send_json_error( 'Stripe publishable key not set in 6ix Portal → Integrations.' );
    $secret = Six_Stripe::create_setup_intent( $client_id );
    if ( ! $secret ) wp_send_json_error( 'Could not start card setup (check the Stripe secret key).' );
    wp_send_json_success( array( 'client_secret' => $secret, 'pk' => $pk ) );
} );

// Advisor saves the confirmed card to the client's account.
add_action( 'wp_ajax_six_admin_save_card', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
    if ( ! class_exists( 'Six_Stripe' ) ) wp_send_json_error( 'Stripe not configured' );
    $client_id = intval( $_POST['client_id'] ?? 0 );
    $pm        = sanitize_text_field( wp_unslash( $_POST['payment_method_id'] ?? '' ) );
    if ( ! $client_id || ! $pm ) wp_send_json_error( 'Missing data.' );
    Six_Stripe::save_payment_method( $client_id, $pm );
    $d    = Six_Stripe::get_payment_method_details( $pm );
    $card = ( is_array( $d ) && ! empty( $d['card'] ) ) ? $d['card'] : array();
    wp_send_json_success( array( 'brand' => ucfirst( $card['brand'] ?? 'Card' ), 'last4' => $card['last4'] ?? '••••' ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// DASHBOARD DATA
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_six_get_dashboard', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $user_id = get_current_user_id();
    global $wpdb;
    $services        = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_client_services WHERE client_id=%d", $user_id ) );
    $metrics         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_metrics WHERE client_id=%d ORDER BY updated_at DESC", $user_id ) );
    $recommendations = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE client_id=%d AND status='active' ORDER BY created_at DESC", $user_id ) );
    $notifications   = Six_Notifications::get_for_user( $user_id, 10 );
    $unread_msgs     = Six_Messaging::get_unread_count( $user_id );
    wp_send_json_success( compact( 'services', 'metrics', 'recommendations', 'notifications', 'unread_msgs' ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// AI INSIGHT — proxy Anthropic API calls server-side with 24hr caching
// Caching means: if same user visits the same tab twice in 24hrs → 0 API calls
// Manual refresh forces a new call and resets the cache
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_ai_insight', 'six_ajax_ai_insight' );
function six_ajax_ai_insight() {
    check_ajax_referer( 'six_nonce', 'nonce' );

    $user_id  = get_current_user_id();
    $prompt   = sanitize_textarea_field( wp_unslash( $_POST['prompt'] ?? '' ) );
    $cache_id = sanitize_key( $_POST['cache_key'] ?? '' );
    if ( ! $prompt ) wp_send_json_error( 'No prompt provided.' );

    // ── Check cache first (saves API call entirely) ───────────────────────
    $transient_key = 'six_ai_' . $user_id . '_' . md5( $prompt );
    $cached = get_transient( $transient_key );
    if ( $cached !== false ) {
        wp_send_json_success( array( 'text' => $cached, 'cached' => true ) );
    }

    // ── Validate API key ──────────────────────────────────────────────────
    $api_key = get_option( 'six_anthropic_api_key', '' );
    if ( ! $api_key ) {
        wp_send_json_error( 'AI not configured. Add your Anthropic API key in WP Admin → 6ix Portal → Integrations.' );
    }

    // ── Call Anthropic ────────────────────────────────────────────────────
    $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
        'timeout' => 45,
        'headers' => array(
            'Content-Type'      => 'application/json',
            'x-api-key'         => $api_key,
            'anthropic-version' => '2023-06-01',
        ),
        'body' => wp_json_encode( array(
            'model'      => 'claude-haiku-4-5-20251001', // cheapest + fastest model
            'max_tokens' => 350,                          // kept low to minimize cost
            'messages'   => array(
                array( 'role' => 'user', 'content' => $prompt )
            ),
        ) ),
    ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( 'Connection error: ' . $response->get_error_message() );
    }

    $code = wp_remote_retrieve_response_code( $response );
    $body = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( $code === 429 ) {
        wp_send_json_error( 'Rate limited — please wait 30 seconds and try again.' );
    }
    if ( $code === 400 && strpos( $body['error']['message'] ?? '', 'credit' ) !== false ) {
        wp_send_json_error( 'Insufficient credits. Please add credits at console.anthropic.com → Billing.' );
    }
    if ( $code !== 200 ) {
        $err = $body['error']['message'] ?? "API error ({$code})";
        wp_send_json_error( $err );
    }

    $text = $body['content'][0]['text'] ?? '';
    if ( ! $text ) wp_send_json_error( 'Empty response from AI.' );

    // ── Cache for 24 hours — no API cost on repeat visits ────────────────
    set_transient( $transient_key, $text, 24 * HOUR_IN_SECONDS );

    wp_send_json_success( array( 'text' => $text, 'cached' => false ) );
}

// Check if any cached insight exists for this user/tab (called on page load)
add_action( 'wp_ajax_six_ai_check_cache', 'six_ajax_ai_check_cache' );
function six_ajax_ai_check_cache() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $user_id = get_current_user_id();
    // Check for any cached insight for this user (transient keys start with six_ai_{user_id}_)
    global $wpdb;
    $like    = $wpdb->esc_like( '_transient_six_ai_' . $user_id . '_' ) . '%';
    $exists  = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $like
    ) );
    wp_send_json_success( array( 'has_cache' => (int)$exists > 0 ) );
}

// ─────────────────────────────────────────────────────────────────────────────
// OPPORTUNITY ENGINE — client requests an AI strategy
// Saves to six_recommendations, notifies advisor, creates Odoo task
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_request_opportunity', 'six_ajax_request_opportunity' );
function six_ajax_request_opportunity() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    global $wpdb;

    $client_id   = get_current_user_id();
    $type        = sanitize_key( $_POST['type'] ?? '' );
    $title       = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
    $description = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );

    if ( ! $type || ! $title ) wp_send_json_error( 'Missing fields.' );

    // Get advisor
    $advisor_id = six_get_client_advisor_id( $client_id );
    if ( ! $advisor_id ) $advisor_id = 1; // fallback to admin

    $source = 'ai_' . $type;

    // Dismiss any previous record of same type so only one active at a time
    $wpdb->update(
        $wpdb->prefix . 'six_recommendations',
        array( 'status' => 'dismissed' ),
        array( 'client_id' => $client_id, 'source' => $source )
    );

    // Insert new opportunity
    $wpdb->insert( $wpdb->prefix . 'six_recommendations', array(
        'client_id'    => $client_id,
        'advisor_id'   => $advisor_id,
        'title'        => $title,
        'description'  => $description,
        'action_label' => 'Approve Strategy',
        'action_type'  => 'ai_opportunity',
        'status'       => 'active',
        'source'       => $source,
        'created_at'   => current_time( 'mysql' ),
    ) );
    $rec_id = $wpdb->insert_id;

    // Notify advisor
    $client     = get_userdata( $client_id );
    $client_name = $client ? $client->display_name : 'A client';
    if ( class_exists( 'Six_Notifications' ) ) {
        Six_Notifications::create( array(
            'user_id' => $advisor_id,
            'type'    => 'opportunity_requested',
            'title'   => 'Strategy Request: ' . $title,
            'message' => $client_name . ' requested the "' . $title . '" strategy. Review and approve in the Approvals tab.',
        ) );
    }

    // Create Odoo task if connected
    if ( class_exists( 'Six_Odoo' ) && function_exists( 'six_odoo_create_onboarding_task' ) ) {
        $checkout = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $client_id
        ) );
        six_odoo_create_onboarding_task( $client_id, $client->user_email ?? '', 'opportunity', array(
            'title'       => 'Strategy Requested: ' . $title,
            'description' => $client_name . ' requested: ' . $title . "\n\n" . substr( $description, 0, 500 ),
        ) );
    }

    wp_send_json_success( array( 'rec_id' => $rec_id, 'message' => 'Strategy request sent to your advisor.' ) );
}

// ─────────────────────────────────────────────────────────────────────────────
// APPROVE OPPORTUNITY — advisor approves from their portal
// Extended version of six_approve_recommendation that also creates Odoo task
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_approve_opportunity', 'six_ajax_approve_opportunity' );
function six_ajax_approve_opportunity() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied' );
    global $wpdb;

    $rec_id     = intval( $_POST['rec_id'] ?? 0 );
    $advisor_id = get_current_user_id();

    $rec = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE id=%d AND advisor_id=%d", $rec_id, $advisor_id
    ) );
    if ( ! $rec ) wp_send_json_error( 'Not found.' );

    $wpdb->update( $wpdb->prefix . 'six_recommendations',
        array( 'status' => 'approved' ), array( 'id' => $rec_id ) );

    // Notify client
    if ( class_exists( 'Six_Notifications' ) ) {
        $advisor    = get_userdata( $advisor_id );
        Six_Notifications::create( array(
            'user_id' => $rec->client_id,
            'type'    => 'opportunity_approved',
            'title'   => 'Strategy Approved: ' . $rec->title,
            'message' => ( $advisor ? $advisor->display_name : 'Your advisor' ) . ' has approved your "' . $rec->title . '" strategy and will begin implementing it.',
        ) );
    }

    // Create Odoo task for implementation
    if ( class_exists( 'Six_Odoo' ) && function_exists( 'six_odoo_create_onboarding_task' ) ) {
        $client = get_userdata( $rec->client_id );
        six_odoo_create_onboarding_task( $rec->client_id, $client->user_email ?? '', 'opportunity', array(
            'title'       => 'Implement Strategy: ' . $rec->title,
            'description' => 'Strategy approved for ' . ( $client ? $client->display_name : 'client' ) . ".\n\n" . substr( $rec->description, 0, 500 ),
        ) );
    }

    wp_send_json_success( array( 'message' => 'Strategy approved.' ) );
}

// ─────────────────────────────────────────────────────────────────────────────
// ADVISOR PUSH SUGGESTION — advisor generates and sends AI rec to client
// Client sees it in their portal and can Approve or Dismiss
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_advisor_push_suggestion', 'six_ajax_advisor_push_suggestion' );
function six_ajax_advisor_push_suggestion() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() ) wp_send_json_error( 'Permission denied.' );

    global $wpdb;
    $advisor_id  = get_current_user_id();
    $client_id   = intval( $_POST['client_id']   ?? 0 );
    $type        = sanitize_key( $_POST['type']        ?? 'advisor_ai' );
    $title       = sanitize_text_field( wp_unslash( $_POST['title']       ?? '' ) );
    $description = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );

    if ( ! $client_id || ! $title || ! $description ) {
        wp_send_json_error( 'Missing required fields.' );
    }

    // Verify advisor owns this client
    $assigned = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}six_assignments WHERE client_id=%d AND advisor_id=%d",
        $client_id, $advisor_id
    ) );
    if ( ! $assigned ) wp_send_json_error( 'Not your client.' );

    // Insert recommendation — status active so client can see + act on it
    $wpdb->insert( $wpdb->prefix . 'six_recommendations', array(
        'client_id'    => $client_id,
        'advisor_id'   => $advisor_id,
        'title'        => $title,
        'description'  => $description,
        'action_label' => 'Approve Strategy',
        'action_type'  => 'ai_opportunity',
        'status'       => 'active',
        'source'       => 'advisor_' . $type,
        'created_at'   => current_time( 'mysql' ),
    ) );
    $rec_id = $wpdb->insert_id;

    // Notify client
    $advisor     = get_userdata( $advisor_id );
    $advisor_name = $advisor ? $advisor->display_name : 'Your advisor';
    if ( class_exists( 'Six_Notifications' ) ) {
        Six_Notifications::create( array(
            'user_id' => $client_id,
            'type'    => 'advisor_suggestion',
            'title'   => 'New Strategy from ' . $advisor_name . ': ' . $title,
            'message' => $advisor_name . ' sent you a new recommendation. Visit your Growth tab to review and approve it.',
        ) );
    }

    wp_send_json_success( array( 'rec_id' => $rec_id ) );
}

// ─────────────────────────────────────────────────────────────────────────────
// CLIENT APPROVE/DISMISS advisor-pushed suggestion
// Extended handler — covers both ai_ and advisor_ sourced recommendations
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_client_respond_suggestion', 'six_ajax_client_respond_suggestion' );
function six_ajax_client_respond_suggestion() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    global $wpdb;
    $client_id = get_current_user_id();
    $rec_id    = intval( $_POST['rec_id']  ?? 0 );
    $action    = sanitize_key( $_POST['response'] ?? '' ); // 'approve' or 'dismiss'

    $rec = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE id=%d AND client_id=%d",
        $rec_id, $client_id
    ) );
    if ( ! $rec ) wp_send_json_error( 'Not found.' );

    $new_status = $action === 'approve' ? 'approved' : 'dismissed';
    $wpdb->update( $wpdb->prefix . 'six_recommendations', array( 'status' => $new_status ), array( 'id' => $rec_id ) );

    // Notify advisor
    $client = get_userdata( $client_id );
    $client_name = $client ? $client->display_name : 'Client';
    if ( class_exists( 'Six_Notifications' ) ) {
        Six_Notifications::create( array(
            'user_id' => $rec->advisor_id,
            'type'    => 'suggestion_' . $action . 'd',
            'title'   => $client_name . ' ' . ( $action === 'approve' ? 'approved' : 'dismissed' ) . ': ' . $rec->title,
            'message' => $client_name . ' has ' . ( $action === 'approve' ? 'approved and wants to move forward with' : 'dismissed' ) . ' the suggestion: "' . $rec->title . '".',
        ) );
    }

    // If approved, create Odoo task
    if ( $action === 'approve' && class_exists( 'Six_Odoo' ) && function_exists( 'six_odoo_create_onboarding_task' ) ) {
        six_odoo_create_onboarding_task( $client_id, $client->user_email ?? '', 'opportunity', array(
            'title'       => 'Client Approved: ' . $rec->title,
            'description' => $client_name . ' approved advisor suggestion.\n\n' . substr( $rec->description, 0, 500 ),
        ) );
    }

    wp_send_json_success( array( 'status' => $new_status ) );
}

// ─────────────────────────────────────────────────────────────────────────────
// CACHE OVERVIEW AI — saves roadmap + action plan to 72hr transient
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_cache_overview_ai', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $user_id  = get_current_user_id();
    $roadmap  = sanitize_textarea_field( wp_unslash( $_POST['roadmap']      ?? '' ) );
    $action   = sanitize_textarea_field( wp_unslash( $_POST['action_plan']  ?? '' ) );
    if ( $roadmap || $action ) {
        set_transient( 'six_overview_ai_' . $user_id, array(
            'roadmap' => $roadmap,
            'action'  => $action,
        ), 72 * HOUR_IN_SECONDS );
    }
    wp_send_json_success();
} );

// ─────────────────────────────────────────────────────────────────────────────
// MARK NOTIFICATIONS READ
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_mark_notifications_read', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( class_exists('Six_Notifications') ) {
        Six_Notifications::mark_all_read( get_current_user_id() );
    }
    wp_send_json_success();
} );

// ─────────────────────────────────────────────────────────────────────────────
// GET AVAILABLE CALENDAR SLOTS
// Returns 30-min slots 8am-6:30pm filtered by existing calendar events
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_get_available_slots', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $advisor_id = intval( $_POST['advisor_id'] ?? 0 );
    $date       = sanitize_text_field( $_POST['date'] ?? '' );
    if ( ! $advisor_id || ! $date ) wp_send_json_error( 'Missing params.' );

    $slots    = array();
    $busy     = array();
    $tz       = 'America/Toronto';

    // Try to get busy times from Google Calendar
    if ( class_exists('Six_Google_Calendar') ) {
        $token = Six_Google_Calendar::get_access_token( $advisor_id );
        if ( $token ) {
            $day_start = $date . 'T00:00:00-05:00';
            $day_end   = $date . 'T23:59:00-05:00';
            $resp = wp_remote_post( 'https://www.googleapis.com/calendar/v3/freeBusy', array(
                'timeout' => 15,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ),
                'body' => wp_json_encode( array(
                    'timeMin' => $day_start,
                    'timeMax' => $day_end,
                    'items'   => array( array( 'id' => 'primary' ) ),
                ) ),
            ) );
            if ( ! is_wp_error( $resp ) ) {
                $data = json_decode( wp_remote_retrieve_body( $resp ), true );
                $busy = $data['calendars']['primary']['busy'] ?? array();
            }
        }
    }

    // Generate 30-min slots from 8:00 to 18:30
    $slot_start = strtotime( $date . ' 08:00:00' );
    $slot_end   = strtotime( $date . ' 18:30:00' );
    $buffer_secs= 15 * 60;

    for ( $t = $slot_start; $t <= $slot_end; $t += 30 * 60 ) {
        $t_end   = $t + 30 * 60;
        $is_busy = false;
        // Check if slot overlaps with any busy period (including 15-min buffer)
        foreach ( $busy as $b ) {
            $b_start = strtotime( $b['start'] ) - $buffer_secs;
            $b_end   = strtotime( $b['end'] )   + $buffer_secs;
            if ( $t < $b_end && $t_end > $b_start ) {
                $is_busy = true;
                break;
            }
        }
        // Don't show past slots
        if ( $t < time() + 3600 ) $is_busy = true;

        $slots[] = array(
            'time'   => gmdate( 'Y-m-d\TH:i:sP', $t ),
            'label'  => date_i18n( 'g:i A', $t ),
            'booked' => $is_busy,
        );
    }

    wp_send_json_success( array( 'slots' => $slots ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// TEST GA4 CONNECTION
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_test_ga4', function() {
    if ( ! check_ajax_referer( 'six_test_ga4', '_ajax_nonce', false ) ) wp_send_json_error('Nonce failed');
    if ( ! current_user_can('manage_options') ) wp_send_json_error('Permission denied');
    $property_id = sanitize_text_field($_POST['property_id'] ?? get_option('six_ga4_property_id',''));
    $json_key    = get_option('six_ga4_service_account_json','');
    if ( ! $property_id ) wp_send_json_error('No Property ID set.');
    if ( ! $json_key )    wp_send_json_error('No Service Account JSON set.');
    $key = json_decode($json_key, true);
    if ( ! $key || empty($key['client_email']) || empty($key['private_key']) ) {
        wp_send_json_error('Invalid Service Account JSON format.');
    }
    // Try to get a Google OAuth token
    $now = time();
    $header  = base64_encode(json_encode(['alg'=>'RS256','typ'=>'JWT']));
    $payload = base64_encode(json_encode([
        'iss'   => $key['client_email'],
        'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now,
    ]));
    $sig_input = $header . '.' . $payload;
    $private_key = openssl_pkey_get_private($key['private_key']);
    if ( ! $private_key ) wp_send_json_error('Could not load private key from JSON.');
    openssl_sign($sig_input, $sig, $private_key, OPENSSL_ALGO_SHA256);
    $jwt = $sig_input . '.' . base64_encode($sig);
    $tok_resp = wp_remote_post('https://oauth2.googleapis.com/token', [
        'body' => ['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt],
    ]);
    if ( is_wp_error($tok_resp) ) wp_send_json_error('Network error: '.$tok_resp->get_error_message());
    $tok = json_decode(wp_remote_retrieve_body($tok_resp), true);
    if ( empty($tok['access_token']) ) wp_send_json_error('Auth failed: '.(json_encode($tok)));
    // Quick test call to GA4 Data API
    $test = wp_remote_post("https://analyticsdata.googleapis.com/v1beta/properties/{$property_id}:runReport", [
        'headers' => ['Authorization'=>'Bearer '.$tok['access_token'],'Content-Type'=>'application/json'],
        'body'    => json_encode(['dateRanges'=>[['startDate'=>'7daysAgo','endDate'=>'today']],'metrics'=>[['name'=>'sessions']]]),
    ]);
    if ( is_wp_error($test) ) wp_send_json_error('GA4 API error: '.$test->get_error_message());
    $res = json_decode(wp_remote_retrieve_body($test), true);
    if ( isset($res['error']) ) wp_send_json_error('GA4 error: '.$res['error']['message']);
    $sessions = $res['rows'][0]['metricValues'][0]['value'] ?? '0';
    wp_send_json_success("Connected! Property {$property_id} · {$sessions} sessions last 7 days.");
});

// ─────────────────────────────────────────────────────────────────────────────
// TEST META ADS CONNECTION
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_test_meta', function() {
    if ( ! check_ajax_referer( 'six_test_meta', '_ajax_nonce', false ) ) wp_send_json_error('Nonce failed');
    if ( ! current_user_can('manage_options') ) wp_send_json_error('Permission denied');
    $token   = get_option('six_meta_access_token','');
    $raw_acct = get_option('six_meta_ad_account_id','');
    if ( ! $token )    wp_send_json_error('No access token set.');
    if ( ! $raw_acct ) wp_send_json_error('No Ad Account ID set.');
    // An ad account must be addressed as act_<digits>. A bare numeric ID is read
    // by Graph as a generic object and fails with "does not exist / missing
    // permissions". Normalize it (also strips act_ dupes and separators).
    $account_id = class_exists('Six_Meta') ? Six_Meta::acct( $raw_acct ) : ( 'act_' . preg_replace('/[^0-9]/','',$raw_acct) );
    if ( ! $account_id || $account_id === 'act_' ) wp_send_json_error('Ad Account ID has no digits. Use the numeric ID from Ads Manager (e.g. act_1234567890 or 1234567890).');
    $gver = class_exists('Six_Meta') ? Six_Meta::API_VERSION : 'v23.0';
    $resp = wp_remote_get("https://graph.facebook.com/{$gver}/{$account_id}?fields=name,account_status,currency&access_token=".rawurlencode($token));
    if ( is_wp_error($resp) ) wp_send_json_error('Network error: '.$resp->get_error_message());
    $data = json_decode(wp_remote_retrieve_body($resp), true);
    if ( isset($data['error']) ) {
        $m = $data['error']['message'] ?? 'error';
        if ( stripos($m,'does not exist')!==false || stripos($m,'missing permission')!==false ) {
            $m .= ' — check that this is the Ad Account ID (not the Business or App ID), that the account is added to your Business Manager, and that the System User token has the ads_read permission and access to this account.';
        }
        wp_send_json_error('Meta error ('.$account_id.'): '.$m);
    }
    $name = $data['name'] ?? $account_id;
    wp_send_json_success("Connected! Account: {$name} ({$account_id}) · Status: ".(($data['account_status']??0)==1?'Active':'Inactive'));
});

// ─────────────────────────────────────────────────────────────────────────────
// ADVISOR: SAVE CLIENT PROFILE (advisor editing client data)
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_adv_save_client_profile', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    // Previous check had a precedence bug ((!meta)==='advisor' is always
    // false) and never denied anyone — any logged-in user could edit any
    // client's profile.
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    global $wpdb;
    $client_id = intval( $_POST['client_id'] ?? 0 );
    if ( ! $client_id ) wp_send_json_error('No client.');

    // Update WP user name/phone
    $user_data = array('ID'=>$client_id);
    if(!empty($_POST['first_name'])) $user_data['first_name']  = sanitize_text_field($_POST['first_name']);
    if(!empty($_POST['last_name']))  $user_data['last_name']   = sanitize_text_field($_POST['last_name']);
    if(!empty($_POST['first_name'])||!empty($_POST['last_name'])) {
        $user_data['display_name'] = trim(($user_data['first_name']??'').' '.($user_data['last_name']??''));
        wp_update_user($user_data);
    }
    if(isset($_POST['phone'])) update_user_meta($client_id,'billing_phone',sanitize_text_field($_POST['phone']));

    // Update checkout progress
    $table  = $wpdb->prefix.'six_checkout_progress';
    $fields = array(
        'business_name' => sanitize_text_field($_POST['business_name']??''),
        'website'       => esc_url_raw($_POST['website']??''),
        'industry'      => sanitize_text_field($_POST['industry']??''),
        'location'      => sanitize_text_field($_POST['location']??''),
        'goal'          => sanitize_text_field($_POST['goal']??''),
        'challenge'     => sanitize_text_field($_POST['challenge']??''),
        'mktg_budget'   => sanitize_text_field($_POST['mktg_budget']??''),
        'competitors'   => sanitize_text_field($_POST['competitors']??''),
        'updated_at'    => current_time('mysql'),
    );
    $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE user_id=%d",$client_id));
    if($existing) $wpdb->update($table,$fields,array('user_id'=>$client_id));
    else { $fields['user_id']=$client_id; $fields['created_at']=current_time('mysql'); $wpdb->insert($table,$fields); }

    // Notify client that advisor updated their profile
    if(class_exists('Six_Notifications')) {
        Six_Notifications::create(array(
            'user_id' => $client_id,
            'type'    => 'profile',
            'title'   => 'Profile Updated',
            'message' => 'Your advisor updated your business profile.',
        ));
    }
    if(class_exists('Six_Odoo')) Six_Odoo::create_or_update_contact($client_id);
    wp_send_json_success();
});

// ─────────────────────────────────────────────────────────────────────────────
// ADVISOR: SET SERVICE BUDGET DIRECTLY
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_adv_set_budget', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    global $wpdb;
    $svc_id    = intval($_POST['service_id']??0);
    $client_id = intval($_POST['client_id']??0);
    $budget    = floatval($_POST['budget']??0);
    if(!$svc_id||!$client_id) wp_send_json_error('Missing params.');
    $wpdb->update("{$wpdb->prefix}six_client_services",
        array('budget'=>$budget,'updated_at'=>current_time('mysql')),
        array('id'=>$svc_id,'client_id'=>$client_id));
    // Notify client
    if(class_exists('Six_Notifications')) {
        Six_Notifications::create(array(
            'user_id' => $client_id,
            'type'    => 'billing',
            'title'   => 'Budget Updated',
            'message' => 'Your advisor updated your service budget to $'.number_format($budget,0).'/mo.',
        ));
    }
    wp_send_json_success();
});

// ─────────────────────────────────────────────────────────────────────────────
// SAVE SINGLE CLIENT DATA SOURCE KEY (GA4 property ID etc)
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_save_client_datasource', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    $client_id = intval($_POST['client_id']??0);
    $key       = sanitize_key($_POST['key']??'');
    $value     = sanitize_text_field( wp_unslash( $_POST['value']??'' ) );
    // Every key a Save button in advisor-dashboard.php can post has to be in
    // here or the write is refused with "Not allowed." six_bl_location_id was
    // missing: the field, the button and the BrightLocal lookup all shipped,
    // and the save was rejected at the last step. A new Data Sources row needs
    // a line here as well as the markup.
    $allowed   = array(
        'six_ga4_property_id','six_meta_pixel_id','six_gbp_location_id','six_gsc_site',
        'six_client_domain','six_target_location','six_bl_location_id',
    );
    if ( ! $client_id ) wp_send_json_error( 'No client specified.' );
    // Name the key. "Not allowed." gave no way to tell a permissions problem
    // from a key this handler has never heard of, which is what it was.
    if ( ! in_array( $key, $allowed, true ) ) {
        wp_send_json_error( sprintf( 'Cannot save "%s" — that field is not on this handler\'s list.', $key ) );
    }
    // Normalize a domain to a bare host so the SEO tools accept it.
    if ( $key === 'six_client_domain' && $value !== '' ) {
        $value = preg_replace('#^https?://#i','',$value);
        $value = preg_replace('#^www\.#i','',$value);
        $value = rtrim( preg_replace('#/.*$#','',$value), '/' );
    }
    update_user_meta($client_id,$key,$value);
    wp_send_json_success();
});

// ─────────────────────────────────────────────────────────────────────────────
// LIST SEARCH CONSOLE PROPERTIES THE SERVICE ACCOUNT CAN ACTUALLY READ
// A Search Console identifier is a literal string, and asking for one you
// cannot see returns the same 403 as not being invited to one you can. This
// turns that guess into a lookup.
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_gsc_list_sites', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Permission denied.' );
    }
    if ( ! class_exists( 'Six_Analytics' ) ) wp_send_json_error( 'Analytics integration unavailable.' );
    $r = Six_Analytics::gsc_sites( true );   // force: the advisor is debugging
    if ( isset( $r['error'] ) ) wp_send_json_error( $r['error'] );
    wp_send_json_success( array(
        'sites'       => $r['sites'] ?? array(),
        'permissions' => $r['permissions'] ?? array(),
    ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// TEST A CLIENT DATA SOURCE — live fetch so the advisor sees it actually works
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_test_client_datasource', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    $client_id = intval($_POST['client_id']??0);
    $source    = sanitize_key($_POST['source']??'');
    if(!$client_id) wp_send_json_error('No client.');

    if ( $source === 'ga4' ) {
        if ( ! class_exists('Six_Analytics') ) wp_send_json_error('Analytics integration unavailable.');
        $prop = get_user_meta($client_id,'six_ga4_property_id',true) ?: get_option('six_ga4_property_id','');
        if ( ! $prop ) wp_send_json_error('No GA4 property ID saved for this client.');
        $r = Six_Analytics::ga4_summary( $prop, 30 );
        if ( isset($r['error']) ) wp_send_json_error( $r['error'] );
        $s = intval($r['sessions'] ?? $r['totals']['sessions'] ?? 0);
        wp_send_json_success( array('message'=>'GA4 connected — '.number_format($s).' sessions in the last 30 days.') );
    }
    if ( $source === 'gsc' ) {
        if ( ! class_exists('Six_Analytics') ) wp_send_json_error('Analytics integration unavailable.');
        $site = get_user_meta($client_id,'six_gsc_site',true);
        if ( ! $site ) wp_send_json_error('No Search Console site saved for this client.');
        $r = Six_Analytics::gsc_summary( $site, 28 );
        if ( isset($r['error']) ) wp_send_json_error( $r['error'] );
        $c = intval($r['clicks'] ?? $r['totals']['clicks'] ?? 0);
        wp_send_json_success( array('message'=>'Search Console connected — '.number_format($c).' clicks in the last 28 days.') );
    }
    if ( $source === 'gads' ) {
        if ( ! class_exists('Six_Google_Ads') ) wp_send_json_error('Google Ads integration unavailable.');
        $m = Six_Google_Ads::get_campaign_metrics_for_client( $client_id, 'THIS_MONTH' );
        if ( $m === false ) wp_send_json_error( Six_Google_Ads::get_last_error() ?: 'Google Ads data unavailable.' );
        if ( empty($m) ) wp_send_json_success( array('message'=>'Google Ads connected — no active-campaign data yet this month.') );
        wp_send_json_success( array('message'=>'Google Ads connected — live campaign metrics retrieved.') );
    }
    if ( $source === 'meta' ) {
        if ( ! class_exists('Six_Meta') ) wp_send_json_error('Meta integration unavailable.');
        if ( ! Six_Meta::configured() ) wp_send_json_error('No Meta System User token set. Add it in 6ix Portal → Integrations.');
        $acct = get_user_meta($client_id,'six_meta_ad_account_id',true);
        if ( ! $acct ) wp_send_json_error('No Meta ad account ID saved for this client.');
        $r = Six_Meta::account_insights( $acct, 30 );
        if ( isset($r['error']) ) wp_send_json_error( $r['error'] );
        $t = $r['totals'] ?? array();
        wp_send_json_success( array('message'=>'Meta Ads connected — $'.number_format($t['spend']??0,2).' spend, '.number_format($t['leads']??0).' leads in the last 30 days.') );
    }
    if ( $source === 'dataforseo' || $source === 'ahrefs' || $source === 'seo_data' ) {
        if ( ! class_exists('Six_AI_Strategist') ) wp_send_json_error('AI Strategist unavailable.');
        $seo = six_seo_provider();
        if ( ! $seo ) wp_send_json_error('No SEO data provider configured. Add the Ahrefs API token in 6ix Portal → Integrations.');
        $label  = $seo === 'Six_Ahrefs' ? 'Ahrefs' : 'DataForSEO';
        $domain = Six_AI_Strategist::client_domain( $client_id );
        if ( ! $domain ) wp_send_json_error('No website/domain saved for this client.');
        $r = $seo::ranked_keywords( $domain, Six_AI_Strategist::target_location($client_id), 1 );
        if ( isset($r['error']) ) wp_send_json_error( $r['error'] );
        wp_send_json_success( array('message'=>$label.' reachable for '.$domain.'.') );
    }
    wp_send_json_error('Unknown source.');
});

// ─────────────────────────────────────────────────────────────────────────────
// COMPETITOR ANALYSIS — DataForSEO competitor domains, one run per month,
// persisted so the table stays populated between visits.
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_competitor_analysis', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $uid = get_current_user_id();
    if ( ! $uid ) wp_send_json_error( 'Not logged in' );

    $window = 30 * DAY_IN_SECONDS;
    $last   = intval( get_user_meta( $uid, 'six_comp_analysis_at', true ) );
    $saved  = get_user_meta( $uid, 'six_comp_analysis_data', true );

    // Once a month: return the saved snapshot instead of spending another run.
    if ( $last && ( time() - $last ) < $window && ! empty( $saved ) ) {
        wp_send_json_success( array( 'locked' => true, 'ran_at' => $last, 'next_at' => $last + $window, 'data' => $saved ) );
    }
    $seo = six_seo_provider();
    if ( ! $seo ) wp_send_json_error( 'Competitor data source is not configured. Add the Ahrefs API token in 6ix Portal → Integrations.' );

    $domain = class_exists( 'Six_AI_Strategist' ) ? Six_AI_Strategist::client_domain( $uid ) : '';
    if ( ! $domain ) {
        global $wpdb;
        $w = $wpdb->get_var( $wpdb->prepare( "SELECT website FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $uid ) );
        $domain = $w ? preg_replace( '/^www\./', '', parse_url( $w, PHP_URL_HOST ) ?: $w ) : '';
    }
    if ( ! $domain ) wp_send_json_error( 'Add your website URL in your profile first, then run the analysis.' );

    $loc = class_exists( 'Six_AI_Strategist' ) ? Six_AI_Strategist::target_location( $uid ) : '';
    $res     = $seo::competitors( $domain, $loc, 12 );
    $api_err = $res['error'] ?? '';   // an empty set is common for small sites — fall through

    $rows = array();
    foreach ( (array) ( $res['competitors'] ?? array() ) as $c ) {
        $d = $c['domain'] ?? '';
        if ( ! $d || $d === $domain ) continue;
        $visits   = intval( $c['organic_traffic'] );
        $keywords = intval( $c['organic_keywords'] );
        $shared   = intval( $c['common_keywords'] );
        if     ( $shared >= 50 && $visits >= 1000 ) $insight = 'Direct rival — high keyword overlap and strong traffic';
        elseif ( $shared >= 50 )                    $insight = 'Direct competitor — competes for many of your keywords';
        elseif ( $visits >= 5000 )                  $insight = 'Market leader — a large footprint to learn from';
        elseif ( $shared > 0 )                      $insight = 'Partial overlap — competes on some terms';
        else                                        $insight = 'Adjacent player';
        $rows[] = array( 'domain' => $d, 'visits' => $visits, 'keywords' => $keywords, 'shared' => $shared, 'insight' => $insight );
        if ( count( $rows ) >= 10 ) break;
    }

    // Fallbacks — competitors() finds nothing when the client's own site has a
    // thin ranking footprint (new/small sites). Use the competitors they named
    // at onboarding, else discover who ranks for their top keyword.
    if ( empty( $rows ) ) {
        global $wpdb;
        $ck = $wpdb->get_row( $wpdb->prepare(
            "SELECT competitors, seo_keywords, ads_keywords FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $uid ) );

        $row_from_domain = function ( $dom, $insight ) use ( $loc, $domain, $seo ) {
            $dom = preg_replace( '/^https?:\/\//', '', trim( (string) $dom ) );
            $dom = preg_replace( '/^www\./', '', $dom );
            $dom = preg_replace( '#/.*$#', '', $dom );
            if ( ! $dom || strpos( $dom, '.' ) === false || $dom === $domain ) return null;
            $rk = $seo::ranked_keywords( $dom, $loc, 100 );
            if ( isset( $rk['error'] ) || empty( $rk['ranked_keywords'] ) ) return null;
            $kws = $rk['ranked_keywords'];

            // Monthly organic visitors. The provider reports this directly, so
            // read it rather than multiplying total search volume by a made-up
            // share — the old 20%-of-volume guess was wrong by an order of
            // magnitude on any domain that doesn't rank near the top.
            $visits = 0;
            if ( method_exists( $seo, 'site_metrics' ) ) {
                $sm = $seo::site_metrics( $dom, $loc );
                if ( empty( $sm['error'] ) ) $visits = (int) ( $sm['organic_traffic'] ?? 0 );
            }
            if ( ! $visits ) {
                // Per-keyword traffic estimates, summed. Still the provider's
                // own numbers, just assembled from the rows we already hold.
                foreach ( $kws as $k ) $visits += intval( $k['traffic'] ?? 0 );
            }

            return array( 'domain' => $dom, 'visits' => $visits, 'keywords' => count( $kws ), 'shared' => 0, 'insight' => $insight );
        };

        // A) Competitors the customer named during onboarding.
        foreach ( array_filter( array_map( 'trim', explode( ',', $ck->competitors ?? '' ) ) ) as $nd ) {
            $r = $row_from_domain( $nd, 'Competitor you named — live keyword footprint' );
            if ( $r ) { $rows[] = $r; if ( count( $rows ) >= 8 ) break; }
        }

        // B) Still nothing? Whoever ranks page 1 for the terms they target.
        //
        // This used strtok() and so only ever looked at the FIRST keyword,
        // which for a client who listed five services meant the competitor
        // set reflected one of them. It now walks several terms and merges
        // the results, counting how many of the client's keywords each rival
        // ranks for so the most relevant surface first.
        if ( empty( $rows ) ) {
            $kw_raw  = (string) ( $ck->seo_keywords ?: $ck->ads_keywords ?: '' );
            $kw_list = array_slice( array_values( array_filter( array_map( 'trim',
                preg_split( '/[\n,;]+/', $kw_raw ) ) ) ), 0, 5 );

            $hits = array();   // domain => array( count, keywords[] )
            foreach ( $kw_list as $kw ) {
                $serp = $seo::serp( $kw, $loc, 10 );
                foreach ( (array) ( $serp['results'] ?? array() ) as $it ) {
                    $du = preg_replace( '/^www\./', '', (string) ( $it['domain'] ?? '' ) );
                    if ( ! $du || $du === $domain ) continue;
                    if ( ! isset( $hits[ $du ] ) ) $hits[ $du ] = array( 'n' => 0, 'kw' => array() );
                    $hits[ $du ]['n']++;
                    if ( count( $hits[ $du ]['kw'] ) < 3 ) $hits[ $du ]['kw'][] = $kw;
                }
            }
            // Most of the client's terms first — a domain ranking for four of
            // their five keywords is a real competitor; one that appears once
            // may be incidental.
            uasort( $hits, function ( $a, $b ) { return $b['n'] <=> $a['n']; } );

            foreach ( $hits as $du => $h ) {
                $label = $h['n'] > 1
                    ? 'Ranks page 1 for ' . $h['n'] . ' of your keywords'
                    : 'Ranks page 1 for “' . $h['kw'][0] . '”';
                $r = $row_from_domain( $du, $label );
                if ( $r ) { $rows[] = $r; if ( count( $rows ) >= 6 ) break; }
            }
        }
    }

    if ( empty( $rows ) ) {
        wp_send_json_error( $api_err
            ? 'Competitor data source error: ' . $api_err
            : 'No competitor data yet for ' . $domain . '. Add a few competitor URLs or target keywords in the profile, then run again.' );
    }

    /* The client's own line on the same table.
     *
     * A list of competitors with the client absent from it answers "who else
     * is out there" and not the question they actually asked, which is "where
     * am I". Their own figures come from the SAME provider on the SAME pull,
     * so the comparison is like with like — their measured analytics belong
     * on a separate line with its own label, never in this column beside
     * third-party estimates of everyone else.
     */
    $me = null;
    if ( method_exists( $seo, 'site_metrics' ) ) {
        $sm = $seo::site_metrics( $domain, $loc );
        if ( empty( $sm['error'] ) ) {
            $me = array(
                'domain'   => $domain,
                'visits'   => (int) ( $sm['organic_traffic'] ?? 0 ),
                'keywords' => (int) ( $sm['organic_keywords'] ?? 0 ),
                'shared'   => 0,
                'you'      => true,
                'insight'  => 'Your site, estimated on the same basis as the rows above',
            );
        }
    }
    if ( $me === null ) {
        $rk = $seo::ranked_keywords( $domain, $loc, 100 );
        if ( empty( $rk['error'] ) && ! empty( $rk['ranked_keywords'] ) ) {
            $v = 0;
            foreach ( $rk['ranked_keywords'] as $k ) $v += intval( $k['traffic'] ?? 0 );
            $me = array(
                'domain'   => $domain,
                'visits'   => $v,
                'keywords' => count( $rk['ranked_keywords'] ),
                'shared'   => 0,
                'you'      => true,
                'insight'  => 'Your site, estimated on the same basis as the rows above',
            );
        }
    }

    // Where they sit on that list. Reported as a position out of a named
    // total, because "3rd" with no denominator is not a fact.
    $place = null;
    if ( $me ) {
        $place = 1;
        foreach ( $rows as $r ) if ( (int) $r['visits'] > (int) $me['visits'] ) $place++;
    }

    $data = array(
        'domain' => $domain,
        'rows'   => $rows,
        'you'    => $me,
        'place'  => $place,
        'of'     => $me ? count( $rows ) + 1 : count( $rows ),
        'ran_at' => time(),
    );
    update_user_meta( $uid, 'six_comp_analysis_data', $data );
    update_user_meta( $uid, 'six_comp_analysis_at', time() );
    wp_send_json_success( array( 'locked' => false, 'ran_at' => time(), 'next_at' => time() + $window, 'data' => $data ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// SAVE MULTIPLE META IDS PER CLIENT
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_save_client_datasources', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    $client_id = intval($_POST['client_id']??0);
    if(!$client_id) wp_send_json_error('No client.');
    $allowed = array('six_meta_business_id','six_meta_ad_account_id','six_meta_pixel_id');
    foreach($allowed as $key){
        if(isset($_POST[$key])) update_user_meta($client_id,$key,sanitize_text_field($_POST[$key]));
    }
    wp_send_json_success();
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE A CUSTOMER — purge from the portal + database, keep Odoo untouched
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_delete_client', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error( array( 'message' => 'Permission denied.' ) );
    }
    $client_id = intval( $_POST['client_id'] ?? 0 );
    if ( ! $client_id )                          wp_send_json_error( array( 'message' => 'No customer specified.' ) );
    if ( $client_id === get_current_user_id() )  wp_send_json_error( array( 'message' => 'You cannot delete your own account.' ) );

    $user = get_userdata( $client_id );
    if ( ! $user )                               wp_send_json_error( array( 'message' => 'Customer not found (already deleted?).' ) );

    // Safety: only customer accounts may be deleted here — never an advisor,
    // sales user or administrator.
    if ( class_exists( 'Six_Roles' ) && ! Six_Roles::is_customer( $client_id ) ) {
        wp_send_json_error( array( 'message' => 'Only customer accounts can be deleted from here.' ) );
    }
    // Confirmation must match the account name (defence in depth alongside the UI).
    $confirm  = trim( sanitize_text_field( wp_unslash( $_POST['confirm_name'] ?? '' ) ) );
    if ( $confirm === '' || strcasecmp( $confirm, trim( $user->display_name ) ) !== 0 ) {
        wp_send_json_error( array( 'message' => 'Confirmation name did not match.' ) );
    }

    global $wpdb;
    $p = $wpdb->prefix;

    // AI chat messages hang off the client's threads — delete them first.
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}six_ai_messages WHERE thread_id IN ( SELECT id FROM {$p}six_ai_threads WHERE client_id = %d )",
        $client_id
    ) );
    // Tables keyed directly by the client. six_ai_playbooks is agency-wide and is
    // intentionally NOT touched.
    $by_client = array(
        'six_ai_threads', 'six_ai_outcomes', 'six_appointments', 'six_assignments',
        'six_client_services', 'six_client_kpis', 'six_metrics', 'six_recommendations',
        'six_reports',
    );
    foreach ( $by_client as $t ) {
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}{$t} WHERE client_id = %d", $client_id ) );
    }
    // Tables keyed by user_id.
    foreach ( array( 'six_checkout_progress', 'six_notifications' ) as $t ) {
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}{$t} WHERE user_id = %d", $client_id ) );
    }
    // Direct messages in either direction.
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}six_messages WHERE sender_id = %d OR receiver_id = %d", $client_id, $client_id
    ) );

    // Finally remove the WordPress user itself — this also drops ALL of their
    // usermeta (data-source IDs, budget requests, onboarding meta, etc.).
    require_once ABSPATH . 'wp-admin/includes/user.php';
    $deleted = wp_delete_user( $client_id );
    if ( ! $deleted ) {
        wp_send_json_error( array( 'message' => 'Portal data was removed, but the user account could not be fully deleted. Contact an administrator.' ) );
    }

    wp_send_json_success( array(
        'message'  => 'Customer removed from the portal. Their Odoo record was kept.',
        'redirect' => home_url( '/advisor-portal/?tab=clients' ),
    ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// SYNC CLIENT TO ODOO ON DEMAND
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_sync_odoo_client', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    $client_id = intval($_POST['client_id']??0);
    if(!$client_id) wp_send_json_error('No client.');
    if(class_exists('Six_Odoo')) {
        $result = Six_Odoo::create_or_update_contact($client_id);
        wp_send_json_success(array('partner_id'=>$result));
    }
    wp_send_json_error('Odoo not configured.');
});

// ─────────────────────────────────────────────────────────────────────────────
// ADVISOR EDIT RECOMMENDATION
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_adv_edit_rec', function() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied.');
    }
    global $wpdb;
    $rec_id = intval($_POST['rec_id']??0);
    if(!$rec_id) wp_send_json_error('No rec.');
    $wpdb->update("{$wpdb->prefix}six_recommendations", array(
        'title'       => sanitize_text_field($_POST['title']??''),
        'description' => sanitize_textarea_field($_POST['description']??''),
    ), array('id'=>$rec_id));
    wp_send_json_success();
});

// ═════════════════════════════════════════════════════════════════════════════
// INTERNAL PRODUCT HUB — Shared issue tracker
//
// Storage: WordPress site option 'six_hub_issues' (JSON array).
// This means every team member hitting the page reads the SAME data from the DB.
//
// Nonce:   'six_hub_nonce' — generated fresh per page load in internal-product-hub.php
//          Falls back to 'six_nonce' for backward compatibility.
//
// Access:  Advisors, Sales reps, and anyone with edit_posts capability.
//          All write operations are sanitized before storage.
//
// Actions: six_hub_get_issues    — read all issues
//          six_hub_save_issues   — write full issues array (append/update in JS)
//          six_hub_delete_issue  — delete single issue by ID
//          six_hub_update_status — update status of single issue by ID
// ═════════════════════════════════════════════════════════════════════════════

function six_hub_check_access() {
    // Any logged-in WordPress user may read/write the hub.
    // The page itself is already protected by WordPress login.
    return is_user_logged_in();
}

// ── Helper: verify hub nonce (accepts both hub-specific and legacy nonce) ──
function six_hub_verify_nonce() {
    $nonce = sanitize_text_field( $_POST['nonce'] ?? '' );
    // Accept the hub-specific nonce (generated by internal-process-page.php)
    if ( wp_verify_nonce( $nonce, 'six_hub_nonce' ) ) return true;
    // Also accept the main portal nonce for backward compatibility
    if ( wp_verify_nonce( $nonce, 'six_nonce' ) ) return true;
    // If both fail, return a clear JSON error (not WordPress's die())
    wp_send_json_error( array(
        'message' => 'Session expired. Please refresh the page and try again.',
        'code'    => 'invalid_nonce',
    ), 403 );
}

// ── Helper: sanitize one issue from POST data ──────────────────────────────
function six_hub_sanitize_issue( $issue ) {
    return array(
        'id'       => intval( $issue['id'] ?? time() ),
        'type'     => in_array( $issue['type']??'', array('bug','suggestion') ) ? $issue['type'] : 'bug',
        'status'   => in_array( $issue['status']??'', array('open','in-progress','fixed') ) ? $issue['status'] : 'open',
        'title'    => sanitize_text_field( $issue['title']    ?? '' ),
        'section'  => sanitize_text_field( $issue['section']  ?? '' ),
        'desc'     => sanitize_textarea_field( $issue['desc'] ?? '' ),
        'steps'    => sanitize_textarea_field( $issue['steps'] ?? '' ),
        'severity' => in_array( $issue['severity']??'', array('low','medium','high') ) ? $issue['severity'] : 'medium',
        'reporter' => sanitize_text_field( $issue['reporter'] ?? '' ),
        'created'  => sanitize_text_field( $issue['created']  ?? '' ),
    );
}

// ── READ all issues ────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_hub_get_issues', function() {
    six_hub_verify_nonce();
    if ( ! six_hub_check_access() ) wp_send_json_error( 'Please log in to view issues.', 403 );
    $raw     = get_option( 'six_hub_issues', '[]' );
    $decoded = json_decode( $raw, true );
    wp_send_json_success( is_array($decoded) ? $decoded : array() );
});
// Not-logged-in users get a clear message
add_action( 'wp_ajax_nopriv_six_hub_get_issues', function() {
    wp_send_json_error( array('message'=>'Please log in to view issues.', 'code'=>'not_logged_in'), 403 );
});

// ── WRITE full issues array ────────────────────────────────────────────────
add_action( 'wp_ajax_six_hub_save_issues', function() {
    six_hub_verify_nonce();
    if ( ! six_hub_check_access() ) wp_send_json_error( 'Please log in to save issues.', 403 );

    $raw    = stripslashes( $_POST['issues'] ?? '[]' );
    $issues = json_decode( $raw, true );
    if ( ! is_array( $issues ) ) wp_send_json_error( 'Invalid data format.' );

    $clean = array_map( 'six_hub_sanitize_issue', $issues );
    update_option( 'six_hub_issues', wp_json_encode( $clean ), false );
    wp_send_json_success( array( 'count' => count($clean), 'saved' => true ) );
});
add_action( 'wp_ajax_nopriv_six_hub_save_issues', function() {
    wp_send_json_error( array('message'=>'Please log in to save issues.', 'code'=>'not_logged_in'), 403 );
});

// ── DELETE single issue by ID ──────────────────────────────────────────────
add_action( 'wp_ajax_six_hub_delete_issue', function() {
    six_hub_verify_nonce();
    if ( ! six_hub_check_access() ) wp_send_json_error( 'Access denied.', 403 );

    $id      = intval( $_POST['issue_id'] ?? 0 );
    $raw     = get_option( 'six_hub_issues', '[]' );
    $issues  = json_decode( $raw, true );
    if ( ! is_array($issues) ) wp_send_json_error('No issues.');

    $filtered = array_values( array_filter( $issues, fn($i) => intval($i['id'] ?? 0) !== $id ) );
    update_option( 'six_hub_issues', wp_json_encode($filtered), false );
    wp_send_json_success( array( 'deleted' => $id, 'remaining' => count($filtered) ) );
});

// ── UPDATE status of single issue ─────────────────────────────────────────
add_action( 'wp_ajax_six_hub_update_status', function() {
    six_hub_verify_nonce();
    if ( ! six_hub_check_access() ) wp_send_json_error( 'Access denied.', 403 );

    $id     = intval( $_POST['issue_id'] ?? 0 );
    $status = sanitize_key( $_POST['status'] ?? '' );
    if ( ! in_array( $status, array('open','in-progress','fixed'), true ) ) wp_send_json_error('Invalid status.');

    $raw    = get_option( 'six_hub_issues', '[]' );
    $issues = json_decode( $raw, true );
    if ( ! is_array($issues) ) wp_send_json_error('No issues.');

    $updated = false;
    foreach ( $issues as &$issue ) {
        if ( intval($issue['id'] ?? 0) === $id ) {
            $issue['status'] = $status;
            $updated = true;
            break;
        }
    }
    unset($issue);

    if ( ! $updated ) wp_send_json_error('Issue not found.');
    update_option( 'six_hub_issues', wp_json_encode($issues), false );
    wp_send_json_success( array( 'id' => $id, 'status' => $status ) );
});

// =============================================================================
// KPI MANAGEMENT — advisor-editable fields, customer dashboard
// Table: six_client_kpis (client_id, kpi_key, kpi_value, kpi_prev, updated_at)
// =============================================================================

// ── One-time table creation (?six_kpi_setup=1) ────────────────────────────
add_action('admin_init', function() {
    if ( ! current_user_can('manage_options') || empty($_GET['six_kpi_setup']) ) return;
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}six_client_kpis (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        client_id   BIGINT UNSIGNED NOT NULL,
        kpi_key     VARCHAR(60) NOT NULL,
        kpi_value   VARCHAR(255) NOT NULL DEFAULT '',
        kpi_prev    VARCHAR(255) NOT NULL DEFAULT '',
        updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY client_kpi (client_id, kpi_key),
        KEY idx_client (client_id)
    ) {$charset};";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    echo '<p style="font-family:monospace;padding:20px;color:#56D364">six_client_kpis table ready.</p>';
    exit;
});

// ── Advisor saves KPI values ──────────────────────────────────────────────
add_action('wp_ajax_six_save_client_kpi', function() {
    check_ajax_referer('six_nonce','nonce');
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied'); return;
    }
    global $wpdb;
    $client_id = intval($_POST['client_id'] ?? 0);
    $kpi_key   = sanitize_key($_POST['kpi_key'] ?? '');
    $kpi_value = sanitize_text_field($_POST['kpi_value'] ?? '');

    // The keys are the catalog's, not a list maintained by hand here. The
    // hand-maintained one had three keys no card reads and was missing every
    // Google Business and most Google Ads metrics, so a GMB client's advisor
    // had nothing they could set at all.
    if ( ! $client_id || ! $kpi_key || ! six_kpi_key_allowed( $kpi_key ) ) {
        wp_send_json_error('Invalid data'); return;
    }

    $tbl = $wpdb->prefix . 'six_client_kpis';
    if ( function_exists('six_table_exists') && ! six_table_exists( $tbl ) ) {
        // Saying "Saved — customer dashboard updated" into a table that isn't
        // there is how this went unnoticed for months.
        wp_send_json_error('The KPI table is missing. Open any WordPress admin page once to build it, then try again.');
        return;
    }

    // Fetch current value to store as prev
    $current = $wpdb->get_var($wpdb->prepare(
        "SELECT kpi_value FROM {$tbl} WHERE client_id=%d AND kpi_key=%s",
        $client_id, $kpi_key
    ));

    $written = $wpdb->replace( $tbl, array(
        'client_id'  => $client_id,
        'kpi_key'    => $kpi_key,
        'kpi_value'  => $kpi_value,
        'kpi_prev'   => $current ?: '',
        'updated_at' => current_time('mysql'),
    ));
    if ( $written === false ) {
        error_log( '6ix KPI: could not save ' . $kpi_key . ' for client ' . $client_id . ' — ' . $wpdb->last_error );
        wp_send_json_error( 'Could not save: ' . ( $wpdb->last_error ?: 'the database refused the write.' ) );
        return;
    }

    // Log to Odoo if lead exists
    if ( class_exists('Six_Odoo') ) {
        $lead_id = intval(get_user_meta($client_id,'six_odoo_lead_id',true));
        if ($lead_id) {
            Six_Odoo::post_note($lead_id,
                "Advisor updated KPI: " . six_kpi_label( $kpi_key ) . "\n" .
                "Previous: " . ($current ?: 'none') . "\n" .
                "New value: {$kpi_value}\n" .
                "Updated at: " . current_time('mysql')
            );
        }
    }

    wp_send_json_success(array('saved' => true, 'prev' => $current ?: ''));
});

/**
 * Is this a metric an advisor is allowed to set?
 *
 * Every catalog metric for every service, plus the client-level ones — not
 * narrowed to the client's active services, because an advisor setting a
 * figure for a service that is about to be activated is normal.
 */
function six_kpi_key_allowed( $key ) {
    if ( ! class_exists( 'Six_Dash_Metrics' ) ) return false;
    $all = Six_Dash_Metrics::editable_metrics(
        array_keys( Six_Dash_Metrics::catalog() ), true
    );
    return isset( $all[ $key ] );
}

/** A metric's human label, for notes and messages. */
function six_kpi_label( $key ) {
    if ( ! class_exists( 'Six_Dash_Metrics' ) ) return $key;
    $all = Six_Dash_Metrics::editable_metrics( array_keys( Six_Dash_Metrics::catalog() ), true );
    return $all[ $key ]['label'] ?? $key;
}

// ── Get all KPIs for a client (advisor dashboard) ─────────────────────────
add_action('wp_ajax_six_get_client_kpis', function() {
    check_ajax_referer('six_nonce','nonce');
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied'); return;
    }
    global $wpdb;
    $client_id = intval($_POST['client_id'] ?? 0);
    if (!$client_id) { wp_send_json_error('Missing client_id'); return; }
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT kpi_key, kpi_value, kpi_prev, updated_at FROM {$wpdb->prefix}six_client_kpis WHERE client_id=%d",
        $client_id
    ));
    $data = array();
    foreach ($rows as $r) $data[$r->kpi_key] = array('value'=>$r->kpi_value,'prev'=>$r->kpi_prev,'updated'=>$r->updated_at);
    wp_send_json_success($data);
});

// =============================================================================
// ADVISOR: COMPLETE ONBOARDING FOR CUSTOMER
// =============================================================================
add_action('wp_ajax_six_advisor_complete_onboarding', 'six_advisor_complete_onboarding');

function six_advisor_complete_onboarding() {
    check_ajax_referer('six_nonce', 'nonce');
    // Previous check (!manage_options && !class_exists) was always false —
    // it never denied anyone.
    if ( ! Six_Roles::is_advisor() && ! current_user_can('manage_options') ) {
        wp_send_json_error('Permission denied'); return;
    }

    $client_id     = intval( $_POST['client_id']      ?? 0 );
    $services      = sanitize_text_field( $_POST['services']        ?? '' );
    $budget        = intval( $_POST['budget']          ?? 0 );
    $payment_note  = sanitize_text_field( $_POST['payment_method']  ?? '' );
    $notes         = sanitize_textarea_field( $_POST['notes']       ?? '' );
    $send_login    = ! empty( $_POST['send_login'] ) && $_POST['send_login'] !== '0';

    if ( ! $client_id ) { wp_send_json_error('No client ID'); return; }
    $client = get_userdata( $client_id );
    if ( ! $client ) { wp_send_json_error('Client account not found'); return; }

    global $wpdb;

    // 1. Update checkout_progress + completion flags (mirror the customer flow)
    $wpdb->update(
        $wpdb->prefix . 'six_checkout_progress',
        array(
            'platforms'   => $services,
            'mktg_budget' => $budget,
            'step'        => 5,
            'score'       => 100,
            'completed'   => 1,
            'updated_at'  => current_time('mysql'),
        ),
        array('user_id' => $client_id)
    );
    update_user_meta($client_id, 'six_checkout_completed', 1);
    update_user_meta($client_id, 'six_checkout_step', 5);
    update_user_meta($client_id, 'six_checkout_score', 100);

    // 2. Create the selected service records so they appear in both dashboards.
    $svc_names = array(
        'google-ads'      => 'Google Ads',
        'seo'             => 'SEO',
        'social-media'    => 'Social Media Marketing',
        'brand-dev'       => 'Brand Development',
        'website'         => 'Website Development',
        'google-business' => 'GMB',
    );
    $svc_slugs = array_filter( array_map( 'trim', explode( ',', $services ) ) );
    $per_svc   = count($svc_slugs) ? intval( round( $budget / count($svc_slugs) ) ) : 0;
    foreach ( $svc_slugs as $slug ) {
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND service_slug=%s",
            $client_id, $slug ) );
        if ( $exists ) {
            // Activate an existing (pending) row.
            $wpdb->update( "{$wpdb->prefix}six_client_services",
                array( 'status' => 'active', 'budget' => $per_svc ),
                array( 'id' => $exists ) );
        } else {
            $wpdb->insert( "{$wpdb->prefix}six_client_services", array(
                'client_id'    => $client_id,
                'service_slug' => $slug,
                'service_name' => $svc_names[$slug] ?? ucwords( str_replace('-',' ',$slug) ),
                'status'       => 'active',
                'budget'       => $per_svc,
            ) );
        }
    }

    // 3. Generate fresh login credentials and email them to the customer.
    //    Call requesters often never set a password, so we set a new one and
    //    send it, guaranteeing they can log in.
    $new_password = '';
    if ( $send_login ) {
        $new_password = wp_generate_password( 12, false );
        wp_set_password( $new_password, $client_id ); // note: also clears sessions
        $login_url = home_url( '/portal/' );
        $svc_list  = array();
        foreach ( $svc_slugs as $slug ) $svc_list[] = $svc_names[$slug] ?? $slug;
        wp_mail(
            $client->user_email,
            'Your 6ix Developers account is ready',
            '<div style="font-family:Helvetica,Arial,sans-serif;max-width:560px;margin:0 auto;color:#1a1a2e">'
            . '<h2 style="color:#0f1428">Welcome to 6ix Developers</h2>'
            . '<p>Hi ' . esc_html( $client->first_name ?: $client->display_name ) . ',</p>'
            . '<p>Your account has been set up and your onboarding is complete. You can now log in to your client dashboard to track your growth, message your advisor, and manage your services.</p>'
            . '<table style="font-size:14px;line-height:1.9;margin:10px 0;background:#f6f8fc;border-radius:8px;padding:6px 14px">'
            . '<tr><td style="color:#666;padding-right:14px">Email</td><td><strong>' . esc_html( $client->user_email ) . '</strong></td></tr>'
            . '<tr><td style="color:#666;padding-right:14px">Password</td><td><strong>' . esc_html( $new_password ) . '</strong></td></tr>'
            . '</table>'
            . ( $svc_list ? '<p style="font-size:13px;color:#555">Services: ' . esc_html( implode( ', ', $svc_list ) ) . '</p>' : '' )
            . '<p style="margin:18px 0"><a href="' . esc_url( $login_url ) . '" style="display:inline-block;background:#FF6699;color:#fff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:8px">Log in to your dashboard</a></p>'
            . '<p style="font-size:12px;color:#888">For your security, change your password after your first login from Profile settings.</p>'
            . '<p style="font-size:12px;color:#999">— 6ix Developers</p></div>',
            array( 'Content-Type: text/html; charset=UTF-8' )
        );
        delete_user_meta( $client_id, 'six_temp_password' );
    }

    // 4. Move Odoo lead to Onboarding Submitted (out of Call Requested).
    if ( class_exists('Six_Odoo') ) {
        Six_Odoo::on_onboarding_completed(
            $client_id,
            $services,
            $budget,
            $payment_note && $payment_note !== '0'
        );

        $lead_id = intval(get_user_meta($client_id, 'six_odoo_lead_id', true));
        if ($lead_id) {
            $advisor  = get_userdata(get_current_user_id());
            $adv_name = $advisor ? $advisor->display_name : 'Advisor';
            Six_Odoo::post_note(
                $lead_id,
                "Onboarding completed by advisor ({$adv_name}).\n"
                . ( $payment_note ? "Payment: {$payment_note}\n" : '' )
                . ( $send_login ? "Login credentials emailed to customer.\n" : '' )
                . ( $notes ? "Notes: {$notes}" : '' )
            );
        }
    }

    // 5. Notify the customer in-portal too.
    if ( class_exists('Six_Notifications') ) {
        Six_Notifications::create( array(
            'user_id'    => $client_id,
            'type'       => 'onboarding_completed',
            'title'      => 'Your account is ready',
            'message'    => 'Your onboarding is complete and your services are active. Welcome aboard!',
            'action_url' => home_url('/portal/'),
        ) );
    }

    error_log("6ix Advisor: completed onboarding for client={$client_id} by advisor=" . get_current_user_id() . " login_sent=" . ($send_login?'yes':'no'));
    wp_send_json_success(array(
        'message'      => 'Onboarding completed.' . ( $send_login ? ' Login details emailed to the customer.' : '' ),
        'login_sent'   => $send_login,
        'password'     => $send_login ? $new_password : '', // shown to advisor as a fallback
        'client_email' => $client->user_email,
    ));
}


// ── Update service budget (advisor) ─────────────────────────────────────
add_action('wp_ajax_six_adv_update_service_budget','six_adv_update_service_budget');
function six_adv_update_service_budget(){
    check_ajax_referer('six_nonce','nonce');
    // Allow advisors and admins
    $is_allowed = ( class_exists('Six_Roles') && Six_Roles::is_advisor() )
                  || current_user_can('manage_options')
                  || current_user_can('six_advisor');
    if ( ! $is_allowed ) wp_send_json_error('Permission denied — not an advisor');
    global $wpdb;
    $client_id  = intval($_POST['client_id']??0);
    $service_id = intval($_POST['service_id']??0);
    $budget     = intval($_POST['budget']??0);
    if(!$client_id||!$service_id) wp_send_json_error('Invalid data');
    $wpdb->update("{$wpdb->prefix}six_client_services",array('budget'=>$budget),array('id'=>$service_id,'client_id'=>$client_id));
    // Update total budget in checkout
    $total = $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(budget),0) FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'",$client_id));
    $wpdb->update("{$wpdb->prefix}six_checkout_progress",array('mktg_budget'=>intval($total)),array('user_id'=>$client_id));
    wp_send_json_success();
}

// End of six-portal AJAX handlers

// ── Default advisor ──────────────────────────────────────────────────────
add_action('wp_ajax_six_get_default_advisor',        'six_get_default_advisor');
add_action('wp_ajax_nopriv_six_get_default_advisor', 'six_get_default_advisor');
function six_get_default_advisor(){
    $email   = get_option('six_default_advisor_email','musab@6ixdevelopers.com');
    $advisor = get_user_by('email',$email);
    if(!$advisor) $advisor = get_users(array('role'=>'six_advisor','number'=>1))[0]??null;
    if(!$advisor) wp_send_json_error('No advisor');
    wp_send_json_success(array(
        'first_name'  => $advisor->first_name,
        'last_name'   => $advisor->last_name,
        'email'       => $advisor->user_email,
        'title'       => get_user_meta($advisor->ID,'six_title',true)?:'Account Manager',
        'avatar_url'  => get_avatar_url($advisor->ID,array('size'=>80)),
        'specialties' => get_user_meta($advisor->ID,'six_specialties',true)?:'',
    ));
}

// ═════════════════════════════════════════════════════════════════════════
// WEBSITE PROJECT — delivery milestones + the maintenance add-on
// Both are advisor-controlled. A customer can see their progress bar and,
// when it's switched on, the maintenance line under their services, but they
// can never set either themselves.
// ═════════════════════════════════════════════════════════════════════════

/** Shared guard for every website-project write. */
function six_website_project_guard() {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $ok = ( class_exists( 'Six_Roles' ) && Six_Roles::is_advisor() ) || current_user_can( 'manage_options' );
    if ( ! $ok ) { wp_send_json_error( 'Permission denied' ); }
    $client_id = intval( $_POST['client_id'] ?? 0 );
    if ( ! $client_id || ! get_userdata( $client_id ) ) { wp_send_json_error( 'Unknown client' ); }
    return $client_id;
}

// Add a milestone (or seed the default list when there is none yet).
add_action( 'wp_ajax_six_website_milestone_add', function () {
    global $wpdb;
    $client_id = six_website_project_guard();
    $title     = sanitize_text_field( $_POST['title'] ?? '' );

    if ( $title === '' ) {
        // No title means "set this project up with the standard milestones".
        $seeded = Six_Website_Project::seed( $client_id );
        if ( ! $seeded ) { wp_send_json_error( 'This project already has milestones.' ); }
        wp_send_json_success( array( 'milestones' => Six_Website_Project::milestones( $client_id ) ) );
    }

    $next = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(MAX(sort_order),-1)+1 FROM {$wpdb->prefix}six_website_milestones WHERE client_id=%d",
        $client_id
    ) );
    $wpdb->insert( $wpdb->prefix . 'six_website_milestones', array(
        'client_id'  => $client_id,
        'title'      => $title,
        'status'     => 'pending',
        'sort_order' => $next,
        'updated_by' => get_current_user_id(),
    ) );
    wp_send_json_success( array( 'milestones' => Six_Website_Project::milestones( $client_id ) ) );
} );

// Flip one milestone between pending and done.
add_action( 'wp_ajax_six_website_milestone_toggle', function () {
    global $wpdb;
    $client_id = six_website_project_guard();
    $id        = intval( $_POST['milestone_id'] ?? 0 );
    $tbl       = $wpdb->prefix . 'six_website_milestones';

    // Scope the lookup to this client so an id from another client's project
    // can't be flipped by passing a mismatched pair.
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tbl} WHERE id=%d AND client_id=%d", $id, $client_id ) );
    if ( ! $row ) { wp_send_json_error( 'Milestone not found' ); }

    $done = $row->status !== 'done';
    $wpdb->update( $tbl, array(
        'status'       => $done ? 'done' : 'pending',
        'completed_at' => $done ? current_time( 'mysql' ) : null,
        'updated_by'   => get_current_user_id(),
    ), array( 'id' => $id ) );

    $progress = Six_Website_Project::progress( $client_id );
    if ( class_exists( 'Six_Odoo' ) ) {
        $lead_id = intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) );
        if ( $lead_id ) {
            Six_Odoo::post_note( $lead_id, 'Website milestone ' . ( $done ? 'completed' : 'reopened' )
                . ': ' . $row->title . ' (' . $progress['done'] . '/' . $progress['total'] . ')' );
        }
    }
    wp_send_json_success( array( 'milestones' => Six_Website_Project::milestones( $client_id ), 'progress' => $progress ) );
} );

// Remove a milestone.
add_action( 'wp_ajax_six_website_milestone_delete', function () {
    global $wpdb;
    $client_id = six_website_project_guard();
    $id        = intval( $_POST['milestone_id'] ?? 0 );
    $wpdb->delete( $wpdb->prefix . 'six_website_milestones', array( 'id' => $id, 'client_id' => $client_id ) );
    wp_send_json_success( array( 'milestones' => Six_Website_Project::milestones( $client_id ) ) );
} );

// Turn the recurring website-maintenance add-on on or off.
add_action( 'wp_ajax_six_website_maintenance_set', function () {
    $client_id = six_website_project_guard();
    $on  = ! empty( $_POST['enabled'] ) && $_POST['enabled'] !== '0';
    $fee = isset( $_POST['fee'] ) ? floatval( $_POST['fee'] ) : null;
    Six_Website_Project::set_maintenance( $client_id, $on, $fee );
    wp_send_json_success( array(
        'enabled' => Six_Website_Project::maintenance_on( $client_id ),
        'fee'     => Six_Website_Project::maintenance_fee( $client_id ),
    ) );
} );

// ═════════════════════════════════════════════════════════════════════════
// SEO QUESTIONNAIRE — the post-signup form in the customer portal
// Saves as the client goes, so a half-finished questionnaire is never lost.
// ═════════════════════════════════════════════════════════════════════════
add_action( 'wp_ajax_six_save_questionnaire', function () {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! function_exists( 'six_seo_questionnaire_save' ) ) { wp_send_json_error( 'Questionnaire unavailable' ); }

    $client_id = get_current_user_id();
    // An advisor filling it in on a call, on the client's behalf.
    $for = intval( $_POST['client_id'] ?? 0 );
    if ( $for && $for !== $client_id ) {
        $staff = ( class_exists( 'Six_Roles' ) && Six_Roles::is_advisor() ) || current_user_can( 'manage_options' );
        if ( ! $staff ) { wp_send_json_error( 'Permission denied' ); }
        $client_id = $for;
    }
    if ( ! $client_id ) { wp_send_json_error( 'Not signed in' ); }

    $answers = $_POST['answers'] ?? array();
    if ( is_string( $answers ) ) $answers = json_decode( wp_unslash( $answers ), true );
    if ( ! is_array( $answers ) ) { wp_send_json_error( 'Nothing to save' ); }

    $result = six_seo_questionnaire_save( $client_id, $answers );
    $slugs  = six_questionnaire_answerable_slugs( $client_id );

    wp_send_json_success( array(
        'saved'    => $result['saved'],
        'rejected' => $result['rejected'],
        // Answers the database would not take. Reported rather than swallowed,
        // so the form can say which one instead of "all answers saved".
        'failed'   => $result['failed'],
        'progress' => six_seo_questionnaire_progress( $client_id, $slugs, 'strategy' ),
    ) );
} );

/**
 * Hand the questionnaire in. Validates every question the client is being
 * asked, and only then marks it submitted and tells the advisor.
 */
add_action( 'wp_ajax_six_submit_questionnaire', function () {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! function_exists( 'six_submit_strategy_questionnaire' ) ) { wp_send_json_error( 'Questionnaire unavailable' ); }

    $client_id = get_current_user_id();
    $for = intval( $_POST['client_id'] ?? 0 );
    if ( $for && $for !== $client_id ) {
        $staff = ( class_exists( 'Six_Roles' ) && Six_Roles::is_advisor() ) || current_user_can( 'manage_options' );
        if ( ! $staff ) { wp_send_json_error( 'Permission denied' ); }
        $client_id = $for;
    }
    if ( ! $client_id ) { wp_send_json_error( 'Not signed in' ); }

    // Save whatever came with the submission first, so a client who fills the
    // last box and goes straight for Submit isn't told it's still blank.
    $answers = $_POST['answers'] ?? array();
    if ( is_string( $answers ) ) $answers = json_decode( wp_unslash( $answers ), true );
    $failed = array();
    if ( is_array( $answers ) && $answers ) {
        $failed = six_seo_questionnaire_save( $client_id, $answers )['failed'];
    }

    $out = six_submit_strategy_questionnaire( $client_id );
    $out['failed'] = $failed;
    if ( ! $out['ok'] ) { wp_send_json_error( $out ); }
    wp_send_json_success( $out );
} );

/**
 * Save from the public questionnaire link. Authenticated by the link's own
 * token rather than a session — the client has no reason to be logged in.
 *
 * Both the token AND a nonce bound to that client must check out, and the
 * token must resolve to the same client the form claims to be for, so a valid
 * link for one client can't be used to write another's answers.
 */
add_action( 'wp_ajax_nopriv_six_save_questionnaire_public', 'six_save_questionnaire_public' );
add_action( 'wp_ajax_six_save_questionnaire_public',        'six_save_questionnaire_public' );
function six_save_questionnaire_public() {
    if ( ! function_exists( 'six_seo_questionnaire_save' ) ) { wp_send_json_error( 'Questionnaire unavailable' ); }

    $claimed = intval( $_POST['client_id'] ?? 0 );
    $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
    $nonce   = sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) );

    if ( ! $claimed || ! wp_verify_nonce( $nonce, 'six_questionnaire_public_' . $claimed ) ) {
        wp_send_json_error( 'This page has expired — please reload it.' );
    }

    $client_id = $token ? six_questionnaire_token_client( $token ) : 0;

    // A signed-in customer may also be filling it in without a token.
    if ( ! $client_id && is_user_logged_in() && get_current_user_id() === $claimed ) {
        $client_id = $claimed;
    }
    if ( ! $client_id || $client_id !== $claimed ) {
        wp_send_json_error( 'This questionnaire link is no longer valid.' );
    }

    $answers = $_POST['answers'] ?? array();
    if ( is_string( $answers ) ) $answers = json_decode( wp_unslash( $answers ), true );
    if ( ! is_array( $answers ) ) { wp_send_json_error( 'Nothing to save' ); }

    $result = six_seo_questionnaire_save( $client_id, $answers );
    $slugs  = six_questionnaire_answerable_slugs( $client_id );

    wp_send_json_success( array(
        'saved'    => $result['saved'],
        'failed'   => $result['failed'],
        'progress' => six_seo_questionnaire_progress( $client_id, $slugs, 'strategy' ),
    ) );
}

/**
 * Hand in from the public link — same token-and-nonce check as the save above,
 * because submitting is a write too.
 */
add_action( 'wp_ajax_nopriv_six_submit_questionnaire_public', 'six_submit_questionnaire_public' );
add_action( 'wp_ajax_six_submit_questionnaire_public',        'six_submit_questionnaire_public' );
function six_submit_questionnaire_public() {
    if ( ! function_exists( 'six_submit_strategy_questionnaire' ) ) { wp_send_json_error( 'Questionnaire unavailable' ); }

    $claimed = intval( $_POST['client_id'] ?? 0 );
    $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
    $nonce   = sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) );

    if ( ! $claimed || ! wp_verify_nonce( $nonce, 'six_questionnaire_public_' . $claimed ) ) {
        wp_send_json_error( array( 'error' => 'This page has expired — please reload it.' ) );
    }

    $client_id = $token ? six_questionnaire_token_client( $token ) : 0;
    if ( ! $client_id && is_user_logged_in() && get_current_user_id() === $claimed ) {
        $client_id = $claimed;
    }
    if ( ! $client_id || $client_id !== $claimed ) {
        wp_send_json_error( array( 'error' => 'This questionnaire link is no longer valid.' ) );
    }

    $answers = $_POST['answers'] ?? array();
    if ( is_string( $answers ) ) $answers = json_decode( wp_unslash( $answers ), true );
    $failed = array();
    if ( is_array( $answers ) && $answers ) {
        $failed = six_seo_questionnaire_save( $client_id, $answers )['failed'];
    }

    $out = six_submit_strategy_questionnaire( $client_id );
    $out['failed'] = $failed;
    if ( ! $out['ok'] ) { wp_send_json_error( $out ); }
    wp_send_json_success( $out );
}

/** Advisor mints (or rotates) a client's shareable questionnaire link. */
add_action( 'wp_ajax_six_questionnaire_link', function () {
    check_ajax_referer( 'six_nonce', 'nonce' );
    $ok = ( class_exists( 'Six_Roles' ) && Six_Roles::is_advisor() ) || current_user_can( 'manage_options' );
    if ( ! $ok ) { wp_send_json_error( 'Permission denied' ); }

    $client_id = intval( $_POST['client_id'] ?? 0 );
    if ( ! $client_id || ! get_userdata( $client_id ) ) { wp_send_json_error( 'Unknown client' ); }

    // Generating a link is how the strategy questionnaire gets issued — the
    // advisor does it once the audit has been reviewed and the client wants
    // to proceed. Until then the client never sees these questions.
    six_issue_strategy_questionnaire( $client_id );

    // Always rotates: we only keep the hash, so an existing link's URL can't
    // be shown again. Sending a new one invalidates the old.
    $link = six_questionnaire_link( $client_id, true );

    if ( class_exists( 'Six_Odoo' ) ) {
        $lead = intval( get_user_meta( $client_id, 'six_odoo_lead_id', true ) );
        if ( $lead ) Six_Odoo::post_note( $lead, 'Questionnaire link generated for the client (previous link, if any, is now invalid).' );
    }
    wp_send_json_success( array( 'link' => $link, 'expires_days' => SIX_Q_TOKEN_DAYS ) );
} );

// ─────────────────────────────────────────────────────────────────────────────
// ADVISOR → CONNECT CLAUDE — mint and revoke API tokens.
//
// Advisors do not have WP Admin, so connecting a Claude session previously
// meant asking an administrator to mint a token. These two handlers let them
// do it themselves from the advisor dashboard.
//
// The plaintext is returned exactly once and never stored; only a SHA-256
// hash is kept, so a lost token can be revoked but never recovered.
// ─────────────────────────────────────────────────────────────────────────────
add_action( 'wp_ajax_six_advisor_create_token', function () {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Permission denied.' );
    }
    if ( ! class_exists( 'Six_Profile_API' ) ) {
        wp_send_json_error( 'The profile API is not available on this site.' );
    }
    $label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
    $scope = ( ( $_POST['scope'] ?? 'read' ) === 'write' ) ? 'write' : 'read';
    if ( $label === '' ) wp_send_json_error( 'Give the token a name so it can be identified later.' );

    // Who minted it, kept in the label: the token list is shared across
    // advisors, and "Claude" twice with no owner is impossible to audit.
    $me = wp_get_current_user();
    if ( $me && $me->display_name ) $label .= ' (' . $me->display_name . ')';

    $plain = Six_Profile_API::create_token( $label, $scope );
    if ( ! $plain ) wp_send_json_error( 'Could not create the token.' );

    wp_send_json_success( array( 'token' => $plain, 'scope' => $scope, 'label' => $label ) );
} );

add_action( 'wp_ajax_six_advisor_revoke_token', function () {
    check_ajax_referer( 'six_nonce', 'nonce' );
    if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Permission denied.' );
    }
    if ( ! class_exists( 'Six_Profile_API' ) ) {
        wp_send_json_error( 'The profile API is not available on this site.' );
    }
    $id = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) );
    if ( $id === '' ) wp_send_json_error( 'No token specified.' );
    Six_Profile_API::revoke_token( $id );
    wp_send_json_success();
} );

/* ─────────────────────────────────────────────────────────────────────────
 * Claude's figures, and the work log
 *
 * Two sources of truth now meet on the advisor's screen: numbers pulled from
 * a connected account, and numbers a Claude session read while doing the work.
 * The second kind never reaches the customer on its own — it waits here until
 * the person who answers for this client accepts it and sets a target. That
 * review step is the whole design, not a formality.
 * ───────────────────────────────────────────────────────────────────────── */

/** Pending proposals for a client, so the panel can render them. */
add_action( 'wp_ajax_six_list_proposals', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_success( array( 'proposals' => array() ) );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	$slug      = sanitize_key( $_POST['service_slug'] ?? '' );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );

	wp_send_json_success( array(
		'proposals' => Six_Tracking::proposals( $client_id, 'pending', $slug ),
	) );
} );

/**
 * Accept a proposal: write the figure onto the dashboard and set its target.
 *
 * Writes to both tables on purpose. six_client_kpis is what the customer's
 * stat cards read; six_metrics is what the service page's detail rows read.
 * Filling only one is how an advisor's number used to stop at the advisor's
 * own screen.
 */
add_action( 'wp_ajax_six_accept_proposal', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_error( 'Tracking is not available on this site.' );
	global $wpdb;

	$id        = intval( $_POST['proposal_id'] ?? 0 );
	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $id || ! $client_id ) wp_send_json_error( 'Missing proposal or client.' );

	$tbl = Six_Tracking::proposals_table();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tbl} WHERE id=%d AND client_id=%d", $id, $client_id ) );
	if ( ! $row ) wp_send_json_error( 'That proposal no longer exists.' );

	// The advisor can change anything before accepting; what they submit wins
	// over what was proposed, because they are the one standing behind it.
	$current  = sanitize_text_field( wp_unslash( $_POST['current_value']  ?? $row->current_value ) );
	$previous = sanitize_text_field( wp_unslash( $_POST['previous_value'] ?? $row->previous_value ) );
	$target   = sanitize_text_field( wp_unslash( $_POST['target_value']   ?? $row->suggested_target ) );
	$label    = sanitize_text_field( wp_unslash( $_POST['label'] ?? $row->label ) );
	if ( $current === '' ) wp_send_json_error( 'A figure is required before this can be accepted.' );

	$failed = array();
	$wpdb->suppress_errors( true );

	// 1. The stat cards, keyed. Only for keys the catalog knows.
	if ( $row->metric_key && function_exists( 'six_kpi_key_allowed' ) && six_kpi_key_allowed( $row->metric_key ) ) {
		$ktbl = $wpdb->prefix . 'six_client_kpis';
		if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $ktbl ) ) {
			$failed['kpi'] = 'The KPI table is missing — open any WordPress admin page once to build it.';
		} else {
			$ok = $wpdb->replace( $ktbl, array(
				'client_id'  => $client_id,
				'kpi_key'    => $row->metric_key,
				'kpi_value'  => $current,
				'kpi_prev'   => $previous,
				'updated_at' => current_time( 'mysql' ),
			) );
			if ( $ok === false ) $failed['kpi'] = $wpdb->last_error ?: 'the stat-card write failed';
		}
	}

	// 2. The service detail rows, by label, with the target.
	$mtbl = $wpdb->prefix . 'six_metrics';
	if ( function_exists( 'six_table_exists' ) && ! six_table_exists( $mtbl ) ) {
		$failed['metric'] = 'The metrics table is missing.';
	} else {
		$data = array(
			'client_id'      => $client_id,
			'service_slug'   => $row->service_slug,
			'label'          => $label,
			'previous_value' => $previous,
			'current_value'  => $current,
			'target_value'   => $target,
			'unit'           => $row->unit,
			'updated_at'     => current_time( 'mysql' ),
		);
		$existing = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$mtbl} WHERE client_id=%d AND service_slug=%s AND label=%s",
			$client_id, $row->service_slug, $label
		) );
		$ok = $existing
			? $wpdb->update( $mtbl, $data, array( 'id' => (int) $existing ) )
			: $wpdb->insert( $mtbl, $data );
		if ( $ok === false ) $failed['metric'] = $wpdb->last_error ?: 'the detail-row write failed';
	}
	$wpdb->suppress_errors( false );

	// Only mark it resolved if something actually landed. A proposal marked
	// accepted whose write failed is the worst of both: gone from the queue
	// and absent from the dashboard.
	if ( count( $failed ) >= ( $row->metric_key ? 2 : 1 ) ) {
		wp_send_json_error( implode( ' ', $failed ) );
	}
	Six_Tracking::resolve_proposal( $id, 'accepted' );

	wp_send_json_success( array(
		'accepted' => true,
		'partial'  => $failed ? implode( ' ', $failed ) : '',
		'message'  => $failed
			? 'Saved, but not everywhere: ' . implode( ' ', $failed )
			: 'Saved. The customer sees this now.',
	) );
} );

/** Dismiss a proposal without writing it anywhere. */
add_action( 'wp_ajax_six_dismiss_proposal', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_error( 'Tracking is not available on this site.' );
	$id = intval( $_POST['proposal_id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( 'Missing proposal.' );
	if ( ! Six_Tracking::resolve_proposal( $id, 'dismissed' ) ) wp_send_json_error( 'Could not dismiss it.' );
	wp_send_json_success( array( 'dismissed' => true ) );
} );

/**
 * Log work done by hand.
 *
 * Claude logs what it changes through the connector; this is for everything
 * an advisor or developer did themselves. The customer's optimization-proof
 * section reads both the same way, which is the point — it should show the
 * work, not the tool that happened to do it.
 */
add_action( 'wp_ajax_six_log_work', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_error( 'Tracking is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );

	$count = max( 1, min( 500, intval( $_POST['count'] ?? 1 ) ) );
	$base  = array(
		'service_slug' => sanitize_key( $_POST['service_slug'] ?? '' ),
		'category'     => sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) ),
		'action'       => sanitize_text_field( wp_unslash( $_POST['action_type'] ?? 'changed' ) ),
		'entity'       => sanitize_text_field( wp_unslash( $_POST['entity'] ?? '' ) ),
		'title'        => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
		'detail'       => sanitize_textarea_field( wp_unslash( $_POST['detail'] ?? '' ) ),
		'before_value' => sanitize_textarea_field( wp_unslash( $_POST['before_value'] ?? '' ) ),
		'after_value'  => sanitize_textarea_field( wp_unslash( $_POST['after_value'] ?? '' ) ),
		'status'       => sanitize_key( $_POST['status'] ?? 'deployed' ),
		'verify_url'   => esc_url_raw( wp_unslash( $_POST['verify_url'] ?? '' ) ),
		'verify_how'   => sanitize_textarea_field( wp_unslash( $_POST['verify_how'] ?? '' ) ),
		'performed_at' => sanitize_text_field( wp_unslash( $_POST['performed_at'] ?? '' ) ),
		'approver'     => wp_get_current_user()->display_name,
		'origin'       => 'advisor',
	);
	if ( $base['title'] === '' ) wp_send_json_error( 'Give it a title — one line somebody reading the dashboard would understand.' );

	// A bulk count exists because real work arrives in batches: "44 image alt
	// attributes added" is one action, not 44 forms. The rows are identical
	// apart from a sequence, so the rollup counts them correctly.
	$saved = 0; $error = '';
	for ( $i = 0; $i < $count; $i++ ) {
		$row = $base;
		if ( $count > 1 ) $row['title'] = $base['title'] . ' (' . ( $i + 1 ) . ' of ' . $count . ')';
		$r = Six_Tracking::log_work( $client_id, $row );
		if ( $r['ok'] ) $saved++;
		elseif ( ! $error ) $error = $r['error'];
	}

	if ( ! $saved ) wp_send_json_error( $error ?: 'Nothing was logged.' );
	wp_send_json_success( array(
		'logged'  => $saved,
		'message' => $saved === $count
			? ( $saved === 1 ? 'Logged.' : $saved . ' entries logged.' )
			: $saved . ' of ' . $count . ' logged. ' . $error,
	) );
} );

/** The work log for one client, for the advisor's own review. */
add_action( 'wp_ajax_six_get_work_log', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_success( array( 'entries' => array(), 'by_category' => array() ) );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	$slug      = sanitize_key( $_POST['service_slug'] ?? '' );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );

	wp_send_json_success( array(
		'entries'     => Six_Tracking::work_log( $client_id, array( 'service_slug' => $slug, 'limit' => 50 ) ),
		'by_category' => Six_Tracking::proof( $client_id, $slug ),
	) );
} );

/**
 * Backfill and refresh a client's daily history, on demand.
 *
 * The daily sync is a WP-Cron job, and WP-Cron only fires when somebody
 * visits the site. On a portal that nobody browses for a day, the job that
 * fills six_daily_metrics may not have run at all — and until it has, the
 * visitors chart falls back to its old modelled view and the advisor has no
 * way to tell whether the feature is broken or simply has no data yet.
 *
 * So: a button. It also reports what came back per source, including the
 * reason a source produced nothing, because "0 rows" and "Search Console says
 * you do not have access to that property" need different responses.
 */
add_action( 'wp_ajax_six_sync_tracking', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_error( 'Tracking is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );
	@set_time_limit( 180 );

	// A full backfill when asked for, otherwise the normal incremental window.
	$days = ! empty( $_POST['backfill'] ) ? 480 : 0;
	$res  = Six_Tracking::sync_client( $client_id, $days );

	$first = Six_Tracking::measurement_started( $client_id );
	$start = Six_Tracking::engagement_start( $client_id );

	// Can the "without us" line be drawn yet? This is the question the advisor
	// actually has, and it has a precise answer: enough readings from before
	// the engagement started to fit a trend on.
	$fit_note = '';
	if ( $first && $start ) {
		$before = 0;
		foreach ( Six_Tracking::daily( $client_id, 'gsc_clicks', 480 ) as $d ) {
			if ( $d['date'] < $start ) $before++;
		}
		if ( ! $before ) {
			foreach ( Six_Tracking::daily( $client_id, 'organic_sessions', 480 ) as $d ) {
				if ( $d['date'] < $start ) $before++;
			}
		}
		$fit_note = $before >= Six_Tracking::MIN_FIT_POINTS
			? 'The "without us" comparison can be drawn: ' . $before . ' days of history from before ' . $start . '.'
			: 'Only ' . $before . ' day(s) of history from before ' . $start . ', so the chart shows the measured line alone. '
			  . Six_Tracking::MIN_FIT_POINTS . ' are needed before a trend can honestly be fitted.';
	}

	wp_send_json_success( array(
		'daily_rows'  => $res['daily'],
		'page_rows'   => $res['pages'],
		'notes'       => $res['notes'],
		'first_day'   => $first,
		'start'       => $start,
		'fit_note'    => $fit_note,
		'message'     => $res['daily'] || $res['pages']
			? sprintf( '%d daily readings and %d page readings recorded.', $res['daily'], $res['pages'] )
			: 'Nothing came back. ' . ( $res['notes'] ? implode( ' ', $res['notes'] ) : 'No source is connected for this client.' ),
	) );
} );

/* ─────────────────────────────────────────────────────────────────────────
 * The task board
 *
 * An approved strategy becomes rows here: one per thing that has to be done,
 * across the engagement. Claude writes the plan through MCP, the advisor edits
 * and publishes it, and Claude reads it back to know what has already shipped.
 *
 * Tasks arrive unpublished on purpose. A generated plan is a draft until a
 * human has looked at the dates and the order; publishing is the deliberate
 * act that lets it count as a commitment.
 * ───────────────────────────────────────────────────────────────────────── */

/** The board for one client, grouped as the Reports tab renders it. */
add_action( 'wp_ajax_six_list_tasks', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tasks' ) ) wp_send_json_success( array( 'tasks' => array(), 'summary' => array(), 'statuses' => array() ) );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );
	$slug = sanitize_key( $_POST['service_slug'] ?? '' );

	wp_send_json_success( array(
		'tasks'    => Six_Tasks::all( $client_id, array(
			'service_slug' => $slug,
			'status'       => sanitize_key( $_POST['status'] ?? '' ),
			'phase'        => intval( $_POST['phase'] ?? 0 ),
		) ),
		'summary'  => Six_Tasks::summary( $client_id, $slug ),
		'statuses' => Six_Tasks::STATUSES,
		'meanings' => Six_Tasks::STATUS_MEANS,
	) );
} );

/**
 * Change one task.
 *
 * Reports the database's answer rather than its own optimism — the pattern
 * this codebase keeps getting wrong. A status that did not save must not look
 * like one that did, because the whole point of the board is that it says what
 * is true.
 */
add_action( 'wp_ajax_six_update_task', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tasks' ) ) wp_send_json_error( 'The task board is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	$task_id   = intval( $_POST['task_id'] ?? 0 );
	if ( ! $client_id || ! $task_id ) wp_send_json_error( 'Missing task.' );

	$fields = array();
	foreach ( array( 'status', 'title', 'detail', 'deliverable', 'entity', 'keyword',
	                 'category', 'assigned_to', 'notes' ) as $f ) {
		if ( isset( $_POST[ $f ] ) ) $fields[ $f ] = wp_unslash( $_POST[ $f ] );
	}
	foreach ( array( 'priority', 'month_no', 'sort_order' ) as $f ) {
		if ( isset( $_POST[ $f ] ) && $_POST[ $f ] !== '' ) $fields[ $f ] = intval( $_POST[ $f ] );
	}
	if ( isset( $_POST['due_date'] ) ) $fields['due_date'] = sanitize_text_field( wp_unslash( $_POST['due_date'] ) );

	$res = Six_Tasks::update( $client_id, $task_id, $fields );
	if ( ! $res['ok'] ) wp_send_json_error( $res['error'] );

	wp_send_json_success( array(
		'task_id' => $task_id,
		'summary' => Six_Tasks::summary( $client_id ),
		'message' => 'Saved.',
	) );
} );

/** Add one task by hand, for work the strategy did not foresee. */
add_action( 'wp_ajax_six_add_task', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tasks' ) ) wp_send_json_error( 'The task board is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	$title     = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );
	if ( $title === '' ) wp_send_json_error( 'A task needs a title.' );

	$res = Six_Tasks::create( $client_id, array( array(
		'title'        => $title,
		'service_slug' => sanitize_key( $_POST['service_slug'] ?? '' ),
		'category'     => sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) ),
		'detail'       => wp_kses_post( wp_unslash( $_POST['detail'] ?? '' ) ),
		'deliverable'  => sanitize_text_field( wp_unslash( $_POST['deliverable'] ?? '' ) ),
		'entity'       => sanitize_text_field( wp_unslash( $_POST['entity'] ?? '' ) ),
		'month_no'     => max( 1, intval( $_POST['month_no'] ?? 1 ) ),
		'priority'     => intval( $_POST['priority'] ?? 2 ),
		'due_date'     => sanitize_text_field( wp_unslash( $_POST['due_date'] ?? '' ) ),
	) ), 'advisor' );

	if ( ! $res['saved'] ) {
		wp_send_json_error( $res['failed'] ? reset( $res['failed'] ) : 'The task was not created.' );
	}
	wp_send_json_success( array( 'id' => $res['ids'][0] ?? 0, 'message' => 'Task added.' ) );
} );

/** Remove a task the advisor does not want on the plan. */
add_action( 'wp_ajax_six_delete_task', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tasks' ) ) wp_send_json_error( 'The task board is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	$task_id   = intval( $_POST['task_id'] ?? 0 );
	if ( ! $client_id || ! $task_id ) wp_send_json_error( 'Missing task.' );

	$res = Six_Tasks::delete( $client_id, $task_id );
	if ( ! $res['ok'] ) wp_send_json_error( $res['error'] );
	wp_send_json_success( array( 'task_id' => $task_id, 'summary' => Six_Tasks::summary( $client_id ) ) );
} );

/**
 * Publish the plan, or one phase of it.
 *
 * Publishing is what turns a draft into the timeline the client is shown, so
 * it reports how many rows actually changed. "Published" with nothing written
 * is exactly the failure this codebase keeps repeating.
 */
/**
 * Which BrightLocal location is this client?
 *
 * The Google Business metric pull is keyed on a numeric BrightLocal location
 * id, and until now nothing in the portal could set one — so the pull
 * answered "no BrightLocal location is linked" for every client, every time.
 * That is the failure this codebase keeps repeating: a feature gated on data
 * nobody could create.
 *
 * Rather than send an advisor into another product to copy an id out of a
 * URL, this asks BrightLocal what it holds and matches on the client's own
 * domain. An exact domain match is offered as the answer; anything else comes
 * back as a list to choose from, because picking the wrong location would
 * report another business's rankings as this client's.
 */
add_action( 'wp_ajax_six_find_bl_location', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_BrightLocal' ) || ! Six_BrightLocal::configured() ) {
		wp_send_json_error( 'BrightLocal is not configured — add the API key under 6ix Portal → Integrations.' );
	}

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );

	// The client's own domain, however it was stored.
	$site = (string) get_user_meta( $client_id, 'six_gsc_site', true );
	if ( ! $site ) {
		global $wpdb;
		$site = (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT website FROM {$wpdb->prefix}six_checkouts WHERE user_id=%d ORDER BY id DESC LIMIT 1", $client_id ) );
	}
	$host = strtolower( preg_replace( '#^www\.#i', '', (string) wp_parse_url(
		( strpos( $site, '//' ) === false ? 'https://' . $site : $site ), PHP_URL_HOST ) ) );

	$res = Six_BrightLocal::get( '/manage/v1/locations', array( 'num_per_page' => '15' ) );
	if ( ! empty( $res['error'] ) ) wp_send_json_error( 'BrightLocal: ' . $res['error'] );

	$items = $res['items'] ?? ( $res['data']['items'] ?? array() );
	if ( ! $items ) wp_send_json_error( 'BrightLocal answered, but this account holds no locations.' );

	$all = array(); $exact = null;
	foreach ( $items as $it ) {
		$lid = (int) ( $it['location_id'] ?? 0 );
		if ( ! $lid ) continue;
		$lhost = strtolower( preg_replace( '#^www\.#i', '', (string) wp_parse_url(
			(string) ( $it['website_url'] ?? '' ), PHP_URL_HOST ) ) );
		$row = array(
			'id'      => $lid,
			'name'    => sanitize_text_field( (string) ( $it['business_name'] ?? '' ) ),
			'city'    => sanitize_text_field( (string) ( $it['city'] ?? '' ) ),
			'website' => $lhost,
		);
		$all[] = $row;
		if ( $host && $lhost && $lhost === $host ) $exact = $row;
	}

	wp_send_json_success( array(
		'host'      => $host,
		'match'     => $exact,
		'locations' => $all,
	) );
} );

add_action( 'wp_ajax_six_publish_tasks', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tasks' ) ) wp_send_json_error( 'The task board is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );
	$publish = empty( $_POST['unpublish'] );
	$phase   = intval( $_POST['phase'] ?? 0 );
	$service = sanitize_key( wp_unslash( $_POST['service'] ?? '' ) );

	$res = Six_Tasks::publish( $client_id, $publish, $phase, $service );
	if ( ! $res['ok'] ) wp_send_json_error( $res['error'] );

	// The summary comes back scoped the same way, so the panel that asked
	// redraws with its own counts rather than the whole client's.
	$scope = $service ? ' for ' . $service : '';
	wp_send_json_success( array(
		'changed' => $res['count'],
		'service' => $service,
		'summary' => Six_Tasks::summary( $client_id, $service ),
		'message' => $res['count']
			? sprintf( '%d task%s %s%s.', $res['count'], $res['count'] === 1 ? '' : 's',
				$publish ? 'published' : 'unpublished', $scope )
			: 'Nothing changed — every task' . $scope . ' was already ' . ( $publish ? 'published' : 'a draft' ) . '.',
	) );
} );

/**
 * The day work began, set by hand.
 *
 * This is what the customer's chart splits on, and without it there is no
 * "without us" line at all. It used to fall back to the first day we had any
 * reading, which guaranteed zero readings before the start and so guaranteed
 * no second line — and Backfill made it worse rather than better. One box
 * fixes it, which is the point: a feature gated on data nobody could create
 * is the failure this codebase keeps repeating.
 */
add_action( 'wp_ajax_six_set_engagement_start', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );
	if ( ! class_exists( 'Six_Tracking' ) ) wp_send_json_error( 'Tracking is not available on this site.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );

	$res = Six_Tracking::set_engagement_start( $client_id, sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ) );
	if ( ! $res['ok'] ) wp_send_json_error( $res['error'] );

	// Say immediately whether that was enough, rather than leaving the
	// advisor to reload the customer's dashboard and guess.
	$diag = Six_Tracking::baseline_diagnosis( $client_id, 'gsc_clicks', array( gmdate( 'Y-m-d' ) ) );
	wp_send_json_success( array(
		'date'    => $res['date'],
		'source'  => Six_Tracking::engagement_start_source( $client_id ),
		'ok'      => $diag['ok'],
		'blocker' => $diag['blocker'],
		'message' => $res['date']
			? ( $diag['ok']
				? 'Set. The comparison line will draw on their dashboard.'
				: $diag['message'] )
			: 'Cleared — the date falls back to when the service was approved.',
	) );
} );

/**
 * Which four metrics appear on the customer's overview.
 *
 * The dashboard used to take the first N metrics of each active service in
 * catalog order, so an advisor who cared about calls and a client whose
 * conversions mattered both got impressions. Four slots, chosen per client.
 */
add_action( 'wp_ajax_six_save_overview_cards', function () {
	check_ajax_referer( 'six_nonce', 'nonce' );
	if ( ! Six_Roles::is_advisor() && ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied.' );

	$client_id = intval( $_POST['client_id'] ?? 0 );
	if ( ! $client_id ) wp_send_json_error( 'Missing client.' );

	$raw  = json_decode( wp_unslash( $_POST['cards'] ?? '[]' ), true );
	$keep = array();
	foreach ( (array) $raw as $entry ) {
		$entry = (string) $entry;
		if ( strpos( $entry, ':' ) === false ) continue;
		list( $slug, $key ) = explode( ':', $entry, 2 );
		$slug = sanitize_key( $slug ); $key = sanitize_key( $key );
		if ( $slug && $key ) $keep[] = $slug . ':' . $key;
		if ( count( $keep ) >= 4 ) break;
	}

	// An empty choice is a real choice: it means "go back to the default
	// order", not "show nothing". Deleting the meta is what does that.
	if ( $keep ) update_user_meta( $client_id, 'six_overview_cards', $keep );
	else         delete_user_meta( $client_id, 'six_overview_cards' );

	wp_send_json_success( array(
		'saved'   => count( $keep ),
		'message' => $keep
			? count( $keep ) . ' card' . ( count( $keep ) === 1 ? '' : 's' ) . ' chosen — their overview updates on the next load.'
			: 'Cleared. Their overview goes back to the first metrics of each service.',
	) );
} );
