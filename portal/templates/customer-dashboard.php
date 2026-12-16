<?php
/**
 * Customer Dashboard v5 — Full Redesign
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$user_id    = get_current_user_id();
$user       = wp_get_current_user();
$initials   = six_get_initials( $user->display_name );
$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';
// Messaging now lives inside the Advisor section — route any old links there.
if ( $active_tab === 'messages' ) $active_tab = 'advisor';
$nonce      = wp_create_nonce( 'six_nonce' );
$ajax_url   = admin_url( 'admin-ajax.php' );

global $wpdb;

$advisor_id  = six_get_client_advisor_id( $user_id );
$advisor     = $advisor_id ? get_userdata( $advisor_id ) : null;
// Every DISTINCT advisor assigned to this client — one entry per person
// (an advisor covering every service, whether via "All Services" or by
// holding every individual role, still counts as one). Used by the Advisor
// tab to decide whether to show a "Your Team" breakdown at all.
$all_advisors = six_get_client_advisors_grouped( $user_id );
$services    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_client_services WHERE client_id=%d ORDER BY status DESC", $user_id ) );
/* Only what the advisor ticked.
 *
 * Filtered in PHP rather than in the WHERE clause on purpose: `published`
 * is added by a migration, and a database it has not reached yet would
 * fail the whole query on an unknown column and leave the customer with a
 * blank dashboard. An absent column means every row shows, which is the
 * behaviour before the column existed and the column's own default. */
if ( class_exists( 'Six_Dash_Metrics' ) ) Six_Dash_Metrics::ensure_metric_columns();
$metrics     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_metrics WHERE client_id=%d ORDER BY service_slug,label", $user_id ) );
$metrics     = array_values( array_filter( (array) $metrics, function ( $m ) {
	return ! isset( $m->published ) || (int) $m->published === 1;
} ) );
$recs        = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE client_id=%d AND status='active' ORDER BY created_at DESC LIMIT 10", $user_id ) );
$reports     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_reports WHERE client_id=%d ORDER BY created_at DESC", $user_id ) );
$checkout    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $user_id ) );

// Backfill WP user meta into empty checkout rows (handles pre-fix completions)
if ( $checkout && empty($checkout->first_name) ) {
    $um_first = get_user_meta($user_id,'first_name',true) ?: '';
    $um_last  = get_user_meta($user_id,'last_name',true)  ?: '';
    $um_phone = get_user_meta($user_id,'billing_phone',true) ?: '';
    if ($um_first || $um_last) {
        $wpdb->update(
            $wpdb->prefix.'six_checkout_progress',
            array_filter(array('first_name'=>$um_first,'last_name'=>$um_last,'phone'=>$um_phone)),
            array('user_id'=>$user_id)
        );
        $checkout->first_name = $um_first;
        $checkout->last_name  = $um_last;
        if ($um_phone) $checkout->phone = $um_phone;
    }
}

// Safe defaults if no onboarding row exists yet
if ( ! $checkout ) {
    $checkout = (object) array(
        'business_name'  => get_user_meta($user_id,'billing_company',true) ?: '',
        'website'        => '',
        'industry'       => '',
        'location'       => get_user_meta($user_id,'billing_city',true) ?: '',
        'employees'      => '',
        'monthly_revenue'=> '',
        'goal'           => '',
        'challenge'      => '',
        'mktg_budget'    => 0,
        'competitors'    => '',
        'platforms'      => '',
        'ads_keywords'   => '',
        'ads_usp'        => '',
        'seo_keywords'   => '',
        'seo_pages'      => '',
        'web_goal'       => '',
        'years_in_business'=> '',
        'business_address' => '',
        'ai_plan_json'   => '',
    );
}
// New v5 questionnaire fields
$q_ads_keywords = $checkout->ads_keywords ?? '';
$q_ads_usp      = $checkout->ads_usp      ?? '';
$q_seo_keywords = $checkout->seo_keywords ?? '';
$q_seo_pages    = $checkout->seo_pages    ?? '';
$q_web_goal     = $checkout->web_goal     ?? '';
$q_years        = $checkout->years_in_business ?? '';
$q_address      = $checkout->business_address  ?? '';
$ai_plan_json   = $checkout->ai_plan_json ?? '';
$all_notifs  = class_exists('Six_Notifications') ? Six_Notifications::get_for_user( $user_id, 50 ) : array();
$unread_msgs = class_exists('Six_Messaging')     ? Six_Messaging::get_unread_count( $user_id )    : 0;
$unread_n    = class_exists('Six_Notifications') ? Six_Notifications::get_unread_count( $user_id ) : 0;

$active_svcs      = array_values( array_filter( (array)$services, fn($s) => $s->status === 'active' ) );
$pending_svcs     = array_values( array_filter( (array)$services, fn($s) => $s->status === 'pending' ) );
$active_svc_slugs = array_column( $active_svcs, 'service_slug' );
$total_budget     = array_sum( array_column( $active_svcs, 'budget' ) );

// ── "Something new in here" dots ─────────────────────────────────────────
// A notification tells the client once, then it's gone. The dot stays until
// they open the section, which is the part they actually asked for.
//
// Computed BEFORE the active tab is marked seen, so opening Reports still
// shows that this visit is what cleared it, and the dot is simply gone on the
// next page load rather than clearing under the cursor.
$dot = array( 'reports' => '', 'svc' => array() );
if ( class_exists('Six_Unread') ) {
    $dot['reports'] = Six_Unread::dot( $user_id, 'reports' );
    foreach ( $active_svc_slugs as $slug ) {
        $dot['svc'][ $slug ] = Six_Unread::dot( $user_id, 'metrics', $slug );
    }
    if ( $active_tab === 'reports' ) {
        Six_Unread::mark_seen( $user_id, 'reports' );
        $dot['reports'] = '';
    }
    if ( strpos( (string) $active_tab, 'svc_' ) === 0 ) {
        $open = substr( $active_tab, 4 );
        Six_Unread::mark_seen( $user_id, 'metrics', $open );
        $dot['svc'][ $open ] = '';
    }
}
$ai_business      = $checkout->business_name ?? $user->display_name;
$ai_industry      = $checkout->industry ?? '';
$ai_goal          = $checkout->goal ?? '';
$ai_challenge     = $checkout->challenge ?? '';
$ai_svc_names     = implode(', ', array_column( $active_svcs, 'service_name' ) );
$ai_metrics_summary = '';
foreach ( $metrics as $m ) $ai_metrics_summary .= $m->label . ': ' . $m->current_value . '; ';
$missing_svcs = implode(', ', array_filter(
    array('Google Ads','SEO','GMB','Website Development'),
    fn($s) => stripos($ai_svc_names, $s) === false
));
$website_url = $checkout->website ?? '';
$comp_list   = array_filter( array_map('trim', explode(',', $checkout->competitors ?? '')) );
$comp_str    = !empty($comp_list) ? implode(', ', $comp_list) : '';

// Marketing Maturity Score
$maturity_items = array(
    array('label'=>'Business Profile',    'weight'=>15, 'earned'=>($checkout&&$checkout->business_name&&$checkout->industry)?15:($checkout&&$checkout->business_name?8:0)),
    array('label'=>'Active Services',     'weight'=>25, 'earned'=>min(25,count($active_svcs)*8)),
    array('label'=>'Competitor Tracking', 'weight'=>10, 'earned'=>!empty($comp_list)?10:0),
    array('label'=>'Campaign Metrics',    'weight'=>20, 'earned'=>min(20,count($metrics)*4)),
    array('label'=>'Marketing Budget',    'weight'=>15, 'earned'=>$total_budget>0?15:0),
    array('label'=>'Advisor Engagement',  'weight'=>15, 'earned'=>$advisor_id?15:0),
);
$maturity_score = array_sum( array_column($maturity_items,'earned') );
$maturity_grade = $maturity_score>=80?'Elite':($maturity_score>=65?'Advanced':($maturity_score>=45?'Growing':'Emerging'));
$maturity_color = $maturity_score>=80?'var(--success)':($maturity_score>=65?'var(--cyan)':($maturity_score>=45?'var(--warning)':'var(--pink)'));

$svc_def = array(
    'google-ads'      => array('name'=>'Google Ads',              'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="3"/><path d="M7 15V9m5 6V7m5 8V5" stroke-width="2"/></svg>', 'color'=>'#4285F4'),
    'seo'             => array('name'=>'SEO',                     'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>', 'color'=>'#56D364'),
    'google-business' => array('name'=>'GMB', 'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>', 'color'=>'#FBBC05'),
    'website'         => array('name'=>'Website Development',     'icon'=>'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>', 'color'=>'#8781BA'),
);
?>
<!-- Notifications panel -->
<div id="six-notif-panel" style="display:none;position:fixed;top:52px;right:16px;width:360px;max-height:480px;background:var(--dark2);border:1px solid var(--border);border-radius:12px;z-index:9999;box-shadow:0 8px 32px rgba(0,0,0,0.4);overflow:hidden">
    <div style="padding:14px 16px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
        <span style="font-size:13px;font-weight:700">Notifications</span>
        <div style="display:flex;gap:8px">
            <button id="six-mark-all-read-btn" style="font-size:11px;background:none;border:none;color:var(--cyan);cursor:pointer;padding:0">Mark all read</button>
            <button onclick="document.getElementById('six-notif-panel').style.display='none'" style="background:none;border:none;color:var(--text3);cursor:pointer;font-size:16px;padding:0;line-height:1">×</button>
        </div>
    </div>
    <div style="overflow-y:auto;max-height:420px" id="six-notif-list">
        <?php if(empty($all_notifs)): ?>
        <div style="padding:32px;text-align:center;color:var(--text3);font-size:13px">You're all caught up ✓</div>
        <?php else: foreach($all_notifs as $n): ?>
        <div style="padding:12px 16px;border-bottom:1px solid var(--border);display:flex;gap:10px;<?php echo !$n->is_read?'background:rgba(255,102,153,0.04)':''; ?>">
            <div style="width:8px;height:8px;border-radius:50%;margin-top:5px;flex-shrink:0;background:<?php echo !$n->is_read?'var(--pink)':'var(--dark4)'; ?>"></div>
            <div style="flex:1">
                <div style="font-size:13px;font-weight:600;margin-bottom:2px"><?php echo esc_html($n->title); ?></div>
                <div style="font-size:12px;color:var(--text2);line-height:1.5;margin-bottom:4px"><?php echo esc_html($n->message); ?></div>
                <div style="font-size:11px;color:var(--text3)"><?php echo human_time_diff(strtotime($n->created_at),time()); ?> ago</div>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<!-- Topbar -->
<div class="six-topbar">
    <!-- Hamburger — always first on mobile -->
    <button class="six-mobile-menu-btn" id="six-menu-toggle" aria-label="Open menu">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
    </button>
    <!-- Desktop sidebar collapse toggle -->
    <button class="six-sidebar-collapse-btn" id="six-sidebar-collapse" aria-label="Toggle sidebar" title="Toggle sidebar">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
    </button>
    <!-- Logo — links to the public website -->
    <a class="six-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>">6ix Developers</a>
    <!-- Right controls -->
    <div class="six-topbar-right">
        <!-- Theme toggle — icon only on mobile -->
        <button class="six-theme-toggle" id="six-theme-btn" title="Toggle light/dark">
            <div class="toggle-track"><div class="toggle-thumb"></div></div>
            <span id="six-theme-label">Dark</span>
        </button>
        <!-- Notification bell -->
        <button id="six-notif-btn" style="position:relative;background:none;border:none;cursor:pointer;padding:5px;color:var(--text1);display:flex;align-items:center">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/>
            </svg>
            <?php if($unread_n>0): ?><span class="six-badge" style="position:absolute;top:-2px;right:-2px;min-width:16px;height:16px;padding:0 3px;font-size:9px"><?php echo min($unread_n,9); ?></span><?php endif; ?>
        </button>
        <!-- Avatar — initials only, no name -->
        <a href="?tab=profile" style="text-decoration:none">
            <div class="six-avatar" title="<?php echo esc_attr($user->display_name); ?>"><?php echo esc_html($initials); ?></div>
        </a>
    </div>
</div>

<div id="six-overlay" class="six-overlay"></div>

<!-- ── BOTTOM NAVIGATION (mobile only) ──────────────────────────── -->
<nav class="six-bottom-nav" id="six-bottom-nav">
  <a class="six-bnav-item <?php echo $active_tab==='overview'?'active':''; ?>" href="?tab=overview">
    <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
    <span>Overview</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='services'?'active':''; ?>" href="?tab=services">
    <svg viewBox="0 0 24 24"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v16"/></svg>
    <span>Services</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='advisor'?'active':''; ?>" href="?tab=advisor">
    <?php if($unread_msgs > 0): ?><span class="six-bnav-badge"><?php echo min($unread_msgs,9); ?></span><?php endif; ?>
    <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
    <span>Advisor</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='reports'?'active':''; ?>" href="?tab=reports">
    <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
    <span>Reports</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='profile'?'active':''; ?>" href="?tab=profile">
    <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
    <span>Profile</span>
  </a>
</nav>

<div class="six-layout">

<!-- Sidebar -->
<nav class="six-sidebar">
    <div class="six-nav-section">
        <div class="six-nav-label">Dashboard</div>
        <a href="?tab=overview"     class="six-nav-item <?php echo $active_tab==='overview'    ?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg></span> Overview</a>
        <a href="?tab=competitor"   class="six-nav-item <?php echo $active_tab==='competitor'  ?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></span> Competitors</a>
    </div>
    <div class="six-nav-section">
        <div class="six-nav-label">Services</div>
        <a href="?tab=services" class="six-nav-item <?php echo $active_tab==='services'?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg></span> Services</a>
        <?php
$svc_svg_icons = array(
    'google-ads' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><rect x="2" y="2" width="20" height="20" rx="3"/><path d="M7 15V9m5 6V7m5 8V5" stroke-width="2"/></svg>',
    'seo' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>',
    'google-business' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>',
    'website' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>',
);?>
        <?php foreach($active_svcs as $s):
            $svc_icon_svg = $svc_svg_icons[$s->service_slug] ?? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>'; ?>
        <a href="?tab=svc_<?php echo esc_attr($s->service_slug); ?>" class="six-nav-item <?php echo $active_tab==='svc_'.$s->service_slug?'active':''; ?>" style="padding-left:28px">
            <span class="six-nav-icon"><?php echo $svc_icon_svg; ?></span>
            <span style="font-size:12px"><?php echo esc_html($s->service_name); ?></span>
            <?php echo $dot['svc'][$s->service_slug] ?? ''; ?>
        </a>
        <?php endforeach; ?>
        <?php /* Website maintenance is a billing line, not a service with a
                 dashboard of its own. It used to appear here under Services
                 the moment an advisor switched it on, which put a nav item in
                 front of the customer that leads to nothing they manage — it
                 belongs in Billing, where its charge is, and nowhere else. */ ?>
        <a href="?tab=advisor"  class="six-nav-item <?php echo $active_tab==='advisor' ?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span> Advisor<?php if($unread_msgs>0): ?><span class="six-badge"><?php echo $unread_msgs; ?></span><?php endif; ?></a>
        <?php
        // Only once an advisor has issued it — before that the client has no
        // reason to be answering strategy questions.
        $q_issued = function_exists('six_strategy_questionnaire_issued')
            && six_strategy_questionnaire_issued($user_id);
        /* The questions they were actually given, not whatever services are
           active right now — activating a second service used to add its
           questions to a form the client had already finished. And a
           questionnaire that is done clears itself three days later rather
           than sitting at the top of their dashboard for ever. */
        // The answerable set, not the frozen one — the same set the submit
        // handler validates against. See six_questionnaire_answerable_slugs().
        $q_scope = function_exists('six_questionnaire_answerable_slugs')
            ? six_questionnaire_answerable_slugs($user_id) : $active_svc_slugs;
        $q_vis   = function_exists('six_questionnaire_visible')
            ? six_questionnaire_visible($user_id) : array('show'=>true);
        $q_prog = $q_issued && $q_vis['show'] && function_exists('six_seo_questionnaire_progress')
            ? six_seo_questionnaire_progress($user_id, $q_scope, 'strategy') : null;
        if ( $q_prog && $q_prog['total'] > 0 ): ?>
        <a href="?tab=questionnaire" class="six-nav-item <?php echo $active_tab==='questionnaire'?'active':''; ?>">
            <span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M9 15l2 2 4-4"/></svg></span> Strategy Questionnaire
            <?php if ( $q_prog['percent'] < 100 ): ?><span class="six-badge"><?php echo intval($q_prog['total'] - $q_prog['done']); ?></span><?php endif; ?>
        </a>
        <?php endif; ?>
        <a href="?tab=reports"  class="six-nav-item <?php echo $active_tab==='reports' ?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg></span> Reports<?php echo $dot['reports']; ?></a>
    </div>
    <div class="six-nav-section">
        <div class="six-nav-label">Account</div>
        <a href="?tab=billing" class="six-nav-item <?php echo $active_tab==='billing'?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg></span> Billing</a>
        <a href="?tab=profile" class="six-nav-item <?php echo $active_tab==='profile'?'active':''; ?>"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span> Profile</a>
    </div>
    <div class="six-sidebar-bottom">
        <a href="<?php echo esc_url(wp_logout_url(home_url('/get-started/'))); ?>" class="six-nav-item" style="color:var(--text3)"><span class="six-nav-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" ><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></span> Log Out</a>
        <?php if($advisor): ?>
        <div class="six-advisor-card">
            <div class="six-advisor-avatar"><?php echo esc_html(six_get_initials($advisor->display_name)); ?></div>
            <div class="six-advisor-info">
                <div class="six-advisor-name"><?php echo esc_html($advisor->display_name); ?></div>
                <div class="six-advisor-role">Your Advisor</div>
            </div>
            <span class="six-online-dot"></span>
        </div>
        <?php endif; ?>
    </div>
</nav>

<main class="six-main">
<?php if($active_tab==='overview'):
// Load cached AI content for overview
// v2: clear cache once to force re-render with new fmtRoadmap/fmtActions format
$overview_cache_key = 'six_overview_ai_' . $user_id;
$cache_version_key  = 'six_overview_ai_v2_' . $user_id;
if ( ! get_user_meta($user_id, $cache_version_key, true) ) {
    delete_transient($overview_cache_key);
    update_user_meta($user_id, $cache_version_key, 1);
}
$cached_overview = get_transient($overview_cache_key);
$roadmap_cached  = $cached_overview['roadmap'] ?? '';
$action_cached   = $cached_overview['action']  ?? '';
?>



<!-- Dashboard Hero + KPI Row v3 — replaces Marketing Maturity -->
<?php
// ── Toronto timezone everywhere ───────────────────────────────────────────
$tz_toronto = new DateTimeZone('America/Toronto');
$dt_now     = new DateTime('now', $tz_toronto);
$hour       = intval($dt_now->format('H'));
$greeting   = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$date_str   = $dt_now->format('l, F j, Y');

// ── KPI data — from six_client_kpis (advisor-editable) ───────────────────
$kpi_table   = $wpdb->prefix . 'six_client_kpis';
$kpi_data    = array();
$kpi_exists  = $wpdb->get_var("SHOW TABLES LIKE '{$kpi_table}'") === $kpi_table;
if ( $kpi_exists ) {
    $kpi_rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT kpi_key, kpi_value, kpi_prev FROM {$kpi_table} WHERE client_id=%d", $user_id
    ) );
    foreach ( $kpi_rows as $row ) $kpi_data[$row->kpi_key] = $row;
}

// ── What they're paying for, and how much ─────────────────────────────────
$est_platforms   = array_filter(array_map('trim', explode(',', $checkout->platforms ?? '')));
$onb_budget      = intval($checkout->mktg_budget ?? 0);
$est_from_onb    = empty($active_svcs) && !empty($est_platforms);

// Percentage change between a card's current and previous value, or null when
// there's no comparable previous figure.
function six_calc_trend($val_str, $prev_str) {
    if (!$prev_str || !$val_str || $val_str==='—') return null;
    $cv = floatval(preg_replace('/[^0-9.]/','',$val_str));
    $pv = floatval(preg_replace('/[^0-9.]/','',$prev_str));
    if ($pv <= 0) return null;
    return round((($cv - $pv) / $pv) * 100, 1);
}

// ── Service-aware stat cards + visitors series (see class-dashboard-metrics.php).
// Resolution order per metric is live connector → advisor-entered → benchmark.
// No revenue/ROI projections: we can't guarantee returns.
$dash_slugs   = array();
$dash_budgets = array();
if ( ! empty($active_svcs) ) {
    foreach ( $active_svcs as $s ) {
        $dash_slugs[] = $s->service_slug;
        $dash_budgets[$s->service_slug] = floatval($s->budget);
    }
} elseif ( ! empty($est_platforms) ) {
    // Not activated yet — fall back to what they picked during onboarding,
    // splitting their stated budget evenly so the benchmarks have something
    // real to scale from.
    $dash_slugs   = $est_platforms;
    $per          = $onb_budget > 0 ? $onb_budget / max(1, count($est_platforms)) : 0;
    foreach ( $est_platforms as $slug ) $dash_budgets[$slug] = $per;
}

$dash_ctx = array(
    'slugs'   => $dash_slugs,
    'budgets' => $dash_budgets,
    'kpi'     => $kpi_data,
    'cpc'     => floatval( get_user_meta($user_id,'six_market_avg_cpc',true) ),
    'window'  => ( isset($_GET['range']) && in_array((int)$_GET['range'], array(30,90,180,365), true) ) ? (int)$_GET['range'] : 30,
);

$dash_cards = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::cards($user_id, $dash_ctx) : array();
$six_visits = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::visitor_series($user_id, $dash_ctx) : array('has'=>false);

/* How long a window the overview covers. The chart was fixed at the last 30
 * days with no way to ask for anything else, so a client could not see
 * whether a quiet fortnight was a trend or a fortnight. The daily series is
 * already fetched over 180 days, so the longer windows cost nothing extra. */
$six_ranges  = array( 30 => 'Last 30 days', 90 => 'Last 3 months', 180 => 'Last 6 months', 365 => 'Last 12 months' );
$six_range   = isset($_GET['range']) ? (int) $_GET['range'] : 30;
if ( ! isset( $six_ranges[ $six_range ] ) ) $six_range = 30;
$six_visits['range']  = $six_range;
$six_visits['ranges'] = $six_ranges;

$six_engage = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::engagement($user_id, $six_range) : array('ok'=>false);
?>

<!-- ── GREETING ──────────────────────────────────────────────────────────── -->
<div class="six-greeting-row">
    <div>
        <h1 class="six-page-title" style="margin:0"><?php echo esc_html($greeting); ?>, <?php echo esc_html($user->first_name ?: explode(' ',$user->display_name)[0]); ?></h1>
        <p class="six-page-sub" style="margin:4px 0 0"><?php echo esc_html($date_str); ?></p>
    </div>
    <a href="?tab=services" class="six-btn six-btn-primary">+ Add Service</a>
</div>

<?php
/* ── The audit is under way ───────────────────────────────────────────────
 *
 * Every service except a website build opens with an audit, and until it
 * lands there is nothing on this page for the client to look at: no metrics,
 * no tasks, no report. The page they were sent to after onboarding read as an
 * empty dashboard rather than as work in progress, so this says plainly what
 * is happening and what arrives next.
 *
 * It goes away by itself the moment the work visibly starts — no advisor has
 * to remember to switch it off, which is the only reason a banner like this
 * survives contact with a real account.
 *
 * It used to switch off on exactly one signal: a report row of type `audit`.
 * That is too narrow, and NR Lawyers proved it — the audit was delivered and
 * the build was months under way while the dashboard still told them their
 * audit was being prepared. An audit written in a client session and handed
 * over as a document never creates that row.
 *
 * So any of four signals ends it, because each one means work has started and
 * the client can see something:
 *   - an audit report filed
 *   - any report at all filed (a strategy implies the audit came first)
 *   - a task published to their board
 *   - work logged against their account
 *
 * Deliberately generous. The cost of hiding it early is a slightly emptier
 * page for a client whose work has begun; the cost of showing it late is
 * telling a client we have not started when we are in month six. */
$audited_slugs = array_intersect( $dash_slugs, array( 'seo', 'google-ads', 'google-business' ) );
$work_started  = ! empty( $reports );
if ( ! $work_started && class_exists( 'Six_Tasks' ) ) {
    $t_sum        = Six_Tasks::summary( $user_id );
    $work_started = ! empty( $t_sum['published'] );
}
if ( ! $work_started && class_exists( 'Six_Tracking' ) ) {
    $work_started = (bool) Six_Tracking::work_log( $user_id, array( 'limit' => 1 ) );
}
if ( $audited_slugs && ! $work_started ) :
    $svc_names = array( 'seo' => 'SEO', 'google-ads' => 'Google Ads', 'google-business' => 'GMB' );
    $named     = array_values( array_map( function ( $s ) use ( $svc_names ) { return $svc_names[ $s ]; }, $audited_slugs ) );
    $named_txt = count( $named ) === 1 ? $named[0]
               : implode( ', ', array_slice( $named, 0, -1 ) ) . ' and ' . end( $named );
?>
<div style="display:flex;align-items:flex-start;gap:14px;background:rgba(255,102,153,.06);
            border:1px solid rgba(255,102,153,.28);border-radius:14px;padding:16px 18px;margin-bottom:18px">
    <div style="width:34px;height:34px;border-radius:10px;background:var(--dark2);
                border:1px solid rgba(255,102,153,.3);display:flex;align-items:center;
                justify-content:center;flex-shrink:0">
        <svg viewBox="0 0 24 24" fill="none" stroke="#FF6699" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
    </div>
    <div>
        <div style="font-size:13.5px;font-weight:700;color:var(--text1);margin-bottom:3px">Your <?php echo esc_html($named_txt); ?> audit is under way</div>
        <div style="font-size:12px;color:var(--text2);line-height:1.6">
            Your account manager is going through your site, your rankings and your market in full. You will get the audit in writing here, with the plan we would run from it — and the work starts as soon as you have read it.
        </div>
    </div>
</div>
<?php endif; ?>

<?php
/* ── Where they came from, and what they did ──────────────────────────────
 *
 * Three figures GA4 has always held and the overview never showed: the
 * channel sending the most sessions, taps on the phone number, and form
 * submissions. The old card row could answer "how many people" and never
 * "where from" or "did any of them get in touch", which is the question a
 * client actually has.
 *
 * Each tile is omitted when its figure is null rather than drawn as a zero.
 * A property with no call event is not a property where nobody called, and
 * a measured-looking zero is the kind of number nobody can tell apart from
 * a real one. */
if ( ! empty( $six_engage['ok'] ) &&
     ( $six_engage['top'] || $six_engage['calls'] !== null || $six_engage['forms'] !== null ) ) :
    $eng_win = $six_ranges[ $six_range ] ?? 'Last 30 days';
?>
<div class="six-card" style="margin-bottom:18px">
    <div class="six-card-header">
        <span class="six-card-title">Where your visitors came from</span>
        <span style="font-size:11px;color:var(--text2)"><?php echo esc_html( strtolower( $eng_win ) ); ?> &middot; Google Analytics</span>
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:28px;padding:16px 18px 18px">
        <?php if ( $six_engage['top'] ) : $t = $six_engage['top']; ?>
        <div style="min-width:150px">
            <div style="font-size:10px;letter-spacing:.05em;text-transform:uppercase;color:var(--text2)">Top traffic source</div>
            <div style="font-size:19px;font-weight:800;letter-spacing:-.02em;color:var(--text1);margin-top:2px"><?php echo esc_html( $t['channel'] ); ?></div>
            <div style="font-size:11.5px;color:var(--text2)">
                <?php echo esc_html( number_format_i18n( $t['sessions'] ) ); ?> visits<?php
                if ( $t['share'] !== null ) echo ' &middot; ' . intval( $t['share'] ) . '% of all visits'; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if ( $six_engage['calls'] !== null ) : ?>
        <div style="min-width:120px">
            <div style="font-size:10px;letter-spacing:.05em;text-transform:uppercase;color:var(--text2)">Calls from the site</div>
            <div style="font-size:19px;font-weight:800;letter-spacing:-.02em;color:var(--text1);margin-top:2px"><?php echo esc_html( number_format_i18n( (int) $six_engage['calls'] ) ); ?></div>
            <div style="font-size:11.5px;color:var(--text2)">people tapped your number</div>
        </div>
        <?php endif; ?>
        <?php if ( $six_engage['forms'] !== null ) : ?>
        <div style="min-width:120px">
            <div style="font-size:10px;letter-spacing:.05em;text-transform:uppercase;color:var(--text2)">Form submissions</div>
            <div style="font-size:19px;font-weight:800;letter-spacing:-.02em;color:var(--text1);margin-top:2px"><?php echo esc_html( number_format_i18n( (int) $six_engage['forms'] ) ); ?></div>
            <div style="font-size:11.5px;color:var(--text2)">enquiries sent through the site</div>
        </div>
        <?php endif; ?>
        <?php
        /* Say when a figure is missing because nothing is tracking it. A
         * blank where a number should be reads as zero, and the fix — adding
         * the event in Analytics — is not something the client would guess. */
        $eng_missing = array();
        if ( $six_engage['calls'] === null ) $eng_missing[] = 'calls';
        if ( $six_engage['forms'] === null ) $eng_missing[] = 'form submissions';
        if ( $eng_missing ) : ?>
        <div style="flex-basis:100%;font-size:11px;color:var(--text2);line-height:1.5;padding-top:4px">
            Your Analytics is not yet tracking <?php echo esc_html( implode( ' or ', $eng_missing ) ); ?>.
            We can set that up so it shows here &mdash; ask your account manager.
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- ── 4 KPI CARDS ───────────────────────────────────────────────────────── -->
<?php
// Determine metrics source for the disclaimer. A card row built purely from
// benchmarks gets the "estimate" notice; a row with any live or
// advisor-confirmed number does not.
$metrics_are_real = !empty($active_svcs) && !empty($kpi_data);
$has_any_data     = !empty($dash_cards);
/* The "benchmark estimate" banner is gone with the benchmarks themselves.
   Every card now carries a measured figure, a figure a person entered, or an
   em dash saying what to connect — there is no third kind to caption. */
?>
<?php if (!$has_any_data && empty($active_svcs)): ?>
<div style="display:flex;align-items:flex-start;gap:12px;background:var(--dark2);border:1px solid var(--border);border-radius:12px;padding:14px 18px;margin-bottom:16px">
    <svg viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="2" width="18" height="18" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
    <div>
        <div style="font-size:12.5px;font-weight:600;color:var(--text1);margin-bottom:2px">Your advisor is setting up your metrics</div>
        <div style="font-size:11.5px;color:var(--text3);line-height:1.5">Your dashboard fills with real performance data as soon as your services are active. Your advisor will be in touch within one business day.</div>
    </div>
</div>
<?php endif; ?>

<div class="six-kpi-row">
<?php if ( empty($dash_cards) ): ?>
    <div class="six-kc" style="grid-column:1/-1">
        <div class="six-kc-head"><span class="six-kc-label">Performance</span></div>
        <div class="six-kc-val" style="font-size:13px;color:var(--text3);font-weight:500;line-height:1.5">
            Your performance cards appear here once a service is active. Your advisor will have you set up within one business day.
        </div>
    </div>
<?php else: foreach ( $dash_cards as $card ):
    $c_trend = six_calc_trend( $card['value'], $card['prev'] );
?>
    <div class="six-kc" data-kpi="<?php echo esc_attr($card['key']); ?>" data-service="<?php echo esc_attr($card['service']); ?>">
        <div class="six-kc-bar" style="background:linear-gradient(90deg,<?php echo esc_attr($card['accent'][0]); ?>,<?php echo esc_attr($card['accent'][1]); ?>)"></div>
        <div class="six-kc-head">
            <span class="six-kc-label"><?php echo esc_html($card['label']); ?></span>
            <span style="font-size:9.5px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:<?php echo esc_attr($card['accent'][0]); ?>;background:rgba(0,0,0,.04);padding:2.5px 7px;border-radius:5px;white-space:nowrap"><?php echo esc_html($card['svc_label']); ?></span>
        </div>
        <div class="six-kc-val"><?php echo esc_html($card['value']); ?></div>
        <?php /* What the number is, in words. A figure with no unit is one
                 nobody can check — a month's visitors or a day's? */ ?>
        <?php if ( ! empty($card['unit']) ): ?>
        <div style="font-size:10.5px;color:var(--text3);margin-top:-2px;margin-bottom:4px"><?php echo esc_html($card['unit']); ?></div>
        <?php endif; ?>
        <?php if ( $c_trend !== null ): ?>
        <div class="six-kc-trend <?php echo $c_trend>=0?'up':'dn'; ?>">
            <?php if($c_trend>=0): ?>
            <svg width="10" height="10" viewBox="0 0 10 10"><polyline points="1,7 5,2 9,7" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
            <?php else: ?>
            <svg width="10" height="10" viewBox="0 0 10 10"><polyline points="1,3 5,8 9,3" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
            <?php endif; ?>
            <?php echo abs($c_trend); ?>%
        </div>
        <?php elseif ( $card['value'] !== '—' ): ?>
        <div class="six-kc-sub"><?php echo esc_html($card['sub']); ?></div>
        <?php else: ?>
        <div class="six-kc-sub" style="opacity:.4">No data yet</div>
        <?php endif; ?>
        <?php if ( $card['prev'] ): ?><div class="six-kc-from">From <?php echo esc_html($card['prev']); ?></div><?php endif; ?>
    </div>
<?php endforeach; endif; ?>
</div><!-- /.six-kpi-row -->

<?php
// ── Website build progress ───────────────────────────────────────────────
// A website build is a one-off project, so it gets a delivery progress bar
// instead of monthly performance cards. Milestones are set by the advisor.
$web_proj = ( class_exists('Six_Website_Project') && Six_Website_Project::has_project($user_id) )
    ? Six_Website_Project::progress($user_id) : null;
if ( $web_proj && $web_proj['total'] > 0 ):
?>
<div class="six-card" style="margin-bottom:16px">
    <div class="six-card-header">
        <span class="six-card-title">Website Build</span>
        <span style="font-size:11px;color:var(--text3)"><?php echo intval($web_proj['done']); ?> of <?php echo intval($web_proj['total']); ?> milestones</span>
    </div>
    <div class="six-card-body">
        <div style="display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin-bottom:10px">
            <div style="font-size:13px;color:var(--text2)">
                <?php echo $web_proj['percent'] >= 100
                    ? 'Your site is live.'
                    : 'Currently: <strong style="color:var(--text1)">' . esc_html($web_proj['current']) . '</strong>'; ?>
            </div>
            <div style="font-family:var(--font-head);font-size:20px;font-weight:800;color:var(--text1);font-variant-numeric:tabular-nums"><?php echo intval($web_proj['percent']); ?>%</div>
        </div>
        <div style="height:8px;border-radius:5px;background:var(--dark3);overflow:hidden">
            <div style="height:100%;width:<?php echo intval($web_proj['percent']); ?>%;border-radius:5px;background:linear-gradient(90deg,#7C5CBF,#6ACAFD);transition:width .6s cubic-bezier(.4,0,.2,1)"></div>
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:10px">Your advisor updates this as each stage is completed.</div>
    </div>
</div>
<?php endif; ?>

<!-- ── HERO CONTENT ROW: Chart left | Advisor right ──────────────────────── -->
<div class="six-hero-row">

    <!-- LEFT: Overview chart placeholder (existing chart code preserved) -->
    <div class="six-chart-pane" id="six-chart-wrap" style="overflow:hidden;padding:0">
        <div id="six-analytics-chart" style="flex:1;display:flex;flex-direction:column;min-height:280px"></div>
    </div>

    <!-- RIGHT: Advisor card -->
    <div class="six-advisor-pane">
        <div class="six-pane-title">Your Advisor</div>
        <?php if($advisor): ?>
        <!-- Avatar -->
        <div style="display:flex;align-items:center;gap:14px;margin-bottom:18px">
            <div class="six-adv-avatar-ring">
                <div class="six-adv-avatar"><?php echo esc_html(six_get_initials($advisor->display_name)); ?></div>
            </div>
            <div>
                <div style="font-family:var(--font-head);font-size:17px;font-weight:800;color:var(--text1)"><?php echo esc_html($advisor->display_name); ?></div>
                <div style="display:flex;align-items:center;gap:5px;margin-top:3px">
                    <span style="width:6px;height:6px;border-radius:50%;background:#56D364;display:inline-block"></span>
                    <span style="font-size:11px;color:#56D364;font-weight:600">Active</span>
                </div>
            </div>
        </div>
        <!-- CTA buttons -->
        <div style="display:flex;gap:10px;margin-bottom:20px">
            <a href="?tab=advisor" class="six-adv-btn six-adv-msg">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                </svg>
                Message
            </a>
            <a href="?tab=advisor" class="six-adv-btn six-adv-book">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                </svg>
                Book Call
            </a>
        </div>
        <!-- Upcoming call (from unified appointments) -->
        <?php
        $my_appts  = class_exists('Six_Appointments') ? ( Six_Appointments::get_upcoming_for_client($user_id, 60) ?: array() ) : array();
        $next_appt = !empty($my_appts) ? $my_appts[0] : null;
        if ($next_appt):
            if (!empty($next_appt->start_datetime)) { $na_when = date('D, M j · g:i A', strtotime($next_appt->start_datetime)); }
            else { $na_when = ($next_appt->time_window ?: 'Time to be confirmed'); }
        ?>
        <div style="background:rgba(106,202,253,.06);border:1px solid rgba(106,202,253,.2);border-radius:12px;padding:14px;margin-bottom:20px">
            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--text3);font-weight:700;margin-bottom:6px">Upcoming Call</div>
            <div style="font-size:14px;font-weight:700;color:var(--text1)"><?php echo esc_html($na_when); ?></div>
            <?php if(!empty($next_appt->notes)):?><div style="font-size:11px;color:var(--text3);margin-top:3px"><?php echo esc_html(mb_substr($next_appt->notes,0,80)); ?></div><?php endif;?>
            <?php if(!empty($next_appt->meet_link)): ?>
                <a href="<?php echo esc_url($next_appt->meet_link); ?>" target="_blank" class="six-btn six-btn-primary six-btn-sm" style="margin-top:10px;width:100%;justify-content:center">Join Google Meet</a>
            <?php else: ?>
                <div style="font-size:11px;color:var(--text3);margin-top:6px">Your advisor will send the Google Meet link before the call.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <!-- Services list -->
        <div class="six-adv-services">
            <?php foreach($active_svcs as $s):
                $sd = $svc_def[$s->service_slug] ?? array('color'=>'#6ACAFD');
            ?>
            <div class="six-adv-svc-row">
                <div style="display:flex;align-items:center;gap:8px">
                    <div style="width:7px;height:7px;border-radius:2px;background:<?php echo esc_attr($sd['color']); ?>;flex-shrink:0"></div>
                    <span class="six-adv-svc-name"><?php echo esc_html($s->service_name); ?></span>
                </div>
                <span class="six-adv-svc-price" style="color:<?php echo floatval($s->budget)>0?'#6ACAFD':'rgba(255,255,255,0.3)'; ?>">
                    $<?php echo number_format(floatval($s->budget),0); ?>
                </span>
            </div>
            <?php endforeach; ?>
            <?php if(empty($active_svcs)): ?>
            <div style="font-size:12px;color:var(--text3);text-align:center;padding:12px 0">No active services yet</div>
            <?php endif; ?>
        </div>
        <!-- Footer note -->
        <div class="six-adv-footer">Advisor will review and confirm your services &amp; pricing</div>
        <?php else: ?>
        <div style="text-align:center;padding:32px 16px;color:var(--text3)">
            <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="margin:0 auto 12px;display:block;opacity:.3">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>
            </svg>
            <div style="font-size:13px;font-weight:600">Advisor being assigned</div>
            <div style="font-size:11px;margin-top:4px">You'll be notified shortly</div>
        </div>
        <?php endif; ?>
    </div>

</div><!-- /.six-hero-row -->

<style>
/* ── Dashboard Hero Styles ───────────────────────────────────────────────── */
.six-nav-icon{display:flex;align-items:center;justify-content:center;flex-shrink:0;width:18px;height:18px}
.six-nav-icon svg{width:16px;height:16px;display:block}

/* KPI Row */
.six-kpi-row{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:18px}
.six-kc{background:var(--dark2);border:1px solid var(--border);border-radius:16px;padding:20px 20px 18px;position:relative;overflow:hidden;transition:border-color .2s}
.six-kc:hover{border-color:rgba(255,102,153,0.25)}
.six-kc-bar{position:absolute;top:0;left:0;right:0;height:2px}
.six-kc-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px}
.six-kc-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.9px;color:var(--text3)}
.six-kc-icon{width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.six-kc-val{font-family:var(--font-num,'Inter',sans-serif);font-size:22px;font-weight:700;color:var(--text1);line-height:1;letter-spacing:-.5px;margin-bottom:10px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-variant-numeric:tabular-nums}
.six-roi-val{font-family:var(--font-num,'Inter',sans-serif);font-size:22px;font-weight:800;font-variant-numeric:tabular-nums;color:#FF6699}
.six-kc-trend{display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px}
.six-kc-trend.up{background:rgba(86,211,100,.12);color:#1a7a2e}
.six-kc-trend.dn{background:rgba(220,38,38,.1);color:#b91c1c}
.six-kc-sub{font-size:11px;color:var(--text3)}
.six-kc-from{font-size:11px;color:var(--text3);margin-top:3px}

/* Dark mode overrides — only what the vars don't cover */
[data-theme="dark"] .six-kc-trend.up{background:rgba(86,211,100,.12);color:#56D364}
[data-theme="dark"] .six-kc-trend.dn{background:rgba(255,107,107,.12);color:#FF6B6B}
[data-theme="dark"] .six-roi-val{color:#FF7DA8}

/* Hero row */
.six-hero-row{display:grid;grid-template-columns:1fr 320px;gap:16px;margin-bottom:20px;align-items:stretch}
.six-chart-pane{background:var(--dark2);border:1px solid var(--border);border-radius:16px;padding:24px;display:flex;flex-direction:column}
.six-advisor-pane{background:var(--dark2);border:1px solid rgba(255,102,153,.2);border-radius:16px;padding:22px;display:flex;flex-direction:column}
.six-pane-title{font-family:var(--font-head);font-size:15px;font-weight:800;color:var(--text1);margin-bottom:18px}

/* Light mode hero row */
/* Chart + advisor pane use --dark2 var (already correct for both modes) */
/* Legend color adapts to theme via vars */

/* Advisor */
.six-adv-avatar-ring{width:54px;height:54px;border-radius:50%;padding:2px;background:linear-gradient(135deg,#FF6699,#8781BA,#6ACAFD);flex-shrink:0}
.six-adv-avatar{border-radius:50%;background:linear-gradient(135deg,var(--dark3,#1a1f2e),var(--dark1,#0E1117));display:flex;align-items:center;justify-content:center;font-family:var(--font-head);font-size:15px;font-weight:800;color:var(--text1);width:100%;height:100%}
:not([data-theme="dark"]) .six-adv-avatar{background:#E8EDF2;color:#111827}
.six-adv-btn{flex:1;display:flex;align-items:center;justify-content:center;gap:6px;font-size:13px;font-weight:600;padding:9px 12px;border-radius:10px;text-decoration:none;cursor:pointer;transition:all .2s}
.six-adv-msg{background:rgba(255,102,153,.08);border:1px solid rgba(255,102,153,.25);color:#FF6699}
.six-adv-msg:hover{background:rgba(255,102,153,.15);color:#FF6699}
.six-adv-book{background:rgba(106,202,253,.06);border:1px solid rgba(106,202,253,.2);color:#6ACAFD}
.six-adv-book:hover{background:rgba(106,202,253,.12);color:#6ACAFD}



.six-adv-services{flex:1;border-top:1px solid var(--border);padding-top:14px;margin-bottom:12px}
:not([data-theme="dark"]) .six-adv-services{border-color:rgba(0,0,0,.08)}
.six-adv-svc-row{display:flex;justify-content:space-between;align-items:center;padding:7px 0;border-bottom:1px solid rgba(255,255,255,.04)}
.six-adv-svc-row:last-child{border-bottom:none}
:not([data-theme="dark"]) .six-adv-svc-row{border-color:rgba(0,0,0,.06)}
.six-adv-svc-name{font-size:13px;color:var(--text2)}
.six-adv-svc-price{font-size:13px;font-weight:700}
.six-adv-footer{font-size:11px;color:var(--text3);text-align:center;padding-top:10px;border-top:1px solid var(--border);line-height:1.5}

/* Legend */
.six-legend-item{display:flex;align-items:center;gap:6px;font-size:12px;color:var(--text2)}
.six-legend-dot{width:10px;height:10px;border-radius:3px;flex-shrink:0}

/* Responsive */
@media(max-width:900px){
    .six-kpi-row{grid-template-columns:1fr 1fr;gap:10px}
    .six-hero-row{grid-template-columns:1fr;gap:14px}
    .six-chart-pane{min-height:auto}
}
@media(max-width:560px){
    .six-kpi-row{grid-template-columns:1fr 1fr;gap:8px}
    .six-kc{padding:16px}
    .six-kc-val{font-size:20px}
    .six-hero-row{grid-template-columns:1fr}
    .six-chart-pane{padding:16px}
    .six-chart-pane{min-height:280px}
    .six-chart-pane > div{min-height:200px}
}

/* ── Comprehensive theme text fixes ─────────────────────────────── */
/* All text in portal uses CSS vars — these vars are correct already. */
/* These rules override anything that breaks them. */

/* KPI cards */
.six-kc .six-kc-label,.six-kc .six-kc-sub,.six-kc .six-kc-from{color:var(--text3)}
.six-kc .six-kc-val{color:var(--text1)}

/* Hero panes */
.six-chart-pane,.six-advisor-pane{color:var(--text1)}
.six-pane-title{color:var(--text1)}

/* Advisor section */
.six-adv-svc-name{color:var(--text2)}
.six-adv-footer{color:var(--text3)}

/* Greeting */
.six-page-title{color:var(--text1)}
.six-page-sub{color:var(--text2)}

/* Legend */
.six-legend-item{color:var(--text2)}

/* Nav */
.six-nav-item{color:var(--text2)}
.six-nav-item.active{color:var(--text1)}
.six-nav-label{color:var(--text3)}

/* Chart month labels — set via JS tickCol which now uses correct isDark */

</style>

<style>
/* Growth projection card fills the pane; the plot keeps a fixed, bounded
   height so it can never run away. */
#six-analytics-chart { width:100%; height:100%; }
#analytics-root { border-radius:14px !important; height:100%; overflow:hidden; display:flex; flex-direction:column; }
#proj-plot { height:250px !important; }
.proj-pill{cursor:pointer;font-size:11.5px;font-weight:700;padding:5px 12px;border-radius:20px;border:1px solid transparent;transition:all .18s;user-select:none}
.proj-pill.off{opacity:.4;cursor:not-allowed}
</style>

<script>
// ── Visitors: before us vs with us ───────────────────────────────────────────
// Two lines, visitors only. "Without us" is where their traffic was sitting
// before we started (advisor-entered where we have it, otherwise the share of
// today's traffic that isn't coming from work we do). "With us" is the combined
// figure across every service they're paying for. The badge says plainly
// whether that second line is measured or still projected — we never pass an
// estimate off as measured traffic.
(function() {
  var VIS   = <?php echo wp_json_encode($six_visits); ?>;
  // Named by the metric that won, not by a source column that can say
  // something else. A caption naming the wrong tool is worse than one
  // naming none, because the client goes and checks it.
  var tool  = VIS.measured_tool || 'Google Search Console';
  var mount = document.getElementById('six-analytics-chart');
  if (!mount) return;

  var ns = 'http://www.w3.org/2000/svg';
  var isDark, GEO = null;

  function theme(){
    var r = document.getElementById('six-portal-root') || document.documentElement;
    if (r.getAttribute('data-theme') === 'dark')  return true;
    if (r.getAttribute('data-theme') === 'light') return false;
    return (localStorage.getItem('six_theme') || 'light') === 'dark';
  }
  function grid(){ return isDark ? 'rgba(255,255,255,0.06)' : 'rgba(15,20,40,0.07)'; }
  function lbl(){  return isDark ? 'rgba(255,255,255,0.34)' : 'rgba(15,20,40,0.42)'; }
  function fmt(n){ return Math.round(n).toLocaleString(); }

  if (!VIS.has) {
    isDark = theme();
    mount.innerHTML = '<div id="analytics-root" style="background:'+(isDark?'#0B0F1A':'#F4F6FB')+';padding:28px;display:flex;align-items:center;justify-content:center;text-align:center">'
      + '<div style="color:'+(isDark?'rgba(255,255,255,.5)':'rgba(15,20,40,.5)')+';font-size:13px;line-height:1.6;max-width:300px">Your visitor comparison appears here once a service is active.</div></div>';
    return;
  }

  // Catmull-Rom through the points for a smooth line.
  function smooth(pts){
    if (pts.length < 2) return pts.length ? 'M '+pts[0][0]+','+pts[0][1] : '';
    var d = 'M ' + pts[0][0] + ',' + pts[0][1];
    for (var i=0;i<pts.length-1;i++){
      var p0=pts[Math.max(0,i-1)], p1=pts[i], p2=pts[i+1], p3=pts[Math.min(pts.length-1,i+2)];
      d += ' C '+(p1[0]+(p2[0]-p0[0])/6)+','+(p1[1]+(p2[1]-p0[1])/6)
         + ' '+(p2[0]-(p3[0]-p1[0])/6)+','+(p2[1]-(p3[1]-p1[1])/6)
         + ' '+p2[0]+','+p2[1];
    }
    return d;
  }

  function render(){
    var wrap = document.getElementById('vis-plot');
    var svg  = document.getElementById('vis-svg');
    if (!wrap || !svg) return;
    var W = wrap.clientWidth, H = wrap.clientHeight;
    if (!W || !H) return;
    svg.setAttribute('viewBox','0 0 '+W+' '+H);

    var pad = { t:14, b:26, l:46, r:22 };
    var pts = VIS.points, n = pts.length;
    // A "without us" line only exists when we could fit one on readings from
    // before the engagement started. Where we could not, nothing is drawn
    // rather than a flat line asserted at a baseline nobody measured.
    // The split is the day the service was switched on. Before it there is
    // one line, because there was nothing to compare against yet; from it
    // the measured line and the "without us" line diverge. A client whose
    // service started before this window sees both lines run the full width
    // (split 0); one with no recorded start date sees neither (split null),
    // because a comparison line drawn from no start date is a claim about a
    // day we never identified.
    var split = (VIS.split_at === null || VIS.split_at === undefined) ? -1 : VIS.split_at;
    var hasBefore = VIS.projected_from && VIS.projected_from !== 'none' && split >= 0;

    // The line tops out at 80% of the plot: a chart whose line touches the
    // frame reads as a number with nowhere left to go.
    var peak = Math.max.apply(null, pts.map(function(p){
      return (hasBefore && p.before !== null && p.before !== undefined)
        ? Math.max(p.before, p.after) : p.after;
    })) || 1;
    var maxY = peak / 0.88;
    // Horizontally this used to stop at 80% of the plot, reserving the right
    // fifth for "the end of the line's marker and its label" — but no end
    // label is ever drawn, so a fifth of the chart was blank. That empty
    // band is most of why the chart read as unfinished next to Search
    // Console, which runs its line the full width. Keep only what the end
    // marker needs.
    var spanW = (W - pad.l - pad.r) * 0.985;
    var X = function(i){ return pad.l + (n > 1 ? (i/(n-1)) * spanW : spanW/2); };
    var Y = function(v){ return H-pad.b - (v/maxY) * (H-pad.t-pad.b); };

    var g = document.getElementById('vis-grid'); g.innerHTML='';
    var yl = document.getElementById('vis-ylbl'); yl.innerHTML='';
    for (var s=0;s<=4;s++){
      var val = maxY * s/4, y = Y(val);
      var ln = document.createElementNS(ns,'line');
      ln.setAttribute('x1',pad.l); ln.setAttribute('x2',W-pad.r);
      ln.setAttribute('y1',y);     ln.setAttribute('y2',y);
      ln.setAttribute('stroke',grid()); ln.setAttribute('stroke-width','1');
      g.appendChild(ln);
      var t = document.createElementNS(ns,'text');
      t.setAttribute('x',pad.l-8); t.setAttribute('y',y+3);
      t.setAttribute('text-anchor','end'); t.setAttribute('font-size','10');
      t.setAttribute('fill',lbl()); t.setAttribute('font-family','monospace');
      t.textContent = val>=1000 ? (Math.round(val/100)/10)+'k' : Math.round(val);
      yl.appendChild(t);
    }
    // Real dates. The axis used to read "Wk 1 … Wk 12", which told a client
    // nothing about when any of it happened; the server now sends a date and
    // a short label with every point. Pick four evenly spaced ticks for
    // whatever number of points came back, and keep the first and last.
    var xl = document.getElementById('vis-xlbl'); xl.innerHTML='';
    var ticks = [];
    if (n <= 4) { for (var ti=0; ti<n; ti++) ticks.push(ti); }
    else { ticks = [0, Math.round((n-1)/3), Math.round(2*(n-1)/3), n-1]; }
    ticks.filter(function(v,i,a){ return a.indexOf(v)===i; }).forEach(function(i){
      var t = document.createElementNS(ns,'text');
      t.setAttribute('x',X(i)); t.setAttribute('y',H-9);
      t.setAttribute('text-anchor', i===0 ? 'start' : (i===n-1 ? 'end' : 'middle'));
      t.setAttribute('font-size','10');
      t.setAttribute('fill',lbl()); t.setAttribute('font-family','monospace');
      t.textContent = (pts[i] && pts[i].label) ? pts[i].label : ('Wk ' + (i+1));
      xl.appendChild(t);
    });

    // The day the service was switched on, marked on the plot. Without it
    // the divergence looks like something that happened on its own.
    if (split > 0 && split < n) {
      var sx = X(split);
      var sl = document.createElementNS(ns,'line');
      sl.setAttribute('x1',sx); sl.setAttribute('x2',sx);
      sl.setAttribute('y1',pad.t); sl.setAttribute('y2',H-pad.b);
      sl.setAttribute('stroke', isDark ? 'rgba(255,255,255,0.18)' : 'rgba(15,20,40,0.18)');
      sl.setAttribute('stroke-width','1'); sl.setAttribute('stroke-dasharray','3 4');
      g.appendChild(sl);
      var st = document.createElementNS(ns,'text');
      st.setAttribute('x', sx + 5); st.setAttribute('y', pad.t + 11);
      st.setAttribute('font-size','10'); st.setAttribute('fill', lbl());
      st.setAttribute('font-family','monospace');
      st.textContent = 'we started';
      g.appendChild(st);
    }

    var afterPts = pts.map(function(p,i){ return [X(i), Y(p.after)]; });
    document.getElementById('vis-after').setAttribute('d', smooth(afterPts));

    if (hasBefore) {
      // Only from the split onwards. Mapping every point would draw the
      // grey line across days before the work started, where it would be
      // claiming to describe a period in which we did nothing.
      var beforePts = [];
      for (var bi = Math.max(0, split); bi < n; bi++) {
        if (pts[bi].before === null || pts[bi].before === undefined) continue;
        beforePts.push([X(bi), Y(pts[bi].before)]);
      }
      if (beforePts.length < 2) {
        document.getElementById('vis-gap').setAttribute('d','');
        document.getElementById('vis-before').setAttribute('d','');
      } else {
      var afterFrom = afterPts.slice(Math.max(0, split));
      // Shade the gap between the two lines — that gap is the whole point.
      var rev = ''; for (var k=beforePts.length-1;k>=0;k--){ rev += 'L '+beforePts[k][0]+','+beforePts[k][1]+' '; }
      document.getElementById('vis-gap').setAttribute('d',
        smooth(afterFrom) + ' L ' + beforePts[beforePts.length-1][0] + ',' + beforePts[beforePts.length-1][1] + ' ' + rev + ' Z');
      document.getElementById('vis-before').setAttribute('d', smooth(beforePts));
      }
    } else {
      document.getElementById('vis-gap').setAttribute('d','');
      document.getElementById('vis-before').setAttribute('d','');
    }

    var end = document.getElementById('vis-end');
    end.setAttribute('cx', afterPts[afterPts.length-1][0]);
    end.setAttribute('cy', afterPts[afterPts.length-1][1]);

    // spanW goes in GEO because the hover has to invert X() exactly. It used
    // to divide by the full plot width while X() multiplies by 80% of it, so
    // every lookup landed at 0.8 of the index under the cursor — hover over
    // week 6 and week 4 or 5 came back. Any future change to X() has to
    // change here too, which is the reason the span travels with it rather
    // than being written out twice.
    GEO = { X:X, Y:Y, pad:pad, W:W, H:H, n:n, spanW:spanW };
  }

  function build(){
    isDark = theme();
    var bg     = isDark ? '#0B0F1A' : '#F4F6FB';
    var strong = isDark ? '#fff' : '#0f1428';
    var muted  = isDark ? 'rgba(255,255,255,.32)' : 'rgba(15,20,40,.4)';
    var measured = VIS.source === 'measured';
    var live     = measured || VIS.source === 'live';
    var hasFit   = VIS.projected_from === 'fit';
    // "+N vs before" is only a real comparison when there is a fitted line to
    // compare against. Against a flat assumed baseline it was arithmetic on a
    // number nobody measured.
    var lift     = hasFit ? (VIS.current_mo - VIS.baseline_mo) : 0;
    var badge    = measured ? 'Measured' : (VIS.source === 'live' ? 'Live' : 'Projected');
    var lastMo   = VIS.last_month || null;
    var target   = VIS.target || null;
    var unit     = VIS.metric || 'visitors';
    // The short form repeated beside every figure in the row, so all three
    // are visibly the same thing. "organic sessions" is too long to sit
    // after a number three times; "sessions" and "clicks" are not.
    var unitShort = /click/i.test(unit) ? 'clicks'
                  : /session/i.test(unit) ? 'sessions'
                  : 'visitors';
    // Why the comparison line is absent, in four or five words, for the
    // legend. The full sentence stays in the caption and the tooltip.
    // Pressing Backfill twice and seeing no second line taught nobody
    // anything, and this is the first place anyone looks.
    var blockerShort = ({
      'no_start'      : 'no start date recorded',
      'no_readings'   : 'no daily readings yet',
      'too_few_before': 'too little history before we started',
      'fit_failed'    : 'the earlier readings could not be fitted',
      'no_dates'      : 'nothing to compare against yet'
    })[VIS.blocker] || 'not enough history before we started';

    // The range pills. The current one is kept out of the links so it reads
    // as state rather than as something to click.
    var rangeBtns = '';
    Object.keys(VIS.ranges || {}).forEach(function(d){
      var on = String(VIS.range) === String(d);
      var u  = new URL(window.location.href);
      u.searchParams.set('range', d);
      rangeBtns += '<a href="' + u.pathname + u.search + '" style="font-size:10.5px;font-weight:700;'
        + 'padding:4px 9px;border-radius:14px;text-decoration:none;white-space:nowrap;'
        + (on ? 'background:#FF6699;color:#fff'
              : 'color:'+muted+';border:1px solid '+(isDark?'rgba(255,255,255,.14)':'rgba(15,20,40,.14)'))
        + '">' + VIS.ranges[d].replace('Last ','') + '</a>';
    });
    // Say what the chart is actually showing. The old subtitle promised a
    // comparison the chart could not always draw.
    var subtitle = hasFit
      ? ('Your own trend before we started, carried forward, against what actually happened')
      : (VIS.daily
          ? ('Measured ' + unit + ', day by day')
          : 'Measured across the services you are running with us');

    mount.innerHTML = [
    '<div id="analytics-root" style="background:'+bg+';padding:20px 22px 14px;font-family:var(--font-body);transition:background .3s">',
    '  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px">',
    '    <div>',
    '      <div style="display:flex;align-items:center;gap:9px">',
    '        <div style="font-size:15px;font-weight:700;letter-spacing:-.01em;color:'+(isDark?'rgba(255,255,255,.9)':'rgba(15,20,40,.9)')+'">Visitors</div>',
    '        <span style="font-size:9.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;'
         + (live ? 'color:#0b3b1e;background:#56D364' : 'color:#5b4708;background:#E3B341')
         + ';padding:2.5px 7px;border-radius:5px">' + badge + '</span>',
    '      </div>',
    '      <div style="font-size:11.5px;color:'+muted+';margin-top:4px">'+subtitle+'</div>',
    '    </div>',
    /* The window picker. The chart was fixed at 30 days with no way to ask
     * for anything else, so a quiet fortnight could not be told from a
     * trend. These are links rather than a JS control because the server
     * already slices the series — reloading with ?range= keeps one
     * implementation of the window instead of two that can disagree. */
    '    <div style="display:flex;gap:4px;flex-shrink:0;flex-wrap:wrap;justify-content:flex-end">' + rangeBtns + '</div>',
    '  </div>',
    /* One row, one unit, in time order.
     *
     * These three used to sit apart — the 30-day total alone in the top
     * right, last month and the target on a strip below — and they were not
     * comparable. The top right read "3,745 organic sessions · last 30 days"
     * while the strip underneath read "October 2026 · 114 visitors", which
     * was the MEAN of the five October days that happened to fall inside the
     * 30-day display window, printed as if it were the month's total. Two
     * numbers for the same thing, thirty times apart, labelled the same way.
     *
     * Now all three are monthly totals of the same metric, carry the same
     * unit, and sit next to each other so the comparison is the obvious one:
     * where we are, where we were, where we are going. Anything we cannot
     * state on that basis is left out rather than converted. */
    '  <div style="display:flex;flex-wrap:wrap;align-items:flex-end;gap:26px;margin-top:12px;padding-top:12px;border-top:1px solid '+(isDark?'rgba(255,255,255,.08)':'rgba(15,20,40,.08)')+'">'
      + '<div><div style="font-size:10px;letter-spacing:.05em;text-transform:uppercase;color:'+muted+'">Last 30 days</div>'
      + '<div style="font-size:22px;font-weight:800;letter-spacing:-.02em;font-variant-numeric:tabular-nums;color:'+strong+'">'+fmt(VIS.current_mo)
      + ' <span style="font-size:10.5px;font-weight:400;color:'+muted+'">'+unitShort+'</span></div>'
      + (lift>0 ? '<div style="font-size:10px;color:#1a7f5a;font-weight:700">+'+fmt(lift)+' vs your own trend</div>' : '')
      + '</div>'
      + (lastMo ?
        '<div><div style="font-size:10px;letter-spacing:.05em;text-transform:uppercase;color:'+muted+'">'+lastMo.label+'</div>'
        + '<div style="font-size:16px;font-weight:700;font-variant-numeric:tabular-nums;color:'+strong+'">'+fmt(lastMo.value)
        + ' <span style="font-size:10.5px;font-weight:400;color:'+muted+'">'+unitShort+'</span></div></div>' : '')
      + (target ?
        '<div><div style="font-size:10px;letter-spacing:.05em;text-transform:uppercase;color:'+muted+'">Target &middot; '+target.label+'</div>'
        + '<div style="font-size:16px;font-weight:700;font-variant-numeric:tabular-nums;color:#FF6699">'+fmt(target.value)
        + ' <span style="font-size:10.5px;font-weight:400;color:'+muted+'">'+unitShort+' / mo</span></div></div>' : '')
    + '  </div>',
    /* The legend listed "Without us" whether or not that line was drawn, so
     * a client whose comparison could not be built read a key for a line
     * that was not on the chart and assumed something was broken. It is
     * listed only when it exists; when it does not, the reason takes its
     * place, in the legend row where it will actually be read rather than
     * in grey 10px at the foot of the card. */
    '  <div style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin:12px 0 2px;font-size:11px;color:'+muted+'">',
    '    <span style="display:flex;align-items:center;gap:6px"><span style="width:14px;height:2.6px;border-radius:2px;background:#FF6699;display:inline-block"></span>With 6ix Developers</span>',
    (hasFit
      ? '    <span style="display:flex;align-items:center;gap:6px"><span style="width:14px;height:0;border-top:2px dashed '+(isDark?'rgba(255,255,255,.45)':'rgba(15,20,40,.4)')+';display:inline-block"></span>Without us</span>'
      : '    <span title="'+String(VIS.note||'').replace(/"/g,'&quot;')+'" style="display:flex;align-items:center;gap:6px;opacity:.8">'
        + '<span style="width:14px;height:0;border-top:2px dashed '+(isDark?'rgba(255,255,255,.2)':'rgba(15,20,40,.18)')+';display:inline-block"></span>'
        + '<span style="text-decoration:underline dotted">No &ldquo;without us&rdquo; line &mdash; ' + blockerShort + '</span></span>'),
    '  </div>',
    '  <div id="vis-plot" style="position:relative;width:100%;height:210px;margin:6px 0 4px">',
    '    <svg id="vis-svg" style="width:100%;height:100%;overflow:visible" role="img" aria-label="Visitors over the last 30 days, with and without 6ix Developers">',
    '      <defs>',
    '        <linearGradient id="visGap" x1="0" y1="0" x2="0" y2="1">',
    '          <stop offset="0%" stop-color="#FF6699" stop-opacity=".22"/>',
    '          <stop offset="100%" stop-color="#FF6699" stop-opacity=".02"/>',
    '        </linearGradient>',
    '      </defs>',
    '      <g id="vis-grid"></g>',
    '      <path id="vis-gap" fill="url(#visGap)"/>',
    '      <path id="vis-before" fill="none" stroke="'+(isDark?'rgba(255,255,255,.45)':'rgba(15,20,40,.4)')+'" stroke-width="2" stroke-dasharray="5,4"/>',
    '      <path id="vis-after" fill="none" stroke="#FF6699" stroke-width="2.6" stroke-linecap="round"/>',
    '      <g id="vis-xlbl"></g><g id="vis-ylbl"></g>',
    '      <circle id="vis-end" r="4.5" fill="#FF6699"/>',
    '      <line id="vis-hv" stroke="'+(isDark?'rgba(255,255,255,.22)':'rgba(15,20,40,.22)')+'" stroke-width="1" stroke-dasharray="3,3" opacity="0"/>',
    '      <circle id="vis-hdot" r="4" fill="#FF6699" stroke="'+bg+'" stroke-width="2" opacity="0"/>',
    '      <circle id="vis-hdot-b" r="3.5" fill="'+(isDark?'rgba(255,255,255,.55)':'rgba(15,20,40,.45)')+'" stroke="'+bg+'" stroke-width="2" opacity="0"/>',
    '    </svg>',
    // Fully opaque. At 98% the "we started" label drawn in the SVG beneath
    // bled through the tooltip and the two sets of text overlapped.
    '    <div id="vis-tt" style="position:absolute;pointer-events:none;opacity:0;background:'+(isDark?'#121826':'#ffffff')+';border:1px solid '+(isDark?'rgba(255,102,153,.25)':'rgba(15,20,40,.14)')+';border-radius:9px;padding:8px 11px;font-size:11.5px;min-width:172px;box-shadow:0 8px 28px rgba(0,0,0,.32);transition:opacity .12s;z-index:20;color:'+strong+'">',
    '      <div id="vis-tt-w" style="font-size:9.5px;text-transform:uppercase;letter-spacing:.06em;opacity:.5;margin-bottom:5px"></div>',
    '      <div style="display:flex;justify-content:space-between;gap:12px;margin-bottom:2px"><span style="color:#FF6699;font-weight:700">With us</span><span id="vis-tt-a" style="font-variant-numeric:tabular-nums;font-weight:700"></span></div>',
    '      <div id="vis-tt-brow" style="display:none;justify-content:space-between;gap:12px;font-size:10.5px;opacity:.75"><span>Without us</span><span id="vis-tt-b" style="font-variant-numeric:tabular-nums"></span></div>',
    '      <div id="vis-tt-drow" style="display:none;justify-content:space-between;gap:12px;font-size:10.5px;margin-top:4px;padding-top:4px;border-top:1px solid '+(isDark?'rgba(255,255,255,.1)':'rgba(15,20,40,.1)')+'"><span style="opacity:.6">Difference</span><span id="vis-tt-d" style="font-variant-numeric:tabular-nums;font-weight:700"></span></div>',
    '    </div>',
    '  </div>',
    '  <div style="font-size:10.5px;line-height:1.5;color:'+(isDark?'rgba(255,255,255,.34)':'rgba(15,20,40,.45)')+';margin-top:6px">'
       + (!live
          ? 'Entered by your advisor. It becomes a daily measured line once Google Analytics or Search Console is connected under Data Sources.'
          : hasFit
            ? ('The last ' + (VIS.window_days || 30) + ' days, smoothed over seven so a weekend does not read as a drop. '
               + 'Solid line: your ' + unit + ', measured daily by ' + tool + '. '
               + 'Dashed line, from the day we started' + (VIS.split_on ? ' (' + VIS.split_on + ')' : '') + ': '
               + (VIS.hold_level ? 'the ' + fmt(VIS.hold_level) + ' a day you were averaging' : 'the level you were holding')
               + ' over the ' + VIS.fitted_on + ' days before that, held flat. We hold it rather than '
               + 'projecting growth, because nobody can show what an untouched site would have done.')
            : (VIS.blocker === 'no_start'
               ? ('Your ' + unit + ', measured daily by ' + tool + '. '
                  + 'The "without us" comparison needs the date the work began, which has not been recorded yet — your advisor can add it.')
               : VIS.daily
               ? ('Your ' + unit + ', measured daily by ' + tool + '. '
                  + (VIS.note || 'There is not yet enough history from before we started to draw a "without us" comparison.'))
               : 'Measured across the services you\'re running with us.'))
       + '</div>',
    '</div>'
    ].join('');

    var plot = document.getElementById('vis-plot');
    plot.addEventListener('mousemove', function(e){
      if (!GEO) return;
      var rect = plot.getBoundingClientRect();
      // The exact inverse of X(): X(i) = pad.l + (i/(n-1)) * spanW.
      var i = GEO.n > 1
        ? Math.round((((e.clientX - rect.left) - GEO.pad.l) / GEO.spanW) * (GEO.n - 1))
        : 0;
      i = Math.max(0, Math.min(GEO.n-1, i));
      var p = VIS.points[i], x = GEO.X(i);
      var hv = document.getElementById('vis-hv');
      hv.setAttribute('x1',x); hv.setAttribute('x2',x);
      hv.setAttribute('y1',GEO.pad.t); hv.setAttribute('y2',GEO.H-GEO.pad.b);
      hv.setAttribute('opacity','1');
      // Put a dot on the line being read. Search Console and GA4 both do
      // this, and without it the crosshair is a vertical line with no
      // indication of which value on it the tooltip belongs to.
      var dot = document.getElementById('vis-hdot');
      dot.setAttribute('cx', x); dot.setAttribute('cy', GEO.Y(p.after));
      dot.setAttribute('opacity','1');
      var dotB = document.getElementById('vis-hdot-b');
      var hasB = (p.before !== null && p.before !== undefined);
      if (hasB) { dotB.setAttribute('cx', x); dotB.setAttribute('cy', GEO.Y(p.before)); dotB.setAttribute('opacity','1'); }
      else dotB.setAttribute('opacity','0');

      // The real date, not "Week N". The axis has carried real dates since
      // the series went daily, and a tooltip saying "Week 6" next to an axis
      // saying "14 Nov" is the chart disagreeing with itself.
      document.getElementById('vis-tt-w').textContent =
        p.date ? new Date(p.date + 'T00:00:00').toLocaleDateString(undefined,
                   { weekday:'short', day:'numeric', month:'short' })
               : (p.label || ('Day ' + (i+1)));
      document.getElementById('vis-tt-a').textContent = fmt(p.after) + ' ' + unitShort;
      var ttb = document.getElementById('vis-tt-b');
      var ttbRow = document.getElementById('vis-tt-brow');
      // Before the split there is no "without us" value, and fmt(null) was
      // printing 0 — a measured-looking zero on days we had not started.
      if (ttbRow) ttbRow.style.display = hasB ? 'flex' : 'none';
      if (ttb && hasB) ttb.textContent = fmt(p.before) + ' ' + unitShort;
      // The gap is the number the whole chart exists to show, so it is
      // stated rather than left to be eyeballed off two lines.
      var ttd = document.getElementById('vis-tt-d');
      var ttdRow = document.getElementById('vis-tt-drow');
      if (ttdRow) ttdRow.style.display = hasB ? 'flex' : 'none';
      if (ttd && hasB) {
        var diff = p.after - p.before;
        ttd.textContent = (diff >= 0 ? '+' : '−') + fmt(Math.abs(diff)) + ' ' + unitShort;
        ttd.style.color = diff >= 0 ? '#1a7f5a' : (isDark ? 'rgba(255,255,255,.6)' : 'rgba(15,20,40,.5)');
      }
      var tt = document.getElementById('vis-tt');
      var left = x + 14; if (left + 185 > GEO.W) left = x - 185;
      tt.style.left = Math.max(0, left) + 'px'; tt.style.top = '10px'; tt.style.opacity = '1';
    });
    plot.addEventListener('mouseleave', function(){
      document.getElementById('vis-tt').style.opacity='0';
      document.getElementById('vis-hv').setAttribute('opacity','0');
      document.getElementById('vis-hdot').setAttribute('opacity','0');
      document.getElementById('vis-hdot-b').setAttribute('opacity','0');
    });

    render();
  }

  document.addEventListener('six-theme-changed', build);
  window.addEventListener('resize', render);
  window.addEventListener('load', render);
  // The theme toggle swaps an attribute rather than reloading the page, and
  // this chart reads its colours once at build time — so without a handle on
  // the builder it kept its light greys on a dark background.
  window.sixRedrawVisits = build;
  build();
})();
</script>





<!-- Connect Your Data Sources card removed from the customer dashboard (advisors set account IDs from their side). -->

<!-- Recommendations -->
<?php
$adv_recs=array_values(array_filter((array)$recs,fn($r)=>strpos($r->source??'','advisor_')===0));
$ai_recs =array_values(array_filter((array)$recs,fn($r)=>strpos($r->source??'','ai_')===0));
$all_show=array_merge($adv_recs,$ai_recs);
if(!empty($all_show)): ?>
<div class="six-card">
    <div class="six-card-header">
        <span class="six-card-title">Recommendations</span>
        <?php if(count($adv_recs)>0): ?><span style="font-size:11px;background:rgba(255,102,153,0.1);color:var(--pink);padding:3px 10px;border-radius:20px"><?php echo count($adv_recs); ?> from advisor</span><?php endif; ?>
    </div>
    <div class="six-card-body" style="padding:0">
    <?php foreach($all_show as $rec): $from_adv=strpos($rec->source??'','advisor_')===0; ?>
    <div id="rec-<?php echo $rec->id; ?>" style="padding:16px 20px;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;gap:12px;<?php echo $from_adv?'background:rgba(255,102,153,0.03)':''; ?>">
        <span style="font-size:20px;flex-shrink:0"><?php echo $from_adv?'':''; ?></span>
        <div style="flex:1">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap">
                <span style="font-size:13px;font-weight:600"><?php echo esc_html($rec->title); ?></span>
                <?php if($from_adv): ?><span style="font-size:10px;background:rgba(255,102,153,0.1);color:var(--pink);padding:2px 7px;border-radius:6px">From Advisor</span><?php endif; ?>
            </div>
            <div style="font-size:12px;color:var(--text2);line-height:1.65;margin-bottom:10px"><?php echo esc_html($rec->description); ?></div>
            <div style="display:flex;gap:8px">
                <?php if($from_adv): ?>
                <button class="six-btn six-btn-primary six-btn-sm six-respond-suggestion" data-rec-id="<?php echo $rec->id; ?>" data-response="approve" style="font-size:11px">✓ Approve</button>
                <button class="six-btn six-btn-ghost  six-btn-sm six-respond-suggestion" data-rec-id="<?php echo $rec->id; ?>" data-response="dismiss" style="font-size:11px;color:var(--text3)">Dismiss</button>
                <?php else: ?>
                <?php if($rec->action_label): ?><button class="six-btn six-btn-primary six-btn-sm six-approve-rec" data-rec-id="<?php echo $rec->id; ?>" style="font-size:11px">✓ <?php echo esc_html($rec->action_label); ?></button><?php endif; ?>
                <button class="six-btn six-btn-ghost six-btn-sm six-dismiss-rec" data-rec-id="<?php echo $rec->id; ?>" style="font-size:11px">Dismiss</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php /* The AI Insights tab is gone. It generated commentary about the
         client's own business from a model rather than from their numbers,
         which is the one thing this dashboard must not do. */ ?>
<?php elseif($active_tab==='competitor'):
$domain  = $website_url ? preg_replace('/^www\./','',(parse_url($website_url,PHP_URL_HOST)??'')) : '';
$has_data = $domain || $ai_industry || ($checkout->competitors ?? '');
$saved_comps = array_filter(array_map('trim', explode(',', $checkout->competitors ?? '')));
$ctx     = "Business: {$ai_business}, Industry: {$ai_industry}, Website: ".($domain?:'not set').", Location: ".($checkout->location??'not set').", Current services: ".($ai_svc_names?:'none').". Known competitors: ".($comp_str?:'analyze typical industry competitors').". Available 6ix services: Google Ads, SEO, , Website Development.";
?>
<?php
$comp_saved  = get_user_meta($user_id,'six_comp_analysis_data',true);
$comp_last   = intval(get_user_meta($user_id,'six_comp_analysis_at',true));
$comp_window = 30*DAY_IN_SECONDS;
$comp_locked = $comp_last && (time()-$comp_last)<$comp_window;
$comp_next   = $comp_last + $comp_window;
$comp_rows   = (is_array($comp_saved) && !empty($comp_saved['rows'])) ? $comp_saved['rows'] : array();
?>
<div class="six-page-header">
    <div><h1 class="six-page-title">Competitor Intelligence</h1><p class="six-page-sub">Live competitor data for your market — refreshed monthly</p></div>
    <?php if($comp_locked): ?>
    <button class="six-btn six-btn-ghost" id="six-run-competitor-analysis" disabled title="One analysis per month keeps the data meaningful" style="opacity:.65;cursor:not-allowed">Next analysis <?php echo date('M j', $comp_next); ?></button>
    <?php else: ?>
    <button class="six-btn six-btn-primary" id="six-run-competitor-analysis">Run Analysis</button>
    <?php endif; ?>
</div>
<?php if(!$has_data): ?>
<div class="six-card"><div class="six-card-body" style="text-align:center;padding:60px">
    <div style="font-size:40px;margin-bottom:16px"></div>
    <div style="font-size:15px;font-weight:600;margin-bottom:8px">Set up your profile first</div>
    <p style="font-size:13px;color:var(--text2);max-width:360px;margin:0 auto 20px;line-height:1.7">Add your website and industry to your profile and we can run a competitor analysis. Your advisor can add them for you.</p>
    <a href="?tab=profile" class="six-btn six-btn-primary">Complete Profile →</a>
</div></div>
<?php else: ?>
<div class="six-card" style="margin-bottom:20px">
    <div class="six-card-body" style="padding:14px 18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
        <div style="display:flex;gap:24px;flex-wrap:wrap">
            <?php foreach(array('Your Site'=>$domain?:'Not set','Industry'=>$ai_industry?:'Not set','Competitors'=>$comp_str?:'Not set') as $lbl=>$val): ?>
            <div><div style="font-size:10px;color:var(--text3);font-weight:600;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:2px"><?php echo $lbl; ?></div><div style="font-size:13px;font-weight:600"><?php echo esc_html(strlen($val)>40?substr($val,0,37).'…':$val); ?></div></div>
            <?php endforeach; ?>
        </div>
        <a href="?tab=profile" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px"> Update</a>
    </div>
</div>
<div id="comp-meta" style="font-size:12px;color:var(--text3);margin-bottom:10px">
    <?php if($comp_last): ?>Last analyzed <?php echo date('M j, Y', $comp_last); ?> &middot; next available <?php echo date('M j, Y', $comp_next); ?><?php else: ?>Run your first analysis to pull live competitor data into the table below.<?php endif; ?>
</div>

<?php
/* The client's own line, on the same table.
 *
 * A table of competitors with the client missing from it answers "who else is
 * out there" and not the question they clicked to ask, which is "where am I".
 * Their own row carries the SAME third-party estimate as everybody else's, so
 * the comparison is like with like. Their measured analytics are a different
 * claim and get their own line underneath, named as measured.
 */
$comp_you   = (is_array($comp_saved) && !empty($comp_saved['you'])) ? $comp_saved['you'] : null;
$comp_place = $comp_saved['place'] ?? null;
$comp_of    = $comp_saved['of'] ?? (count($comp_rows) + ($comp_you ? 1 : 0));
$comp_all   = $comp_rows;
if ($comp_you) $comp_all[] = $comp_you;
usort($comp_all, function($a,$b){ return intval($b['visits']) <=> intval($a['visits']); });

/* Their real figure, where an account is connected. Shown beside the estimate
   rather than inside the column, because a measured number and an estimated
   one on the same axis is exactly the comparison a client can catch us
   making. */
$comp_measured = null;
if (class_exists('Six_Dash_Metrics')) {
    $mv = Six_Dash_Metrics::live('seo', $user_id);
    if (is_array($mv) && !empty($mv['organic_visitors'])) {
        $comp_measured = (int) $mv['organic_visitors'];
    }
}
?>
<div class="six-card">
    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
        <span class="six-card-title">Where you stand</span>
        <span style="font-size:11px;color:var(--text3)">
            <?php if($comp_place): ?>#<?php echo (int)$comp_place; ?> of <?php echo (int)$comp_of; ?> by estimated organic visits
            <?php else: ?>Live search data<?php endif; ?>
        </span>
    </div>
    <div class="six-card-body" style="padding:0;overflow-x:auto">
        <table style="width:100%;border-collapse:collapse;min-width:660px">
            <thead>
                <tr style="text-align:left">
                    <?php $th='padding:10px 16px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text3);border-bottom:1px solid var(--border);white-space:nowrap'; ?>
                    <th style="<?php echo $th; ?>">#</th>
                    <th style="<?php echo $th; ?>">Site</th>
                    <th style="<?php echo $th; ?>;text-align:right">Est. Monthly Visits</th>
                    <th style="<?php echo $th; ?>;text-align:right">Keywords Ranked</th>
                    <th style="<?php echo $th; ?>;text-align:right">Shared Keywords</th>
                    <th style="<?php echo $th; ?>">What it means</th>
                </tr>
            </thead>
            <tbody id="comp-tbody">
                <?php if($comp_all): $td='padding:11px 16px;font-size:13px;border-bottom:1px solid rgba(255,255,255,0.04);vertical-align:top';
                    foreach($comp_all as $ri=>$r):
                        $is_you = !empty($r['you']); ?>
                <tr<?php echo $is_you ? ' style="background:rgba(255,102,153,0.07)"' : ''; ?>>
                    <td style="<?php echo $td; ?>;color:var(--text3);font-variant-numeric:tabular-nums"><?php echo $ri+1; ?></td>
                    <td style="<?php echo $td; ?>;font-weight:600"><?php echo esc_html($r['domain']); ?><?php
                        if($is_you): ?> <span style="font-size:10px;font-weight:700;color:var(--pink);background:rgba(255,102,153,0.12);padding:2px 6px;border-radius:20px;margin-left:4px">You</span><?php endif; ?></td>
                    <td style="<?php echo $td; ?>;text-align:right;font-variant-numeric:tabular-nums"><?php echo number_format(intval($r['visits'])); ?></td>
                    <td style="<?php echo $td; ?>;text-align:right;font-variant-numeric:tabular-nums"><?php echo number_format(intval($r['keywords'])); ?></td>
                    <td style="<?php echo $td; ?>;text-align:right;font-variant-numeric:tabular-nums"><?php echo number_format(intval($r['shared'])); ?></td>
                    <td style="<?php echo $td; ?>;color:var(--text2);font-size:12px"><?php echo esc_html($r['insight']??''); ?></td>
                </tr>
                <?php endforeach; else: ?>
                <tr><td colspan="6" style="padding:36px 16px;text-align:center;color:var(--text3);font-size:13px">No analysis yet — click <strong>Run Analysis</strong> to pull your competitors' traffic and keywords.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if($comp_all): ?>
    <div style="padding:12px 16px;border-top:1px solid var(--border);font-size:11px;color:var(--text3);line-height:1.6">
        Every figure in this table is a third-party estimate of what each site earns from search, pulled on the same day so the rows compare.
        <?php if($comp_measured !== null): ?>
        <br>Your own analytics measured <strong style="color:var(--text2)"><?php echo number_format($comp_measured); ?></strong> organic visitors over the last 30 days. That is the measured figure for this site. The estimate above is there so every row compares on the same basis.
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<div id="comp-run-msg" style="font-size:12px;margin-top:10px"></div>

<script>
(function(){
  var btn=document.getElementById('six-run-competitor-analysis');
  if(!btn||btn.disabled) return;
  var tbody=document.getElementById('comp-tbody'), meta=document.getElementById('comp-meta'), msg=document.getElementById('comp-run-msg');
  function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
  function nf(n){return (parseInt(n,10)||0).toLocaleString();}
  function fmtDate(ts){var d=new Date(ts*1000);return d.toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric'});}
  function render(rows){
    if(!rows||!rows.length){ tbody.innerHTML='<tr><td colspan="5" style="padding:36px 16px;text-align:center;color:var(--text3);font-size:13px">No competitor data found — your advisor can refine your keywords.</td></tr>'; return; }
    var td='padding:11px 16px;font-size:13px;border-bottom:1px solid rgba(255,255,255,0.04);vertical-align:top';
    tbody.innerHTML=rows.map(function(r){
      return '<tr>'
        +'<td style="'+td+';font-weight:600">'+esc(r.domain)+'</td>'
        +'<td style="'+td+';text-align:right;font-variant-numeric:tabular-nums">'+nf(r.visits)+'</td>'
        +'<td style="'+td+';text-align:right;font-variant-numeric:tabular-nums">'+nf(r.keywords)+'</td>'
        +'<td style="'+td+';text-align:right;font-variant-numeric:tabular-nums">'+nf(r.shared)+'</td>'
        +'<td style="'+td+';color:var(--text2);font-size:12px">'+esc(r.insight||'')+'</td></tr>';
    }).join('');
  }
  btn.addEventListener('click',function(){
    btn.textContent='Analyzing…'; btn.disabled=true; if(msg){msg.style.color='var(--text3)';msg.textContent='Pulling live competitor data — this can take a moment…';}
    post({action:'six_competitor_analysis'}).then(function(r){
      if(r&&r.success&&r.data&&r.data.data){
        render(r.data.data.rows||[]);
        if(meta) meta.innerHTML='Last analyzed '+fmtDate(r.data.ran_at)+' &middot; next available '+fmtDate(r.data.next_at);
        if(msg){msg.style.color='var(--success)';msg.textContent=r.data.locked?'Showing your saved analysis (one run per month).':'Analysis complete and saved.';}
        // Lock the button until next month.
        btn.className='six-btn six-btn-ghost'; btn.style.opacity='.65'; btn.style.cursor='not-allowed';
        btn.textContent='Next analysis '+new Date(r.data.next_at*1000).toLocaleDateString(undefined,{month:'short',day:'numeric'});
        btn.disabled=true;
      } else {
        btn.textContent='Run Analysis'; btn.disabled=false;
        if(msg){msg.style.color='var(--danger)';msg.textContent=(r&&r.data)||'Could not run analysis.';}
      }
    }).catch(function(){ btn.textContent='Run Analysis'; btn.disabled=false; if(msg){msg.style.color='var(--danger)';msg.textContent='Network error — please try again.';} });
  });
})();
</script>
<?php endif; ?>

<?php elseif($active_tab==='services'): ?>
<div class="six-page-header"><div><h1 class="six-page-title">Services</h1><p class="six-page-sub">Manage your marketing services and budgets</p></div></div>
<div class="six-services-grid">
<?php
$all_svc_defs=array(
    array('slug'=>'google-ads',       'name'=>'Google Ads',              'desc'=>'Paid ads that reach people searching for what you sell, today.'),
    array('slug'=>'seo',              'name'=>'SEO',                     'desc'=>'Rankings that build month over month and keep working after the work stops.'),
    array('slug'=>'google-business',  'name'=>'GMB', 'desc'=>'Show up on the map when people nearby search, and turn that into calls and visits.'),
    array('slug'=>'website',          'name'=>'Website Development',     'desc'=>'A site built to turn visitors into enquiries, and to grow with you.'),
);
foreach($all_svc_defs as $def):
    $existing=null; foreach($services as $s){if($s->service_slug===$def['slug']){$existing=$s;break;}}
    $sd=$svc_def[$def['slug']]??array('icon'=>'','color'=>'var(--pink)');
    $pending_req=$existing?get_user_meta($user_id,'six_budget_req_'.$existing->id,true):null;
?>
<div class="six-card">
    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:14px">
        <div style="display:flex;align-items:center;gap:12px">
            <div style="width:42px;height:42px;border-radius:11px;background:<?php echo $sd['color']; ?>18;display:flex;align-items:center;justify-content:center;font-size:20px"><?php echo $sd['icon']; ?></div>
            <div><div style="font-size:14px;font-weight:700"><?php echo esc_html($def['name']); ?></div><div style="font-size:11px;color:var(--text3);margin-top:2px"><?php echo esc_html($def['desc']); ?></div></div>
        </div>
        <?php if($existing): ?><span class="six-status-badge <?php echo $existing->status; ?>"><?php echo ucfirst($existing->status); ?></span><?php else: ?><span style="font-size:11px;color:var(--text3);background:var(--dark4);padding:3px 9px;border-radius:8px">Not Active</span><?php endif; ?>
    </div>
    <div class="six-card-body" style="padding:14px 16px">
    <?php if($existing&&$existing->status==='active'): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
            <span style="font-size:11px;color:var(--text3);font-weight:600;text-transform:uppercase;letter-spacing:0.5px">Monthly Budget</span>
            <strong style="color:var(--cyan);font-size:15px"><?php echo $existing->budget>0?'$'.number_format($existing->budget,0).'/mo':'<span style="color:var(--text3)">Not set</span>'; ?></strong>
        </div>
        <?php if($pending_req&&($pending_req['status']??'')==='pending'): ?>
        <div class="six-pending-msg" style="font-size:11px;padding:8px;margin-bottom:8px"> Change to $<?php echo number_format($pending_req['requested_budget'],0); ?>/mo pending</div>
        <?php else: ?>
        <div id="svc-budget-form-<?php echo $existing->id; ?>" style="display:none;margin-bottom:8px">
            <div style="display:flex;gap:8px">
                <input type="number" class="six-input six-budget-input" value="<?php echo esc_attr(intval($existing->budget)); ?>" placeholder="e.g. 1500" min="0" style="flex:1;padding:7px 10px;font-size:12px">
                <button class="six-btn six-btn-primary six-btn-sm six-submit-budget" data-service-id="<?php echo $existing->id; ?>">Request</button>
                <button class="six-btn six-btn-ghost six-btn-sm" onclick="document.getElementById('svc-budget-form-<?php echo $existing->id; ?>').style.display='none';document.getElementById('svc-budget-trigger-<?php echo $existing->id; ?>').style.display=''"></button>
            </div>
            <div class="six-budget-msg" style="font-size:11px;margin-top:5px"></div>
        </div>
        <button id="svc-budget-trigger-<?php echo $existing->id; ?>" class="six-btn six-btn-ghost six-btn-sm" onclick="document.getElementById('svc-budget-form-<?php echo $existing->id; ?>').style.display='block';this.style.display='none'" style="font-size:11px;margin-bottom:8px"><?php echo $existing->budget>0?' Request Change':'+ Set Budget'; ?></button>
        <?php endif; ?>
        <a href="?tab=svc_<?php echo esc_attr($existing->service_slug); ?>" class="six-btn six-btn-secondary six-btn-sm" style="font-size:11px;display:block;text-align:center">View Performance →</a>
    <?php elseif($existing&&$existing->status==='pending'): ?>
        <button class="six-btn six-btn-secondary six-btn-sm" disabled style="width:100%;justify-content:center;opacity:.7;cursor:not-allowed">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            Awaiting Approval
        </button>
    <?php else: ?>
        <div style="font-size:12px;color:var(--text3);margin-bottom:12px;line-height:1.6">Request this service and your advisor will review it within 24 hours.</div>
        <button class="six-btn six-btn-primary six-btn-sm six-request-service" data-service="<?php echo esc_attr($def['slug']); ?>" style="width:100%;justify-content:center">Request Service</button>
    <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>

<?php elseif(strpos($active_tab,'svc_')===0):
$svc_slug = substr($active_tab, 4);
$cur_svc  = null;
foreach($services as $s){ if($s->service_slug===$svc_slug && $s->status==='active'){ $cur_svc=$s; break; } }
if(!$cur_svc): ?>
<div class="six-card"><div class="six-card-body" style="text-align:center;padding:60px;color:var(--text3)">Service not active. <a href="?tab=services" class="six-btn six-btn-ghost six-btn-sm" style="margin-left:12px">← Back</a></div></div>
<?php else:
$sd        = $svc_def[$svc_slug] ?? array('name'=>ucfirst($svc_slug),'icon'=>'','color'=>'var(--pink)');
$s_mets    = array_values(array_filter((array)$metrics, fn($m)=>$m->service_slug===$svc_slug));
// Only pull recs that are explicitly for this service
// advisor_ recs are included only if title/source mentions the service slug
$s_recs = array_values(array_filter((array)$recs, fn($r) =>
    stripos($r->title??'',   $sd['name'])  !== false ||
    stripos($r->title??'',   $svc_slug)    !== false ||
    stripos($r->source??'',  $svc_slug)    !== false ||
    ( strpos($r->source??'','advisor_')===0 &&
      ( stripos($r->title??'',$sd['name'])!==false ||
        stripos($r->description??'',$sd['name'])!==false ) )
));
$svc_metrics_ctx = '';
foreach($s_mets as $m) $svc_metrics_ctx .= $m->label.': '.$m->current_value.' (prev: '.($m->previous_value?:'N/A').', target: '.$m->target_value.'); ';

// Build chart data from metrics
$chart_labels  = array();
$chart_current = array();
$chart_prev    = array();
$chart_target  = array();
foreach(array_slice($s_mets, 0, 6) as $m) {
    $chart_labels[]  = $m->label;
    $chart_current[] = floatval(preg_replace('/[^0-9.]/','',$m->current_value));
    $chart_prev[]    = floatval(preg_replace('/[^0-9.]/','',$m->previous_value));
    $chart_target[]  = floatval(preg_replace('/[^0-9.]/','',$m->target_value));
}
// A real trend over time, where we have one.
//
// "Performance Trend" was a bar chart of the current metric values with a
// Previous series beside them — and previous/target are blank for most
// metrics, so it rendered as a row of lonely bars with nothing to compare
// against. That is what made it look empty: there was no trend in it.
//
// Snapshots give us actual values on actual dates, so when two or more exist
// this becomes the line chart the heading already promises. Nothing is
// modelled: with fewer than two captures it falls back to the bar comparison
// rather than drawing a curve through a single point.
$trend = array( 'has' => false, 'labels' => array(), 'series' => array() );

/* First choice: the backfilled daily readings.
 *
 * sync_client() reaches back about sixteen months on its first run and
 * writes six daily keys, and none of them ever reached a service page —
 * these graphs read six_snapshots, which starts the day the portal first
 * captured one. So every line began partway along however much history we
 * actually hold, and a client who had just been backfilled saw a graph that
 * did not come from anywhere.
 *
 * Snapshots stay as the fallback, for metrics nothing is syncing daily. */
if ( class_exists( 'Six_Dash_Metrics' ) && method_exists( 'Six_Dash_Metrics', 'trend_series' ) ) {
    $bt = Six_Dash_Metrics::trend_series( $user_id, $svc_slug, $six_range );
    if ( ! empty( $bt['has'] ) ) $trend = $bt;
}

if ( empty( $trend['has'] ) && class_exists( 'Six_Performance' ) && class_exists( 'Six_Dash_Metrics' ) ) {
    $hist = array_reverse( Six_Performance::history( $user_id, 52 ) );   // oldest first
    /* Same window control as the overview. A service page showed every
     * snapshot ever captured with no way to narrow it, so a client six
     * months in read a year of axis to find this month.
     *
     * Falls back to the full history when the window holds fewer than two
     * captures, because an empty chart answers nothing — better to show
     * everything and say so than to show a blank where a trend was. */
    if ( count( $hist ) >= 2 ) {
        $cut   = gmdate( 'Y-m-d', strtotime( '-' . (int) $six_range . ' days' ) );
        $inwin = array_values( array_filter( $hist, function ( $h ) use ( $cut ) {
            return substr( (string) $h['captured_at'], 0, 10 ) >= $cut;
        } ) );
        $svc_range_full = count( $inwin ) < 2;
        if ( ! $svc_range_full ) $hist = $inwin;
    }
    if ( count( $hist ) >= 2 ) {
        $cat  = Six_Dash_Metrics::catalog();
        $keys = array_keys( $cat[ $svc_slug ]['metrics'] ?? array() );
        $labels = array();
        foreach ( $hist as $h ) $labels[] = gmdate( 'j M', strtotime( $h['captured_at'] ) );

        $series = array();
        foreach ( $keys as $k ) {
            $vals = array(); $any = false;
            foreach ( $hist as $h ) {
                if ( isset( $h['values'][ $k ] ) ) { $vals[] = (float) $h['values'][ $k ]; $any = true; }
                else { $vals[] = null; }
            }
            if ( ! $any ) continue;   // a metric nothing ever captured adds an empty line
            $series[] = array(
                'key'    => $k,
                'label'  => $cat[ $svc_slug ]['metrics'][ $k ]['label'] ?? $k,
                'values' => $vals,
                'lower_better' => Six_Dash_Metrics::lower_is_better( $k ),
            );
        }
        if ( $series ) $trend = array( 'has' => true, 'labels' => $labels, 'series' => $series );
    }
}

$chart_json = json_encode(array(
    'labels'  => $chart_labels,
    'current' => $chart_current,
    'prev'    => $chart_prev,
    'target'  => $chart_target,
    'color'   => $sd['color'],
    'trend'   => $trend,
));
?>

<!-- Service page header -->
<div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:24px;flex-wrap:wrap;gap:12px;max-width:100%;overflow:hidden">
    <div style="display:flex;align-items:center;gap:14px;min-width:0">
        <div style="width:52px;height:52px;border-radius:14px;background:<?php echo $sd['color']; ?>18;display:flex;align-items:center;justify-content:center;font-size:24px;flex-shrink:0;border:1px solid <?php echo $sd['color']; ?>30"><?php echo $sd['icon']; ?></div>
        <div>
            <h1 class="six-page-title" style="margin:0"><?php echo esc_html($sd['name']); ?></h1>
            <div style="display:flex;align-items:center;gap:12px;margin-top:4px">
                <span style="font-size:12px;color:var(--success);font-weight:600">● Active</span>
                <span style="font-size:12px;color:var(--cyan);font-weight:600">$<?php echo number_format($cur_svc->budget,0); ?>/mo</span>
                <?php if($advisor): ?><span style="font-size:12px;color:var(--text3)">Managed by <?php echo esc_html($advisor->display_name); ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div style="display:flex;gap:8px">
        <a href="?tab=advisor" class="six-btn six-btn-primary six-btn-sm" style="font-size:12px">Message Advisor</a>
    </div>
</div>

<?php
/* Fetched before the metrics panel so the proof can stand on its own: a
   client whose advisor has not entered metrics yet still has work logged
   against them, and that work is the part they asked to see. */
$proof_rows = class_exists('Six_Tracking') ? Six_Tracking::proof($user_id, $svc_slug) : array();
/* The individual changes behind each category, so a row opens onto the real
   before and after rather than onto a second count. Replaces the single
   "see the last 5 changes" fold at the bottom, which showed the five newest
   changes across every category and so could not answer "what did you
   actually do to my title tags". */
$proof_detail = ($proof_rows && class_exists('Six_Tracking'))
    ? Six_Tracking::proof_detail($user_id, array_column($proof_rows,'category'), $svc_slug)
    : array();

/* One renderer, used by both proof panels — the one under Reporting and the
   standalone one a client sees before their advisor has entered any metrics.
   They had drifted into two slightly different tables. */
$six_proof_table = function( array $rows, array $detail, $accent ) {
    foreach ( $rows as $pr ) :
        $pct  = (int) round( $pr['completion'] * 100 );
        $col  = $pct >= 90 ? 'var(--success)' : ( $pct >= 50 ? $accent : 'var(--warning)' );
        $logs = $detail[ $pr['category'] ] ?? array();
        $tag  = $logs ? 'details' : 'div';
        $head = $logs ? 'summary' : 'div';
        ?>
        <<?php echo $tag; ?> class="six-proof-row">
        <<?php echo $head; ?> class="six-proof-head"<?php echo $logs ? ' style="cursor:pointer"' : ''; ?>>
            <div class="six-proof-cat"><?php echo esc_html( $pr['category'] ); ?></div>
            <div class="six-proof-n"><?php echo number_format( $pr['deployed'] ); ?> live</div>
            <div class="six-proof-n"><?php echo $pr['pending'] ? number_format( $pr['pending'] ) . ' pending' : '—'; ?></div>
            <div class="six-proof-bar">
                <div style="height:100%;width:<?php echo $pct; ?>%;background:<?php echo $col; ?>;border-radius:3px"></div>
            </div>
            <div class="six-proof-pct" style="color:<?php echo $col; ?>"><?php echo $pct; ?>%</div>
            <div class="six-proof-more">
                <?php if ( $logs ) : ?>
                    <span class="six-proof-caret" aria-hidden="true">▸</span> See details
                <?php elseif ( ! empty( $pr['last_at'] ) ) : ?>
                    last <?php echo esc_html( date_i18n( 'j M', strtotime( $pr['last_at'] ) ) ); ?>
                <?php endif; ?>
            </div>
        </<?php echo $head; ?>>
        <?php if ( $logs ) : ?>
        <div class="six-proof-body">
            <?php foreach ( $logs as $w ) :
                /* Only a real, absolute link is rendered. A verify_url with a
                   note attached to it used to be percent-encoded into the
                   href — "https://miralaw.ca/%20(29%20pages%20and%201%20post)"
                   — and a dead link on a client's dashboard is worse than no
                   link, because they click it. */
                $w_url  = class_exists( 'Six_Tracking' ) ? Six_Tracking::clean_url( $w['verify_url'] ) : '';
                $w_ent  = class_exists( 'Six_Tracking' ) ? Six_Tracking::clean_url( $w['entity'] ) : '';
            ?>
            <div class="six-change">
                <div class="six-change-head">
                    <div class="six-change-title"><?php echo esc_html( $w['title'] ); ?></div>
                    <div class="six-change-when">
                        <?php echo esc_html( date_i18n( 'j M Y', strtotime( $w['performed_at'] ) ) ); ?>
                        <?php if ( $w['status'] !== 'deployed' ) : ?> &middot; <?php echo esc_html( $w['status'] ); ?><?php endif; ?>
                    </div>
                </div>
                <?php if ( $w['entity'] ) : ?>
                <div class="six-change-on"><?php if ( $w_ent ) : ?><a href="<?php echo esc_url( $w_ent ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $w['entity'] ); ?></a><?php else : ?><?php echo esc_html( $w['entity'] ); ?><?php endif; ?></div>
                <?php endif; ?>

                <?php /* Before and after, labelled. Red and green appear here
                         and nowhere else on this panel: the client asked for
                         those two colours to mean one thing. */
                if ( $w['before'] !== '' || $w['after'] !== '' ) : ?>
                <div class="six-ba">
                    <?php if ( $w['before'] !== '' ) : ?>
                    <div class="six-ba-row six-ba-before">
                        <span class="six-ba-tag">Before</span>
                        <span class="six-ba-val"><?php echo esc_html( $w['before'] ); ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ( $w['after'] !== '' ) : ?>
                    <div class="six-ba-row six-ba-after">
                        <span class="six-ba-tag">After</span>
                        <span class="six-ba-val"><?php echo esc_html( $w['after'] ); ?></span>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ( $w['detail'] ) : ?>
                <div class="six-change-note"><?php echo esc_html( $w['detail'] ); ?></div>
                <?php endif; ?>
                <?php if ( $w['verify_how'] || $w_url ) : ?>
                <div class="six-change-check">
                    <span class="six-check-tag">Check it yourself</span>
                    <?php if ( $w['verify_how'] ) : ?><span><?php echo esc_html( $w['verify_how'] ); ?></span><?php endif; ?>
                    <?php if ( $w_url ) : ?><a href="<?php echo esc_url( $w_url ); ?>" target="_blank" rel="noopener">Open the page</a><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <?php if ( count( $logs ) < (int) $pr['found'] ) : ?>
            <div class="six-proof-rest">The <?php echo count( $logs ); ?> most recent of <?php echo number_format( $pr['found'] ); ?>.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        </<?php echo $tag; ?>>
        <?php
    endforeach;
};
?>
<style>
/* A details row has to lay out like the table row it replaced: the default
   marker forces list-item display and pushes every column 16px right. */
.six-proof-row > summary{list-style:none}
.six-proof-row > summary::-webkit-details-marker{display:none}
.six-proof-row > summary::marker{content:""}
.six-proof-row > summary:hover{background:rgba(255,255,255,0.025)}
.six-proof-caret{display:inline-block;transition:transform .12s ease}
.six-proof-row[open] > summary .six-proof-caret{transform:rotate(90deg)}

/* ── The proof rows ──
   The sizes here went up across the board. The client's words were "my
   eyesight is perfect and I still need to lean on the screen", which is a
   fair description of 10.5px body text on a dark background. */
.six-proof-row{border-top:1px solid var(--border)}
.six-proof-row:first-child{border-top:0}
.six-proof-row[open]{background:rgba(255,255,255,0.02)}
.six-proof-head{display:flex;align-items:center;gap:14px;padding:13px 20px}
.six-proof-cat{width:190px;flex-shrink:0;font-size:13.5px;font-weight:600;color:var(--text1)}
.six-proof-n{width:92px;flex-shrink:0;font-size:12.5px;color:var(--text3);font-variant-numeric:tabular-nums}
.six-proof-bar{flex:1;min-width:60px;height:6px;background:rgba(255,255,255,0.06);border-radius:3px;overflow:hidden}
.six-proof-pct{width:44px;text-align:right;font-size:12.5px;font-weight:700;font-variant-numeric:tabular-nums}
.six-proof-more{width:118px;text-align:right;font-size:12px;color:var(--text2);white-space:nowrap}
.six-proof-body{padding:2px 20px 16px}
.six-proof-rest{font-size:12px;color:var(--text3);margin-top:12px}

/* One change. Each is a card with its own edge, because a column of them
   with nothing between them reads as one long paragraph. */
.six-change{margin-top:12px;padding:12px 14px;border:1px solid var(--border);border-radius:10px;
  background:var(--dark2)}
.six-change-head{display:flex;align-items:baseline;justify-content:space-between;gap:12px;flex-wrap:wrap}
.six-change-title{font-size:14px;font-weight:600;color:var(--text1);line-height:1.4}
.six-change-when{font-size:12px;color:var(--text3);white-space:nowrap;font-variant-numeric:tabular-nums}
.six-change-on{font-size:12.5px;color:var(--text3);margin-top:3px;word-break:break-word}
.six-change-on a{color:var(--text2)}
.six-change-note{font-size:13px;color:var(--text2);line-height:1.6;margin-top:9px}

/* Before and after. These two colours mean one thing on this panel and are
   used nowhere else on it — not for the note, not for the check line. */
.six-ba{margin-top:10px;display:flex;flex-direction:column;gap:5px}
.six-ba-row{display:flex;gap:9px;align-items:flex-start;font-size:13px;line-height:1.55;
  padding:7px 10px;border-radius:7px;word-break:break-word}
.six-ba-tag{flex:0 0 auto;font-size:10px;font-weight:700;letter-spacing:.7px;text-transform:uppercase;
  padding-top:3px;width:52px;white-space:nowrap}
.six-ba-val{flex:1;min-width:0;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
.six-ba-before{background:rgba(220,38,38,.09)}
.six-ba-before .six-ba-tag{color:var(--danger)}
.six-ba-after{background:rgba(26,157,92,.11)}
.six-ba-after .six-ba-tag{color:var(--success)}

.six-change-check{margin-top:10px;padding-top:9px;border-top:1px dashed var(--border);
  font-size:12.5px;color:var(--text3);line-height:1.6;display:flex;gap:8px;flex-wrap:wrap;align-items:baseline}
.six-check-tag{font-size:10px;font-weight:700;letter-spacing:.7px;text-transform:uppercase;color:var(--text3)}
.six-change-check a{color:var(--cyan);white-space:nowrap}
@media(max-width:620px){
  .six-proof-head{flex-wrap:wrap;gap:8px 12px}
  .six-proof-cat{width:100%}
  .six-proof-bar{order:9;flex-basis:100%}
}
.six-plan-month > summary{list-style:none}
.six-plan-month > summary::-webkit-details-marker{display:none}
.six-plan-month > summary::marker{content:""}
.six-plan-month > summary:hover{background:rgba(255,255,255,0.03)}
.six-plan-caret{display:inline-block;transition:transform .12s ease}
.six-plan-month[open] > summary .six-plan-caret{transform:rotate(90deg)}
</style>
<?php
/* Rendered here, shown under Reporting — the client's tasks belong beside
   the record of what has been done, not stacked below the graphs where the
   last two sections of a service page went unread. Buffered rather than
   moved because a client with no metrics yet has no Reporting pane to put
   it in, and the plan still has to appear for them. */
ob_start();
?>
<?php
/* ── The plan, as the client sees it ──────────────────────────────────────
   Only what the advisor has published. A draft plan is working material: the
   dates move while it is being edited, and a client who watched them move
   would reasonably conclude the schedule means nothing.

   Grouped into category tabs rather than printed as one list. A year of work
   is ninety-odd rows, and ninety rows under one heading is a document nobody
   reads — a client wants to know what is happening to their content, or to
   their links, not to scroll through both to find either.

   Four states, and the client-review one is the reason this block earns its
   place: it names the things that are waiting on them, which no chart can. */
$plan_rows = class_exists('Six_Tasks')
    ? Six_Tasks::all($user_id, array('service_slug'=>$svc_slug, 'published'=>true))
    : array();
if ( $plan_rows ):
    $plan_labels = Six_Tasks::STATUSES;
    $plan_colors = array('todo'=>'var(--text3)','client_review'=>'var(--warning)','implementation'=>$sd['color'],'complete'=>'var(--success)');
    $plan_count  = array('todo'=>0,'client_review'=>0,'implementation'=>0,'complete'=>0);
    foreach($plan_rows as $pl){ if(isset($plan_count[$pl['status']])) $plan_count[$pl['status']]++; }
    $plan_waiting = $plan_count['client_review'];

    /* By category, with "Everything" first so the full plan is still one
       click away. A task the plan left uncategorised lands under Other
       rather than vanishing from every tab. */
    $plan_cats = array();
    foreach($plan_rows as $pl){ $plan_cats[trim($pl['category']) ?: 'Other'][] = $pl; }
    uksort($plan_cats, function($x,$y){
        if($x==='Other') return 1;
        if($y==='Other') return -1;
        return strcasecmp($x,$y);
    });
    $plan_uid = 'plan-'.substr(md5($svc_slug),0,6);
    /* The plan's length, from the whole plan rather than from whichever
       category pane is being drawn. Taken per pane it would read "Month 3
       of 9" on a tab whose last task happens to fall in month 9, which is
       the same class of bug as a month heading above an empty list.
       Derived rather than fixed at 12 because a six-month engagement has a
       six-month plan — see seo-strategy-builder/references/engagement-plans.md. */
    $plan_last = 0;
    foreach($plan_rows as $pl){ $plan_last = max($plan_last, (int)$pl['month_no']); }
    /* Rounded up to the term that was sold, not to the last month that
       happens to carry a task: a twelve-month plan whose month 12 is light
       should still read "of 12". */
    $plan_total_months = $plan_last <= 6 ? 6 : ($plan_last <= 12 ? 12 : $plan_last);
?>
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
    <div style="padding:14px 20px;border-bottom:1px solid rgba(255,255,255,0.05)">
        <div style="font-size:12px;font-weight:700;color:var(--text1)">Your plan</div>
        <div style="font-size:10.5px;color:var(--text3);margin-top:2px">
            <?php echo number_format($plan_count['complete']); ?> of <?php echo number_format(count($plan_rows)); ?> complete<?php
            if($plan_waiting): ?> &middot; <span style="color:var(--warning)"><?php echo $plan_waiting; ?> waiting on your approval</span><?php endif; ?>
        </div>
    </div>

    <div class="six-plan-tabs" data-plan="<?php echo esc_attr($plan_uid); ?>">
        <button type="button" class="six-plan-tab" data-cat="__all" aria-selected="true">Everything
            <span class="six-plan-n"><?php echo count($plan_rows); ?></span></button>
        <?php foreach($plan_cats as $cat => $rows): ?>
        <button type="button" class="six-plan-tab" data-cat="<?php echo esc_attr($cat); ?>" aria-selected="false"><?php echo esc_html($cat); ?>
            <span class="six-plan-n"><?php echo count($rows); ?></span></button>
        <?php endforeach; ?>
    </div>

    <?php foreach(array_merge(array('__all'=>$plan_rows), $plan_cats) as $cat => $rows): ?>
    <div class="six-plan-pane" data-plan="<?php echo esc_attr($plan_uid); ?>" data-cat="<?php echo esc_attr($cat); ?>"
         <?php echo $cat==='__all' ? '' : 'hidden'; ?>>
        <?php
        $by_month = array();
        foreach($rows as $pl){ $by_month[(int)$pl['month_no']][] = $pl; }
        ksort($by_month);
        /* Every month closed on load. Twelve months of tasks is three
           screens of scrolling before the client reaches anything else on
           the page, and they asked for the months shut. The month's own
           counts are on the summary line so a closed month still says how
           much of it is done — a fold that hides the answer is just a
           click to get back where you were. */
        foreach($by_month as $pm => $pms):
            $m_done = 0; $m_wait = 0;
            foreach($pms as $pl){
                if($pl['status']==='complete') $m_done++;
                if($pl['status']==='client_review') $m_wait++;
            }
        ?>
        <details class="six-plan-month">
        <summary style="display:flex;align-items:center;gap:10px;padding:9px 20px;border-top:1px solid rgba(255,255,255,0.05);background:var(--dark3);cursor:pointer">
            <span class="six-plan-caret" aria-hidden="true" style="color:var(--text3);font-size:9px">▸</span>
            <span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:var(--text3)">Month <?php echo (int)$pm; ?> of <?php echo (int)$plan_total_months; ?></span>
            <span style="margin-left:auto;font-size:10px;color:var(--text3);font-variant-numeric:tabular-nums"><?php
                echo (int)$m_done.' of '.count($pms).' done';
                if($m_wait) echo ' <span style="color:var(--warning)">&middot; '.(int)$m_wait.' waiting on you</span>';
            ?></span>
        </summary>
            <?php foreach($pms as $pl): ?>
            <div style="display:flex;align-items:baseline;gap:12px;padding:9px 20px;border-top:1px solid rgba(255,255,255,0.03)">
                <div style="flex:1;min-width:0">
                    <div style="font-size:12px;color:var(--text1);line-height:1.35"><?php echo esc_html($pl['title']); ?></div>
                    <?php if($pl['deliverable']): ?><div style="font-size:10px;color:var(--text3);margin-top:1px"><?php echo esc_html($pl['deliverable']); ?></div><?php endif; ?>
                </div>
                <div style="flex-shrink:0;font-size:10px;font-weight:700;padding:3px 9px;border-radius:20px;white-space:nowrap;color:<?php echo $plan_colors[$pl['status']]; ?>;background:<?php echo $plan_colors[$pl['status']]; ?>18">
                    <?php echo esc_html($plan_labels[$pl['status']] ?? $pl['status']); ?>
                </div>
            </div>
            <?php endforeach; ?>
        </details>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php $plan_html = ob_get_clean(); ?>

<?php if(!empty($s_mets)): ?>

<!-- Metrics — clean table row layout instead of box-on-box -->
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
    <div style="padding:14px 20px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
        <div style="width:6px;height:6px;border-radius:50%;background:<?php echo $sd['color']; ?>"></div>
        <span style="font-size:12px;font-weight:700;color:var(--text1)">Performance Metrics</span>
        <span style="font-size:11px;color:var(--text3);margin-left:4px">· Updated by your advisor</span>
        <?php
        /* The same window control as the overview, on the same query string,
         * so moving between the two keeps the range rather than silently
         * resetting it. It narrows the trend graphs below; the summary row
         * is always the latest reading and does not move. */
        if ( ! empty( $trend['has'] ) || ! empty( $svc_range_full ) ) : ?>
        <span style="margin-left:auto;display:flex;gap:4px;flex-wrap:wrap">
            <?php foreach ( $six_ranges as $rd => $rlabel ) :
                $on = ( (int) $rd === (int) $six_range ); ?>
            <a href="?tab=<?php echo esc_attr( $active_tab ); ?>&range=<?php echo (int) $rd; ?>"
               style="font-size:10.5px;font-weight:700;padding:3px 9px;border-radius:14px;text-decoration:none;white-space:nowrap;<?php
               echo $on ? 'background:' . esc_attr( $sd['color'] ) . ';color:#fff'
                        : 'color:var(--text3);border:1px solid var(--border)'; ?>"><?php
               echo esc_html( str_replace( 'Last ', '', $rlabel ) ); ?></a>
            <?php endforeach; ?>
        </span>
        <?php endif; ?>
    </div>
    <?php if ( ! empty( $svc_range_full ) ) : ?>
    <div style="padding:8px 20px;font-size:11px;color:var(--text3);border-bottom:1px solid rgba(255,255,255,0.05)">
        Fewer than two readings in that window, so the graphs below show everything recorded so far.
    </div>
    <?php endif; ?>
    <!-- Summary row — big numbers across top -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));border-bottom:1px solid rgba(255,255,255,0.05)">
    <?php foreach(array_slice($s_mets,0,4) as $met):
        /* Direction matters: an average position falling from 18 to 11 is an
           improvement, and the old arithmetic painted it red. */
        $lower = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::lower_is_better($met->label) : false;
        $chg   = class_exists('Six_Dash_Metrics')
            ? Six_Dash_Metrics::change($met->current_value, $met->previous_value, $lower)
            : array('pct'=>null,'good'=>null,'arrow'=>'');
    ?>
    <div style="padding:18px 20px;border-right:1px solid rgba(255,255,255,0.05)">
        <div style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;color:var(--text3);margin-bottom:6px"><?php echo esc_html($met->label); ?></div>
        <div style="font-size:22px;font-weight:800;font-family:var(--font-head);color:var(--text1);line-height:1;margin-bottom:4px"><?php echo esc_html($met->current_value); ?></div>
        <?php /* The unit, so the figure says what it is a count of and over
                 what period, rather than leaving the customer to guess. */
        $met_unit = $met->unit ?: ( class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::unit_for( $met->label ) : '' );
        if ( $met_unit ): ?>
        <div style="font-size:10px;color:var(--text3);margin-bottom:6px"><?php echo esc_html($met_unit); ?></div>
        <?php else: ?><div style="height:2px"></div><?php endif; ?>
        <?php if($chg['pct']!==null): ?>
        <div style="display:flex;align-items:center;gap:4px">
            <span style="font-size:10px;font-weight:700;color:<?php echo $chg['good']===null?'var(--text3)':($chg['good']?'var(--success)':'var(--danger)'); ?>"><?php echo $chg['arrow']; ?><?php echo $chg['pct']; ?>%</span>
            <span style="font-size:10px;color:var(--text3)">vs previous<?php echo $lower?' · lower is better':''; ?></span>
        </div>
        <?php elseif($met->previous_value): ?>
        <div style="font-size:10px;color:var(--text3)">Was: <?php echo esc_html($met->previous_value); ?></div>
        <?php else: ?>
        <div style="font-size:10px;color:var(--text3)">No prior data</div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div>
</div>

<?php /* The two halves of a service page. The numbers above are always on
         screen; everything else belongs to one side or the other. Reporting
         used to sit below Performance, which put the record of what we did
         below the fold on every service page a client opened. */ ?>
<div class="six-svc-switch" role="tablist" data-slug="<?php echo esc_attr($svc_slug); ?>">
    <button type="button" role="tab" data-pane="performance" aria-selected="true"
            aria-controls="six-pane-performance">Performance</button>
    <button type="button" role="tab" data-pane="reporting" aria-selected="false"
            aria-controls="six-pane-reporting">Reporting</button>
</div>

<div id="six-pane-performance" role="tabpanel">
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
    <!-- One graph per metric, two to a row.
         The progress bars these replace could say 62% and nothing else: not
         whether the number is moving, not how fast, not whether it had moved
         at all since the work started. Each graph draws the readings we
         actually have, with the target as a marked point the line is heading
         towards — and says plainly when there are only two readings, rather
         than drawing a month of days nobody measured. -->
    <div class="six-target-grid">
    <?php foreach($s_mets as $i=>$met):
        $tser = class_exists('Six_Dash_Metrics')
            ? Six_Dash_Metrics::target_series($user_id, $met->label, $met->current_value,
                                              $met->target_value, $met->previous_value)
            : array('has'=>false);
        $lower = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::lower_is_better($met->label) : false;
        $pct   = $tser['pct'] ?? null;
        $mc    = $pct===null ? 'var(--text3)' : ($pct>=75?'var(--success)':($pct>=40?$sd['color']:'var(--warning)'));
        $gid   = 'tg-'.$i.'-'.substr(md5($met->label),0,6);
    ?>
        <div class="six-target-card">
            <div class="six-target-head">
                <div>
                    <div class="six-target-name"><?php echo esc_html($met->label); ?></div>
                    <?php
                    /* "· lower is better" with no unit in front of it left a
                       stray separator leading the line. */
                    $row_unit = $met->unit ?: ($tser['unit'] ?? '');
                    $unit_bits = array_filter(array($row_unit, $lower ? 'lower is better' : ''));
                    if ($unit_bits): ?><div class="six-target-unit"><?php echo esc_html(implode(' · ', $unit_bits)); ?></div><?php endif; ?>
                </div>
                <div style="text-align:right">
                    <div class="six-target-now" style="color:<?php echo $mc; ?>"><?php echo esc_html($met->current_value); ?></div>
                    <div class="six-target-pct">
                        <?php if($pct===null): ?>No target set
                        <?php elseif(!empty($tser['met'])): ?><span style="color:#1a9d5c;font-weight:700">Target achieved</span>
                        <?php else: ?><?php echo (int)$pct; ?>% of the way<?php endif; ?>
                    </div>
                </div>
            </div>
            <?php if(!empty($tser['has'])): ?>
            <div class="six-target-plot" data-graph="<?php echo esc_attr(wp_json_encode($tser)); ?>"
                 data-colour="<?php echo esc_attr($sd['color']); ?>" id="<?php echo $gid; ?>"></div>
            <div class="six-target-foot">
                <span title="<?php echo esc_attr($tser['note_long'] ?? ''); ?>"><?php echo $tser['sparse'] ? esc_html($tser['note']) : 'Measured daily'; ?></span>
                <?php if($tser['target']!==null): ?>
                <span class="six-target-goal">Target <?php echo esc_html($met->target_value); ?><?php echo $lower?' or lower':''; ?></span>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="six-target-empty">Nothing measured for this yet.</div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
</div>
</div><!-- /performance pane -->

<div id="six-pane-reporting" role="tabpanel" hidden>
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
    <?php
    /* ── Optimization proof ───────────────────────────────────────────────
       What we actually did, rolled up by category. The dashboard could show a
       number moving and could not show the work behind it, which makes a
       monthly report a chart and an assertion. These rows come from the work
       log — written by the Claude sessions that do the work and by advisors
       adding anything done by hand — so a category only appears here once
       somebody logged real changes against it. */
    if ( $proof_rows ):
        $proof_found = array_sum(array_column($proof_rows,'found'));
        $proof_done  = array_sum(array_column($proof_rows,'deployed'));
        $proof_pct   = $proof_found > 0 ? round($proof_done / $proof_found * 100) : 0;
    ?>
    <div style="border-bottom:1px solid rgba(255,255,255,0.05)">
        <div style="display:flex;align-items:baseline;justify-content:space-between;gap:12px;padding:14px 20px 8px;flex-wrap:wrap">
            <div>
                <div style="font-size:12px;font-weight:700;color:var(--text1)">Optimization proof</div>
                <div style="font-size:10.5px;color:var(--text3);margin-top:2px">Every change we have made, by type. Open a row to see what changed.</div>
            </div>
            <div style="text-align:right">
                <div style="font-size:16px;font-weight:800;font-variant-numeric:tabular-nums;color:var(--text1)"><?php echo number_format($proof_done); ?> <span style="font-size:11px;font-weight:400;color:var(--text3)">of <?php echo number_format($proof_found); ?> live</span></div>
                <div style="font-size:10px;color:var(--text3)"><?php echo $proof_pct; ?>% deployed</div>
            </div>
        </div>
        <?php $six_proof_table( $proof_rows, $proof_detail, $sd['color'] ); ?>
    </div>
    <?php endif; ?>

</div>
<?php echo $plan_html; $plan_html = ''; ?>
</div><!-- /reporting pane -->

<?php
/* Work logged but no metrics entered yet. The proof still belongs on screen:
   it is the part that does not depend on an advisor having filled a form. */
if ( empty($s_mets) && $proof_rows ):
    $proof_found = array_sum(array_column($proof_rows,'found'));
    $proof_done  = array_sum(array_column($proof_rows,'deployed'));
?>
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
    <div style="padding:14px 20px;border-bottom:1px solid rgba(255,255,255,0.05)">
        <div style="font-size:12px;font-weight:700;color:var(--text1)">Optimization proof</div>
        <div style="font-size:10.5px;color:var(--text3);margin-top:2px"><?php echo number_format($proof_done); ?> of <?php echo number_format($proof_found); ?> changes live. Open a row to see what changed. Your advisor has not set performance targets for this service yet.</div>
    </div>
    <?php $six_proof_table( $proof_rows, $proof_detail, $sd['color'] ); ?>
</div>
<?php endif; ?>

<?php /* No metrics yet means no Reporting pane to hold the plan, so it goes
         here on its own. Emitted once either way: the pane clears the
         variable after printing it. */
if ( ! empty( $plan_html ) ) { echo $plan_html; $plan_html = ''; } ?>

<?php /* The "Performance Trend" bar chart is gone. It plotted each metric's
         current value beside a Previous series that is blank for most of
         them, so it rendered as a row of lonely bars with nothing to compare
         against — and it put metrics measured in different units on one
         axis. Each metric now has its own target graph above. */ ?>

<?php else: ?>
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:28px 24px;margin-bottom:20px;display:flex;align-items:center;gap:20px">
    <div style="width:48px;height:48px;border-radius:12px;background:<?php echo $sd['color']; ?>12;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0"><?php echo $sd['icon']; ?></div>
    <div>
        <div style="font-size:13px;font-weight:700;margin-bottom:4px">Metrics coming soon</div>
        <div style="font-size:12px;color:var(--text3)">Your advisor will add performance data as your <?php echo esc_html($sd['name']); ?> campaign runs. You'll be notified when the first report is ready.</div>
    </div>
</div>
<?php endif; ?>

<!-- Advisor Recommendations -->
<?php if(!empty($s_recs)): ?>
<div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px;max-width:100%;box-sizing:border-box">
    <div style="padding:16px 20px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
        <span></span><span style="font-size:13px;font-weight:700">Advisor Recommendations</span>
        <span style="font-size:11px;color:var(--pink);background:rgba(255,102,153,0.1);padding:2px 8px;border-radius:10px"><?php echo count($s_recs); ?> active</span>
    </div>
    <?php foreach($s_recs as $rec): $from_adv=strpos($rec->source??'','advisor_')===0; ?>
    <div id="rec-<?php echo $rec->id; ?>" style="padding:14px 20px;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;gap:10px;min-width:0;overflow:hidden">
        <span style="font-size:16px;flex-shrink:0;margin-top:2px"><?php echo $from_adv?'':''; ?></span>
        <div style="flex:1;min-width:0;overflow:hidden">
            <div style="font-size:13px;font-weight:600;margin-bottom:4px;overflow:hidden;text-overflow:ellipsis"><?php echo esc_html($rec->title); ?></div>
            <div style="font-size:12px;color:var(--text2);line-height:1.65;margin-bottom:8px;word-wrap:break-word;overflow-wrap:break-word"><?php echo esc_html($rec->description); ?></div>
            <div style="display:flex;gap:8px">
                <?php if($from_adv): ?>
                <button class="six-btn six-btn-primary six-btn-sm six-respond-suggestion" data-rec-id="<?php echo $rec->id; ?>" data-response="approve" style="font-size:11px">✓ Approve</button>
                <button class="six-btn six-btn-ghost  six-btn-sm six-respond-suggestion" data-rec-id="<?php echo $rec->id; ?>" data-response="dismiss" style="font-size:11px;color:var(--text3)">Dismiss</button>
                <?php else: ?>
                <?php if($rec->action_label): ?><button class="six-btn six-btn-primary six-btn-sm six-approve-rec" data-rec-id="<?php echo $rec->id; ?>" style="font-size:11px">✓ <?php echo esc_html($rec->action_label); ?></button><?php endif; ?>
                <button class="six-btn six-btn-ghost six-btn-sm six-dismiss-rec" data-rec-id="<?php echo $rec->id; ?>" style="font-size:11px">Dismiss</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php endif; // cur_svc ?>

<?php elseif($active_tab==='messages'): ?>
<div class="six-page-header"><div><h1 class="six-page-title">Messages</h1></div></div>
<?php if($advisor): $conv=class_exists('Six_Messaging')?Six_Messaging::get_conversation($user_id,$advisor_id):array(); ?>
<div class="six-card">
    <div class="six-card-header">
        <div style="display:flex;align-items:center;gap:10px">
            <div class="six-advisor-avatar" style="width:36px;height:36px"><?php echo esc_html(six_get_initials($advisor->display_name)); ?></div>
            <div><div style="font-weight:700;font-size:14px"><?php echo esc_html($advisor->display_name); ?></div><div style="font-size:11px;color:var(--success)">● Your Advisor · 6ix Developers</div></div>
        </div>
    </div>
    <div class="six-card-body" style="padding:0">
        <div class="six-msg-thread" id="six-msg-thread" style="height:460px;overflow-y:auto;padding:16px">
            <?php if(empty($conv)): ?><div style="text-align:center;padding:40px;color:var(--text3)">No messages yet. Say hello! </div>
            <?php else: foreach($conv as $msg): $is_mine=intval($msg->sender_id)===$user_id; ?>
            <div class="six-msg <?php echo $is_mine?'mine':''; ?>">
                <div class="six-msg-avatar" style="background:<?php echo $is_mine?'linear-gradient(135deg,var(--pink),#8781BA)':'linear-gradient(135deg,var(--blue),var(--cyan))'; ?>"><?php echo esc_html(six_get_initials($msg->sender_name)); ?></div>
                <div><div class="six-msg-bubble"><?php echo esc_html($msg->message); ?></div><div class="six-msg-time"><?php echo human_time_diff(strtotime($msg->created_at),time()); ?> ago</div></div>
            </div>
            <?php endforeach; endif; ?>
        </div>
        <div class="six-msg-input-row" style="padding:12px 16px;border-top:1px solid var(--border)">
            <input class="six-msg-input" id="six-msg-input" placeholder="Type a message…" data-receiver="<?php echo $advisor_id; ?>" style="flex:1">
            <button class="six-btn six-btn-primary" id="six-msg-send" style="flex-shrink:0">Send →</button>
        </div>
    </div>
</div>
<?php else: ?><div class="six-card"><div class="six-card-body" style="text-align:center;padding:40px;color:var(--text3)">No advisor assigned yet.</div></div><?php endif; ?>

<?php elseif($active_tab==='advisor'): ?>
<div class="six-page-header"><div><h1 class="six-page-title">Your Advisor</h1></div></div>
<?php if(count($all_advisors)>1): ?>
<!-- ── Your Team — every advisor assigned to this account, by role ────── -->
<div class="six-card" style="margin-bottom:20px">
    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
        <span class="six-card-title">Your Team</span>
        <span style="font-size:11px;color:var(--text3)">Different specialists manage different services</span>
    </div>
    <div class="six-card-body" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px">
        <?php foreach($all_advisors as $ca): ?>
        <div style="display:flex;align-items:center;gap:10px;background:var(--dark4);border-radius:10px;padding:12px">
            <div class="six-advisor-avatar" style="width:38px;height:38px;flex-shrink:0"><?php echo esc_html(six_get_initials($ca['name'])); ?></div>
            <div style="min-width:0">
                <div style="font-weight:700;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?php echo esc_html($ca['name']); ?></div>
                <div style="font-size:11px;color:var(--pink);font-weight:600"><?php echo esc_html($ca['role_label']); ?><?php echo in_array('',$ca['roles'],true)?' · Main contact':''; ?></div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<?php if($advisor):
$adv_bio=$advisor->description??get_user_meta($advisor_id,'description',true);
$adv_phone=get_user_meta($advisor_id,'billing_phone',true);
// Full conversation history with the advisor. get_conversation() also marks the
// advisor's messages as read, so the unread badge clears when this tab opens.
$conv = class_exists('Six_Messaging') ? Six_Messaging::get_conversation($user_id,$advisor_id) : array();
?>
<div style="display:grid;grid-template-columns:70% 30%;gap:20px;align-items:start">
    <div class="six-card">
        <div class="six-card-body" style="text-align:center;padding:32px 24px">
            <div style="width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,var(--pink),#8781BA);display:flex;align-items:center;justify-content:center;font-size:28px;font-weight:700;margin:0 auto 16px;color:white"><?php echo esc_html(six_get_initials($advisor->display_name)); ?></div>
            <div style="font-size:20px;font-weight:800;font-family:var(--font-head);margin-bottom:4px"><?php echo esc_html($advisor->display_name); ?></div>
            <div style="font-size:13px;color:var(--pink);font-weight:600;margin-bottom:16px">Senior Marketing Advisor · 6ix Developers</div>
            <div style="background:var(--dark4);border-radius:12px;padding:15px 16px;margin-bottom:18px;text-align:left">
                <div style="font-size:12px;color:var(--text2);line-height:1.75"><?php
                    $first_name=$user->first_name?:$user->display_name;
                    echo esc_html("Hi {$first_name} — I'm personally committed to growing {$ai_business}. I review your campaigns regularly and you can reach me anytime. Your success is my priority, and I'm here every step of the way.");
                ?></div>
            </div>
            <?php if($adv_bio): ?><div style="font-size:12px;color:var(--text3);line-height:1.6;margin-bottom:16px;text-align:left"><?php echo esc_html($adv_bio); ?></div><?php endif; ?>
            <div style="display:flex;flex-direction:column;gap:8px">
                <?php if($adv_phone): ?><a href="tel:<?php echo esc_attr($adv_phone); ?>" class="six-btn six-btn-ghost six-btn-sm" style="justify-content:center;gap:7px"><?php echo class_exists('Six_Icon')?Six_Icon::get('phone','','15px'):''; ?><?php echo esc_html($adv_phone); ?></a><?php endif; ?>
            </div>
            <?php if(!empty($active_svcs)): ?>
            <div style="margin-top:18px;padding-top:14px;border-top:1px solid var(--border);text-align:left">
                <div style="font-size:10px;color:var(--text3);font-weight:600;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:8px">Managing for you</div>
                <?php foreach($active_svcs as $s):$sd=$svc_def[$s->service_slug]??array('icon'=>'','color'=>'var(--pink)'); ?>
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
                    <span style="font-size:12px"><?php echo $sd['icon']; ?> <?php echo esc_html($s->service_name); ?></span>
                    <span style="font-size:11px;color:var(--cyan);font-weight:600">$<?php echo number_format($s->budget,0); ?>/mo</span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="six-card">
        <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
            <span class="six-card-title">Book a Strategy Meeting</span>
            <span style="font-size:11px;color:var(--success)">● Available 8am – 6:30pm</span>
        </div>
        <div class="six-card-body" style="padding:20px">
            <div style="margin-bottom:16px">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:var(--text3);display:block;margin-bottom:8px">Select a Date</label>
                <input type="date" class="six-input" id="meeting-date" min="<?php echo date('Y-m-d',strtotime('+1 day')); ?>" max="<?php echo date('Y-m-d',strtotime('+30 days')); ?>" style="font-size:13px">
            </div>
            <div id="meeting-slots-wrap" style="display:none;margin-bottom:16px">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:var(--text3);display:block;margin-bottom:8px">Available Times</label>
                <div id="meeting-slots" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(90px,1fr));gap:8px"></div>
                <div id="meeting-slots-loading" style="display:none"><div class="six-ai-loading"><span class="six-ai-spinner"></span> Loading available times…</div></div>
            </div>
            <div style="margin-bottom:16px">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:var(--text3);display:block;margin-bottom:8px">What would you like to discuss?</label>
                <textarea class="six-input" id="meeting-notes" rows="3" placeholder="e.g. Review my Google Ads performance, discuss budget changes…"></textarea>
            </div>
            <button class="six-btn six-btn-primary" id="six-book-meeting-new" disabled style="width:100%;justify-content:center;opacity:0.5">Book 30-Minute Meeting</button>
            <div id="six-meeting-result" style="margin-top:12px;font-size:13px"></div>
            <div style="margin-top:14px;padding:12px;background:var(--dark4);border-radius:8px;font-size:11px;color:var(--text3);line-height:1.6"> Meetings are 30 minutes · Google Meet link is generated automatically · Both you and your advisor receive email confirmations</div>
        </div>
    </div>
</div>

<!-- ── Interactive chat with your advisor (history + send) ─────────────── -->
<div class="six-card" style="margin-top:20px">
    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
        <div style="display:flex;align-items:center;gap:10px">
            <div class="six-advisor-avatar" style="width:34px;height:34px"><?php echo esc_html(six_get_initials($advisor->display_name)); ?></div>
            <div>
                <div style="font-weight:700;font-size:14px">Chat with <?php echo esc_html(explode(' ',$advisor->display_name)[0]); ?></div>
                <div style="font-size:11px;color:var(--success)">● Your Advisor · usually replies within a few hours</div>
            </div>
        </div>
    </div>
    <div class="six-card-body" style="padding:0">
        <div class="six-msg-thread" id="six-msg-thread" style="height:420px;overflow-y:auto;padding:16px">
            <?php if(empty($conv)): ?>
            <div style="text-align:center;padding:48px 20px;color:var(--text3);font-size:13px">No messages yet — send your advisor a note and their replies will show up here.</div>
            <?php else: foreach($conv as $msg): $is_mine=intval($msg->sender_id)===$user_id; ?>
            <div class="six-msg <?php echo $is_mine?'mine':''; ?>">
                <div class="six-msg-avatar" style="background:<?php echo $is_mine?'linear-gradient(135deg,var(--pink),#8781BA)':'linear-gradient(135deg,var(--blue),var(--cyan))'; ?>"><?php echo esc_html(six_get_initials($msg->sender_name)); ?></div>
                <div><div class="six-msg-bubble"><?php echo esc_html($msg->message); ?></div><div class="six-msg-time"><?php echo human_time_diff(strtotime($msg->created_at),time()); ?> ago</div></div>
            </div>
            <?php endforeach; endif; ?>
        </div>
        <div class="six-msg-input-row" style="display:flex;gap:8px;padding:12px 16px;border-top:1px solid var(--border)">
            <input class="six-msg-input" id="six-msg-input" placeholder="Type a message…" data-receiver="<?php echo intval($advisor_id); ?>" style="flex:1">
            <button class="six-btn six-btn-primary" id="six-msg-send" style="flex-shrink:0">Send →</button>
        </div>
    </div>
</div>
<?php else: ?><div class="six-card"><div class="six-card-body" style="text-align:center;padding:60px;color:var(--text3)"><div style="margin-bottom:12px;color:var(--text3)"><?php echo class_exists('Six_Icon')?Six_Icon::get('advisor','','40px'):''; ?></div><div style="font-size:14px;font-weight:600">No advisor assigned yet</div><div style="font-size:13px;margin-top:8px">Contact us at hello@6ixdevelopers.com to get started.</div></div></div><?php endif; ?>

<?php elseif($active_tab==='questionnaire'):
/* Same frozen scope the nav item used. Reading the live service list here
   and the frozen one there would show a badge for questions the form never
   rendered. */
$q_scope   = function_exists('six_questionnaire_client_slugs')
    ? six_questionnaire_client_slugs( $user_id ) : $active_svc_slugs;
$q_schema  = six_seo_questionnaire_for_client( $q_scope, 'strategy' );
$q_answers = six_seo_questionnaire_answers( $user_id, $q_scope, 'strategy' );
$q_prog    = six_seo_questionnaire_progress( $user_id, $q_scope, 'strategy' );
$q_done    = function_exists('six_strategy_questionnaire_submitted') && six_strategy_questionnaire_submitted( $user_id );
$q_done_at = $q_done ? six_strategy_questionnaire_submitted_at( $user_id ) : '';
?>
<div class="six-greeting-row">
    <div>
        <h1 class="six-page-title" style="margin:0">SEO Strategy Questionnaire</h1>
        <p class="six-page-sub" style="margin:4px 0 0">Everything we need to audit your site and build your strategy. It saves as you go — you can stop and come back.</p>
    </div>
</div>

<div class="six-card" style="margin-bottom:18px">
    <div class="six-card-body">
        <div style="display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin-bottom:10px">
            <div style="font-size:13px;color:var(--text2)" id="q-status">
                <?php echo intval($q_prog['done']); ?> of <?php echo intval($q_prog['total']); ?> answered
            </div>
            <div style="font-family:var(--font-head);font-size:20px;font-weight:800;color:var(--text1);font-variant-numeric:tabular-nums" id="q-pct"><?php echo intval($q_prog['percent']); ?>%</div>
        </div>
        <div style="height:8px;border-radius:5px;background:var(--dark3);overflow:hidden">
            <div id="q-bar" style="height:100%;width:<?php echo intval($q_prog['percent']); ?>%;border-radius:5px;background:linear-gradient(90deg,#56D364,#6ACAFD);transition:width .5s cubic-bezier(.4,0,.2,1)"></div>
        </div>

        <?php /* A percentage on its own is a dead end: at 95% there is no way
                 to tell which two of sixty questions are blank. Name them, and
                 make each one a link to its own field.
                 Only near the end, though — see SIX_Q_OUTSTANDING_MAX. With
                 forty left this list is the form printed twice, and it turns a
                 questionnaire the client was about to start into a backlog. */
        $out_n    = count( (array) $q_prog['outstanding'] );
        $out_show = six_questionnaire_outstanding_shown( $out_n ); ?>
        <div id="q-outstanding" data-max="<?php echo (int) SIX_Q_OUTSTANDING_MAX; ?>" style="margin-top:14px;<?php echo $out_show ? '' : 'display:none'; ?>">
            <div style="font-size:12px;font-weight:700;color:var(--text1);margin-bottom:6px" id="q-outstanding-head">
                Still to answer<?php echo $out_show ? ' (' . $out_n . ')' : ''; ?>
            </div>
            <div id="q-outstanding-list" style="display:flex;flex-direction:column;gap:4px">
                <?php foreach ( (array) $q_prog['outstanding'] as $o ): ?>
                <a href="#q_<?php echo esc_attr($o['key']); ?>" data-jump="<?php echo esc_attr($o['key']); ?>"
                   style="font-size:12px;color:var(--text2);text-decoration:none;display:flex;gap:6px">
                    <span style="color:var(--text3)"><?php echo esc_html($o['section']); ?> —</span>
                    <span style="text-decoration:underline;text-underline-offset:2px"><?php echo esc_html($o['label']); ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div id="q-submitted-note" style="margin-top:12px;font-size:12px;color:var(--success);<?php echo $q_done ? '' : 'display:none'; ?>">
            Submitted<?php echo $q_done_at ? ' on ' . esc_html( date_i18n( 'F j, Y', strtotime( $q_done_at ) ) ) : ''; ?> — your advisor has it. You can still change an answer; we'll pick up the latest version.
        </div>

        <div style="font-size:11px;color:var(--text3);margin-top:10px">Questions you already answered during signup are filled in — change them here if anything has moved on.</div>
    </div>
</div>

<form id="six-questionnaire">
<?php foreach ( $q_schema as $skey => $section ):
    if ( empty( $section['fields'] ) ) continue; ?>
<div class="six-card" style="margin-bottom:16px">
    <div class="six-card-header">
        <span class="six-card-title"><?php echo esc_html($section['title']); ?></span>
        <?php if ( ! empty($section['skippable']) ): ?><span style="font-size:11px;color:var(--text3)">Skip if not applicable</span><?php endif; ?>
    </div>
    <div class="six-card-body">
        <?php if ( ! empty($section['intro']) ): ?>
        <div style="font-size:12px;color:var(--text3);line-height:1.6;margin-bottom:16px"><?php echo esc_html($section['intro']); ?></div>
        <?php endif; ?>

        <?php foreach ( $section['fields'] as $f ):
            $ans  = $q_answers[$f['key']] ?? array('value'=>'','answered'=>false,'from_onboarding'=>false);
            $val  = $ans['value'];
            $fid  = 'q_' . esc_attr($f['key']);
        ?>
        <div class="six-q-field" style="margin-bottom:18px">
            <label for="<?php echo $fid; ?>" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:12.5px;font-weight:600;color:var(--text1);margin-bottom:6px">
                <?php echo esc_html($f['label']); ?>
                <?php if ( ! empty($f['optional']) ): ?><span style="font-size:10px;font-weight:500;color:var(--text3)">optional</span><?php endif; ?>
                <?php if ( $ans['from_onboarding'] && $val !== '' ): ?>
                <span style="font-size:10px;font-weight:600;color:var(--success);background:rgba(86,211,100,.12);padding:2px 7px;border-radius:5px">From your signup</span>
                <?php endif; ?>
            </label>
            <?php if ( ! empty($f['help']) ): ?>
            <div style="font-size:11.5px;color:var(--text3);line-height:1.5;margin-bottom:6px"><?php echo esc_html($f['help']); ?></div>
            <?php endif; ?>

            <?php if ( ($f['type'] ?? 'text') === 'textarea' ): ?>
            <textarea class="ob-input six-q-input" id="<?php echo $fid; ?>" data-q="<?php echo esc_attr($f['key']); ?>" rows="3"
                placeholder="<?php echo esc_attr($f['placeholder'] ?? ''); ?>" style="width:100%;font-size:13px;padding:10px 12px"><?php echo esc_textarea($val); ?></textarea>
            <?php elseif ( ($f['type'] ?? '') === 'select' ): ?>
            <select class="ob-input six-q-input" id="<?php echo $fid; ?>" data-q="<?php echo esc_attr($f['key']); ?>" style="width:100%;font-size:13px;padding:10px 12px">
                <option value="">Choose one…</option>
                <?php foreach ( (array) $f['options'] as $opt ): ?>
                <option value="<?php echo esc_attr($opt); ?>" <?php selected($val,$opt); ?>><?php echo esc_html($opt); ?></option>
                <?php endforeach; ?>
            </select>
            <?php else: ?>
            <input class="ob-input six-q-input" id="<?php echo $fid; ?>" data-q="<?php echo esc_attr($f['key']); ?>"
                type="<?php echo esc_attr($f['type']==='url'?'url':($f['type']==='tel'?'tel':'text')); ?>"
                value="<?php echo esc_attr($val); ?>" placeholder="<?php echo esc_attr($f['placeholder'] ?? ''); ?>"
                style="width:100%;font-size:13px;padding:10px 12px">
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>
</form>

<div style="position:sticky;bottom:0;background:var(--dark1,var(--dark2));border-top:1px solid var(--border);padding:12px 0;display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <button class="six-btn six-btn-primary" id="q-submit"><?php echo $q_done ? 'Submit changes' : 'Submit questionnaire'; ?></button>
    <button class="six-btn six-btn-ghost" id="q-save">Save and finish later</button>
    <span id="q-saved-msg" style="font-size:12px;color:var(--success)"></span>
</div>

<script>
(function(){
  var form=document.getElementById('six-questionnaire'); if(!form) return;
  var dirty={}, timer=null;
  var msg=document.getElementById('q-saved-msg');
  var outWrap=document.getElementById('q-outstanding');
  var outHead=document.getElementById('q-outstanding-head');
  var outList=document.getElementById('q-outstanding-list');

  function collect(all){
    var out={};
    form.querySelectorAll('.six-q-input').forEach(function(el){
      var k=el.getAttribute('data-q');
      if(all || dirty[k]) out[k]=el.value;
    });
    return out;
  }
  function say(text,bad){
    msg.style.color=bad?'var(--danger,#D93B3B)':'var(--success)';
    msg.textContent=text;
  }
  function showProgress(p){
    if(!p) return;
    document.getElementById('q-pct').textContent=p.percent+'%';
    document.getElementById('q-bar').style.width=p.percent+'%';
    document.getElementById('q-status').textContent=p.done+' of '+p.total+' answered';
    if(!outWrap) return;
    var items=p.outstanding||[];
    // Same rule as the server, with SIX_Q_OUTSTANDING_MAX carried on the
    // wrapper so the two cannot drift: the list appears only once the number
    // left is small enough to read at a glance.
    var max=parseInt(outWrap.getAttribute('data-max'),10)||10;
    var show=items.length>0&&items.length<max;
    outWrap.style.display=show?'':'none';
    outHead.textContent='Still to answer'+(show?' ('+items.length+')':'');
    outList.textContent='';
    if(!show) return;
    items.forEach(function(o){
      var a=document.createElement('a');
      a.href='#q_'+o.key; a.setAttribute('data-jump',o.key);
      a.style.cssText='font-size:12px;color:var(--text2);text-decoration:none;display:flex;gap:6px';
      var s=document.createElement('span'); s.style.color='var(--text3)'; s.textContent=o.section+' —';
      var l=document.createElement('span'); l.style.cssText='text-decoration:underline;text-underline-offset:2px'; l.textContent=o.label;
      a.appendChild(s); a.appendChild(l); outList.appendChild(a);
    });
  }
  // An answer the database refused is named, not swallowed. "All answers
  // saved" over a dropped one is how a client retypes it and watches it
  // vanish again.
  function reportFailures(failed){
    var keys=Object.keys(failed||{});
    if(!keys.length) return false;
    keys.forEach(function(k){ mark(k,true); });
    say(keys.length+(keys.length===1?' answer could not be saved — ':' answers could not be saved — ')+'we have been told about it.',true);
    jumpTo(keys[0]);
    return true;
  }
  function mark(key,bad){
    var el=document.getElementById('q_'+key);
    if(el) el.style.borderColor=bad?'var(--danger,#D93B3B)':'';
  }
  function clearMarks(){ form.querySelectorAll('.six-q-input').forEach(function(el){ el.style.borderColor=''; }); }
  function jumpTo(key){
    var el=document.getElementById('q_'+key);
    if(!el) return;
    el.scrollIntoView({behavior:'smooth',block:'center'});
    if(el.focus) try{ el.focus({preventScroll:true}); }catch(e){ el.focus(); }
  }

  function save(all,quiet){
    var answers=collect(all);
    if(!Object.keys(answers).length) return Promise.resolve(true);
    return fetch(sixPortal.ajax_url,{method:'POST',credentials:'same-origin',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body:new URLSearchParams({nonce:sixPortal.nonce,action:'six_save_questionnaire',answers:JSON.stringify(answers)})
    }).then(function(r){return r.json();}).then(function(r){
      if(!(r&&r.success)){ say('Could not save — try again',true); return false; }
      var d=r.data||{};
      (d.saved||[]).forEach(function(k){ mark(k,false); delete dirty[k]; });
      showProgress(d.progress);
      if(reportFailures(d.failed)) return false;
      say(quiet?'Saved':'All answers saved',false);
      setTimeout(function(){ if(msg.textContent==='Saved'||msg.textContent==='All answers saved') msg.textContent=''; },2500);
      return true;
    }).catch(function(){ say('Could not save — try again',true); return false; });
  }

  // Autosave a field shortly after they stop typing in it, so a long
  // questionnaire is never lost to a closed tab.
  form.addEventListener('input',function(e){
    var k=e.target.getAttribute && e.target.getAttribute('data-q');
    if(!k) return;
    dirty[k]=true;
    clearTimeout(timer);
    timer=setTimeout(function(){ save(false,true); },1200);
  });
  form.addEventListener('change',function(e){
    var k=e.target.getAttribute && e.target.getAttribute('data-q');
    if(k){ dirty[k]=true; save(false,true); }
  });
  document.getElementById('q-save').addEventListener('click',function(e){ e.preventDefault(); save(true,false); });

  if(outWrap) outWrap.addEventListener('click',function(e){
    var a=e.target.closest && e.target.closest('[data-jump]');
    if(!a) return;
    e.preventDefault(); jumpTo(a.getAttribute('data-jump'));
  });

  // Submit: send everything, then let the server be the judge of whether it
  // is complete — the browser's idea of "filled in" is not what the strategy
  // is built from.
  var btn=document.getElementById('q-submit');
  btn.addEventListener('click',function(e){
    e.preventDefault();
    btn.disabled=true;
    var label=btn.textContent;
    btn.textContent='Submitting…';
    fetch(sixPortal.ajax_url,{method:'POST',credentials:'same-origin',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body:new URLSearchParams({nonce:sixPortal.nonce,action:'six_submit_questionnaire',answers:JSON.stringify(collect(true))})
    }).then(function(r){return r.json();}).then(function(r){
      var d=(r&&r.data)||{};
      showProgress(d.progress);
      if(r&&r.success){
        dirty={};
        if(reportFailures(d.failed)) return;
        clearMarks();
        var note=document.getElementById('q-submitted-note');
        if(note){ note.textContent='Submitted just now — your advisor has it. You can still change an answer; we’ll pick up the latest version.'; note.style.display=''; }
        btn.textContent='Submit changes';
        say(d.resubmitted?'Your changes have been sent to your advisor.':'Thank you — your advisor has been notified.',false);
      } else {
        btn.textContent=label;
        if(reportFailures(d.failed)) return;
        say(d.error||(typeof r.data==='string'?r.data:'Could not submit — try again'),true);
        if(d.outstanding&&d.outstanding.length) jumpTo(d.outstanding[0].key);
      }
    }).catch(function(){ btn.textContent=label; say('Could not submit — try again',true); })
      .finally(function(){ btn.disabled=false; });
  });
})();
</script>

<?php elseif($active_tab==='reports'): ?>
<div class="six-page-header"><div><h1 class="six-page-title">Reports</h1></div></div>
<div class="six-card"><div class="six-card-body">
<?php
/* A row used to be a filename and a date. Nothing said which service the
   report covered, what period it measured, or what was in it — so a client
   opening this page before a call could not tell which of five files to
   read. Everything below is a field the advisor filled in on upload; a
   report filed before those fields existed simply shows fewer of them. */
$rep_kinds = array(
    'audit'          => array('SEO audit', 'What we found on the site, and the opportunities we can go after.'),
    'strategy'       => array('Strategy', 'The plan: what gets built, in what order, and the targets it commits to.'),
    'monthly'        => array('Monthly performance', 'What moved last month, and what we changed to move it.'),
    'implementation' => array('Implementation log', 'Every change made on the site, with what it was before.'),
    'other'          => array('Report', ''),
);
$rep_svc = array('seo'=>'SEO','google-ads'=>'Google Ads','google-business'=>'GMB','website'=>'Website');
?>
<?php if(empty($reports)): ?>
<div style="text-align:center;padding:40px;color:var(--text3)"><div style="margin-bottom:12px;color:var(--text3)"><?php echo class_exists('Six_Icon')?Six_Icon::get('reports','','36px'):''; ?></div>Your advisor will upload monthly reports here once campaigns are running.</div>
<?php else: foreach($reports as $rep):
    $rk = $rep_kinds[$rep->type ?? 'other'] ?? $rep_kinds['other'];
    $rs = !empty($rep->service_slug) ? ($rep_svc[$rep->service_slug] ?? $rep->service_slug) : '';
    $rp = '';
    if (!empty($rep->period_start) && !empty($rep->period_end)) {
        $rp = date_i18n('j M', strtotime($rep->period_start)) . ' – ' . date_i18n('j M Y', strtotime($rep->period_end));
    } elseif (!empty($rep->period)) { $rp = $rep->period; }
?>
<div class="six-report-row" style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;padding:14px 0;border-bottom:1px solid var(--border)">
    <div style="min-width:0">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:3px">
            <span style="font-size:10px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:var(--pink);background:rgba(255,102,153,.1);padding:2.5px 8px;border-radius:20px"><?php echo esc_html($rk[0]); ?></span>
            <?php if($rs): ?><span style="font-size:10.5px;color:var(--text3)"><?php echo esc_html($rs); ?></span><?php endif; ?>
        </div>
        <div style="font-weight:600;font-size:13px"><?php echo esc_html($rep->title); ?></div>
        <div style="font-size:11.5px;color:var(--text2);margin-top:2px;line-height:1.5">
            <?php echo esc_html(!empty($rep->summary) ? $rep->summary : $rk[1]); ?>
        </div>
        <div style="font-size:10.5px;color:var(--text3);margin-top:3px">
            <?php if($rp): ?>Covers <?php echo esc_html($rp); ?> &middot; <?php endif; ?>
            Added <?php echo esc_html(date_i18n('j M Y', strtotime($rep->created_at))); ?>
            <?php if(!empty($rep->file_size)): ?> &middot; <?php echo esc_html($rep->file_size); ?><?php endif; ?>
        </div>
    </div>
    <?php if($rep->file_url): ?><a href="<?php echo esc_url($rep->file_url); ?>" class="six-btn six-btn-secondary six-btn-sm" target="_blank" style="flex-shrink:0">↓ Download</a><?php endif; ?>
</div>
<?php endforeach; endif; ?>
</div></div>

<?php elseif($active_tab==='billing'):
$has_card=get_user_meta($user_id,'six_stripe_payment_method',true);
$customer_id=get_user_meta($user_id,'six_stripe_customer_id',true);
$last4='••••';$brand='Card';$exp='';$invoices=array();
// Stripe calls hit an external API — never let a failure there take the whole
// billing page down with a WordPress "critical error".
try {
    if($has_card&&$customer_id&&class_exists('Six_Stripe')){
        $pm=Six_Stripe::get_payment_method_details($has_card);
        if(is_array($pm)&&!empty($pm['card'])){$last4=$pm['card']['last4']??'••••';$brand=ucfirst($pm['card']['brand']??'Card');$exp=sprintf('%02d/%s',intval($pm['card']['exp_month']??0),substr((string)($pm['card']['exp_year']??''),2));}
    }
    if($customer_id&&class_exists('Six_Stripe')){
        $inv=Six_Stripe::get_invoices($user_id);
        if(is_array($inv)) $invoices=$inv;
    }
} catch (\Throwable $e) { $invoices=array(); }
$active_svcs_b=array_filter((array)$services,fn($s)=>$s->status==='active'&&floatval($s->budget)>0);
$billing_total=array_sum(array_map(fn($s)=>floatval($s->budget),(array)$active_svcs_b));

/* Website maintenance is an advisor-enabled add-on with no row in
   six_client_services, so it was invisible here — it only ever appeared as a
   nav item under Services, which is the one place it does not belong. It is a
   recurring charge; this is where a recurring charge is listed. */
$maint_on  = class_exists('Six_Website_Project') && Six_Website_Project::maintenance_on($user_id);
$maint_fee = $maint_on ? floatval(Six_Website_Project::maintenance_fee($user_id)) : 0;
if ($maint_fee > 0) $billing_total += $maint_fee;
$next_billing=date('M 1, Y',strtotime('first day of next month'));
?>
<div class="six-page-header"><div><h1 class="six-page-title">Billing</h1><p class="six-page-sub">Payment method and billing history</p></div></div>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">
    <div class="six-card">
        <div class="six-card-header" style="border-bottom:1px solid var(--border)"><span class="six-card-title">Payment Method</span></div>
        <div class="six-card-body" style="padding:20px">
            <?php if($has_card): ?>
            <div class="six-credit-card" style="margin-bottom:14px">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:20px"><div class="six-card-chip"></div><div style="font-size:14px;font-weight:700;color:rgba(255,255,255,0.9)"><?php echo esc_html($brand); ?></div></div>
                <div class="six-card-number">•••• •••• •••• <?php echo esc_html($last4); ?></div>
                <div class="six-card-meta">
                    <div><div class="six-card-meta-label">Card Holder</div><div class="six-card-meta-val"><?php echo esc_html($user->display_name); ?></div></div>
                    <?php if($exp): ?><div><div class="six-card-meta-label">Expires</div><div class="six-card-meta-val"><?php echo esc_html($exp); ?></div></div><?php endif; ?>
                </div>
            </div>
            <button class="six-btn six-btn-ghost six-btn-sm" id="six-update-card" style="width:100%;justify-content:center"> Update Card</button>
            <div id="six-card-update-result" style="font-size:12px;margin-top:8px"></div>
            <?php else: ?>
            <div style="text-align:center;padding:24px"><div style="margin-bottom:12px;color:var(--text3)"><?php echo class_exists('Six_Icon')?Six_Icon::get('card','','36px'):''; ?></div><div style="font-size:13px;color:var(--text2);margin-bottom:16px">No payment method saved yet.</div><button class="six-btn six-btn-primary" id="six-add-card">+ Add Payment Method</button></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="six-card">
        <div class="six-card-header" style="border-bottom:1px solid var(--border)"><span class="six-card-title">Current Plan</span></div>
        <div class="six-card-body" style="padding:20px">
            <?php if(empty($active_svcs_b) && !$maint_on): ?>
            <div style="text-align:center;padding:20px;color:var(--text3);font-size:13px">No active services with budget set.</div>
            <?php else: ?>
            <table style="width:100%;font-size:12px;border-collapse:collapse;margin-bottom:14px">
                <thead><tr>
                    <th style="text-align:left;padding:6px 0;color:var(--text3);font-size:10px;text-transform:uppercase;letter-spacing:0.5px;border-bottom:1px solid var(--border)">Service</th>
                    <th style="text-align:right;padding:6px 0;color:var(--text3);font-size:10px;text-transform:uppercase;letter-spacing:0.5px;border-bottom:1px solid var(--border)">Monthly</th>
                </tr></thead>
                <tbody>
                <?php foreach($active_svcs_b as $s): ?>
                <tr style="border-bottom:1px solid rgba(255,255,255,0.04)">
                    <td style="padding:10px 0;color:var(--text2)"><?php echo esc_html($s->service_name); ?></td>
                    <td style="padding:10px 0;text-align:right;font-weight:700">$<?php echo number_format($s->budget,0); ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if($maint_on): ?>
                <tr style="border-bottom:1px solid rgba(255,255,255,0.04)">
                    <td style="padding:10px 0;color:var(--text2)">Website Maintenance</td>
                    <td style="padding:10px 0;text-align:right;font-weight:700">
                        <?php echo $maint_fee > 0 ? '$'.number_format($maint_fee,0) : '<span style="font-weight:400;color:var(--text3);font-size:11px">fee not set</span>'; ?>
                    </td>
                </tr>
                <?php endif; ?>
                </tbody>
            </table>
            <div style="display:flex;justify-content:space-between;padding:12px 0 0;font-size:15px;font-weight:800;font-family:var(--font-head);border-top:2px solid var(--border)"><span>Total / Month</span><span style="color:var(--pink)">$<?php echo number_format($billing_total,0); ?></span></div>
            <?php endif; ?>
            <?php if($billing_total>0): ?>
            <div style="margin-top:14px;padding:12px;background:rgba(106,202,253,0.08);border:1px solid rgba(106,202,253,0.2);border-radius:8px;text-align:center">
                <div style="font-size:10px;color:var(--text3);font-weight:600;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:4px">Next Billing</div>
                <div style="font-size:15px;font-weight:700;color:var(--cyan)"><?php echo esc_html($next_billing); ?></div>
                <div style="font-size:20px;font-weight:800;font-family:var(--font-head);color:var(--pink);margin-top:4px">$<?php echo number_format($billing_total,0); ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if(!empty($invoices)): ?>
<div class="six-card">
    <div class="six-card-header"><span class="six-card-title">Billing History</span></div>
    <div class="six-card-body" style="padding:0">
        <table class="six-table">
            <thead><tr><th>Date</th><th>Description</th><th>Amount</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach(array_slice($invoices,0,12) as $inv):
                $amt='$'.number_format(($inv['amount_paid']??0)/100,2);
                $date=date('M j, Y',$inv['created']??time());
                $status=$inv['status']??'draft';
                $sc=$status==='paid'?'var(--success)':($status==='open'?'var(--warning)':'var(--text3)');
            ?>
            <tr>
                <td style="font-size:12px;color:var(--text3)"><?php echo esc_html($date); ?></td>
                <td style="font-size:12px"><?php echo esc_html($inv['description']??($inv['number']??'Invoice')); ?></td>
                <td style="font-weight:700"><?php echo esc_html($amt); ?></td>
                <td><span style="font-size:11px;font-weight:600;color:<?php echo $sc; ?>;text-transform:capitalize"><?php echo esc_html($status); ?></span></td>
                <td><?php if(!empty($inv['hosted_invoice_url'])): ?><a href="<?php echo esc_url($inv['hosted_invoice_url']); ?>" target="_blank" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px">View</a><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="six-card"><div class="six-card-body" style="text-align:center;padding:32px;color:var(--text3);font-size:13px">No billing history yet.</div></div>
<?php endif; ?>

<?php elseif($active_tab==='profile'): ?>
<div class="six-page-header"><div><h1 class="six-page-title">Profile</h1><p class="six-page-sub">Your information — used by AI for personalized insights</p></div></div>
<div id="profile-saved-msg" style="display:none;background:rgba(86,211,100,0.1);border:1px solid rgba(86,211,100,0.3);color:var(--success);padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:13px">✓ Profile saved successfully.</div>
<div id="profile-error-msg" style="display:none;background:rgba(255,107,107,0.1);border:1px solid var(--danger);color:var(--danger);padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:13px"></div>
<div class="six-grid-2" style="margin-bottom:16px">
    <div class="six-card">
        <div class="six-card-header"><span class="six-card-title">Personal Information</span></div>
        <div class="six-card-body">
            <div class="six-form-group"><label class="six-label">First Name</label>
                <input class="six-input" id="prof-first" value="<?php echo esc_attr($user->first_name); ?>" placeholder="First name" autocomplete="given-name">
            </div>
            <div class="six-form-group"><label class="six-label">Last Name</label>
                <input class="six-input" id="prof-last" value="<?php echo esc_attr($user->last_name); ?>" placeholder="Last name" autocomplete="family-name">
            </div>
            <div class="six-form-group"><label class="six-label">Email</label>
                <input class="six-input" value="<?php echo esc_attr($user->user_email); ?>" readonly style="opacity:.6">
            </div>
            <div class="six-form-group"><label class="six-label">Phone</label>
                <input class="six-input" id="prof-phone" value="<?php echo esc_attr(get_user_meta($user_id,'billing_phone',true)); ?>" placeholder="+1 (416) 000-0000" autocomplete="tel">
            </div>
        </div>
    </div>
    <div class="six-card">
        <div class="six-card-header"><span class="six-card-title">Business Information</span></div>
        <div class="six-card-body">
            <div class="six-form-group"><label class="six-label">Business Name</label>
                <input class="six-input" id="prof-biz" value="<?php echo esc_attr($checkout->business_name??''); ?>" placeholder="Your Business Name">
            </div>
            <div class="six-form-group"><label class="six-label">Website</label>
                <input class="six-input" id="prof-website" value="<?php echo esc_attr($checkout->website??''); ?>" placeholder="https://yoursite.com">
            </div>
            <div class="six-form-group"><label class="six-label">Industry</label>
                <input class="six-input" id="prof-industry" value="<?php echo esc_attr($checkout->industry??''); ?>" placeholder="e.g. Dental, Legal, HVAC…">
            </div>
            <div class="six-form-group"><label class="six-label">Location</label>
                <input class="six-input" id="prof-location" value="<?php echo esc_attr($checkout->location??$checkout->business_address??''); ?>" placeholder="City, Province">
            </div>
            <div class="six-form-group"><label class="six-label">Monthly Budget</label>
                <?php
                // Monthly budget can live in mktg_budget, the per-service budget
                // columns, or the active service rows depending on how far the
                // customer got. Prefer the Odoo helper (same fallback everywhere),
                // then fall back locally so the field is never wrongly blank.
                $prof_budget = 0;
                if ( class_exists('Six_Odoo') && method_exists('Six_Odoo','effective_monthly_budget') ) {
                    $prof_budget = intval( Six_Odoo::effective_monthly_budget( $user_id, $checkout ) );
                }
                if ( $prof_budget <= 0 ) {
                    $prof_budget = intval($checkout->mktg_budget ?? 0);
                    if ( $prof_budget <= 0 ) {
                        $prof_budget = intval($checkout->ads_budget ?? 0) + intval($checkout->seo_budget ?? 0)
                                     + intval($checkout->gbp_budget ?? 0) + intval($checkout->web_budget ?? 0);
                    }
                    if ( $prof_budget <= 0 ) $prof_budget = intval($total_budget);
                }
                ?>
                <input class="six-input" id="prof-budget" type="number" min="0" value="<?php echo $prof_budget; ?>" placeholder="0">
            </div>
        </div>
    </div>
</div>

<div class="six-card" style="margin-bottom:16px">
    <div class="six-card-header"><span class="six-card-title">Competitor Websites</span><span style="font-size:11px;color:var(--text3)">Used for Competitor Intelligence</span></div>
    <div class="six-card-body">
        <?php $comp_arr=array_pad(array_filter(array_map('trim',explode(',',$checkout->competitors??''))),3,''); ?>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px">
            <div><label class="six-label">Competitor 1</label><input class="six-input" id="prof-comp1" value="<?php echo esc_attr($comp_arr[0]); ?>" placeholder="competitor1.com"></div>
            <div><label class="six-label">Competitor 2</label><input class="six-input" id="prof-comp2" value="<?php echo esc_attr($comp_arr[1]); ?>" placeholder="competitor2.com"></div>
            <div><label class="six-label">Competitor 3</label><input class="six-input" id="prof-comp3" value="<?php echo esc_attr($comp_arr[2]); ?>" placeholder="competitor3.com"></div>
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:8px">Our AI uses these domains to build your competitive intelligence report.</div>
    </div>
</div>
<div style="display:flex;justify-content:flex-end"><button class="six-btn six-btn-primary" id="save-profile" style="padding:12px 32px;font-size:14px">Save Profile</button></div>

<?php endif; ?>
</main>
</div>

<style>
/* ── The greeting row ────────────────────────────────────────────────────
   Used by the Overview tab AND the Questionnaire tab, and it was styled
   inside `if($active_tab==='overview')`. So on the questionnaire the row
   lost its flex: the heading and the progress figure beside it stacked, and
   the 22px below it went with them. Same fault as the target graphs below,
   found by tools/tests/test_css_reach.php. */
.six-greeting-row{display:flex;align-items:center;justify-content:space-between;margin-bottom:22px;flex-wrap:wrap;gap:12px}
.six-greeting-row h1{color:var(--text1)}

/* ── Target graphs and the service-page switch ───────────────────────────
   These live in the always-emitted stylesheet, not in the Overview tab's
   own <style> block, which is where they were first written. That block is
   inside `if($active_tab==='overview')`, so on a service page — the only
   page that uses any of this — none of it loaded: the graphs stacked one
   per row and the switch rendered as two lines of unstyled text. Anything
   a non-Overview tab needs belongs here. */
/* ── Target graphs ───────────────────────────────────────────────────
   Two to a row on a desktop, one on a phone. Everything inside is drawn
   from CSS variables so the same markup reads correctly in both themes;
   the one hard-coded colour is the target's glow, which is built from the
   service's own accent at a fixed opacity. */
.six-target-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;padding:16px 20px 18px}
@media(max-width:620px){.six-target-grid{grid-template-columns:1fr}}
.six-target-card{background:var(--dark3,rgba(127,127,127,.05));border:1px solid var(--border);
  border-radius:12px;padding:14px 14px 10px;min-width:0}
.six-target-head{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;margin-bottom:8px}
.six-target-name{font-size:12px;font-weight:700;color:var(--text1);line-height:1.3}
.six-target-unit{font-size:10px;color:var(--text3);margin-top:2px}
.six-target-now{font-size:19px;font-weight:800;line-height:1;font-variant-numeric:tabular-nums}
.six-target-pct{font-size:10px;color:var(--text3);margin-top:3px;white-space:nowrap}
.six-target-plot{height:112px;margin:2px -2px 0;position:relative}
.six-target-plot svg{display:block;width:100%;height:100%;overflow:visible}
/* The hover readout. Positioned by the drawing code against the plot box,
   so the box has to be the containing block — hence position:relative above. */
.six-target-tip{position:absolute;transform:translateX(-50%);pointer-events:none;z-index:3;
  background:var(--dark1,#14161c);color:var(--text1);border:1px solid var(--border);
  border-radius:6px;padding:4px 8px;font-size:10.5px;font-weight:600;white-space:nowrap;
  font-variant-numeric:tabular-nums;box-shadow:0 4px 14px rgba(0,0,0,.18)}
.six-target-foot{display:flex;align-items:baseline;justify-content:space-between;gap:8px;
  flex-wrap:wrap;font-size:10px;color:var(--text3);margin-top:6px;line-height:1.4}
.six-target-goal{white-space:nowrap;font-weight:600;color:var(--text2)}
.six-target-empty{height:112px;display:flex;align-items:center;justify-content:center;
  font-size:11px;color:var(--text3)}

/* The plan's category tabs. A year of work is ninety-odd rows, and ninety
   rows under one heading is a document nobody reads. */
.six-plan-tabs{display:flex;gap:4px;padding:10px 20px 0;flex-wrap:wrap;
  border-bottom:1px solid rgba(127,127,127,.12)}
.six-plan-tab{appearance:none;background:transparent;border:0;border-bottom:2px solid transparent;
  font-family:inherit;font-size:12px;font-weight:700;color:var(--text3);cursor:pointer;
  padding:8px 10px;display:flex;align-items:center;gap:6px;transition:color .15s,border-color .15s}
.six-plan-tab:hover{color:var(--text2)}
.six-plan-tab[aria-selected="true"]{color:var(--text1);border-bottom-color:#FF6699}
.six-plan-n{font-size:10px;font-weight:600;color:var(--text3);background:rgba(127,127,127,.14);
  padding:1px 7px;border-radius:20px}
.six-plan-tab[aria-selected="true"] .six-plan-n{color:#FF6699;background:rgba(255,102,153,.14)}

/* Performance / Reporting switch — the two halves of a service page */
.six-svc-switch{display:grid;grid-template-columns:1fr 1fr;gap:0;margin:0 0 20px;
  border:1px solid var(--border);border-radius:12px;overflow:hidden;background:var(--dark2)}
.six-svc-switch button{appearance:none;border:0;background:transparent;cursor:pointer;
  padding:13px 10px;font-size:13px;font-weight:700;color:var(--text3);font-family:inherit;
  transition:background .15s,color .15s;border-right:1px solid var(--border)}
.six-svc-switch button:last-child{border-right:0}
.six-svc-switch button:hover{color:var(--text2)}
.six-svc-switch button[aria-selected="true"]{color:#fff;background:linear-gradient(135deg,#FF6699,#8781BA)}


.six-ai-body{font-size:13px;color:var(--text2);line-height:1.8;min-height:60px}
.six-ai-loading{display:flex;align-items:center;gap:10px;color:var(--text3);font-size:12px;padding:8px 0}
.six-ai-spinner{width:14px;height:14px;border-radius:50%;border:2px solid rgba(255,102,153,0.3);border-top-color:var(--pink);animation:aiSpin 0.8s linear infinite;flex-shrink:0}
@keyframes aiSpin{to{transform:rotate(360deg)}}
.six-opp-card{transition:transform 0.2s,box-shadow 0.2s}
.six-opp-card:hover{transform:translateY(-2px);box-shadow:0 4px 24px rgba(0,0,0,0.3)}
.meeting-slot{padding:8px 10px;border:1px solid var(--border);border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;text-align:center;transition:all 0.15s;background:var(--dark3);color:var(--text2)}
.meeting-slot:hover{border-color:var(--pink);color:var(--pink);background:rgba(255,102,153,0.06)}
.meeting-slot.selected{border-color:var(--pink);background:rgba(255,102,153,0.12);color:var(--pink)}
.meeting-slot.booked{opacity:0.3;cursor:not-allowed;text-decoration:line-through}
.six-steps-body{padding:4px 0}
#six-notif-panel{animation:slideDown 0.2s ease}
@keyframes slideDown{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:translateY(0)}}
</style>

<script>
var AJAX  = '<?php echo esc_js($ajax_url); ?>';
var NONCE = '<?php echo esc_js($nonce); ?>';
var INI   = '<?php echo esc_js($initials); ?>';
var ADV_ID= '<?php echo intval($advisor_id); ?>';
// Shared global so every script block (incl. the earlier Data Sources IIFE)
// can post — previously post() was trapped inside later IIFEs, so the
// Data Sources save threw "post is not defined" and hung on "Saving…".
function post(d){ return fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(Object.assign({nonce:NONCE},d))}).then(function(r){ return r.json(); }); }

// ── Theme toggle (light/dark) ─────────────────────────────────────────────
(function(){
    var root  = document.getElementById('six-portal-root') || document.documentElement;
    var btn   = document.getElementById('six-theme-btn');
    var label = document.getElementById('six-theme-label');
    var stored = localStorage.getItem('six_theme') || 'light';

    function applyTheme(theme){
        if(theme==='dark'){
            root.setAttribute('data-theme','dark');
            if(label) label.textContent = 'Light';
        } else {
            root.removeAttribute('data-theme');
            if(label) label.textContent = 'Dark';
        }
        localStorage.setItem('six_theme', theme);
        // Redraw anything that baked a colour in at build time.
        if(typeof window.sixRedrawVisits === 'function') {
            try { window.sixRedrawVisits(); } catch(e) {}
        }
        if(window.sixDashChart) {
            var dk = theme==='dark';
            var tc = dk ? 'rgba(255,255,255,0.5)' : 'rgba(0,0,0,0.65)';
            var gc = dk ? 'rgba(255,255,255,0.05)' : 'rgba(0,0,0,0.07)';
            var lc = dk ? 'rgba(255,255,255,0.55)' : 'rgba(30,30,30,0.7)';
            window.sixDashChart.options.scales.x.ticks.color = tc;
            window.sixDashChart.options.scales.y.ticks.color = tc;
            window.sixDashChart.options.scales.y.grid.color  = gc;
            window.sixDashChart.options.plugins.legend.labels.color = lc;
            window.sixDashChart.data.datasets[0].backgroundColor = dk ? 'rgba(106,202,253,0.30)' : 'rgba(60,100,120,0.16)';
            window.sixDashChart.update();
        }
    }

    applyTheme(stored);

    if(btn){
        btn.addEventListener('click', function(){
            var current = root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
            applyTheme(current === 'dark' ? 'light' : 'dark');
        });
    }
})();
</script>

<script>
(function(){
'use strict';
function post(d){return fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(Object.assign({nonce:NONCE},d))}).then(r=>r.json());}

// ── Notifications panel ──────────────────────────────────────────────────
var notifBtn=document.getElementById('six-notif-btn');
var notifPanel=document.getElementById('six-notif-panel');
if(notifBtn&&notifPanel){
    notifBtn.addEventListener('click',function(e){e.stopPropagation();var vis=notifPanel.style.display!=='none';notifPanel.style.display=vis?'none':'block';if(!vis)post({action:'six_mark_notifications_read'});});
    document.addEventListener('click',function(e){if(notifPanel&&!notifPanel.contains(e.target)&&e.target!==notifBtn)notifPanel.style.display='none';});
}
var markAllBtn=document.getElementById('six-mark-all-read-btn');
if(markAllBtn)markAllBtn.addEventListener('click',function(){
    post({action:'six_mark_notifications_read'}).then(function(){
        document.querySelectorAll('[style*="rgba(255,102,153,0.04)"]').forEach(function(r){r.style.background='';});
        var b=document.querySelector('#six-notif-btn span[style*="border-radius:50%"]');if(b)b.remove();
    });
});

// ── Budget submit ────────────────────────────────────────────────────────
document.querySelectorAll('.six-submit-budget').forEach(function(btn){
    btn.addEventListener('click',function(){
        var svcId=this.dataset.serviceId,form=this.closest('div'),input=form.querySelector('.six-budget-input'),msgEl=form.querySelector('.six-budget-msg');
        var budget=parseFloat(input.value);
        if(!budget||budget<=0){if(msgEl)msgEl.innerHTML='<span style="color:var(--danger)">Enter a valid amount.</span>';return;}
        this.textContent='Sending…';this.disabled=true;var self=this;
        post({action:'six_request_budget_change',service_id:svcId,new_budget:budget}).then(function(res){
            if(res.success){form.style.display='none';var p=document.createElement('div');p.className='six-pending-msg';p.style.cssText='font-size:11px;padding:8px;margin-top:6px';p.textContent=' Request sent.';form.parentNode.insertBefore(p,form);}
            else{if(msgEl)msgEl.innerHTML='<span style="color:var(--danger)">'+(res.data||'Error')+'</span>';self.textContent='Request';self.disabled=false;}
        });
    });
});

// ── Request service ─────────────────────────────────────────────────────
document.querySelectorAll('.six-request-service').forEach(function(btn){
    btn.addEventListener('click',function(){
        var svc=this.dataset.service;this.textContent='Requesting…';this.disabled=true;var self=this;
        post({action:'six_request_service',service:svc}).then(function(res){
            if(res.success)self.textContent='✓ Requested',self.style.background='var(--success)';
            else{self.textContent='Request Service';self.disabled=false;}
        });
    });
});

// ── Approve/dismiss recs ─────────────────────────────────────────────────
document.querySelectorAll('.six-approve-rec').forEach(function(btn){
    btn.addEventListener('click',function(){
        var recId=this.dataset.recId;this.disabled=true;
        post({action:'six_approve_recommendation',rec_id:recId}).then(function(res){
            if(res.success){var row=document.getElementById('rec-'+recId);if(row)row.style.opacity='0.4';}
        });
    });
});
document.querySelectorAll('.six-dismiss-rec').forEach(function(btn){
    btn.addEventListener('click',function(){
        var recId=this.dataset.recId;this.disabled=true;
        post({action:'six_dismiss_recommendation',rec_id:recId}).then(function(res){
            if(res.success){var row=document.getElementById('rec-'+recId);if(row){row.style.transition='opacity 0.3s';row.style.opacity='0';setTimeout(function(){row.remove();},320);}}
        });
    });
});
document.querySelectorAll('.six-respond-suggestion').forEach(function(btn){
    btn.addEventListener('click',function(){
        var recId=this.dataset.recId,response=this.dataset.response,row=document.getElementById('rec-'+recId);
        this.textContent='…';this.disabled=true;
        post({action:'six_client_respond_suggestion',rec_id:recId,response:response}).then(function(d){
            if(d&&d.success){if(row){if(response==='approve'){row.style.borderColor='rgba(86,211,100,0.3)';var ab=row.querySelector('[data-response]');if(ab)ab.closest('div').innerHTML='<span style="font-size:12px;color:var(--success);font-weight:600">✓ Approved — advisor notified</span>';}else{row.style.transition='opacity 0.3s';row.style.opacity='0';setTimeout(function(){row.remove();},320);}}}
        });
    });
});

// ── Messages ─────────────────────────────────────────────────────────────
var msgIn=document.getElementById('six-msg-input'),msgSend=document.getElementById('six-msg-send');
if(msgSend&&msgIn){
    var sendMsg=function(){var msg=msgIn.value.trim(),receiver=msgIn.dataset.receiver;if(!msg||!receiver)return;
        post({action:'six_send_message',receiver_id:receiver,message:msg}).then(function(res){
            if(res.success){var t=document.getElementById('six-msg-thread');var d=document.createElement('div');d.className='six-msg mine';d.innerHTML='<div class="six-msg-avatar" style="background:linear-gradient(135deg,var(--pink),#8781BA)">'+INI+'</div><div><div class="six-msg-bubble">'+msg.replace(/</g,'&lt;')+'</div><div class="six-msg-time">just now</div></div>';t.appendChild(d);t.scrollTop=t.scrollHeight;msgIn.value='';}
        });
    };
    msgSend.addEventListener('click',sendMsg);
    msgIn.addEventListener('keydown',function(e){if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();sendMsg();}});
}
var msgThread=document.getElementById('six-msg-thread');
if(msgThread)msgThread.scrollTop=msgThread.scrollHeight;

// ── Meeting calendar slots ───────────────────────────────────────────────
var meetDate=document.getElementById('meeting-date');
var slotsWrap=document.getElementById('meeting-slots-wrap');
var slotsEl=document.getElementById('meeting-slots');
var slotsLoading=document.getElementById('meeting-slots-loading');
var bookBtn=document.getElementById('six-book-meeting-new');
var selectedSlot=null;
if(meetDate){
    meetDate.addEventListener('change',function(){
        if(!this.value)return;
        slotsWrap.style.display='block';slotsEl.innerHTML='';slotsLoading.style.display='block';
        selectedSlot=null;if(bookBtn){bookBtn.disabled=true;bookBtn.style.opacity='0.5';}
        // Always hide spinner — whether success, error or network failure
        function hideSlotSpinner(){
            slotsLoading.style.display='none';
        }
        function showSlotError(msg){
            hideSlotSpinner();
            slotsEl.innerHTML='<div style="color:var(--text3);font-size:12px;padding:8px">'+(msg||'Could not load slots. Try another date.')+'</div>';
        }

        // If no advisor assigned, generate fallback open slots immediately
        if(!ADV_ID || ADV_ID==='0'){
            hideSlotSpinner();
            var fb=[];
            var d=this.value;
            for(var h=8;h<=18;h++){
                var mins=[0];if(h<18)mins=[0,30];
                mins.forEach(function(m){
                    var hh=('0'+h).slice(-2),mm=('0'+m).slice(-2);
                    var el=document.createElement('div');
                    el.className='meeting-slot';
                    el.textContent=(h>12?(h-12):h)+':'+(m===0?'00':'30')+' '+(h>=12?'PM':'AM');
                    el.dataset.time=d+'T'+hh+':'+mm+':00';
                    el.addEventListener('click',function(){
                        document.querySelectorAll('.meeting-slot').forEach(function(b){b.classList.remove('selected');});
                        this.classList.add('selected');selectedSlot=this.dataset.time;
                        if(bookBtn){bookBtn.disabled=false;bookBtn.style.opacity='1';}
                    });
                    slotsEl.appendChild(el);
                });
            }
            return;
        }

        post({action:'six_get_available_slots',advisor_id:ADV_ID,date:this.value}).then(function(res){
            hideSlotSpinner();
            if(res&&res.success&&res.data&&res.data.slots&&res.data.slots.length){
                res.data.slots.forEach(function(slot){
                    var el=document.createElement('div');
                    el.className='meeting-slot'+(slot.booked?' booked':'');
                    el.textContent=slot.label;el.dataset.time=slot.time;
                    if(!slot.booked){
                        el.addEventListener('click',function(){
                            document.querySelectorAll('.meeting-slot').forEach(function(b){b.classList.remove('selected');});
                            this.classList.add('selected');selectedSlot=this.dataset.time;
                            if(bookBtn){bookBtn.disabled=false;bookBtn.style.opacity='1';}
                        });
                    }
                    slotsEl.appendChild(el);
                });
            } else {
                showSlotError('No available slots this day. Try another date.');
            }
        }).catch(function(){
            showSlotError('Could not reach calendar. Please try again.');
        });
    });
}
if(bookBtn){
    bookBtn.addEventListener('click',function(){
        if(!selectedSlot)return;
        var notes=(document.getElementById('meeting-notes')||{}).value||'';
        this.textContent='Booking…';this.disabled=true;var self=this;
        post({action:'six_book_meeting',start:selectedSlot,duration:30,notes:notes}).then(function(d){
            self.textContent='Book 30-Minute Meeting';
            var result=document.getElementById('six-meeting-result');
            if(d&&d.success){
                if(result)result.innerHTML='<div style="background:rgba(86,211,100,0.1);border:1px solid rgba(86,211,100,0.3);border-radius:8px;padding:12px;font-size:13px;color:var(--success)">✓ Meeting booked!'+(d.data&&d.data.meet_link?'<br><a href="'+d.data.meet_link+'" target="_blank" style="color:var(--cyan)">Join Google Meet →</a>':'')+'</div>';
                meetDate.value='';slotsWrap.style.display='none';selectedSlot=null;
            } else {
                self.disabled=false;self.style.opacity='1';
                if(result)result.innerHTML='<div style="color:var(--danger);font-size:12px">'+(d&&d.data?d.data:'Could not book — please try again.')+'</div>';
            }
        });
    });
}

// ── Inline "message your advisor" box ────────────────────────────────────
var advMsgBtn=document.getElementById('adv-msg-send');
if(advMsgBtn){
    advMsgBtn.addEventListener('click',function(){
        var ta=document.getElementById('adv-msg-text');
        var out=document.getElementById('adv-msg-result');
        var msg=(ta&&ta.value||'').trim();
        var to=this.getAttribute('data-advisor');
        if(!msg){if(out)out.innerHTML='<span style="color:var(--warning)">Please type a message first.</span>';return;}
        var self=this;self.disabled=true;var label=self.innerHTML;self.textContent='Sending…';
        post({action:'six_send_message',receiver_id:to,message:msg}).then(function(d){
            self.disabled=false;self.innerHTML=label;
            if(d&&d.success){
                if(ta)ta.value='';
                if(out)out.innerHTML='<span style="color:var(--success)">Message sent — your advisor will reply soon.</span>';
            } else {
                if(out)out.innerHTML='<span style="color:var(--danger)">'+((d&&d.data)||'Could not send. Please try again.')+'</span>';
            }
        }).catch(function(){
            self.disabled=false;self.innerHTML=label;
            if(out)out.innerHTML='<span style="color:var(--danger)">Network error. Please try again.</span>';
        });
    });
}

// ── Profile save ─────────────────────────────────────────────────────────
var saveBtn=document.getElementById('save-profile');
if(saveBtn){
    saveBtn.addEventListener('click',function(){
        this.textContent='Saving…';this.disabled=true;var self=this;
        var savedMsg=document.getElementById('profile-saved-msg');
        var errMsg=document.getElementById('profile-error-msg');
        if(savedMsg)savedMsg.style.display='none';if(errMsg)errMsg.style.display='none';
        post({
            action:'six_save_profile',
            first_name:      (document.getElementById('prof-first')    ||{}).value||'',
            last_name:       (document.getElementById('prof-last')     ||{}).value||'',
            phone:           (document.getElementById('prof-phone')    ||{}).value||'',
            business_name:   (document.getElementById('prof-biz')      ||{}).value||'',
            website:         (document.getElementById('prof-website')  ||{}).value||'',
            industry:        (document.getElementById('prof-industry') ||{}).value||'',
            location:        (document.getElementById('prof-location') ||{}).value||'',
            mktg_budget:     (document.getElementById('prof-budget')   ||{}).value||'',
            competitors:     [(document.getElementById('prof-comp1')||{}).value||'',
                              (document.getElementById('prof-comp2')||{}).value||'',
                              (document.getElementById('prof-comp3')||{}).value||''].filter(Boolean).join(','),
        }).then(function(res){
            self.textContent='Save Profile';self.disabled=false;
            if(res.success){if(savedMsg){savedMsg.style.display='block';setTimeout(function(){savedMsg.style.display='none';},4000);}}
            else{if(errMsg){errMsg.textContent='Error: '+(res.data||'Could not save.');errMsg.style.display='block';}}
        });
    });
}

// ── Reusable inline Stripe card capture (SetupIntent + Elements) ─────────
function sixLoadStripe(cb){
    if(window.Stripe){cb();return;}
    var s=document.createElement('script');s.src='https://js.stripe.com/v3/';
    s.onload=function(){cb();};s.onerror=function(){cb(new Error('Could not load Stripe.'));};
    document.head.appendChild(s);
}
function sixCardFlow(opts){
    opts=opts||{};
    var params=opts.params||{};
    // Build modal
    var ov=document.createElement('div');
    ov.style.cssText='position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;padding:20px';
    ov.innerHTML='<div style="background:var(--dark2,#161B22);border:1px solid var(--border,#30363D);border-radius:14px;max-width:440px;width:100%;padding:22px;color:var(--text1,#F0F4F8)">'
        +'<div style="font-size:15px;font-weight:700;margin-bottom:4px">'+(opts.title||'Add payment method')+'</div>'
        +'<div style="font-size:12px;color:var(--text3,#8B96A3);margin-bottom:14px">Card details are sent directly to Stripe — 6ix never sees or stores the number.</div>'
        +'<div id="six-cardflow-el" style="background:#fff;border:1px solid var(--border,#30363D);border-radius:10px;padding:12px 14px;min-height:44px"></div>'
        +'<div id="six-cardflow-err" style="font-size:12px;color:var(--danger,#FF6B6B);margin-top:8px;min-height:16px"></div>'
        +'<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:14px">'
        +'<button type="button" id="six-cardflow-cancel" class="six-btn six-btn-ghost six-btn-sm">Cancel</button>'
        +'<button type="button" id="six-cardflow-save" class="six-btn six-btn-primary six-btn-sm" disabled style="opacity:.6">Save card</button>'
        +'</div></div>';
    document.body.appendChild(ov);
    var errEl=ov.querySelector('#six-cardflow-err');
    var saveBtn=ov.querySelector('#six-cardflow-save');
    function close(){ ov.remove(); }
    ov.querySelector('#six-cardflow-cancel').addEventListener('click',close);
    ov.addEventListener('click',function(e){ if(e.target===ov) close(); });
    errEl.textContent='Loading secure form…';
    sixLoadStripe(function(loadErr){
        if(loadErr){ errEl.textContent=loadErr.message; return; }
        post(Object.assign({action:opts.setupAction},params)).then(function(r){
            if(!(r&&r.success&&r.data&&r.data.client_secret&&r.data.pk)){
                errEl.textContent=(r&&r.data&&(r.data.message||r.data))||'Could not start card setup.'; return;
            }
            var secret=r.data.client_secret;
            var stripe=Stripe(r.data.pk);
            var elements=stripe.elements();
            var card=elements.create('card',{hidePostalCode:true,style:{base:{fontSize:'15px',color:'#0F1923','::placeholder':{color:'#8B96A3'}}}});
            card.mount('#six-cardflow-el');
            errEl.textContent='';
            card.on('change',function(ev){ errEl.textContent=ev.error?ev.error.message:''; saveBtn.disabled=!ev.complete; saveBtn.style.opacity=ev.complete?'1':'.6'; });
            saveBtn.addEventListener('click',function(){
                saveBtn.disabled=true; saveBtn.textContent='Saving…'; errEl.style.color='var(--text3,#8B96A3)'; errEl.textContent='Confirming with Stripe…';
                stripe.confirmCardSetup(secret,{payment_method:{card:card}}).then(function(res){
                    if(res.error){ errEl.style.color='var(--danger,#FF6B6B)'; errEl.textContent=res.error.message; saveBtn.disabled=false; saveBtn.textContent='Save card'; return; }
                    var pmId=res.setupIntent.payment_method;
                    post(Object.assign({action:opts.saveAction,payment_method_id:pmId},params)).then(function(sr){
                        if(sr&&sr.success){ errEl.style.color='#1a7a2e'; errEl.textContent='Card saved. Refreshing…'; setTimeout(function(){ opts.onDone?opts.onDone(sr.data):location.reload(); },900); }
                        else { errEl.style.color='var(--danger,#FF6B6B)'; errEl.textContent=(sr&&sr.data&&(sr.data.message||sr.data))||'Could not save the card.'; saveBtn.disabled=false; saveBtn.textContent='Save card'; }
                    }).catch(function(){ errEl.textContent='Network error saving card.'; saveBtn.disabled=false; saveBtn.textContent='Save card'; });
                });
            });
        }).catch(function(){ errEl.textContent='Network error starting card setup.'; });
    });
}

// ── Billing: add / update card (inline Stripe Elements) ──────────────────
function handleCardBtn(id){
    var btn=document.getElementById(id);if(!btn)return;
    btn.addEventListener('click',function(){
        sixCardFlow({
            setupAction:'six_stripe_setup',
            saveAction:'six_save_card',
            title:(id==='six-update-card'?'Update payment method':'Add payment method')
        });
    });
}
handleCardBtn('six-update-card');handleCardBtn('six-add-card');

})();
</script>

<script>
(function(){
'use strict';
function post(d){return fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(Object.assign({nonce:NONCE},d))}).then(r=>r.json());}

// ── fmtAI ───────────────────────────────────────────────────────────────
function fmtAI(text){
    if(!text)return'';
    // Strip markdown headings (# ## ###) at start of lines
    text=text.replace(/^#{1,3}\s+(.+)$/gm,'<strong>$1</strong>');
    // Arrow bullets with bold
    text=text.replace(/[→\-\*]+\s*\*\*(.*?)\*\*:?\s*/g,'<li><strong>$1</strong>: ');
    text=text.replace(/[→]+\s*/g,'<li>');
    if(text.indexOf('<li>')!==-1){text='<ul style="padding-left:18px;margin:6px 0;line-height:1.85">'+text+'</ul>';text=text.replace(/<li>([\s\S]*?)(?=<li>|<\/ul>)/g,'<li>$1</li>');}
    text=text.replace(/\*\*(.*?)\*\*/g,'<strong style="color:var(--text1)">$1</strong>');
    text=text.replace(/\n\n/g,'</p><p style="margin:10px 0 0">').replace(/\n/g,'<br>');
    return'<p style="margin:0;line-height:1.75">'+text+'</p>';
}

// ── Parse structured steps (shared by roadmap and actions) ──────────────
function parseSteps(text){
    var lines=text.split('\n').map(function(l){return l.trim();}).filter(Boolean);
    var steps=[],cur=null;
    lines.forEach(function(line){
        var m=line.match(/^(PHASE|ACTION)\s*(\d+)[:\s|]+(.+)/i);
        if(m){
            if(cur)steps.push(cur);
            cur={num:parseInt(m[2]),label:m[1].toUpperCase(),title:'',focus:'',service:'',outcome:''};
            var parts=m[3].split('|').map(function(p){return p.trim();});
            cur.title=parts[0]||'';
            parts.slice(1).forEach(function(p){
                if(/^(add|service):/i.test(p))cur.service=p.replace(/^(Add|Service):\s*/i,'');
                else if(/^(outcome|impact|expected):/i.test(p))cur.outcome=p.replace(/^(Outcome|Impact|Expected):\s*/i,'');
                else if(!cur.focus)cur.focus=p;
            });
        } else if(cur&&line){
            // Continuation line — append to focus or outcome
            if(!cur.focus)cur.focus=line;
            else cur.focus+=' '+line;
        }
    });
    if(cur)steps.push(cur);
    return steps;
}

function getSvcColor(service){
    var map={'Google Ads':'#4285F4','SEO':'#56D364','':'#FF6699','Brand':'#E3B341','Website':'#6ACAFD'};
    var col='#8781BA';
    Object.keys(map).forEach(function(k){if(service&&service.indexOf(k)!==-1)col=map[k];});
    return col;
}

// ── fmtRoadmap — visual timeline for 6-month plan ────────────────────────
function fmtRoadmap(text){
    if(!text)return fmtAI(text);
    var steps=parseSteps(text);
    if(!steps.length)return fmtAI(text);
    // Read CSS variables for theme-awareness
    var cs=getComputedStyle(document.documentElement);
    var cardBg  = cs.getPropertyValue('--dark2').trim()||'#fff';
    var cardBd  = cs.getPropertyValue('--border').trim()||'#e2e6ed';
    var t1      = cs.getPropertyValue('--text1').trim()||'#0F1923';
    var t2      = cs.getPropertyValue('--text2').trim()||'#4A5568';
    var phLabels=['Month 1–2','Month 3–4','Month 5–6'];
    var phColors=['#4285F4','#8781BA','#6ACAFD'];
    var succCol = cs.getPropertyValue('--success').trim()||'#1B9E52';
    var html='<div style="display:flex;flex-direction:column;gap:0;padding:4px 0">';
    steps.forEach(function(s,i){
        var col=phColors[i%phColors.length];
        var sCol=getSvcColor(s.service);
        var label=phLabels[i]||('Phase '+(i+1));
        var isLast=i===steps.length-1;
        html+='<div style="display:flex;gap:0;align-items:stretch">';
        // Timeline column
        html+='<div style="display:flex;flex-direction:column;align-items:center;width:40px;flex-shrink:0">';
        html+='<div style="width:32px;height:32px;border-radius:50%;background:'+col+';display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:white;flex-shrink:0;z-index:1">'+(i+1)+'</div>';
        if(!isLast)html+='<div style="width:2px;flex:1;background:linear-gradient(180deg,'+col+','+phColors[(i+1)%phColors.length]+');margin:4px 0;min-height:20px;opacity:0.5"></div>';
        html+='</div>';
        // Content card — uses resolved CSS variables
        html+='<div style="flex:1;min-width:0;margin-left:12px;padding-bottom:'+(isLast?'4px':'20px')+'">';
        html+='<div style="background:'+cardBg+';border:1px solid '+cardBd+';border-radius:12px;padding:14px 16px;position:relative;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,0.06)">';
        html+='<div style="position:absolute;top:0;left:0;right:0;height:3px;background:'+col+';border-radius:12px 12px 0 0"></div>';
        html+='<div style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.8px;color:'+col+';margin-bottom:5px">'+label+'</div>';
        html+='<div style="font-size:13px;font-weight:700;color:'+t1+';margin-bottom:6px;line-height:1.4">'+s.title.replace(/</g,'&lt;').replace(/\|.*/,'').trim()+'</div>';
        if(s.focus){
            html+='<div style="font-size:12px;color:'+t2+';line-height:1.65;margin-bottom:8px">'+s.focus.replace(/</g,'&lt;')+'</div>';
        }
        var tags=[];
        if(s.service)tags.push('<span style="display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:600;background:'+sCol+'22;color:'+sCol+';padding:3px 8px;border-radius:6px;border:1px solid '+sCol+'44">&#128279; '+s.service.replace(/</g,'&lt;')+'</span>');
        if(s.outcome)tags.push('<span style="display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:600;color:'+succCol+';background:rgba(27,158,82,0.08);padding:3px 8px;border-radius:6px;border:1px solid rgba(27,158,82,0.2)">&#10024; '+s.outcome.replace(/</g,'&lt;')+'</span>');
        if(tags.length)html+='<div style="display:flex;gap:6px;flex-wrap:wrap">'+tags.join('')+'</div>';
        html+='</div></div></div>';
    });
    return html+'</div>';
}

// ── fmtActions — weekly cards for 30-day plan ─────────────────────────────
function fmtActions(text){
    if(!text)return fmtAI(text);
    var steps=parseSteps(text);
    if(!steps.length)return fmtAI(text);
    var weekLabels=['Week 1','Week 2','Week 3','Week 4'];
    var weekColors=['#FF6699','#E3B341','#6ACAFD','#56D364'];
    var html='<div style="display:flex;flex-direction:column;gap:10px;padding:4px 0">';
    var cs2=getComputedStyle(document.documentElement);
    var cb2=cs2.getPropertyValue('--dark2').trim()||'#fff';
    var cd2=cs2.getPropertyValue('--border').trim()||'#e2e6ed';
    var t1b=cs2.getPropertyValue('--text1').trim()||'#0F1923';
    var t2b=cs2.getPropertyValue('--text2').trim()||'#4A5568';
    var sc2=cs2.getPropertyValue('--success').trim()||'#1B9E52';
    steps.forEach(function(s,i){
        var col=weekColors[i%weekColors.length];
        var sCol=getSvcColor(s.service);
        var wLabel=weekLabels[i]||('Week '+(i+1));
        html+='<div style="background:'+cb2+';border:1px solid '+cd2+';border-radius:12px;padding:14px 16px;position:relative;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,0.06)">';
        html+='<div style="position:absolute;left:0;top:0;bottom:0;width:3px;background:'+col+';border-radius:12px 0 0 12px"></div>';
        html+='<div style="padding-left:8px">';
        html+='<div style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.8px;color:'+col+';margin-bottom:5px">'+wLabel+'</div>';
        html+='<div style="font-size:13px;font-weight:700;color:'+t1b+';margin-bottom:6px;line-height:1.4">'+s.title.replace(/</g,'&lt;')+'</div>';
        if(s.focus){
            html+='<div style="font-size:12px;color:'+t2b+';line-height:1.65;margin-bottom:8px">'+s.focus.replace(/</g,'&lt;')+'</div>';
        }
        var tags=[];
        if(s.service)tags.push('<span style="display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:600;background:'+sCol+'22;color:'+sCol+';padding:3px 8px;border-radius:6px;border:1px solid '+sCol+'44">&#128279; '+s.service.replace(/</g,'&lt;')+'</span>');
        if(s.outcome)tags.push('<span style="display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:600;color:'+sc2+';background:rgba(27,158,82,0.08);padding:3px 8px;border-radius:6px;border:1px solid rgba(27,158,82,0.2)">&#10024; '+s.outcome.replace(/</g,'&lt;')+'</span>');
        if(tags.length)html+='<div style="display:flex;gap:6px;flex-wrap:wrap">'+tags.join('')+'</div>';
        html+='</div></div>';
    });
    return html+'</div>';
}

// ── fmtSteps — kept for backward compat (other service tabs) ─────────────
function fmtSteps(text){ return fmtRoadmap(text); }

// ── AI Queue ─────────────────────────────────────────────────────────────
var Q=[],running=false;
function enqueue(el){
    var prompt=el.getAttribute('data-prompt');
    if(!prompt||el.getAttribute('data-loaded')==='1')return;
    el.setAttribute('data-loaded','1');
    var isSteps=el.classList.contains('six-steps-body');
    Q.push({el:el,prompt:prompt,isSteps:isSteps});
    if(!running)drain();
}
function drain(){
    if(!Q.length){running=false;return;}
    running=true;var item=Q.shift();
    var loader='<div class="six-ai-loading"><span class="six-ai-spinner"></span> <span style="font-size:12px;color:var(--text3)">Generating…</span></div>';
    item.el.innerHTML=loader;
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({action:'six_ai_insight',nonce:NONCE,prompt:item.prompt})})
    .then(function(r){return r.json();})
    .then(function(d){
        if(d&&d.success&&d.data&&d.data.text){
            item.el.setAttribute('data-full-text',d.data.text);
            var cacheKey=item.el.getAttribute('data-cache');
            var rendered;
            if(cacheKey==='action')rendered=fmtActions(d.data.text);
            else if(item.isSteps||cacheKey==='roadmap')rendered=fmtRoadmap(d.data.text);
            else rendered=fmtAI(d.data.text);
            item.el.innerHTML=rendered;
            // show action buttons
            var actId=item.el.id?item.el.id.replace('-body','-action'):null;
            if(actId){var a=document.getElementById(actId);if(a)a.style.display='block';}
        } else {
            item.el.innerHTML='<div style="color:var(--text3);font-size:12px;padding:4px 0">\u26a0 '+(d&&typeof d.data==='string'?d.data:'Could not generate.')+'</div>';
            item.el.setAttribute('data-loaded','0');
        }
    })
    .catch(function(){item.el.innerHTML=loader;item.el.setAttribute('data-loaded','0');})
    .finally(function(){setTimeout(drain,800);});
}

// ── Generate All Insights button ─────────────────────────────────────────
// (Generate All Insights removed — insights load per-card via See Insight)

// ── Render cached AI content on page load ────────────────────────────────
document.querySelectorAll('.six-ai-cached-content').forEach(function(el){
    var text=el.getAttribute('data-text');
    var parent=el.parentElement;
    if(text&&parent){
        var cacheKey=parent.getAttribute('data-cache');
        var rendered;
        if(cacheKey==='action')rendered=fmtActions(text);
        else if(parent.classList.contains('six-steps-body')||cacheKey==='roadmap')rendered=fmtRoadmap(text);
        else rendered=fmtAI(text);
        parent.innerHTML=rendered;
        // Show action button
        var actId=parent.id?parent.id.replace('-body','-action'):null;
        if(actId){var a=document.getElementById(actId);if(a)a.style.display='block';}
    }
});

// ── Growth generate button ───────────────────────────────────────────────
var growthBtn=document.getElementById('six-gen-growth-btn');
if(growthBtn){
    growthBtn.addEventListener('click',function(){
        var btn=this;btn.textContent='\u23f3 Generating\u2026';btn.disabled=true;
        var els=['roadmap-body','action-plan-body'];
        els.forEach(function(id){var el=document.getElementById(id);if(el){el.setAttribute('data-loaded','0');enqueue(el);}});
        // After generation, save to server cache
        var interval=setInterval(function(){
            var allDone=els.every(function(id){var el=document.getElementById(id);return el&&el.getAttribute('data-loaded')==='1';});
            if(allDone){
                clearInterval(interval);
                btn.textContent='\u2728 Refresh';btn.disabled=false;
                // Cache the text
                var roadmapEl=document.getElementById('roadmap-body');
                var actionEl =document.getElementById('action-plan-body');
                var roadmapText=roadmapEl?roadmapEl.getAttribute('data-full-text')||roadmapEl.innerText.trim():'';
                var actionText =actionEl ?actionEl.getAttribute('data-full-text') ||actionEl.innerText.trim() :'';
                fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
                    body:new URLSearchParams({action:'six_cache_overview_ai',nonce:NONCE,roadmap:roadmapText,action_plan:actionText})})
                .catch(function(){});
                // Show cached badge
                var badge=document.querySelector('[style*="Up to date"]');
                if(!badge){var d=document.createElement('span');d.style.cssText='font-size:11px;color:var(--success);background:rgba(86,211,100,0.1);padding:4px 10px;border-radius:20px';d.textContent='\u2713 Up to date';btn.parentNode.insertBefore(d,btn);}
            }
        },600);
        setTimeout(function(){clearInterval(interval);if(btn.disabled){btn.textContent='\u2728 Refresh';btn.disabled=false;}},15000);
    });
}

// ── Auto-load service AI on service tabs ─────────────────────────────────
var tab=new URLSearchParams(window.location.search).get('tab')||'';
if(tab.indexOf('svc_')===0){
    document.querySelectorAll('.six-ai-body[data-prompt],[class*="six-ai-body"]').forEach(function(el){
        if(el.getAttribute('data-prompt'))enqueue(el);
    });
    // Also load upsell body
    var slug=tab.replace('svc_','');
    var upsellEl=document.getElementById('svc-upsell-body-'+slug);
    if(upsellEl&&upsellEl.getAttribute('data-prompt'))enqueue(upsellEl);
}

// ── Opportunity: preview insight ─────────────────────────────────────────
function attachPreviewListeners(){
    document.querySelectorAll('.six-preview-opp').forEach(function(btn){
        if(btn._prev)return;btn._prev=true;
        btn.addEventListener('click',function(){
            var cardId=this.dataset.card,content=document.getElementById('opp-content-'+cardId);
            if(!content)return;
            content.setAttribute('data-loaded','0');
            enqueue(content);
            var self=this;self.textContent='Loading\u2026';self.disabled=true;
            var check=setInterval(function(){
                if(content.getAttribute('data-loaded')==='1'){
                    clearInterval(check);
                    var actions=document.getElementById('opp-actions-'+cardId);
                    if(actions){
                        var type=content.getAttribute('data-type');
                        var titleEl=content.closest('.six-card').querySelector('[style*="font-weight:700"]');
                        var title=titleEl?titleEl.textContent.trim():type;
                        actions.innerHTML='<button class="six-btn six-btn-primary six-btn-sm six-request-opp" data-type="'+type+'" data-title="'+title.replace(/"/g,'')+'" data-card="'+cardId+'" style="font-size:12px">+ Add to Action Plan</button>';
                        attachRequestListeners();
                    }
                }
            },400);
        });
    });
}

// ── Opportunity: request ─────────────────────────────────────────────────
function attachRequestListeners(){
    document.querySelectorAll('.six-request-opp').forEach(function(btn){
        if(btn._opp)return;btn._opp=true;
        btn.addEventListener('click',function(){
            var type=this.dataset.type,title=this.dataset.title,card=this.dataset.card;
            var cEl=document.getElementById('opp-content-'+card)||document.getElementById(card+'-body');
            var desc=cEl?(cEl.getAttribute('data-full')||cEl.innerText.trim()):title;
            this.textContent='Sending\u2026';this.disabled=true;var self=this;
            fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
                body:new URLSearchParams({action:'six_request_opportunity',nonce:NONCE,type:type,title:title,description:desc})})
            .then(function(r){return r.json();})
            .then(function(d){
                if(d&&d.success){
                    var actions=document.getElementById('opp-actions-'+card);
                    if(actions)actions.innerHTML='<div style="display:flex;align-items:center;justify-content:space-between"><span style="font-size:12px;color:var(--warning)">\u23f3 Advisor reviewing</span>'+(d.data&&d.data.rec_id?'<button class="six-btn six-btn-ghost six-btn-sm six-dismiss-opp" data-rec-id="'+d.data.rec_id+'" data-card="'+card+'" style="font-size:11px;color:var(--text3)">Remove</button>':'')+'</div>';
                    attachDismissListeners();
                } else {
                    self.textContent='+ Add to Action Plan';self.disabled=false;
                    alert(d&&d.data?d.data:'Error — please try again.');
                }
            })
            .catch(function(){self.textContent='+ Add to Action Plan';self.disabled=false;});
        });
    });
}

// ── Opportunity: dismiss ─────────────────────────────────────────────────
function attachDismissListeners(){
    document.querySelectorAll('.six-dismiss-opp').forEach(function(btn){
        if(btn._opp)return;btn._opp=true;
        btn.addEventListener('click',function(){
            var recId=this.dataset.recId,card=this.dataset.card;
            this.textContent='…';this.disabled=true;
            fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
                body:new URLSearchParams({action:'six_dismiss_recommendation',nonce:NONCE,rec_id:recId})})
            .then(function(r){return r.json();})
            .then(function(){
                var actions=document.getElementById('opp-actions-'+card);
                if(actions)actions.innerHTML='<span style="font-size:11px;color:var(--text3)">Dismissed</span>';
                var badge=document.querySelector('#opp-card-'+card+' .six-opp-badge');if(badge)badge.remove();
            });
        });
    });
}

attachPreviewListeners();
attachRequestListeners();
attachDismissListeners();

// ── Competitor Analysis ──────────────────────────────────────────────────
// Legacy AI-cards handler disabled — the competitor tab now uses the persisted
// DataForSEO table with its own inline script (six_competitor_analysis). Lookup
// points at a dead id so this old block never binds (avoids a double click-bind).
var compBtn=document.getElementById('six-run-competitor-analysis-legacy-off');
if(compBtn){
    compBtn.addEventListener('click',function(){
        var ctxEl=document.getElementById('comp-ctx');
        if(!ctxEl){alert('Please complete your profile first.');return;}
        var ctx=ctxEl.dataset.value||'';
        document.getElementById('competitor-results').style.display='block';
        compBtn.textContent='\u23f3 Analyzing\u2026';compBtn.disabled=true;
        var panels=[
            {id:'ai-comp-landscape-body',prompt:'You are a 6ix Developers competitive analyst. '+ctx+' In 4 bullet points, identify 4 competitors or competitor types. For each: what they do better AND which 6ix service closes that gap. Use \u2192 bullets. Max 100 words. Be specific to the industry.'},
            {id:'ai-comp-gaps-body',prompt:'You are a 6ix Developers market analyst. '+ctx+' Identify 3 specific keyword or traffic gaps where competitors are winning. For each: name it, quantify the loss, name the 6ix service that fixes it. Use \u2192 bolded gap name. Max 90 words.'},
            {id:'ai-comp-keywords-body',prompt:'You are a 6ix Developers SEO strategist. '+ctx+' List 8 specific commercial-intent keywords competitors rank for that this business is missing. Format: \u2192 [keyword] \u2014 why this drives revenue. End: Our SEO service targets these directly. Max 90 words.'},
            {id:'ai-comp-positioning-body',prompt:'You are a 6ix Developers brand strategist. '+ctx+' Give: 1 sharp positioning statement to beat these competitors, 2 unique differentiators they lack, 1 messaging angle to use immediately. Tie each to a 6ix service. Use \u2192 bullets. Max 90 words.'},
            {id:'ai-comp-winplan-body',prompt:'You are a 6ix Developers growth strategist. '+ctx+' Give 4 urgent actions to overtake competitors this quarter. Each: name the tactic, which 6ix service enables it, measurable 90-day outcome. Use \u2192 bolded action. Max 110 words.'}];
        var remaining=panels.length;
        function done(){remaining--;if(remaining<=0){compBtn.textContent='\uD83C\uDFAF Run Analysis';compBtn.disabled=false;}}
        panels.forEach(function(p,i){
            setTimeout(function(){
                var el=document.getElementById(p.id);if(!el){done();return;}
                el.innerHTML='<div class="six-ai-loading"><span class="six-ai-spinner"></span> Generating\u2026</div>';
                fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
                    body:new URLSearchParams({action:'six_ai_insight',nonce:NONCE,prompt:p.prompt})})
                .then(function(r){return r.json();})
                .then(function(d){el.innerHTML=(d&&d.success&&d.data&&d.data.text)?fmtAI(d.data.text):'<span style="color:var(--text3);font-size:12px">Could not generate.</span>';done();})
                .catch(function(){el.innerHTML='<span style="color:var(--text3);font-size:12px">Network error.</span>';done();});
            },i*900);
        });
    });
}

})();
</script>

<script>
// Desktop sidebar collapse — default open, remembered per browser.
(function(){
  var cb=document.getElementById('six-sidebar-collapse');
  if(!cb)return;
  if(localStorage.getItem('six_nav_collapsed')==='1') document.body.classList.add('six-nav-collapsed');
  cb.addEventListener('click',function(){
    var c=document.body.classList.toggle('six-nav-collapsed');
    localStorage.setItem('six_nav_collapsed', c?'1':'0');
  });
})();
(function(){
  var btn=document.getElementById('six-menu-toggle');
  var sidebar=document.querySelector('.six-sidebar');
  var overlay=document.getElementById('six-overlay');
  if(!btn||!sidebar)return;
  function openMenu(){
    sidebar.style.display='block';
    sidebar.getBoundingClientRect(); // force reflow so transition fires
    sidebar.classList.add('open');
    if(overlay){ overlay.style.display='block'; overlay.classList.add('open'); }
    document.body.style.overflow='hidden';
  }
  function closeMenu(){
    sidebar.classList.remove('open');
    if(overlay){ overlay.style.display='none'; overlay.classList.remove('open'); }
    document.body.style.overflow='';
  }
  btn.addEventListener('click',function(){sidebar.classList.contains('open')?closeMenu():openMenu();});
  if(overlay)overlay.addEventListener('click',closeMenu);
  sidebar.querySelectorAll('.six-nav-item').forEach(function(a){a.addEventListener('click',function(){if(window.innerWidth<=768)closeMenu();});});
// ── Bottom nav active state ───────────────────────────────────────────────
function setBnavActive(el) {
  document.querySelectorAll('.six-bnav-item').forEach(function(b){
    b.classList.remove('active');
  });
  el.classList.add('active');
}
// Sync bottom nav with sidebar on page load
(function(){
  var currentTab = new URLSearchParams(window.location.search).get('tab') || 'overview';
  document.querySelectorAll('.six-bnav-item').forEach(function(b){
    var href = b.getAttribute('href') || '';
    if(href.includes('tab='+currentTab)) b.classList.add('active');
  });
})();
})();
</script>

<script>
/* ──────────────────────────────────────────────────────────────────────────
 * Target graphs
 *
 * One per metric: the readings we have, drawn as a line heading towards the
 * target, which sits as a glowing circle near the top of the plot.
 *
 * The y positions are computed server-side (Six_Dash_Metrics::target_series)
 * as fractions of the plot height, already pointing the way the metric
 * improves — so an average position falling from 18 to 11 climbs the chart.
 * This file only draws what it is given. It never interpolates: where the
 * series is `sparse` the connector to the target is dashed and the footer
 * says there are two readings, because a smooth curve through days nobody
 * measured is a measurement we invented.
 *
 * Both themes come from the same markup. Grid and label colours are read off
 * the live theme at draw time and redrawn when it changes; the line and the
 * target take the service's own accent, which is legible on either
 * background.
 * ────────────────────────────────────────────────────────────────────────── */
(function(){
  var NS = 'http://www.w3.org/2000/svg';
  var PAD_L = 8, PAD_R = 10, PAD_T = 12, PAD_B = 20;

  function dark(){
    var r = document.getElementById('six-portal-root') || document.documentElement;
    var a = r.getAttribute('data-theme');
    if (a === 'dark')  return true;
    if (a === 'light') return false;
    try { return (localStorage.getItem('six_theme') || 'light') === 'dark'; }
    catch (e) { return false; }
  }

  function el(name, attrs){
    var n = document.createElementNS(NS, name);
    for (var k in attrs) if (attrs[k] !== null && attrs[k] !== undefined) n.setAttribute(k, attrs[k]);
    return n;
  }

  function draw(box){
    var data;
    try { data = JSON.parse(box.getAttribute('data-graph') || '{}'); }
    catch (e) { return; }
    if (!data.points || !data.points.length) return;

    var accent = box.getAttribute('data-colour') || '#FF6699';
    var isDark = dark();
    var gridC  = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(15,20,40,0.08)';
    var textC  = isDark ? 'rgba(255,255,255,0.40)' : 'rgba(15,20,40,0.45)';

    box.textContent = '';
    // The box's own pixel size, so nothing is scaled and the text is drawn at
    // the size it is set in. preserveAspectRatio="none" on a fixed viewBox
    // stretched every label sideways.
    var W = Math.max(180, Math.round(box.clientWidth || 300));
    var H = Math.max(80,  Math.round(box.clientHeight || 112));
    var svg = el('svg', {viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, role: 'img'});
    svg.setAttribute('aria-label',
      data.label + ': ' + data.current + (data.target !== null ? ' of a target of ' + data.target : ''));

    var plotW = W - PAD_L - PAD_R, plotH = H - PAD_T - PAD_B;
    // y is a fraction of plot height where 1 is the top, so it is flipped
    // here and nowhere else.
    function Y(frac){ return PAD_T + plotH * (1 - frac); }

    // Where the measured line is allowed to run. It stops short of the right
    // edge to leave room for the target, and short of it again so the line
    // never reads as having nowhere left to go — the brief's "not more than
    // 80% of the graph". With no target there is nothing to leave room for,
    // so it runs most of the width.
    var hasTarget = data.target_y !== null && data.target_y !== undefined;
    var lineEnd   = PAD_L + plotW * (hasTarget ? 0.62 : 0.88);
    var targetX   = PAD_L + plotW * 0.88;
    function X(i, n){
      if (n <= 1) return PAD_L + (lineEnd - PAD_L) * 0.5;
      return PAD_L + (lineEnd - PAD_L) * (i / (n - 1));
    }

    var defs = el('defs');
    var uid  = 'tg' + Math.random().toString(36).slice(2, 8);
    var grad = el('linearGradient', {id: uid + 'f', x1: '0', y1: '0', x2: '0', y2: '1'});
    grad.appendChild(el('stop', {offset: '0%',   'stop-color': accent, 'stop-opacity': isDark ? '0.30' : '0.22'}));
    grad.appendChild(el('stop', {offset: '100%', 'stop-color': accent, 'stop-opacity': '0'}));
    defs.appendChild(grad);
    var glow = el('radialGradient', {id: uid + 'g'});
    glow.appendChild(el('stop', {offset: '0%',   'stop-color': accent, 'stop-opacity': '0.55'}));
    glow.appendChild(el('stop', {offset: '55%',  'stop-color': accent, 'stop-opacity': '0.18'}));
    glow.appendChild(el('stop', {offset: '100%', 'stop-color': accent, 'stop-opacity': '0'}));
    defs.appendChild(glow);
    svg.appendChild(defs);

    // Baseline only. A full grid in a 112px box is noise.
    svg.appendChild(el('line', {x1: PAD_L, y1: Y(0), x2: W - PAD_R, y2: Y(0),
                                stroke: gridC, 'stroke-width': 1}));

    var pts = data.points, n = pts.length;
    var xs  = pts.map(function(_, i){ return X(i, n); });
    var ys  = pts.map(function(p){ return Y(p.y); });

    if (n > 1) {
      var area = 'M' + xs[0] + ',' + Y(0);
      for (var i = 0; i < n; i++) area += ' L' + xs[i] + ',' + ys[i];
      area += ' L' + xs[n - 1] + ',' + Y(0) + ' Z';
      svg.appendChild(el('path', {d: area, fill: 'url(#' + uid + 'f)', stroke: 'none'}));

      var line = 'M' + xs[0] + ',' + ys[0];
      for (var j = 1; j < n; j++) line += ' L' + xs[j] + ',' + ys[j];
      svg.appendChild(el('path', {d: line, fill: 'none', stroke: accent, 'stroke-width': 2.2,
                                  'stroke-linecap': 'round', 'stroke-linejoin': 'round'}));
    }

    // The target, and the run towards it.
    if (hasTarget) {
      var tx = targetX, ty = Y(data.target_y);
      var lastX = xs[n - 1], lastY = ys[n - 1];
      // Green once it is reached, whatever the service's accent is. "We got
      // there" is the one thing on this card that should not need the
      // reader to know which colour means what.
      var tcol = data.met ? '#1a9d5c' : accent;

      // The target as a line across the whole plot, not only a dot at the
      // end. Without it there is nothing for the measured line to be seen
      // hitting, which is what the client asked for: a dot off to the right
      // shows where the target sits, and a line across shows whether the
      // readings have got there.
      svg.appendChild(el('line', {
        x1: PAD_L, y1: ty, x2: W - PAD_R, y2: ty,
        stroke: tcol, 'stroke-width': 1, 'stroke-opacity': data.met ? '0.55' : '0.3',
        'stroke-dasharray': '4 4'}));

      // Solid once the target is met: the run from the last reading to the
      // marker is no longer a projection, it is ground already covered.
      svg.appendChild(el('path', {
        d: 'M' + lastX + ',' + lastY + ' L' + tx + ',' + ty,
        fill: 'none', stroke: tcol,
        'stroke-width': data.met ? 2.2 : 1.6,
        'stroke-opacity': data.met ? '0.85' : '0.45',
        'stroke-dasharray': data.met ? null : '3 4', 'stroke-linecap': 'round'}));

      svg.appendChild(el('circle', {cx: tx, cy: ty, r: 13, fill: 'url(#' + uid + 'g)'}));
      svg.appendChild(el('circle', {cx: tx, cy: ty, r: 5.5, fill: data.met ? tcol : 'none',
                                    'fill-opacity': data.met ? '0.22' : null,
                                    stroke: tcol, 'stroke-width': 1.6, 'stroke-opacity': '0.65'}));
      svg.appendChild(el('circle', {cx: tx, cy: ty, r: 3, fill: tcol}));

      if (data.met) {
        var badge = el('text', {x: PAD_L + 2, y: ty - 6, fill: tcol,
                                'font-size': '9.5', 'font-weight': '700'});
        badge.textContent = 'Target achieved';
        svg.appendChild(badge);
      }
    }

    // Where it stands now, as a filled dot with a ring that reads on both
    // backgrounds without knowing the card's exact colour.
    if (n) {
      var cx = xs[n - 1], cy = ys[n - 1];
      svg.appendChild(el('circle', {cx: cx, cy: cy, r: 5.5, fill: accent, 'fill-opacity': '0.18'}));
      svg.appendChild(el('circle', {cx: cx, cy: cy, r: 3, fill: accent}));
    }

    // Two labels at most: the first reading and the last. More than that in
    // a box this wide overlaps into illegibility.
    function tick(x, text, anchorPos){
      var tn = el('text', {x: x, y: H - 6, fill: textC, 'font-size': '9',
                           'text-anchor': anchorPos || 'middle'});
      tn.textContent = text;
      return tn;
    }
    if (n > 1) {
      svg.appendChild(tick(xs[0], pts[0].label, 'start'));
      svg.appendChild(tick(xs[n - 1], pts[n - 1].label, 'middle'));
      if (hasTarget) svg.appendChild(tick(targetX, 'Target', 'middle'));
    } else if (n === 1) {
      svg.appendChild(tick(xs[0], pts[0].label, 'middle'));
    }

    /* ── Hover ──────────────────────────────────────────────────────────
       The card could say where the number stands now and where it is going
       and could not say what it was on any day in between, so a client who
       wanted to know what happened in October had to ask. One capture rect
       over the whole plot, the nearest reading by x, and a crosshair plus a
       label. Touch gets it too, because most of these dashboards are read
       on a phone. */
    if (n) {
      var hair = el('line', {y1: PAD_T, y2: Y(0), stroke: textC,
                             'stroke-width': 1, 'stroke-dasharray': '2 3',
                             opacity: '0'});
      var ring = el('circle', {r: 4.5, fill: 'none', stroke: accent,
                               'stroke-width': 2, opacity: '0'});
      svg.appendChild(hair);
      svg.appendChild(ring);

      var tip = document.createElement('div');
      tip.className = 'six-target-tip';
      tip.hidden = true;
      box.appendChild(tip);

      var unit = data.unit || '';
      function show(ev){
        var r  = svg.getBoundingClientRect();
        var cx = ((ev.touches && ev.touches[0]) ? ev.touches[0].clientX : ev.clientX) - r.left;
        // The rect is in CSS pixels and the viewBox is in the same units
        // only while the SVG is at its natural size; it is not when the
        // card is in a narrow column, so scale back explicitly.
        cx = cx * (W / (r.width || W));
        var best = 0, bd = Infinity;
        for (var k = 0; k < n; k++) {
          var d = Math.abs(xs[k] - cx);
          if (d < bd) { bd = d; best = k; }
        }
        hair.setAttribute('x1', xs[best]); hair.setAttribute('x2', xs[best]);
        hair.setAttribute('opacity', '1');
        ring.setAttribute('cx', xs[best]); ring.setAttribute('cy', ys[best]);
        ring.setAttribute('opacity', '1');

        var v = pts[best].value;
        tip.textContent = pts[best].label + ' · '
          + (Math.round(v) === v ? v.toLocaleString() : v.toFixed(1))
          + (unit ? ' ' + unit : '');
        tip.hidden = false;
        // Clamped to the card so a reading near either edge is not cut off.
        var half = tip.offsetWidth / 2;
        var px   = xs[best] * ((r.width || W) / W);
        tip.style.left = Math.max(half, Math.min((r.width || W) - half, px)) + 'px';
        tip.style.top  = Math.max(0, ys[best] * ((r.height || H) / H) - 30) + 'px';
      }
      function hide(){
        hair.setAttribute('opacity', '0');
        ring.setAttribute('opacity', '0');
        tip.hidden = true;
      }
      svg.addEventListener('mousemove', show);
      svg.addEventListener('mouseleave', hide);
      svg.addEventListener('touchstart', show, {passive: true});
      svg.addEventListener('touchmove', show, {passive: true});
      svg.addEventListener('touchend', hide);
    }

    box.appendChild(svg);
  }

  function drawAll(){
    document.querySelectorAll('.six-target-plot[data-graph]').forEach(draw);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', drawAll);
  } else {
    drawAll();
  }

  // The theme toggle swaps an attribute rather than reloading, so the grid
  // and label colours have to be recomputed when it does.
  var root = document.getElementById('six-portal-root') || document.documentElement;
  if (window.MutationObserver) {
    new MutationObserver(drawAll).observe(root, {attributes: true, attributeFilter: ['data-theme']});
  }
  window.addEventListener('resize', function(){
    clearTimeout(window.__sixTgT);
    window.__sixTgT = setTimeout(drawAll, 150);
  });
})();

/* ──────────────────────────────────────────────────────────────────────────
 * Performance / Reporting
 *
 * A service page is two things: the numbers, and the record of what was done
 * to move them. They were stacked, so the second half was below the fold and
 * nobody scrolled to it. Two halves of one control now, with the choice
 * remembered per service so a client who lives in Reporting does not land on
 * Performance every time.
 * ────────────────────────────────────────────────────────────────────────── */
(function(){
  var sw = document.querySelector('.six-svc-switch');
  if (!sw) return;
  var slug = sw.getAttribute('data-slug') || 'svc';
  var panes = {
    performance: document.getElementById('six-pane-performance'),
    reporting:   document.getElementById('six-pane-reporting')
  };
  if (!panes.performance || !panes.reporting) return;

  function show(which, remember){
    Object.keys(panes).forEach(function(k){
      panes[k].hidden = (k !== which);
    });
    sw.querySelectorAll('button').forEach(function(b){
      b.setAttribute('aria-selected', b.getAttribute('data-pane') === which ? 'true' : 'false');
    });
    if (remember) { try { localStorage.setItem('six_svc_pane_' + slug, which); } catch (e) {} }
    // The graphs are drawn into a hidden element as zero-width unless they
    // are redrawn once the pane is actually on screen.
    window.dispatchEvent(new Event('resize'));
  }

  sw.querySelectorAll('button').forEach(function(b){
    b.addEventListener('click', function(){ show(b.getAttribute('data-pane'), true); });
  });

  var saved = 'performance';
  try { saved = localStorage.getItem('six_svc_pane_' + slug) || 'performance'; } catch (e) {}
  show(panes[saved] ? saved : 'performance', false);
})();
</script>

<script>
/* The plan's category tabs. Server-rendered panes rather than a filter over
 * one list, so the month headings stay correct inside each category — a
 * filter would leave "Month 3 of 12" sitting above nothing. */
(function(){
  document.querySelectorAll('.six-plan-tabs').forEach(function(bar){
    var id = bar.getAttribute('data-plan');
    bar.querySelectorAll('.six-plan-tab').forEach(function(btn){
      btn.addEventListener('click', function(){
        var cat = btn.getAttribute('data-cat');
        bar.querySelectorAll('.six-plan-tab').forEach(function(b){
          b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
        });
        document.querySelectorAll('.six-plan-pane[data-plan="' + id + '"]').forEach(function(p){
          p.hidden = p.getAttribute('data-cat') !== cat;
        });
        try { localStorage.setItem('six_plan_cat_' + id, cat); } catch (e) {}
      });
    });
    var want = '';
    try { want = localStorage.getItem('six_plan_cat_' + id) || ''; } catch (e) {}
    if (!want) return;
    var btn = bar.querySelector('.six-plan-tab[data-cat="' + want.replace(/"/g, '\\"') + '"]');
    if (btn) btn.click();
  });
})();
</script>
