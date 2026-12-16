<?php
/**
 * Advisor Dashboard v3
 * Upload to: /wp-content/themes/6ixClaude/portal/templates/advisor-dashboard.php
 */
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! Six_Roles::is_advisor() ) { wp_redirect( home_url( '/portal/' ) ); exit; }

$advisor_id = get_current_user_id();
$advisor    = wp_get_current_user();
$initials   = six_get_initials( $advisor->display_name );
$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';

// ── Handle Calendar OAuth actions BEFORE any HTML output ─────────────────────
if ( $active_tab === 'calendar' ) {
    if ( isset( $_GET['gcal_disconnect'] ) ) {
        delete_user_meta( $advisor_id, 'six_gcal_refresh_token' );
        delete_user_meta( $advisor_id, 'six_gcal_access_token' );
        delete_user_meta( $advisor_id, 'six_gcal_token_expires' );
        delete_user_meta( $advisor_id, 'six_gcal_email' );
        wp_redirect( home_url( '/advisor-portal/?tab=calendar' ) ); exit;
    }
    if ( isset( $_GET['gcal_auth'] ) ) {
        $gcal_client_id = get_option( 'six_google_client_id' );
        if ( $gcal_client_id ) {
            $gcal_state = base64_encode( json_encode( array(
                'advisor_id' => $advisor_id,
                'nonce'      => wp_create_nonce( 'six_gcal_' . $advisor_id )) ) );
            $gcal_auth_url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( array(
                'client_id'     => $gcal_client_id,
                'redirect_uri'  => home_url( '/advisor-portal/gcal/' ),
                'response_type' => 'code',
                'scope'         => 'https://www.googleapis.com/auth/calendar.readonly https://www.googleapis.com/auth/userinfo.email',
                'access_type'   => 'offline',
                'prompt'        => 'consent',
                'state'         => $gcal_state) );
            wp_redirect( $gcal_auth_url ); exit;
        }
    }
}
$nonce      = wp_create_nonce( 'six_nonce' );
$ajax_url   = admin_url( 'admin-ajax.php' );

global $wpdb;

// ── Clients: server-side search + pagination ──────────────────────────────
$client_search   = sanitize_text_field( $_GET['csearch'] ?? '' );
$client_page     = max(1, intval( $_GET['cpage'] ?? 1 ));
$clients_per_page = 15;
$clients_offset  = ($client_page - 1) * $clients_per_page;

$where_search = '';
$search_params = array($advisor_id);
if ($client_search !== '') {
    $like = '%' . $wpdb->esc_like($client_search) . '%';
    $where_search = " AND (u.display_name LIKE %s OR u.user_email LIKE %s OR
                     EXISTS(SELECT 1 FROM {$wpdb->prefix}usermeta um
                            WHERE um.user_id=u.ID AND um.meta_key='billing_phone'
                            AND um.meta_value LIKE %s))";
    $search_params[] = $like;
    $search_params[] = $like;
    $search_params[] = $like;
}
$search_params_count = array_merge($search_params, array($clients_per_page, $clients_offset));

// DISTINCT/GROUP BY throughout: an advisor can now be assigned to the same
// client via more than one row (General + a service-specific role), so a
// plain JOIN would otherwise list that client twice.
$clients_total = intval($wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(DISTINCT u.ID) FROM {$wpdb->prefix}six_assignments a
     INNER JOIN {$wpdb->prefix}users u ON a.client_id=u.ID
     WHERE a.advisor_id=%d{$where_search}",
    ...$search_params
)));

$clients = $wpdb->get_results($wpdb->prepare(
    "SELECT DISTINCT u.ID, u.display_name, u.user_email FROM {$wpdb->prefix}six_assignments a
     INNER JOIN {$wpdb->prefix}users u ON a.client_id=u.ID
     WHERE a.advisor_id=%d{$where_search}
     ORDER BY u.display_name ASC LIMIT %d OFFSET %d",
    ...$search_params_count
));
$clients_total_pages = max(1, ceil($clients_total / $clients_per_page));

// Keep a full list (IDs only) for other queries that need all clients
$all_client_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT DISTINCT a.client_id FROM {$wpdb->prefix}six_assignments a WHERE a.advisor_id=%d",
    $advisor_id
));

// Total budget across every customer assigned to this advisor — the full
// assignment list ($all_client_ids), not the paginated $clients page, so
// this stays correct once an advisor has more than one page of clients.
$total_budget = 0;
if ( ! empty( $all_client_ids ) ) {
    $placeholders = implode( ',', array_fill( 0, count( $all_client_ids ), '%d' ) );
    $total_budget = floatval( $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(SUM(budget),0) FROM {$wpdb->prefix}six_client_services WHERE status='active' AND client_id IN ($placeholders)",
        ...$all_client_ids
    ) ) );
}

$notifs     = class_exists('Six_Notifications') ? Six_Notifications::get_for_user( $advisor_id, 30 ) : array();
$unread_n   = class_exists('Six_Notifications') ? Six_Notifications::get_unread_count( $advisor_id ) : 0;
$unread_msg = class_exists('Six_Messaging')     ? Six_Messaging::get_unread_count( $advisor_id )    : 0;

// DISTINCT: a client can now have more than one assignment row for this
// advisor (General + a service role), which would otherwise list the same
// pending service twice.
$pending_svcs = $wpdb->get_results( $wpdb->prepare(
    "SELECT DISTINCT cs.*, u.display_name AS client_name FROM {$wpdb->prefix}six_client_services cs
     INNER JOIN {$wpdb->prefix}six_assignments a ON cs.client_id=a.client_id AND a.advisor_id=%d
     INNER JOIN {$wpdb->prefix}users u ON cs.client_id=u.ID
     WHERE cs.status='pending' ORDER BY cs.id DESC", $advisor_id
) );

// Budget change requests pending for my clients
$budget_requests = array();
foreach ( $clients as $c ) {
    $c_svcs = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'", $c->ID
    ) );
    foreach ( $c_svcs as $svc ) {
        $req = get_user_meta( $c->ID, 'six_budget_req_' . $svc->id, true );
        if ( $req && ( $req['status'] ?? '' ) === 'pending' ) {
            $budget_requests[] = array_merge( (array) $svc, array(
                'client_id'        => $c->ID,
                'client_name'      => $c->display_name,
                'client_email'     => $c->user_email,
                'requested_budget' => $req['requested_budget'],
                'requested_at'     => $req['requested_at']) );
        }
    }
}
$total_pending = count( $pending_svcs ) + count( $budget_requests );

$view_client_id = isset( $_GET['client'] ) ? intval( $_GET['client'] ) : 0;
$view_client    = $view_client_id ? get_userdata( $view_client_id ) : null;

$mcc_configured = ! empty( get_option('six_gads_refresh_token') ) && ! empty( get_option('six_gads_developer_token') );
?>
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
        <!-- Theme toggle — track hidden on mobile via CSS, shows icon only -->
        <button class="six-theme-toggle" id="six-theme-btn" title="Toggle light/dark">
            <div class="toggle-track"><div class="toggle-thumb"></div></div>
            <span id="six-theme-label">Dark</span>
        </button>
        <!-- Notification bell -->
        <a href="?tab=notifications" class="six-notif-bell" style="text-decoration:none;color:inherit;position:relative;display:flex;align-items:center;padding:5px">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/>
            </svg>
            <?php if($unread_n>0):?><span class="six-badge" style="position:absolute;top:-2px;right:-2px;min-width:16px;height:16px;padding:0 3px;font-size:9px"><?php echo min($unread_n,99);?></span><?php endif;?>
        </a>
        <!-- Avatar — initials only, no name -->
        <div class="six-avatar" title="<?php echo esc_attr($advisor->display_name);?>"><?php echo esc_html($initials);?></div>
    </div>
</div>

<div id="six-overlay" style="display:none;position:fixed;inset:0;background:rgba(15,25,35,0.5);z-index:399;cursor:pointer" onclick="document.querySelector('.six-sidebar').classList.remove('open');this.style.display='none';document.body.style.overflow=''"></div>
<nav class="six-bottom-nav" id="six-bottom-nav">
  <a class="six-bnav-item <?php echo $active_tab==='overview'?'active':''; ?>" href="?tab=overview">
    <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
    <span>Overview</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='clients'?'active':''; ?>" href="?tab=clients">
    <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
    <span>Clients</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='intelligence'?'active':''; ?>" href="?tab=intelligence">
    <svg viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
    <span>Insights</span>
  </a>
  <a class="six-bnav-item <?php echo $active_tab==='calendar'?'active':''; ?>" href="?tab=calendar">
    <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
    <span>Calendar</span>
  </a>
</nav>
<div class="six-layout">
    <nav class="six-sidebar">
        <div class="six-nav-section">
            <div class="six-nav-label">Mission Control</div>
            <a href="?tab=overview"      class="six-nav-item <?php echo $active_tab==='overview'     ?'active':'';?>"><span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg></span> Overview</a>
            <a href="?tab=clients"       class="six-nav-item <?php echo $active_tab==='clients'      ?'active':'';?>"><span class="six-nav-icon">◈</span> Clients</a>
            <a href="?tab=form-submissions" class="six-nav-item <?php echo $active_tab==='form-submissions'?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><path d="M4 4h16v16H4z"/><path d="M4 8h16"/><path d="M8 4v16"/></svg></span> Form Submissions
                <?php $new_submissions_n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}six_form_submissions WHERE lead_status='new'" );
                if ( $new_submissions_n > 0 ) : ?><span class="six-badge"><?php echo $new_submissions_n; ?></span><?php endif; ?>
            </a>
            <a href="?tab=priority-leads" class="six-nav-item <?php echo $active_tab==='priority-leads'?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg></span> Priority Leads
            </a>
            <a href="?tab=notifications" class="six-nav-item <?php echo $active_tab==='notifications'?'active':'';?>">
                <span class="six-nav-icon">◎</span> Alerts
                <?php $alert_total=intval($unread_n)+intval($unread_msg); if($alert_total>0):?><span class="six-badge"><?php echo $alert_total;?></span><?php endif;?>
            </a>
            <a href="?tab=approvals"     class="six-nav-item <?php echo $active_tab==='approvals'   ?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg></span> Approvals
                <?php if($total_pending>0):?><span class="six-badge"><?php echo $total_pending;?></span><?php endif;?>
            </a>
        </div>
        <div class="six-nav-section">
            <div class="six-nav-label">Management</div>
            <a href="?tab=gads"     class="six-nav-item <?php echo $active_tab==='gads'    ?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></span> Google Ads
                <?php if(!$mcc_configured):?><span style="font-size:9px;color:var(--warning);margin-left:auto">Setup</span><?php endif;?>
            </a>
            <a href="?tab=claude" class="six-nav-item <?php echo $active_tab==='claude'?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><path d="M12 2a5 5 0 0 1 5 5v1a4 4 0 0 1 0 8v1a5 5 0 0 1-10 0v-1a4 4 0 0 1 0-8V7a5 5 0 0 1 5-5z"/><path d="M12 8v8"/></svg></span> Connect Claude
            </a>
            <a href="?tab=intelligence" class="six-nav-item <?php echo $active_tab==='intelligence'?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><circle cx="12" cy="12" r="3"/><path d="M12 1v4M12 19v4M4.22 4.22l2.83 2.83M16.95 16.95l2.83 2.83M1 12h4M19 12h4M4.22 19.78l2.83-2.83M16.95 7.05l2.83-2.83"/></svg></span> Drop-off Funnel
                <?php
                $intel_pending = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(DISTINCT r.id) FROM {$wpdb->prefix}six_recommendations r
                     INNER JOIN {$wpdb->prefix}six_assignments a ON r.client_id=a.client_id
                     WHERE a.advisor_id=%d AND r.status='active' AND r.source LIKE 'ai_%%'", $advisor_id));
                if($intel_pending>0):?><span class="six-badge"><?php echo $intel_pending;?></span><?php endif;?>
            </a>
            <a href="?tab=calendar" class="six-nav-item <?php echo $active_tab==='calendar'?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></span> Calendar
                <?php if(!get_user_meta($advisor_id,'six_gcal_refresh_token',true)):?><span style="font-size:9px;color:var(--warning);margin-left:auto">Connect</span><?php endif;?>
            </a>
            <a href="?tab=playbooks" class="six-nav-item <?php echo $active_tab==='playbooks'?'active':'';?>">
                <span class="six-nav-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg></span> AI Playbooks
            </a>
        </div>
        <div class="six-sidebar-bottom">
            <a href="<?php echo esc_url(wp_logout_url(home_url('/get-started/'))); ?>" class="six-nav-item" style="color:var(--text3);margin-bottom:10px"><span class="six-nav-icon">↩</span> Log Out</a>
            <div class="six-advisor-card">
                <div class="six-advisor-avatar" style="background:linear-gradient(135deg,var(--pink),#8781BA)"><?php echo esc_html($initials);?></div>
                <div class="six-advisor-info">
                    <div class="six-advisor-name"><?php echo esc_html($advisor->display_name);?></div>
                    <div class="six-advisor-role">Account Manager</div>
                </div>
                <span class="six-online-dot"></span>
            </div>
        </div>
    </nav>

    <main class="six-main">

    <script>
    /* Shared Markdown → HTML renderer for ALL AI output (chat, insights,
       strategy/audit) so tables render as real tables everywhere instead of
       raw pipe text. Defined before any tab branch so every later script can
       use it. Handles: headings, bold, inline code, bullet/numbered lists,
       and GitHub-style pipe tables. */
    window.sixRenderMd = function(t){
        if(t==null) return '';
        function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
        function inline(s){ return s.replace(/\*\*(.+?)\*\*/g,'<strong>$1</strong>').replace(/`(.+?)`/g,'<code>$1</code>'); }
        function isSep(s){ return /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(s); }
        function cells(s){ return s.trim().replace(/^\|/,'').replace(/\|\s*$/,'').split(/(?<!\\)\|/).map(function(c){ return inline(c.trim().replace(/\\\|/g,'|')); }); }
        var lines = esc(t).split('\n'), out=[], inUl=false, inOl=false;
        function closeLists(){ if(inUl){out.push('</ul>');inUl=false;} if(inOl){out.push('</ol>');inOl=false;} }
        for(var i=0;i<lines.length;i++){
            var l=lines[i];
            // ── Pipe table: header row followed by a |---|---| separator ──
            if(/^\s*\|.*\|/.test(l) && i+1<lines.length && isSep(lines[i+1])){
                closeLists();
                var head=cells(l); i+=2; var rows=[];
                while(i<lines.length && /^\s*\|/.test(lines[i]) && lines[i].indexOf('|',1)>-1){ rows.push(cells(lines[i])); i++; }
                i--;
                var th='<tr>'+head.map(function(c){ return '<th style="text-align:left;padding:7px 11px;border-bottom:2px solid var(--border);font-size:10.5px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:.4px;white-space:nowrap">'+c+'</th>'; }).join('')+'</tr>';
                var tb=rows.map(function(r,ri){ return '<tr style="background:'+(ri%2?'transparent':'rgba(255,255,255,.02)')+'">'+r.map(function(c){ return '<td style="padding:7px 11px;border-bottom:1px solid var(--border);font-size:12.5px;line-height:1.5;vertical-align:top">'+c+'</td>'; }).join('')+'</tr>'; }).join('');
                out.push('<div style="overflow-x:auto;margin:10px 0;border:1px solid var(--border);border-radius:10px"><table style="border-collapse:collapse;width:100%;min-width:320px">'+th+tb+'</table></div>');
                continue;
            }
            l=inline(l);
            if(/^\s*#{1,4}\s+/.test(l)){ closeLists(); out.push('<div style="font-weight:700;color:var(--text1);margin:10px 0 4px">'+l.replace(/^\s*#{1,4}\s+/,'')+'</div>'); continue; }
            if(/^\s*[-*•]\s+/.test(l)){ if(!inUl){closeLists();out.push('<ul style="margin:4px 0 4px 18px;padding:0">');inUl=true;} out.push('<li style="margin:2px 0">'+l.replace(/^\s*[-*•]\s+/,'')+'</li>'); continue; }
            if(/^\s*\d+[.)]\s+/.test(l)){ if(!inOl){closeLists();out.push('<ol style="margin:4px 0 4px 20px;padding:0">');inOl=true;} out.push('<li style="margin:2px 0">'+l.replace(/^\s*\d+[.)]\s+/,'')+'</li>'); continue; }
            closeLists();
            if(l.trim()==='') out.push('<div style="height:6px"></div>'); else out.push('<div>'+l+'</div>');
        }
        closeLists();
        return out.join('');
    };
    </script>

    <?php /* ════════════ OVERVIEW / MISSION CONTROL ════════════ */ if($active_tab==='overview'):
        // Build client data for overview
        $clients_attention = array();
        $total_avg_health  = 0;
        $health_count      = 0;
        /* What this month owes, per client, instead of a health score.
           The health score was one opaque percentage built from logins and
           service count: an advisor could read it and still not know what
           to do before the month ended. This is the plan's own month —
           published tasks due now, and how many are finished. */
        $month_total = 0; $month_done = 0; $month_waiting = 0; $month_behind = 0;
        foreach ($clients as $cl) {
            $h  = class_exists('Six_Health_Score') ? Six_Health_Score::calculate($cl->ID) : 0;
            $mp = class_exists('Six_Tasks')
                ? Six_Tasks::month_progress($cl->ID)
                : array('month'=>0,'total'=>0,'done'=>0,'waiting'=>0,'days_left'=>0,'pct'=>null);
            $sc_raw = $wpdb->get_results($wpdb->prepare(
                "SELECT service_name,status FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'",$cl->ID), ARRAY_A);
            $sc = $sc_raw ?: array();
            $mr = floatval($wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(SUM(budget),0) FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'",$cl->ID)));
            $total_avg_health += $h; $health_count++;
            $month_total += $mp['total']; $month_done += $mp['done']; $month_waiting += $mp['waiting'];
            /* Behind means there is a published plan for this month with
               work still open in it. A client with no plan is not behind;
               they are a client with no plan, which is a different job. */
            if ($mp['total'] > 0 && $mp['done'] < $mp['total']) $month_behind++;
            $clients_attention[] = array('id'=>$cl->ID,'name'=>$cl->display_name,'email'=>$cl->user_email,
                'health'=>$h,'month'=>$mp,'services'=>$sc,'mrr'=>$mr,
                'attention'=>$h<75||($mr==0&&count($sc)>0));
        }
        $avg_health = $health_count ? round($total_avg_health/$health_count) : 0;
        $month_pct  = $month_total > 0 ? (int) round($month_done / $month_total * 100) : null;
        /* Least finished first, and a client with no plan for this month
           sorts last rather than reading as 0% done. */
        usort($clients_attention, function($a,$b){
            $pa = $a['month']['pct']; $pb = $b['month']['pct'];
            if ($pa === null && $pb === null) return $a['health'] <=> $b['health'];
            if ($pa === null) return 1;
            if ($pb === null) return -1;
            return $pa <=> $pb;
        });

        // Today's meetings from Google Calendar
        $today_meetings = array();
        $gcal_token = get_user_meta($advisor_id,'six_gcal_refresh_token',true);
        if ($gcal_token && class_exists('Six_Google_Calendar')) {
            $slots = Six_Google_Calendar::get_today_events($advisor_id);
            $today_meetings = $slots ?: array();
        }

        // Unified scheduled calls + call requests (works even without Google
        // Calendar connected — this is the source of truth).
        $appointments = class_exists('Six_Appointments')
            ? ( Six_Appointments::get_upcoming_for_advisor($advisor_id, 30) ?: array() )
            : array();
        $appts_today   = 0;
        $appts_pending = 0;   // call requests without a confirmed time / gcal event
        foreach ($appointments as $ap) {
            if (!empty($ap->start_datetime) && date('Y-m-d',strtotime($ap->start_datetime))===date('Y-m-d')) $appts_today++;
            if (($ap->status ?? '')==='requested' || empty($ap->meet_link)) $appts_pending++;
        }
        // Meetings-today count: prefer live Google Calendar, fall back to the DB.
        $meetings_today_ct = !empty($today_meetings) ? count($today_meetings) : $appts_today;

        // Upsell opportunities based on health + services
        $upsells = array();
        foreach ($clients_attention as $cl) {
            if (count($cl['services'])>=1 && $cl['health']>=70) {
                $svc_names = array_column($cl['services'],'service_name');
                if (!in_array('seo',$svc_names)) $upsells[]=array('client'=>$cl['name'],'service'=>'SEO','reason'=>'High engagement — strong SEO candidate','color'=>'var(--cyan)');
                if (!in_array('google-business',$svc_names)) $upsells[]=array('client'=>$cl['name'],'service'=>'GMB','reason'=>'Local presence can drive walk-in traffic','color'=>'var(--cyan)');
            }
            if (count($upsells)>=4) break;
        }
        $clients_need_attention = count(array_filter($clients_attention,function($c){ return $c['attention']; }));

        // Intelligence counts for overview stats
        $total_intel_pending = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT r.id) FROM {$wpdb->prefix}six_recommendations r
             INNER JOIN {$wpdb->prefix}six_assignments a ON r.client_id=a.client_id
             WHERE a.advisor_id=%d AND r.status='active' AND r.source LIKE 'ai_%'",
            $advisor_id));
        $total_intel_approved = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT r.id) FROM {$wpdb->prefix}six_recommendations r
             INNER JOIN {$wpdb->prefix}six_assignments a ON r.client_id=a.client_id
             WHERE a.advisor_id=%d AND r.status='approved' AND r.source LIKE 'ai_%'",
            $advisor_id));
        ?>

        <!-- ── Page header ─────────────────────────────────────────── -->
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px;flex-wrap:wrap;gap:12px">
            <div>
                <h1 class="six-page-title" style="margin:0">Mission Control</h1>
                <p class="six-page-sub" style="margin:4px 0 0"><?php echo date('l, F j, Y');?>
                    <?php if($clients_need_attention>0) echo ' — <span style="color:var(--danger);font-weight:600">'.$clients_need_attention.' client'.($clients_need_attention>1?'s':'').' need'.($clients_need_attention>1?'':'s').' attention today</span>';?>
                </p>
            </div>
            <a href="<?php echo admin_url('admin.php?page=six-portal-assign');?>" class="six-btn six-btn-primary" style="font-size:13px">+ Add Client</a>
        </div>

        <!-- ── Today's Priorities (action queue) ───────────────────── -->
        <?php
        $priorities = array();
        $p_ap = intval( $total_pending ?? 0 );
        if ( $p_ap > 0 ) $priorities[] = array('key'=>'approvals','n'=>$p_ap,'t'=>$p_ap.' approval'.($p_ap>1?'s':'').' waiting','d'=>'Budget & service requests need your sign-off','u'=>'?tab=approvals','c'=>'var(--warning)','cta'=>'Review');
        $p_um = intval( $unread_msg ?? 0 );
        if ( $p_um > 0 ) {
            // This used to link to ?tab=clients, which opens the customer
            // list — every client, no messages. Open the conversation
            // instead: straight into it when one person is waiting, and the
            // messages tab when several are, which is as specific as a
            // single button can honestly be.
            $um_from = class_exists('Six_Messaging') && method_exists('Six_Messaging','unread_senders')
                ? Six_Messaging::unread_senders( $advisor_id ) : array();
            $um_url  = count( $um_from ) === 1
                ? '?tab=messages&with=' . intval( $um_from[0]['id'] )
                : '?tab=messages';
            $um_desc = count( $um_from ) === 1
                ? esc_html( $um_from[0]['name'] ) . ' is waiting to hear back from you'
                : ( count( $um_from ) > 1
                    ? count( $um_from ) . ' clients are waiting to hear back from you'
                    : 'Clients are waiting to hear back from you' );
            $priorities[] = array('key'=>'messages','n'=>$p_um,'t'=>$p_um.' unread message'.($p_um>1?'s':''),'d'=>$um_desc,'u'=>$um_url,'c'=>'var(--pink)','cta'=>'Open');
        }
        $p_ai = intval( $total_intel_pending ?? 0 );
        if ( $p_ai > 0 ) $priorities[] = array('key'=>'ai','n'=>$p_ai,'t'=>$p_ai.' AI recommendation'.($p_ai>1?'s':'').' to review','d'=>'Approve or decline growth opportunities for your clients','u'=>'?tab=intelligence','c'=>'#8781BA','cta'=>'Review');
        $p_crit = array_filter( (array)$clients_attention, function($c){ return ($c['health'] ?? 100) < 50; } );
        if ( count($p_crit) > 0 ) { $p_first = reset($p_crit); $priorities[] = array('key'=>'risk','n'=>count($p_crit),'t'=>count($p_crit).' client'.(count($p_crit)>1?'s':'').' at risk','d'=>'Low health scores — reach out before they churn','u'=>'?tab=clients&client='.intval($p_first['id']),'c'=>'var(--danger)','cta'=>'View'); }
        if ( ! empty($today_meetings) ) { $p_next=null; foreach($today_meetings as $m){ if(strtotime($m['start'])>time()){ $p_next=$m; break; } } if($p_next) $priorities[] = array('key'=>'meeting','n'=>strtotime($p_next['start']),'t'=>'Next call at '.date('g:i A',strtotime($p_next['start'])),'d'=>($p_next['title']??'Client meeting'),'u'=>'?tab=calendar','c'=>'var(--cyan)','cta'=>'Prep'); }
        if ( $appts_pending > 0 ) $priorities[] = array('key'=>'calls','n'=>$appts_pending,'t'=>$appts_pending.' call request'.($appts_pending>1?'s':'').' to confirm','d'=>'Clients asked for a call — confirm a time and send the Meet link','u'=>'?tab=calendar','c'=>'#6366f1','cta'=>'Open');
        ?>
        <div class="six-card" style="margin-bottom:24px">
            <div class="six-card-header">
                <span class="six-card-title">Today's Priorities</span>
                <?php if(count($priorities)>0):?><span class="six-badge" style="background:var(--pink)"><?php echo count($priorities);?></span><?php endif;?>
            </div>
            <div class="six-card-body" style="padding:0">
                <div id="six-priorities-empty" style="padding:26px;text-align:center;color:var(--text3);font-size:13px;<?php echo empty($priorities)?'':'display:none';?>">You're all caught up — nothing needs your attention right now.</div>
                <?php foreach($priorities as $pr):?>
                <div class="six-priority-row" data-prio-key="<?php echo esc_attr($pr['key']);?>" data-prio-n="<?php echo intval($pr['n']);?>" style="display:flex;align-items:center;gap:6px;border-bottom:1px solid var(--border)">
                    <a href="<?php echo esc_url($pr['u']);?>" style="flex:1;min-width:0;display:flex;align-items:center;gap:14px;padding:14px 18px;text-decoration:none;transition:background .15s" onmouseover="this.style.background='var(--dark3)'" onmouseout="this.style.background='transparent'">
                        <span style="width:9px;height:9px;border-radius:50%;background:<?php echo $pr['c'];?>;flex-shrink:0"></span>
                        <div style="flex:1;min-width:0">
                            <div style="font-weight:700;font-size:14px;color:var(--text1)"><?php echo esc_html($pr['t']);?></div>
                            <div style="font-size:12px;color:var(--text3);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?php echo esc_html($pr['d']);?></div>
                        </div>
                        <span class="six-btn six-btn-secondary six-btn-sm" style="flex-shrink:0;font-size:12px;pointer-events:none"><?php echo esc_html($pr['cta']);?> →</span>
                    </a>
                    <button type="button" class="six-priority-done" title="Mark done — hide from priorities" aria-label="Mark done" style="flex-shrink:0;background:none;border:none;color:var(--text3);cursor:pointer;font-size:16px;padding:8px 14px;line-height:1">✓</button>
                </div>
                <?php endforeach;?>
            </div>
        </div>
        <script>
        (function(){
            var KEY='six_prio_dismissed_<?php echo intval($advisor_id);?>';
            function load(){ try{return JSON.parse(localStorage.getItem(KEY)||'{}');}catch(e){return {};} }
            function save(o){ try{localStorage.setItem(KEY,JSON.stringify(o));}catch(e){} }
            var dismissed=load(), rows=document.querySelectorAll('.six-priority-row'), shown=0;
            rows.forEach(function(row){
                var k=row.getAttribute('data-prio-key'), n=parseInt(row.getAttribute('data-prio-n'),10)||0;
                // Hide only if snoozed at a count >= the current one; if the situation
                // grew (more items, or a newer meeting), show it again.
                if(dismissed[k]!=null && dismissed[k]>=n){ row.style.display='none'; }
                else { shown++; }
                var btn=row.querySelector('.six-priority-done');
                if(btn) btn.addEventListener('click',function(){
                    var d=load(); d[k]=n; save(d);
                    row.style.display='none';
                    var remaining=0; document.querySelectorAll('.six-priority-row').forEach(function(r){ if(r.style.display!=='none') remaining++; });
                    var empty=document.getElementById('six-priorities-empty'); if(empty&&remaining===0) empty.style.display='';
                });
            });
            var empty=document.getElementById('six-priorities-empty'); if(empty&&shown===0) empty.style.display='';
        })();
        </script>

        <!-- ── Stat cards ──────────────────────────────────────────── -->
        <div style="display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;margin-bottom:24px">
            <div class="six-stat-card pink">
                <div class="six-stat-label">Total Clients</div>
                <div class="six-stat-val"><?php echo count($clients);?></div>
                <?php $new_this_month = count(array_filter($clients_attention,function($c){ $u=get_userdata($c['id']); return $u&&strtotime($u->user_registered)>strtotime('first day of this month'); })); ?>
                <?php if($new_this_month>0):?><div class="six-stat-trend up">↑ <?php echo $new_this_month;?> this month</div><?php endif;?>
            </div>
            <div class="six-stat-card cyan">
                <div class="six-stat-label">Total Budget</div>
                <div class="six-stat-val">$<?php echo number_format($total_budget/1000,1);?>K</div>
                <?php if($total_budget>0):?><div class="six-stat-trend up">↑ Active</div><?php endif;?>
            </div>
            <div class="six-stat-card blue">
                <div class="six-stat-label">Meetings Today</div>
                <div class="six-stat-val"><?php echo intval($meetings_today_ct);?></div>
                <?php if(!empty($today_meetings)):
                    $next=null; foreach($today_meetings as $m){ if(strtotime($m['start'])>time()){$next=$m;break;} }
                    if($next): ?><div class="six-stat-trend" style="color:var(--cyan)">Next: <?php echo date('g:i A',strtotime($next['start']));?></div><?php endif;?>
                <?php elseif($appts_pending>0):?><div class="six-stat-trend" style="color:#6366f1"><a href="?tab=calendar" style="color:#6366f1"><?php echo $appts_pending;?> to confirm →</a></div>
                <?php elseif(!$gcal_token):?><div class="six-stat-trend" style="color:var(--warning)"><a href="?tab=calendar" style="color:var(--warning)">Connect Calendar</a></div><?php endif;?>
            </div>
            <div class="six-stat-card green">
                <div class="six-stat-label">This Month's Tasks</div>
                <?php if($month_total>0): ?>
                <div class="six-stat-val"><span style="color:var(--success)"><?php echo number_format($month_done);?></span><span style="color:var(--text3)">/<?php echo number_format($month_total);?></span></div>
                <?php if($month_behind>0):?>
                <div class="six-stat-trend" style="color:var(--warning)"><?php echo $month_behind;?> client<?php echo $month_behind>1?'s':'';?> with work still open</div>
                <?php else:?><div class="six-stat-trend up">↑ This month is clear</div><?php endif;?>
                <?php else: ?>
                <div class="six-stat-val" style="color:var(--text3)">—</div>
                <div class="six-stat-trend" style="color:var(--text3)">No plan published for this month</div>
                <?php endif; ?>
            </div>
            <div class="six-stat-card" style="border-color:rgba(135,129,186,0.3)">
                <div class="six-stat-label">AI Requests</div>
                <div class="six-stat-val" style="color:#8781BA"><?php echo intval($total_intel_pending);?></div>
                <?php if(intval($total_intel_pending)>0):?>
                <div class="six-stat-trend" style="color:var(--warning)"><a href="?tab=intelligence" style="color:var(--warning)">Review →</a></div>
                <?php else:?><div class="six-stat-trend" style="color:var(--text3)"><?php echo intval($total_intel_approved);?> approved total</div><?php endif;?>
            </div>
        </div>

        <!-- ── Two-column layout (Clients + right panel) ───────────── -->
        <div style="display:grid;grid-template-columns:1fr 340px;gap:20px;align-items:start;min-width:0">

            <!-- Clients Needing Attention -->
            <div class="six-card">
                <div class="six-card-header">
                    <span class="six-card-title">Clients Needing Attention</span>
                    <?php if($clients_need_attention>0):?>
                    <span class="six-badge" style="background:var(--danger);padding:4px 10px;border-radius:100px;font-size:11px"><?php echo $clients_need_attention;?> urgent</span>
                    <?php endif;?>
                </div>
                <div class="six-card-body" style="padding:0">
                <?php if(empty($clients_attention)):?>
                    <div style="padding:40px;text-align:center;color:var(--text3)">No clients assigned. Go to WP Admin → 6ix Portal → Assign Advisors.</div>
                <?php else:?>
                <table class="six-table">
                    <thead><tr><th>Client</th><th>This month's tasks</th><th>Services</th><th>MRR</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php foreach($clients_attention as $cl):
                        $h=$cl['health'];
                        $mp=$cl['month'];
                        $mpct=$mp['pct'];
                        $dot_col=$mpct===null?'var(--text3)':($mpct>=100?'var(--success)':($mpct>=50?'var(--warning)':'var(--danger)'));
                        $svc_ct=count($cl['services']);
                    ?>
                    <tr>
                        <td>
                            <div style="display:flex;align-items:center;gap:10px">
                                <div class="six-client-initials"><?php echo esc_html(six_get_initials($cl['name']));?></div>
                                <div>
                                    <strong><?php echo esc_html($cl['name']);?></strong>
                                    <div style="font-size:11px;color:var(--text3)"><?php
                                        $biz=get_user_meta($cl['id'],'billing_company',true)?:
                                             $wpdb->get_var($wpdb->prepare("SELECT business_name FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d",$cl['id']));
                                        echo esc_html($biz?:'No business name');
                                    ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?php if($mpct===null): ?>
                            <span style="font-size:11px;color:var(--text3)">No plan this month</span>
                            <?php else: ?>
                            <span style="display:inline-flex;align-items:center;gap:6px;font-variant-numeric:tabular-nums">
                                <span style="width:8px;height:8px;border-radius:50%;background:<?php echo $dot_col;?>;display:inline-block"></span>
                                <strong style="color:var(--success)"><?php echo (int)$mp['done'];?></strong><span style="color:var(--text3)">/<?php echo (int)$mp['total'];?></span>
                            </span>
                            <div style="font-size:11px;color:var(--text3);margin-top:2px">
                                Month <?php echo (int)$mp['month'];?><?php
                                if($mp['waiting']) echo ' &middot; <span style="color:var(--warning)">'.(int)$mp['waiting'].' with the client</span>';
                                elseif($mp['done'] < $mp['total'] && $mp['days_left'] !== null) echo ' &middot; '.(int)$mp['days_left'].' days left';
                                ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if($svc_ct===0): ?>
                                <span style="font-size:11px;color:var(--text3)">—</span>
                            <?php elseif($svc_ct===1): ?>
                                <span class="six-tag" style="font-size:11px"><?php
                                    $svc0 = $cl['services'][0];
                                    echo esc_html(is_object($svc0) ? ($svc0->service_name??'') : ($svc0['service_name']??''));
                                ?></span>
                            <?php else: ?>
                                <span class="six-tag" style="font-size:11px"><?php echo $svc_ct;?> Active</span>
                            <?php endif;?>
                        </td>
                        <td><?php echo $cl['mrr']>0?'$'.number_format($cl['mrr'],0):'—';?></td>
                        <td>
                            <?php /* The button follows the column beside it. It used to follow
                                     the health score, so once this column became the month's
                                     tasks a client at 2 of 20 could sit under a quiet "View"
                                     while one at 20 of 20 was flagged for review. */
                            if($mpct!==null && $mpct<50): ?>
                                <a href="?tab=clients&client=<?php echo $cl['id'];?>" class="six-btn six-btn-primary six-btn-sm" style="background:var(--pink)">Review</a>
                            <?php else: ?>
                                <a href="?tab=clients&client=<?php echo $cl['id'];?>" class="six-btn six-btn-ghost six-btn-sm">View</a>
                            <?php endif;?>
                        </td>
                    </tr>
                    <?php endforeach;?>
                    </tbody>
                </table>
                <?php endif;?>
                </div>
            </div>

            <!-- Right panel: Meetings + Upsells -->
            <div style="display:flex;flex-direction:column;gap:16px">

                <!-- Today's Meetings -->
                <div class="six-card">
                    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
                        <span class="six-card-title">Today's Meetings</span>
                        <a href="?tab=calendar" class="six-btn six-btn-ghost six-btn-sm">Calendar →</a>
                    </div>
                    <div class="six-card-body" style="padding:16px 0 0">
                    <?php if(empty($today_meetings) && !$gcal_token): ?>
                        <div style="padding:0 16px 16px;text-align:center">
                            <div style="font-size:28px;margin-bottom:10px"></div>
                            <div style="font-size:12px;color:var(--text3);margin-bottom:12px">Connect Google Calendar to see your meetings here.</div>
                            <a href="?tab=calendar" class="six-btn six-btn-primary" style="font-size:12px;padding:8px 16px">Connect Calendar →</a>
                        </div>
                    <?php elseif(empty($today_meetings)): ?>
                        <div style="padding:0 16px 16px;text-align:center;color:var(--text3);font-size:12px">No meetings scheduled today.</div>
                    <?php else: ?>
                        <?php foreach($today_meetings as $i=>$meeting):
                            $is_next = isset($next) && $meeting['start']===$next['start'];
                            $time_col = $is_next ? 'var(--pink)' : ($i===0?'var(--warning)':'var(--text3)');
                        ?>
                        <div style="display:flex;gap:14px;padding:10px 16px;border-bottom:1px solid rgba(255,255,255,0.04);<?php echo $is_next?'background:rgba(255,102,153,0.04)':'';?>">
                            <div style="font-size:11px;font-weight:700;color:<?php echo $time_col;?>;min-width:52px;padding-top:2px;text-align:right;line-height:1.3">
                                <?php echo date('g:i',$m_start=strtotime($meeting['start']));?><br>
                                <span style="font-weight:400"><?php echo date('A',$m_start);?></span>
                            </div>
                            <div style="flex:1">
                                <div style="font-size:13px;font-weight:600;margin-bottom:2px"><?php echo esc_html($meeting['title']??'Meeting');?></div>
                                <div style="font-size:11px;color:var(--text3)"><?php echo esc_html($meeting['client_name']??'');?>
                                    <?php if(!empty($meeting['duration'])):?> · <?php echo $meeting['duration'];?> min<?php endif;?>
                                </div>
                                <?php if(!empty($meeting['meet_link'])):?>
                                <a href="<?php echo esc_url($meeting['meet_link']);?>" target="_blank" style="font-size:10px;color:var(--cyan);text-decoration:none;margin-top:3px;display:inline-block">Join Meet →</a>
                                <?php endif;?>
                            </div>
                        </div>
                        <?php endforeach;?>
                    <?php endif;?>
                    </div>
                </div>

                <!-- Scheduled Calls & Requests (unified appointments) -->
                <div class="six-card">
                    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
                        <span class="six-card-title">Scheduled Calls &amp; Requests</span>
                        <?php if(!empty($appointments)):?><span class="six-badge" style="background:rgba(99,102,241,.15);color:#6366f1"><?php echo count($appointments);?></span><?php endif;?>
                    </div>
                    <div class="six-card-body" style="padding:16px 0 0">
                    <?php if(empty($appointments)):?>
                        <div style="padding:0 16px 16px;text-align:center;color:var(--text3);font-size:12px">No upcoming calls or requests. When a client books or requests a call, it appears here.</div>
                    <?php else: foreach(array_slice($appointments,0,6) as $ap):
                        $ap_user = get_userdata(intval($ap->client_id));
                        $ap_name = $ap_user ? $ap_user->display_name : 'Client #'.intval($ap->client_id);
                        $is_req  = ($ap->status ?? '')==='requested';
                        if(!empty($ap->start_datetime)){
                            $ap_ts=strtotime($ap->start_datetime);
                            $ap_when=date('D, M j',$ap_ts).' · '.($ap->time_window ?: date('g:i A',$ap_ts));
                        } else {
                            $ap_when=($ap->time_window ?: 'Time TBD');
                        }
                    ?>
                        <div style="display:flex;gap:12px;padding:10px 16px;border-bottom:1px solid rgba(255,255,255,0.04);align-items:flex-start">
                            <div style="flex:1;min-width:0">
                                <div style="font-size:13px;font-weight:600;margin-bottom:2px"><?php echo esc_html($ap_name);?>
                                    <span style="font-size:9.5px;font-weight:700;padding:2px 7px;border-radius:20px;margin-left:6px;<?php echo $is_req?'background:rgba(99,102,241,.15);color:#6366f1':'background:rgba(86,211,100,.14);color:#1a7a2e';?>"><?php echo $is_req?'Requested':'Scheduled';?></span>
                                </div>
                                <div style="font-size:11px;color:var(--text3)"><?php echo esc_html($ap_when);?><?php if(!empty($ap->notes)):?> · <?php echo esc_html(mb_substr($ap->notes,0,50));?><?php endif;?></div>
                                <div style="margin-top:4px;display:flex;gap:12px">
                                    <?php if(!empty($ap->meet_link)):?><a href="<?php echo esc_url($ap->meet_link);?>" target="_blank" style="font-size:10px;color:var(--cyan);text-decoration:none">Join Meet →</a><?php endif;?>
                                    <a href="?tab=clients&client=<?php echo intval($ap->client_id);?>" style="font-size:10px;color:var(--text3);text-decoration:none">Profile →</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; endif;?>
                    </div>
                    <?php if(!empty($appointments)):?>
                    <div style="padding:12px 16px 4px"><a href="?tab=calendar" class="six-btn six-btn-ghost six-btn-sm" style="width:100%;justify-content:center">Open Calendar →</a></div>
                    <?php endif;?>
                </div>

                <!-- Upsell Opportunities -->
                <div class="six-card">
                    <div class="six-card-header" style="border-bottom:1px solid var(--border);padding-bottom:12px">
                        <span class="six-card-title">Upsell Opportunities</span>
                    </div>
                    <div class="six-card-body" style="padding:16px">
                    <?php if(empty($upsells)):?>
                        <div style="font-size:12px;color:var(--text3)">No upsell signals detected yet.</div>
                    <?php else:?>
                        <div style="font-size:11px;color:var(--text3);margin-bottom:12px">Based on campaign performance signals:</div>
                        <?php foreach($upsells as $u):?>
                        <div style="padding:10px 12px;background:var(--dark4);border-radius:10px;margin-bottom:8px">
                            <div style="font-size:12px;font-weight:600;margin-bottom:3px"><?php echo esc_html($u['client']);?> → <?php echo esc_html($u['service']);?></div>
                            <div style="font-size:11px;color:<?php echo $u['color'];?>">↑ <?php echo esc_html($u['reason']);?></div>
                        </div>
                        <?php endforeach;?>
                    <?php endif;?>
                    </div>
                </div>

                <!-- Pending approvals quick widget -->
                <?php if($total_pending>0):?>
                <div class="six-card" style="border-color:rgba(227,179,65,0.3)">
                    <div class="six-card-body" style="padding:14px 16px;display:flex;align-items:center;justify-content:space-between">
                        <div>
                            <div style="font-size:12px;font-weight:700;color:var(--warning)"> <?php echo $total_pending;?> Pending Approval<?php echo $total_pending>1?'s':'';?></div>
                            <div style="font-size:11px;color:var(--text3);margin-top:2px">Service activations &amp; budget changes</div>
                        </div>
                        <a href="?tab=approvals" class="six-btn six-btn-primary six-btn-sm" style="background:var(--warning);color:var(--dark1);white-space:nowrap">Review →</a>
                    </div>
                </div>
                <?php endif;?>
            </div>
        </div><!-- /.two-col -->

    <?php /* ════════════ CLIENTS ════════════ */ elseif($active_tab==='clients'): ?>

    <?php if($view_client && $view_client_id):
        // ── Load ALL client data ──────────────────────────────────────────
        $c_svcs        = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_client_services WHERE client_id=%d ORDER BY status DESC,budget DESC",$view_client_id));
        $c_active_svcs_arr = array_filter((array)$c_svcs, function($s){ return $s->status === 'active'; });
        $c_pending_svcs    = array_filter((array)$c_svcs, function($s){ return $s->status === 'pending'; });
        $c_metrics     = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_metrics WHERE client_id=%d ORDER BY service_slug,label",$view_client_id));
        $c_recs        = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_recommendations WHERE client_id=%d AND status IN('active','approved') ORDER BY created_at DESC",$view_client_id));
        $c_reports     = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_reports WHERE client_id=%d ORDER BY created_at DESC LIMIT 10",$view_client_id));
        $c_checkout    = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d",$view_client_id));

        // ── Fallback: if checkout row is empty, pull from WP user meta ──────────
        // This handles clients who completed onboarding before the guaranteed-save fix
        if ( $c_checkout && empty($c_checkout->first_name) ) {
            $um_first = get_user_meta($view_client_id,'first_name',true);
            $um_last  = get_user_meta($view_client_id,'last_name',true);
            $um_phone = get_user_meta($view_client_id,'billing_phone',true);
            if ($um_first || $um_last) {
                // Backfill into checkout row so future loads are faster
                $wpdb->update(
                    $wpdb->prefix.'six_checkout_progress',
                    array_filter(array(
                        'first_name' => $um_first,
                        'last_name'  => $um_last,
                        'phone'      => $um_phone,
                    )),
                    array('user_id'=>$view_client_id)
                );
                $c_checkout->first_name = $um_first;
                $c_checkout->last_name  = $um_last;
                $c_checkout->phone      = $um_phone;
            }
        }

        $c_biz         = ($c_checkout->business_name ?? '') ?: ($view_client->display_name ?? '');
        $c_industry    = $c_checkout->industry ?? '';
        $c_goal        = $c_checkout->goal ?? '';
        $c_challenge   = $c_checkout->challenge ?? '';
        $c_website     = $c_checkout->website ?? '';
        $c_location    = $c_checkout->location ?? '';
        $c_employees   = $c_checkout->employees ?? '';
        $c_revenue     = $c_checkout->monthly_revenue ?? '';
        $c_mktg_budget = $c_checkout->mktg_budget ?? '';
        $c_competitors = array_filter(array_map('trim', explode(',', $c_checkout->competitors ?? '')));
        $c_comp_str    = implode(', ', $c_competitors);
        // v5 questionnaire fields
        $c_address     = $c_checkout->business_address ?? '';
        $c_years       = $c_checkout->years_in_business ?? '';
        $c_platforms   = $c_checkout->platforms ?? '';
        $c_notes       = $c_checkout->onboarding_notes ?? '';
        $c_crm         = $c_checkout->crm_tools ?? '';
        $c_awards      = $c_checkout->reviews_awards ?? '';
        // Google Ads questionnaire
        $c_ads_loc     = $c_checkout->ads_locations ?? '';
        $c_ads_prod    = $c_checkout->ads_products ?? '';
        $c_ads_kw      = $c_checkout->ads_keywords ?? '';
        $c_ads_usp     = $c_checkout->ads_usp ?? '';
        $c_ads_promo   = $c_checkout->ads_promo ?? '';
        $c_ads_fin     = $c_checkout->ads_financing ?? '';
        $c_ads_bud     = intval($c_checkout->ads_budget ?? 0);
        // Existing-Google-Ads audit branch
        $c_gads_running= $c_checkout->gads_running ?? '';
        $c_gads_audit  = array();
        if ( ! empty($c_checkout->gads_audit_json) ) {
            $decoded = json_decode($c_checkout->gads_audit_json, true);
            if ( is_array($decoded) ) $c_gads_audit = $decoded;
        }
        $c_gads_link   = $c_checkout->gads_link_status ?? get_user_meta($view_client_id,'six_gads_link_status',true);
        $c_gads_cid    = $c_checkout->gads_customer_id ?? get_user_meta($view_client_id,'six_gads_customer_id',true);
        // SEO questionnaire
        $c_seo_pages   = $c_checkout->seo_pages ?? '';
        $c_seo_loc     = $c_checkout->seo_locations ?? '';
        $c_seo_kw      = $c_checkout->seo_keywords ?? '';
        $c_seo_usp     = $c_checkout->seo_usp ?? '';
        $c_seo_gsc     = $c_checkout->seo_gsc ?? '';
        $c_seo_blog    = $c_checkout->seo_blog ?? '';
        $c_seo_comp    = $c_checkout->seo_competitors ?? '';
        $c_seo_crm     = $c_checkout->seo_crm_tools ?? '';
        $c_seo_reviews = $c_checkout->seo_reviews ?? '';
        $c_seo_extra   = $c_checkout->seo_extra_info ?? '';
        $c_seo_bud     = intval($c_checkout->seo_budget ?? 0);
        // Google Business questionnaire
        $c_gbp_name    = $c_checkout->gbp_name ?? '';
        $c_gbp_cat     = $c_checkout->gbp_category ?? '';
        $c_gbp_svcs    = $c_checkout->gbp_services ?? '';
        $c_gbp_hrs     = $c_checkout->gbp_hours ?? '';
        $c_gbp_rating  = $c_checkout->gbp_rating ?? '';
        $c_gbp_bud     = intval($c_checkout->gbp_budget ?? 0);
        $c_ads_sched   = $c_checkout->ads_schedule ?? '';
        // Website questionnaire
        $c_web_goal    = $c_checkout->web_goal ?? '';
        $c_web_pages   = $c_checkout->web_pages ?? '';
        $c_web_style   = $c_checkout->web_style ?? '';
        $c_web_refs    = $c_checkout->web_refs ?? '';
        $c_web_exist   = $c_checkout->web_existing ?? '';
        $c_web_bud     = intval($c_checkout->web_budget ?? 0);
        // AI plan
        $c_ai_plan     = $c_checkout->ai_plan_json ?? '';
        $c_ai_data     = $c_ai_plan ? json_decode($c_ai_plan, true) : null;
        $c_active_svc_names = implode(', ', array_column((array)$c_active_svcs_arr,'service_name'));
        $c_total_budget = array_sum(array_column((array)$c_active_svcs_arr,'budget'));
        $c_missing_svcs = implode(', ', array_filter(
            array('Google Ads','SEO','Website Development'),
            function($s) use ($c_active_svc_names){ return stripos($c_active_svc_names,$s)===false; }
        ));
        // API connection data per client
        $c_gads    = get_user_meta($view_client_id,'six_gads_customer_id_display',true)?:get_user_meta($view_client_id,'six_gads_customer_id',true);
        $c_ga4_id  = get_user_meta($view_client_id,'six_ga4_property_id',true);
        $c_gbp_loc = get_user_meta($view_client_id,'six_gbp_location_id',true);
        $c_gsc_site= get_user_meta($view_client_id,'six_gsc_site',true);
        // Which BrightLocal location this client is. The Google Business
        // metric pull reads this and nothing else could set it, so the
        // pull silently reported "no location linked" for every client.
        $c_bl_loc  = get_user_meta($view_client_id,'six_bl_location_id',true);
        $c_meta_account = get_user_meta($view_client_id,'six_meta_ad_account_id',true);
        $c_meta_business = get_user_meta($view_client_id,'six_meta_business_id',true);
        $c_meta_pixel = get_user_meta($view_client_id,'six_meta_pixel_id',true);
        $c_domain  = class_exists('Six_AI_Strategist') ? Six_AI_Strategist::client_domain($view_client_id) : (get_user_meta($view_client_id,'six_client_domain',true) ?: '');
        $c_tloc    = class_exists('Six_AI_Strategist') ? Six_AI_Strategist::target_location($view_client_id) : (get_user_meta($view_client_id,'six_target_location',true) ?: '');
        $c_sync    = get_user_meta($view_client_id,'six_gads_last_sync',true);
        $health    = class_exists('Six_Health_Score')?Six_Health_Score::calculate($view_client_id):0;
        // Activity/requests from budget change requests
        $c_budget_reqs = $wpdb->get_results($wpdb->prepare(
            "SELECT cs.*, um.meta_value as req_data FROM {$wpdb->prefix}six_client_services cs
             LEFT JOIN {$wpdb->prefix}usermeta um ON um.user_id=%d AND um.meta_key=CONCAT('six_budget_req_',cs.id)
             WHERE cs.client_id=%d AND cs.status='active' ORDER BY cs.id DESC", $view_client_id, $view_client_id));
        // AI recs
        $c_ai_pending  = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE client_id=%d AND status='active' ORDER BY created_at DESC",$view_client_id));
        $c_ai_approved = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}six_recommendations WHERE client_id=%d AND status='approved' ORDER BY created_at DESC LIMIT 8",$view_client_id));

        $svc_def = array(
            'google-ads'      => array('name'=>'Google Ads',              'icon'=>'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="3"/><path d="M7 15V9m5 6V7m5 8V5" stroke-width="2"/></svg>', 'color'=>'#4285F4'),
            'seo'             => array('name'=>'SEO',                     'icon'=>'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>', 'color'=>'#56D364'),
            'google-business' => array('name'=>'GMB', 'icon'=>'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>', 'color'=>'#FBBC05'),
            'website'         => array('name'=>'Website Development',     'icon'=>'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>', 'color'=>'#8781BA'));

        // Determine account status
        $acct_status = count($c_active_svcs_arr)>0 ? 'Active' : (count($c_pending_svcs)>0 ? 'Onboarding' : ($health<40 ? 'At Risk' : 'Active'));
        $acct_color  = $acct_status==='Active'?'var(--success)':($acct_status==='Onboarding'?'var(--warning)':'var(--danger)');

        // Internal tab within client view
        $ctab = isset($_GET['ctab']) ? sanitize_key($_GET['ctab']) : 'overview';
        $base_url = "?tab=clients&client={$view_client_id}";
    ?>

    <!-- ── CLIENT BACK + BREADCRUMB ─────────────────────────────────── -->
    <div style="display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap">
        <a href="?tab=clients" style="font-size:12px;color:var(--text3);text-decoration:none;display:flex;align-items:center;gap:4px">← All Clients</a>
        <span style="color:var(--text3);font-size:12px">/</span>
        <span style="font-size:12px;color:var(--text1);font-weight:600"><?php echo esc_html($c_biz); ?></span>
        <span style="margin-left:auto;display:flex;align-items:center;gap:8px">
            <span style="font-size:11px;font-weight:700;color:<?php echo $acct_color; ?>;background:<?php echo $acct_color; ?>18;border:1px solid <?php echo $acct_color; ?>30;padding:3px 10px;border-radius:20px"><?php echo $acct_status; ?></span>
            <span style="font-size:11px;color:var(--text3)">Health: <strong style="color:<?php echo $health>=70?'var(--success)':($health>=40?'var(--warning)':'var(--danger)'); ?>"><?php echo $health; ?>%</strong></span>
        </span>
    </div>

    <!-- ── CUSTOMER INTELLIGENCE HEADER ─────────────────────────────── -->
    <div class="six-client-header">
        <!-- Top accent bar -->
        <div class="six-client-header-bar"></div>

        <!-- Identity row: avatar + name + contact -->
        <div class="six-client-header-identity">
            <div class="six-client-header-avatar">
                <?php echo esc_html(six_get_initials($c_biz?:$view_client->display_name)); ?>
            </div>
            <div class="six-client-header-info">
                <div class="six-client-header-name"><?php echo esc_html($c_biz); ?></div>
                <div class="six-client-header-meta">
                    <?php echo esc_html($view_client->display_name); ?>
                    <span class="six-client-header-sep">·</span>
                    <?php echo esc_html($view_client->user_email); ?>
                    <?php if($c_industry): ?>
                    <span class="six-client-header-sep">·</span><?php echo esc_html($c_industry); ?>
                    <?php endif; ?>
                </div>
            </div>
            <div style="margin-left:auto;align-self:center;display:flex;gap:8px">
            <button class="six-btn six-btn-ghost six-btn-sm" id="adv-log-call-btn"
                    data-client="<?php echo intval($view_client_id); ?>"
                    data-name="<?php echo esc_attr($view_client->display_name); ?>"
                    style="white-space:nowrap;display:inline-flex;align-items:center;gap:6px">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="14" height="14"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                Log Call
            </button>
            <button class="six-btn six-btn-primary six-btn-sm" id="adv-schedule-meeting-btn"
                    data-client="<?php echo intval($view_client_id); ?>" data-advisor="<?php echo intval($advisor_id); ?>"
                    data-name="<?php echo esc_attr($view_client->display_name); ?>"
                    style="white-space:nowrap;display:inline-flex;align-items:center;gap:6px">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="14" height="14"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                Schedule Meeting
            </button>
            </div>
        </div>

        <script>
        (function(){
          var lcBtn=document.getElementById('adv-log-call-btn');
          if(lcBtn && !lcBtn._bound){
            lcBtn._bound=1;
            lcBtn.addEventListener('click',function(){
              var clientId=lcBtn.dataset.client, name=lcBtn.dataset.name||'client';
              var ov=document.getElementById('adv-logcall-ov'); if(ov) ov.remove();
              ov=document.createElement('div'); ov.id='adv-logcall-ov'; ov.className='six-modal-ov';
              ov.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px';
              ov.innerHTML='<div style="background:var(--dark2,#15151c);border:1px solid var(--border,#2a2a35);border-radius:16px;width:100%;max-width:420px;max-height:90vh;display:flex;flex-direction:column;overflow:hidden">'
                +'<div style="padding:18px 20px;border-bottom:1px solid var(--border,#2a2a35);display:flex;align-items:center;justify-content:space-between;gap:10px"><div style="font-size:14px;font-weight:700">Log a call with '+name+'</div><button id="alc-x" style="background:none;border:none;color:var(--text3,#8a8a99);font-size:24px;cursor:pointer;line-height:1">&times;</button></div>'
                +'<div style="padding:20px;overflow-y:auto">'
                  +'<label style="display:block;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">Direction</label>'
                  +'<select id="alc-direction" class="six-input" style="width:100%;font-size:13px;padding:9px 11px;margin-bottom:14px"><option value="Made">Call made (outbound)</option><option value="Received">Call received (inbound)</option><option value="Missed">Missed call</option></select>'
                  +'<label style="display:block;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">Outcome</label>'
                  +'<select id="alc-outcome" class="six-input" style="width:100%;font-size:13px;padding:9px 11px;margin-bottom:14px"><option>Connected</option><option>No answer</option><option>Left voicemail</option><option>Rescheduled</option><option>Not interested</option><option>Other</option></select>'
                  +'<label style="display:block;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">Notes (optional)</label>'
                  +'<textarea id="alc-notes" rows="3" class="six-input" placeholder="What was discussed…" style="width:100%;font-size:12px;padding:9px 11px;resize:vertical"></textarea>'
                  +'<div id="alc-msg" style="font-size:12px;margin-top:10px;min-height:16px"></div></div>'
                +'<div style="padding:14px 20px;border-top:1px solid var(--border,#2a2a35);display:flex;justify-content:flex-end;gap:10px"><button id="alc-cancel" class="six-btn six-btn-ghost six-btn-sm" style="font-size:12px">Cancel</button><button id="alc-save" class="six-btn six-btn-primary six-btn-sm" style="font-size:12px">Log call</button></div></div>';
              document.body.appendChild(ov);
              function close(){ ov.remove(); }
              ov.querySelector('#alc-x').addEventListener('click',close);
              ov.querySelector('#alc-cancel').addEventListener('click',close);
              ov.addEventListener('click',function(e){ if(e.target===ov) close(); });
              ov.querySelector('#alc-save').addEventListener('click',function(){
                var saveBtn=ov.querySelector('#alc-save'), msg=ov.querySelector('#alc-msg');
                saveBtn.disabled=true; saveBtn.textContent='Saving…'; msg.style.color='var(--text3,#8a8a99)'; msg.textContent='';
                fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({
                  action:'six_log_call', nonce:NONCE, client_id:String(clientId),
                  direction: ov.querySelector('#alc-direction').value,
                  outcome: ov.querySelector('#alc-outcome').value,
                  notes: ov.querySelector('#alc-notes').value
                })})
                .then(function(r){ return r.json(); })
                .then(function(res){
                  if(res && res.success){ msg.style.color='#4ade80'; msg.textContent='Logged.'; setTimeout(close,700); }
                  else { saveBtn.disabled=false; saveBtn.textContent='Log call'; msg.style.color='#f87171'; msg.textContent=(res&&res.data)||'Could not log this call.'; }
                })
                .catch(function(){ saveBtn.disabled=false; saveBtn.textContent='Log call'; msg.style.color='#f87171'; msg.textContent='Network error.'; });
              });
            });
          }
        })();
        </script>
        <script>
        (function(){
          var btn=document.getElementById('adv-schedule-meeting-btn');
          if(!btn||btn._bound) return; btn._bound=1;
          btn.addEventListener('click',function(){
            var clientId=btn.dataset.client, advisorId=btn.dataset.advisor, name=btn.dataset.name||'client';
            var ov=document.getElementById('adv-sched-ov'); if(ov) ov.remove();
            ov=document.createElement('div'); ov.id='adv-sched-ov'; ov.className='six-modal-ov';
            ov.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px';
            var tomorrow=new Date(Date.now()+864e5).toISOString().slice(0,10);
            ov.innerHTML='<div style="background:var(--dark2,#15151c);border:1px solid var(--border,#2a2a35);border-radius:16px;width:100%;max-width:460px;max-height:90vh;display:flex;flex-direction:column;overflow:hidden">'
              +'<div style="padding:18px 20px;border-bottom:1px solid var(--border,#2a2a35);display:flex;align-items:center;justify-content:space-between;gap:10px"><div style="font-size:14px;font-weight:700">Schedule a meeting with '+name+'</div><button id="asc-x" style="background:none;border:none;color:var(--text3,#8a8a99);font-size:24px;cursor:pointer;line-height:1">&times;</button></div>'
              +'<div style="padding:20px;overflow-y:auto">'
                +'<label style="display:block;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">Date</label>'
                +'<input type="date" id="asc-date" min="'+tomorrow+'" value="'+tomorrow+'" class="six-input" style="width:100%;font-size:13px;padding:9px 11px;margin-bottom:14px">'
                +'<label style="display:block;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">Available times</label>'
                +'<div id="asc-slots" style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px;min-height:34px"><span style="font-size:12px;color:var(--text3,#8a8a99)">Pick a date…</span></div>'
                +'<label style="display:block;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">Notes (optional)</label>'
                +'<textarea id="asc-notes" rows="2" class="six-input" placeholder="Agenda, what to prepare…" style="width:100%;font-size:12px;padding:9px 11px;resize:vertical"></textarea>'
                +'<div id="asc-msg" style="font-size:12px;margin-top:10px;min-height:16px"></div></div>'
              +'<div style="padding:14px 20px;border-top:1px solid var(--border,#2a2a35);display:flex;justify-content:flex-end;gap:10px"><button id="asc-cancel" class="six-btn six-btn-ghost six-btn-sm" style="font-size:12px">Cancel</button><button id="asc-book" class="six-btn six-btn-primary six-btn-sm" style="font-size:12px" disabled>Book meeting</button></div></div>';
            document.body.appendChild(ov);
            var selected=null, slotsEl=ov.querySelector('#asc-slots'), dateEl=ov.querySelector('#asc-date'),
                bookBtn=ov.querySelector('#asc-book'), msg=ov.querySelector('#asc-msg');
            function close(){ ov.remove(); }
            ov.querySelector('#asc-x').onclick=close; ov.querySelector('#asc-cancel').onclick=close;
            ov.addEventListener('click',function(e){ if(e.target===ov) close(); });
            function loadSlots(){
              selected=null; bookBtn.disabled=true; slotsEl.innerHTML='<span style="font-size:12px;color:var(--text3,#8a8a99)">Loading…</span>';
              post({action:'six_get_available_slots',advisor_id:advisorId,date:dateEl.value}).then(function(r){
                if(!(r&&r.success&&r.data&&r.data.slots&&r.data.slots.length)){ slotsEl.innerHTML='<span style="font-size:12px;color:var(--text3,#8a8a99)">No availability returned — connect Google Calendar for open slots.</span>'; return; }
                var avail=r.data.slots.filter(function(s){return !s.booked;});
                if(!avail.length){ slotsEl.innerHTML='<span style="font-size:12px;color:var(--text3,#8a8a99)">No open times that day — try another date.</span>'; return; }
                slotsEl.innerHTML='';
                avail.forEach(function(s){
                  var b=document.createElement('button'); b.type='button'; b.textContent=s.label;
                  b.style.cssText='font-size:12px;padding:6px 12px;border-radius:8px;border:1px solid var(--border);background:var(--dark3);color:var(--text1);cursor:pointer';
                  b.onclick=function(){ selected=s.time; slotsEl.querySelectorAll('button').forEach(function(x){x.style.background='var(--dark3)';x.style.borderColor='var(--border)';x.style.color='var(--text1)';}); b.style.background='var(--pink)';b.style.borderColor='var(--pink)';b.style.color='#fff'; bookBtn.disabled=false; };
                  slotsEl.appendChild(b);
                });
              }).catch(function(){ slotsEl.innerHTML='<span style="font-size:12px;color:var(--danger)">Could not load times.</span>'; });
            }
            dateEl.addEventListener('change',loadSlots); loadSlots();
            bookBtn.onclick=function(){
              if(!selected){ msg.style.color='var(--danger)'; msg.textContent='Pick a time first.'; return; }
              bookBtn.disabled=true; bookBtn.textContent='Booking…'; msg.textContent='';
              post({action:'six_adv_book_meeting',client_id:clientId,start:selected,duration:30,notes:(ov.querySelector('#asc-notes').value||'')}).then(function(d){
                if(d&&d.success){ msg.style.color='var(--success)'; msg.innerHTML='Meeting booked'+(d.data&&d.data.meet_link?' — <a href="'+d.data.meet_link+'" target="_blank" style="color:var(--cyan)">Meet link</a>':'')+'. Reloading…'; setTimeout(function(){location.reload();},1300); }
                else { bookBtn.disabled=false; bookBtn.textContent='Book meeting'; msg.style.color='var(--danger)'; msg.textContent=(d&&d.data)||'Could not book.'; }
              }).catch(function(){ bookBtn.disabled=false; bookBtn.textContent='Book meeting'; msg.style.color='var(--danger)'; msg.textContent='Network error.'; });
            };
          });
        })();
        </script>

        <!-- Service badges row -->
        <div class="six-client-header-services">
            <?php foreach($c_active_svcs_arr as $s):
                $sd=$svc_def[$s->service_slug]??array('icon'=>'','color'=>'var(--pink)'); ?>
            <span class="six-svc-badge" style="--bc:<?php echo $sd['color']; ?>"><?php echo $sd['icon']; ?> <?php echo esc_html($s->service_name); ?></span>
            <?php endforeach; ?>
            <?php foreach($c_pending_svcs as $s): ?>
            <span class="six-svc-badge six-svc-badge-pending"> <?php echo esc_html($s->service_name); ?></span>
            <?php endforeach; ?>
        </div>

        <!-- KPI stats grid: 4 tiles -->
        <div class="six-client-header-kpis">
            <div class="six-client-kpi">
                <div class="six-client-kpi-val" style="color:var(--cyan)">$<?php echo number_format($c_total_budget,0); ?></div>
                <div class="six-client-kpi-label">Monthly Budget</div>
            </div>
            <div class="six-client-kpi">
                <div class="six-client-kpi-val" style="color:<?php echo $health>=70?'var(--success)':($health>=40?'var(--warning)':'var(--danger)'); ?>"><?php echo $health; ?>%</div>
                <div class="six-client-kpi-label">Health Score</div>
            </div>
            <div class="six-client-kpi">
                <div class="six-client-kpi-val" style="color:var(--pink)"><?php echo count($c_active_svcs_arr); ?></div>
                <div class="six-client-kpi-label">Active Services</div>
            </div>
            <div class="six-client-kpi">
                <div class="six-client-kpi-val" style="color:var(--success)"><?php echo count($c_metrics); ?></div>
                <div class="six-client-kpi-label">Metrics Tracked</div>
            </div>
        </div>
    </div>

    <!-- ── INTERNAL NAVIGATION TABS ──────────────────────────────────── -->
    <div class="six-client-tabs">
        <?php foreach(array(
            /* Activity is gone — its one panel is now on Overview, where
               an advisor opening a client is already looking. "AI Strategy"
               is just Strategy: the recommendations are the point, not the
               thing that drafted them. */
            'overview'     => array('icon'=>'', 'label'=>'Overview',          'short'=>'Overview'),
            'services'     => array('icon'=>'', 'label'=>'Services',          'short'=>'Services'),
            'strategy'     => array('icon'=>'', 'label'=>'Strategy',          'short'=>'Strategy'),
            'datasources'  => array('icon'=>'', 'label'=>'Data Sources',      'short'=>'Data'),
            'profile'      => array('icon'=>'', 'label'=>'Client Profile',    'short'=>'Profile'),
            'reports'      => array('icon'=>'', 'label'=>'Reports',           'short'=>'Reports')) as $ctab_key => $ctab_def): ?>
        <a href="<?php echo $base_url; ?>&ctab=<?php echo $ctab_key; ?>"
           class="six-client-tab <?php echo $ctab===$ctab_key?'active':''; ?>">
            <span class="six-client-tab-full"><?php echo $ctab_def['label']; ?></span>
            <span class="six-client-tab-short"><?php echo $ctab_def['short']; ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- ═══════════════════════ CTAB: OVERVIEW ═══════════════════════ -->
    <?php if($ctab==='overview'): ?>

    <!-- Onboarding incomplete → prompt advisor to complete it (call requesters etc.) -->
    <?php
    $ov_completed  = intval( get_user_meta($view_client_id, 'six_checkout_completed', true) );
    $ov_sched_date = $c_checkout->schedule_call_date ?? '';
    if ( ! $ov_completed ):
    ?>
    <div style="background:linear-gradient(135deg,rgba(245,158,11,0.1),rgba(255,102,153,0.06));border:1.5px solid rgba(245,158,11,0.35);border-radius:14px;padding:18px 20px;margin-bottom:20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap">
        <div style="width:10px;height:10px;border-radius:50%;background:#f59e0b;flex-shrink:0"></div>
        <div style="flex:1;min-width:220px">
            <div style="font-size:14px;font-weight:700;color:var(--text1)">Onboarding not completed<?php if($ov_sched_date): ?> · call requested for <?php echo esc_html($ov_sched_date); ?><?php endif; ?></div>
            <div style="font-size:12px;color:var(--text3);margin-top:3px">Set up this client's services and send their login credentials from the Profile tab.</div>
        </div>
        <a href="<?php echo $base_url; ?>&ctab=profile#complete-onboarding" class="six-btn six-btn-primary" style="font-size:13px;white-space:nowrap">Complete Onboarding →</a>
    </div>
    <?php endif; ?>

    <!-- AI Plan summary card (from onboarding) -->
    <?php if($c_ai_data): ?>
    <div style="background:linear-gradient(135deg,rgba(255,102,153,0.08),rgba(106,202,253,0.06));border:1px solid rgba(255,102,153,0.2);border-radius:14px;padding:20px;margin-bottom:20px;position:relative;overflow:hidden">
        <div style="position:absolute;top:0;left:0;right:0;height:2px;background:linear-gradient(90deg,var(--pink),var(--cyan))"></div>
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px">
            <div>
                <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--text3);margin-bottom:4px">AI Growth Plan (from onboarding)</div>
                <div style="font-size:14px;font-weight:600;color:var(--text1);line-height:1.4;max-width:520px"><?php echo esc_html($c_ai_data['headline']??'Growth plan pending.'); ?></div>
            </div>
            <a href="<?php echo $base_url; ?>&ctab=services" style="font-size:11px;color:var(--cyan);text-decoration:none;white-space:nowrap;margin-top:2px">Edit KPI targets →</a>
        </div>
        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px">
            <?php
            // The plan JSON carries its KPIs as a kpis:[{label,value}] array —
            // read the first three straight off it rather than guessing at
            // flat keys it never had.
            $ai_colors = array('var(--cyan)','var(--success)','var(--pink)');
            $ai_stats  = array();
            foreach ( array_slice( (array) ( $c_ai_data['kpis'] ?? array() ), 0, 3 ) as $ai_i => $ai_kpi ) {
                $ai_stats[] = array(
                    'label' => $ai_kpi['label'] ?? '',
                    'val'   => $ai_kpi['value'] ?? '—',
                    'color' => $ai_colors[ $ai_i ] ?? 'var(--cyan)',
                );
            }
            foreach($ai_stats as $stat): ?>
            <div style="background:var(--dark3);border-radius:10px;padding:12px;text-align:center">
                <div style="font-family:var(--font-head);font-size:16px;font-weight:700;color:<?php echo $stat['color']; ?>"><?php echo esc_html($stat['val']); ?></div>
                <div style="font-size:10px;color:var(--text3);margin-top:3px"><?php echo esc_html($stat['label']); ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <div style="background:rgba(227,179,65,0.08);border:1px solid rgba(227,179,65,0.2);border-radius:8px;padding:10px 14px;display:flex;align-items:flex-start;gap:8px">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--warning)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span style="font-size:12px;color:var(--warning)">These are AI-generated estimates based on the client&rsquo;s onboarding answers. <strong>Review and set accurate KPI targets</strong> in the Services tab before the client sees them in their dashboard.</span>
        </div>
    </div>
    <?php elseif($c_mktg_budget||$c_goal): ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:12px;padding:16px 18px;margin-bottom:20px">
        <div style="font-size:11px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:10px">Onboarding Summary</div>
        <div style="display:flex;gap:16px;flex-wrap:wrap">
            <?php if($c_goal): ?><span style="font-size:12px;color:var(--text2)"><strong>Goals:</strong> <?php echo esc_html($c_goal); ?></span><?php endif; ?>
            <?php if($c_mktg_budget): ?><span style="font-size:12px;color:var(--text2)"><strong>Budget:</strong> $<?php echo esc_html($c_mktg_budget); ?>/mo</span><?php endif; ?>
            <?php if($c_platforms): ?><span style="font-size:12px;color:var(--text2)"><strong>Services:</strong> <?php echo esc_html(str_replace(',',', ',$c_platforms)); ?></span><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Metrics summary -->
    <?php if(!empty($c_metrics)): ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:20px">
        <?php foreach($c_metrics as $met):
            $c_n=floatval(preg_replace('/[^0-9.]/','',$met->current_value));
            $p_n=floatval(preg_replace('/[^0-9.]/','',$met->previous_value));
            $tr =($p_n>0)?round((($c_n-$p_n)/$p_n)*100):null;
            $sd2=$svc_def[$met->service_slug]??array('color'=>'var(--pink)');
        ?>
        <div style="background:var(--dark2);border:1px solid <?php echo $sd2['color']; ?>20;border-radius:12px;padding:14px;position:relative;overflow:hidden">
            <div style="position:absolute;top:0;left:0;right:0;height:2px;background:<?php echo $sd2['color']; ?>"></div>
            <div style="font-size:9px;color:var(--text3);font-weight:700;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px"><?php echo esc_html($met->label); ?></div>
            <div style="font-size:22px;font-weight:800;font-family:var(--font-head);color:var(--text1);line-height:1;margin-bottom:6px"><?php echo esc_html($met->current_value); ?></div>
            <?php if($tr!==null): ?>
            <div style="font-size:10px;font-weight:700;color:<?php echo $tr>=0?'var(--success)':'var(--danger)'; ?>"><?php echo $tr>=0?'↑':'↓'; ?><?php echo abs($tr); ?>% vs prev</div>
            <?php else: ?>
            <div style="font-size:10px;color:var(--text3)"><?php echo esc_html($met->service_slug); ?></div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:12px;padding:16px 18px;margin-bottom:20px;display:flex;align-items:center;gap:12px">
        <span style="font-size:20px"></span>
        <div>
            <div style="font-size:13px;font-weight:600;margin-bottom:2px">No metrics added yet</div>
            <div style="font-size:12px;color:var(--text3)">Add metrics in the Services & Metrics tab to track performance here.</div>
        </div>
        <a href="<?php echo $base_url; ?>&ctab=services" class="six-btn six-btn-primary six-btn-sm" style="margin-left:auto;font-size:11px">Add Metrics →</a>
    </div>
    <?php endif; ?>

    <!-- Advisor Recommendations section -->
    <?php $active_recs = array_filter((array)$c_recs, function($r){ return $r->status === 'active'; }); ?>
    <?php if(!empty($active_recs)): ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;justify-content:space-between">
            <span style="font-size:13px;font-weight:700">Active Recommendations <span style="font-size:11px;color:var(--pink);background:rgba(255,102,153,0.1);padding:2px 8px;border-radius:10px;margin-left:6px"><?php echo count($active_recs); ?></span></span>
            <a href="<?php echo $base_url; ?>&ctab=ai" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px">Manage →</a>
        </div>
        <?php foreach(array_slice($active_recs,0,3) as $rec): ?>
        <div style="padding:12px 18px;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;align-items:flex-start;gap:10px;min-width:0">
            <span style="font-size:14px;flex-shrink:0"></span>
            <div style="flex:1;min-width:0">
                <div style="font-size:12px;font-weight:600;margin-bottom:2px"><?php echo esc_html($rec->title); ?></div>
                <div style="font-size:11px;color:var(--text3);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html($rec->description); ?></div>
            </div>
            <span style="font-size:10px;color:var(--text3);flex-shrink:0"><?php echo human_time_diff(strtotime($rec->created_at),time()); ?> ago</span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Budget change requests -->
    <?php
    $pending_budgets=array();
    foreach($c_budget_reqs as $row){
        if($row->req_data){$rd=maybe_unserialize($row->req_data);if(is_array($rd)&&($rd['status']??'')!=='approved')$pending_budgets[]=$row;}
    }
    if(!empty($pending_budgets)): ?>
    <div style="background:rgba(227,179,65,0.06);border:1px solid rgba(227,179,65,0.2);border-radius:12px;padding:16px 18px;margin-bottom:20px">
        <div style="font-size:12px;font-weight:700;color:var(--warning);margin-bottom:10px"> Pending Budget Change Requests</div>
        <?php foreach($pending_budgets as $row):
            $rd=maybe_unserialize($row->req_data);
            $sd2=$svc_def[$row->service_slug]??array('icon'=>'','color'=>'var(--pink)');
        ?>
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;flex-wrap:wrap">
            <span style="font-size:12px"><?php echo $sd2['icon']; ?> <?php echo esc_html($row->service_name); ?></span>
            <span style="font-size:12px;color:var(--text3)">Current: <strong>$<?php echo number_format($row->budget,0); ?>/mo</strong></span>
            <span style="font-size:12px;color:var(--warning)">Requested: <strong>$<?php echo number_format($rd['requested_budget']??0,0); ?>/mo</strong></span>
            <div style="display:flex;gap:6px;margin-left:auto">
                <button class="six-btn six-btn-primary six-btn-sm six-adv-approve-budget" data-service-id="<?php echo $row->id; ?>" data-budget="<?php echo intval($rd['requested_budget']??0); ?>" style="font-size:11px">Approve</button>
                <button class="six-btn six-btn-ghost six-btn-sm six-adv-decline-budget" data-service-id="<?php echo $row->id; ?>" style="font-size:11px">Decline</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php
    /* Which four numbers the client sees first.
     *
     * The overview used to take the first metrics of each active service in
     * catalog order, so every SEO client led with the same four whatever
     * their business cared about. Four slots, chosen here. Choosing none
     * means the old order, which is a real answer rather than an empty
     * dashboard. */
    $oc_choices = class_exists('Six_Dash_Metrics')
        ? Six_Dash_Metrics::card_choices( array_column( (array) $c_active_svcs_arr, 'service_slug' ) ) : array();
    $oc_chosen  = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::chosen_cards( $view_client_id ) : array();
    $oc_ids     = array_map( function($c){ return $c['slug'].':'.$c['key']; }, $oc_chosen );
    if ( $oc_choices ):
    ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:13px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:baseline;justify-content:space-between;gap:10px;flex-wrap:wrap">
            <span style="font-size:13px;font-weight:700">The four numbers on their overview</span>
            <span style="font-size:10.5px;color:var(--text3)"><?php echo $oc_ids ? count($oc_ids).' chosen' : 'Not chosen — showing the first of each service'; ?></span>
        </div>
        <div style="padding:14px 18px">
            <div style="font-size:11px;color:var(--text3);margin-bottom:10px">Pick up to four. A card with nothing measured and no figure from you shows a dash and names the account to connect — it never shows a benchmark.</div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:7px">
                <?php foreach($oc_choices as $ch): $on = in_array($ch['id'], $oc_ids, true); ?>
                <label style="display:flex;align-items:flex-start;gap:8px;padding:9px 11px;border:1px solid <?php echo $on?'rgba(255,102,153,.35)':'var(--border)'; ?>;border-radius:9px;cursor:pointer;background:<?php echo $on?'rgba(255,102,153,.06)':'transparent'; ?>">
                    <input type="checkbox" class="oc-pick" value="<?php echo esc_attr($ch['id']); ?>" <?php checked($on); ?> style="margin-top:2px">
                    <span style="min-width:0">
                        <span style="display:block;font-size:12px;font-weight:600;color:var(--text1)"><?php echo esc_html($ch['label']); ?></span>
                        <span style="display:block;font-size:10px;color:var(--text3)"><?php echo esc_html($ch['service']); ?><?php if($ch['unit']): ?> &middot; <?php echo esc_html($ch['unit']); ?><?php endif; ?></span>
                    </span>
                </label>
                <?php endforeach; ?>
            </div>
            <div style="display:flex;gap:8px;align-items:center;margin-top:11px;flex-wrap:wrap">
                <button class="six-btn six-btn-primary six-btn-sm" id="oc-save" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save</button>
                <span id="oc-count" style="font-size:10.5px;color:var(--text3)"></span>
                <span id="oc-result" style="font-size:11px"></span>
            </div>
        </div>
    </div>
    <script>
    (function(){
        var picks=function(){ return Array.prototype.slice.call(document.querySelectorAll('.oc-pick:checked')); };
        var count=document.getElementById('oc-count');
        function tally(){
            var n=picks().length;
            // Four slots. The fifth tick is refused here rather than silently
            // dropped on save, which would leave the advisor believing they
            // had chosen something they had not.
            document.querySelectorAll('.oc-pick').forEach(function(c){ c.disabled = (!c.checked && n>=4); });
            if(count) count.textContent = n ? n+' of 4 chosen' : 'None chosen — the default order is used';
        }
        document.querySelectorAll('.oc-pick').forEach(function(c){ c.addEventListener('change',tally); });
        tally();
        var b=document.getElementById('oc-save');
        if(b) b.addEventListener('click',function(){
            var res=document.getElementById('oc-result');
            b.disabled=true; b.textContent='Saving…';
            post({action:'six_save_overview_cards', client_id:b.dataset.client,
                  cards:JSON.stringify(picks().map(function(c){return c.value;}))})
            .then(function(r){
                b.disabled=false; b.textContent='Save';
                if(res){ res.style.color = (r&&r.success)?'var(--success)':'var(--danger)';
                         res.textContent = (r&&r.success)?(r.data.message||'Saved.'):((r&&r.data)||'Could not save it.'); }
            }).catch(function(){
                b.disabled=false; b.textContent='Save';
                if(res){ res.style.color='var(--danger)'; res.textContent='Could not reach the server. Nothing was changed.'; }
            });
        });
    })();
    </script>
    <?php endif; ?>

    <?php
    /* Moved here from the Services tab and the Activity tab.
     *
     * Overview is where an advisor lands when they open a client, so it is
     * where the two things they need first belong: whether the client has
     * answered the questionnaire, and what has been said to them lately.
     * Activity was a whole tab for one panel. */
    ?>
    <?php if ( empty($cq_vis) || !empty($cq_vis['show']) ): ?>

    <!-- ── SEO questionnaire progress ── -->
    <?php
    /* The questions they were actually given. Reading the live service list
       here is what made a finished questionnaire sprout new questions when a
       second service went live. */
    $cq_slugs = function_exists('six_questionnaire_client_slugs')
        ? six_questionnaire_client_slugs( $view_client_id )
        : (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT service_slug FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'",
            $view_client_id ) );
    $cq_vis = function_exists('six_questionnaire_visible')
        ? six_questionnaire_visible( $view_client_id ) : array('show'=>true,'clears_on'=>'');
    $cq_gap = function_exists('six_questionnaire_scope_gap')
        ? six_questionnaire_scope_gap( $view_client_id ) : array();
    $cq = function_exists('six_seo_questionnaire_progress')
        ? six_seo_questionnaire_progress($view_client_id, $cq_slugs, 'strategy') : null;
    $cq_issued = function_exists('six_strategy_questionnaire_issued')
        && six_strategy_questionnaire_issued($view_client_id);
    $cq_issued_at = $cq_issued && function_exists('six_strategy_questionnaire_issued_at')
        ? six_strategy_questionnaire_issued_at($view_client_id) : '';
    $cq_audit = function_exists('six_seo_questionnaire_progress')
        ? six_seo_questionnaire_progress($view_client_id, $cq_slugs, 'audit') : null;
    // Answered and handed in are not the same thing. 100% can mean the client
    // is still editing; submitting is them saying they are done with it.
    $cq_submitted_at = function_exists('six_strategy_questionnaire_submitted_at')
        ? six_strategy_questionnaire_submitted_at($view_client_id) : '';
    if ( $cq && $cq['total'] > 0 ):
    ?>
    <div style="background:var(--dark3);border:1px solid var(--border);border-radius:12px;padding:20px;margin-bottom:20px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px">
            <div>
                <div style="font-size:14px;font-weight:700;color:var(--text1)">SEO Strategy Questionnaire</div>
                <div style="font-size:11px;color:var(--text3);margin-top:2px">
                    <?php if ( $cq_issued ): ?>
                        <?php echo intval($cq['done']); ?> of <?php echo intval($cq['total']); ?> answered — issued <?php echo esc_html( $cq_issued_at ? mysql2date('j M Y', $cq_issued_at) : '' ); ?>.
                        <?php if ( $cq_submitted_at ): ?>
                        <span style="color:var(--success)">Submitted <?php echo esc_html( mysql2date('j M Y', $cq_submitted_at) ); ?>.</span>
                        <?php endif; ?>
                    <?php else: ?>
                        Not issued yet. Send this once the audit has been reviewed and they want to proceed.
                    <?php endif; ?>
                    <?php if ( $cq_audit ): ?>
                        <span style="color:<?php echo $cq_audit['percent']>=100?'var(--success)':'var(--warning)'; ?>">Audit intake <?php echo intval($cq_audit['percent']); ?>% complete.</span>
                    <?php endif; ?>
                </div>
            </div>
            <div style="font-family:var(--font-head);font-size:20px;font-weight:800;color:<?php echo $cq['percent']>=100?'var(--success)':'var(--text1)'; ?>"><?php echo intval($cq['percent']); ?>%</div>
        </div>
        <div style="height:7px;border-radius:5px;background:var(--dark2);overflow:hidden;margin-bottom:12px">
            <div style="height:100%;width:<?php echo intval($cq['percent']); ?>%;border-radius:5px;background:linear-gradient(90deg,#56D364,#6ACAFD)"></div>
        </div>
        <!-- A link the advisor can email, so the client doesn't need their
             portal password to finish the questionnaire. -->
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
            <button class="six-btn <?php echo $cq_issued ? 'six-btn-ghost' : 'six-btn-primary'; ?> six-btn-sm" id="cq-link-btn" data-client="<?php echo intval($view_client_id); ?>" style="font-size:11px">
                <?php echo $cq_issued ? 'Generate a new link' : 'Issue questionnaire &amp; get link'; ?>
            </button>
            <input type="text" id="cq-link-out" readonly onclick="this.select()" placeholder="The link appears here"
                   style="flex:1;min-width:240px;font-size:11.5px;padding:7px 10px;border-radius:7px;border:1px solid var(--border);background:var(--dark2);color:var(--text2)">
            <span id="cq-link-msg" style="font-size:11px;color:var(--text3)"></span>
        </div>
        <script>
        (function(){
          var b=document.getElementById('cq-link-btn'); if(!b) return;
          b.addEventListener('click',function(){
            var msg=document.getElementById('cq-link-msg');
            msg.textContent='Generating…';
            fetch(sixPortal.ajax_url,{method:'POST',credentials:'same-origin',
              headers:{'Content-Type':'application/x-www-form-urlencoded'},
              body:new URLSearchParams({action:'six_questionnaire_link',nonce:sixPortal.nonce,client_id:b.getAttribute('data-client')})
            }).then(function(r){return r.json();}).then(function(r){
              if(r&&r.success&&r.data.link){
                var out=document.getElementById('cq-link-out');
                out.value=r.data.link; out.select();
                try{ document.execCommand('copy'); msg.textContent='Copied — valid '+r.data.expires_days+' days'; }
                catch(e){ msg.textContent='Valid '+r.data.expires_days+' days'; }
                b.textContent='Generate a new link';
              } else { msg.textContent=(r&&r.data)||'Could not generate a link'; }
            }).catch(function(){ msg.textContent='Could not generate a link'; });
          });
        })();
        </script>
        <?php if ( $cq_issued && ! empty($cq['outstanding']) ): ?>
        <details>
            <summary style="font-size:12px;color:var(--cyan);cursor:pointer">Still outstanding (<?php echo count($cq['outstanding']); ?>)</summary>
            <div style="margin-top:10px;display:flex;flex-direction:column;gap:5px;max-height:220px;overflow:auto">
                <?php foreach ( $cq['outstanding'] as $o ): ?>
                <div style="font-size:11.5px;color:var(--text2);background:var(--dark2);border-radius:6px;padding:7px 10px">
                    <span style="color:var(--text3)"><?php echo esc_html($o['section']); ?>:</span> <?php echo esc_html($o['label']); ?>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php elseif ( $cq_issued ): ?>
        <div style="font-size:12px;color:var(--success)">
            <?php echo $cq_submitted_at
                ? 'Complete and submitted — everything we need is on file.'
                : 'Every question is answered, but they have not pressed Submit yet, so they may still be editing.'; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

        <?php endif; ?>

    <?php if ( !empty($cq_gap) ): ?>
    <div style="background:rgba(227,179,65,0.06);border:1px solid rgba(227,179,65,0.25);border-radius:12px;padding:13px 16px;margin-bottom:20px">
        <div style="font-size:12px;font-weight:700;color:var(--warning);margin-bottom:3px">A service was activated after the questionnaire went out</div>
        <div style="font-size:11.5px;color:var(--text2);line-height:1.55">
            The questionnaire never asked about
            <?php
            $gap_names = array();
            foreach($cq_gap as $gs){ $gap_names[] = $svc_def[$gs]['name'] ?? $gs; }
            echo esc_html(implode(', ', $gap_names));
            ?>. Re-issue it to add those questions — the client keeps every answer they have already given.
        </div>
    </div>
    <?php endif; ?>



    <?php
    // Communication history — every email/SMS this lead has actually been
    // sent, at every stage (onboarding abandon nudge, the shared recovery
    // sequence, admin notices excluded), read straight from Odoo's chatter —
    // the same place Six_Odoo::log_communication()/send_email_odoo() already
    // log every send to, so there's nothing new to keep in sync here.
    $c_odoo_lead_id = intval( get_user_meta( $view_client_id, 'six_odoo_lead_id', true ) );
    $c_messages     = ( $c_odoo_lead_id && class_exists( 'Six_Odoo' ) ) ? Six_Odoo::get_lead_messages( $c_odoo_lead_id, 100 ) : array();
    $c_msg_colors   = array( 'Email' => 'var(--cyan)', 'SMS' => 'var(--success)', 'Portal Message' => 'var(--pink)', 'Call' => 'var(--warning)', 'Note' => 'var(--text3)' );
    ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;justify-content:space-between">
            <span style="font-size:13px;font-weight:700">Communication History</span>
            <?php if ( $c_odoo_lead_id && get_option( 'six_odoo_url' ) ) : ?>
            <a href="<?php echo esc_url( rtrim( get_option( 'six_odoo_url' ), '/' ) . '/odoo/crm/' . $c_odoo_lead_id ); ?>" target="_blank" rel="noopener" style="font-size:11px;color:var(--cyan);text-decoration:none">Full record in Odoo →</a>
            <?php endif; ?>
        </div>
        <?php if ( ! $c_odoo_lead_id ) : ?>
        <div style="padding:32px;text-align:center;color:var(--text3);font-size:13px">Not synced to Odoo yet — nothing to show.</div>
        <?php elseif ( empty( $c_messages ) ) : ?>
        <div style="padding:32px;text-align:center;color:var(--text3);font-size:13px">No emails or texts have gone out to this lead yet.</div>
        <?php else : ?>
        <div style="padding:14px 18px;max-height:480px;overflow-y:auto">
        <?php foreach ( $c_messages as $msg ) :
            $mcolor = $c_msg_colors[ $msg['channel'] ] ?? 'var(--text3)';
            $lines  = explode( "\n", $msg['body'] );
            $first  = array_shift( $lines );
            $rest   = trim( implode( "\n", $lines ) );
        ?>
        <div style="display:flex;gap:12px;align-items:flex-start;margin-bottom:14px">
            <div style="width:30px;height:30px;border-radius:8px;background:<?php echo $mcolor; ?>15;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:<?php echo $mcolor; ?>;flex-shrink:0"><?php echo esc_html( strtoupper( substr( $msg['channel'], 0, 1 ) ) ); ?></div>
            <div style="flex:1;min-width:0;padding-top:2px">
                <div style="font-size:11px;font-weight:700;color:<?php echo $mcolor; ?>"><?php echo esc_html( $msg['channel'] ); ?><?php if ( $msg['direction'] ) : ?> · <?php echo esc_html( $msg['direction'] ); ?><?php endif; ?></div>
                <div style="font-size:12.5px;line-height:1.6;margin-top:2px"><?php echo esc_html( $first ); ?></div>
                <?php if ( $rest !== '' ) : ?>
                <div style="font-size:11.5px;color:var(--text3);line-height:1.6;margin-top:4px;white-space:pre-wrap"><?php echo esc_html( $rest ); ?></div>
                <?php endif; ?>
                <div style="font-size:10px;color:var(--text3);margin-top:4px"><?php echo $msg['date'] ? esc_html( date_i18n( 'M j, Y \a\t g:i a', strtotime( $msg['date'] ) ) ) : ''; ?></div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php
    // Build unified activity feed
    $activity = array();
    foreach((array)$c_svcs as $s){
        $activity[]=array('time'=>strtotime($s->created_at??'now'),'icon'=>'◈','color'=>'var(--cyan)','text'=>"Service request: <strong>".esc_html($s->service_name)."</strong> — ".ucfirst($s->status));
    }
    foreach((array)$c_recs as $r){
        $activity[]=array('time'=>strtotime($r->created_at??'now'),'icon'=>'','color'=>'var(--pink)','text'=>"Recommendation: <strong>".esc_html($r->title)."</strong> — ".ucfirst($r->status));
    }
    foreach((array)$c_reports as $r){
        $activity[]=array('time'=>strtotime($r->created_at??'now'),'icon'=>'','color'=>'var(--success)','text'=>"Report uploaded: <strong>".esc_html($r->title)."</strong>");
    }
    usort($activity, function($a,$b){ return $b['time'] - $a['time']; });
    ?>

    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05)">
            <span style="font-size:13px;font-weight:700">Activity Timeline</span>
        </div>
        <?php if(empty($activity)): ?>
        <div style="padding:32px;text-align:center;color:var(--text3);font-size:13px">No activity yet for this client.</div>
        <?php else: ?>
        <div style="padding:14px 18px">
        <?php foreach($activity as $act): ?>
        <div style="display:flex;gap:12px;align-items:flex-start;margin-bottom:14px">
            <div style="width:30px;height:30px;border-radius:8px;background:<?php echo $act['color']; ?>15;display:flex;align-items:center;justify-content:center;font-size:13px;flex-shrink:0"><?php echo $act['icon']; ?></div>
            <div style="flex:1;min-width:0;padding-top:4px">
                <div style="font-size:12px;line-height:1.6"><?php echo $act['text']; ?></div>
                <div style="font-size:10px;color:var(--text3);margin-top:2px"><?php echo human_time_diff($act['time'],time()); ?> ago</div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Budget change requests log -->
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05)">
            <span style="font-size:13px;font-weight:700">Budget Change Requests</span>
        </div>
        <div style="padding:0">
        <?php $has_reqs=false;
        foreach($c_budget_reqs as $row){
            $rd=maybe_unserialize($row->req_data);
            if(!is_array($rd))continue; $has_reqs=true;
            $sd2=$svc_def[$row->service_slug]??array('icon'=>'','color'=>'var(--pink)');
            $status=$rd['status']??'pending';
            $sc=$status==='approved'?'var(--success)':($status==='declined'?'var(--danger)':'var(--warning)');
        ?>
        <div style="padding:12px 18px;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;align-items:center;gap:12px;flex-wrap:wrap">
            <span style="font-size:13px"><?php echo $sd2['icon']; ?></span>
            <span style="font-size:12px;font-weight:600"><?php echo esc_html($row->service_name); ?></span>
            <span style="font-size:12px;color:var(--text3)">$<?php echo number_format($row->budget,0); ?> → $<?php echo number_format($rd['requested_budget']??0,0); ?>/mo</span>
            <span style="margin-left:auto;font-size:11px;color:<?php echo $sc; ?>;font-weight:700;text-transform:capitalize"><?php echo $status; ?></span>
            <?php if($status==='pending'): ?>
            <div style="display:flex;gap:6px">
                <button class="six-btn six-btn-primary six-btn-sm six-adv-approve-budget" data-service-id="<?php echo $row->id; ?>" data-budget="<?php echo intval($rd['requested_budget']??0); ?>" style="font-size:11px">Approve</button>
                <button class="six-btn six-btn-ghost six-btn-sm six-adv-decline-budget" data-service-id="<?php echo $row->id; ?>" style="font-size:11px">Decline</button>
            </div>
            <?php endif; ?>
        </div>
        <?php } if(!$has_reqs): ?>
        <div style="padding:24px;text-align:center;color:var(--text3);font-size:12px">No budget change requests.</div>
        <?php endif; ?>
        </div>
    </div>


    <!-- ═══════════════════════ CTAB: SERVICES & METRICS ═══════════════════════ -->
    <?php elseif($ctab==='services'): ?>

    <?php
    /* One tab per service, rather than a stack of every service we sell.
     *
     * The page used to render all four — Google Ads, SEO, Google Business
     * Profile, Website — for every client, with "Not requested" under three
     * of them. An advisor scrolled past most of the page to reach the one
     * service the client actually pays for. The tabs are the services they
     * have; everything else is reachable from the Profile tab, where a
     * service gets added in the first place.
     */
    $svc_live = array();
    foreach($svc_def as $slug => $sd_item){
        foreach($c_svcs as $s){
            if($s->service_slug===$slug && in_array($s->status, array('active','pending'), true)){
                $svc_live[$slug] = $sd_item; break;
            }
        }
    }
    $svc_first = $svc_live ? array_key_first($svc_live) : '';
    ?>
    <?php if(!$svc_live): ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:40px;text-align:center">
        <div style="font-size:14px;font-weight:600;margin-bottom:6px">No services yet</div>
        <p style="font-size:12.5px;color:var(--text3);max-width:420px;margin:0 auto">
            Add a service from the <a href="<?php echo $base_url; ?>&ctab=profile" style="color:var(--cyan)">Profile tab</a>.
            Each one gets its own tab here once it is requested or active.
        </p>
    </div>
    <?php else: ?>

    <div class="six-svctabs" style="display:flex;gap:4px;margin-bottom:16px;border-bottom:1px solid var(--border);flex-wrap:wrap">
        <?php foreach($svc_live as $slug => $sd_item): ?>
        <button type="button" class="six-svctab" data-svc="<?php echo esc_attr($slug); ?>"
            style="background:none;border:none;border-bottom:2px solid <?php echo $slug===$svc_first?$sd_item['color']:'transparent'; ?>;
                   color:<?php echo $slug===$svc_first?'var(--text1)':'var(--text3)'; ?>;font-size:13px;font-weight:700;
                   padding:10px 14px;cursor:pointer;display:flex;align-items:center;gap:7px">
            <span style="display:flex"><?php echo $sd_item['icon']; ?></span><?php echo esc_html($sd_item['name']); ?>
        </button>
        <?php endforeach; ?>
    </div>
    <script>
    (function(){
        var tabs=document.querySelectorAll('.six-svctab');
        var colours={<?php $cj=array(); foreach($svc_live as $s2=>$d2) $cj[]="'".esc_js($s2)."':'".esc_js($d2['color'])."'"; echo implode(',', $cj); ?>};
        function show(slug){
            tabs.forEach(function(b){
                var on=b.dataset.svc===slug;
                b.style.borderBottomColor=on?(colours[b.dataset.svc]||'var(--cyan)'):'transparent';
                b.style.color=on?'var(--text1)':'var(--text3)';
            });
            document.querySelectorAll('[data-svcpane]').forEach(function(p){
                p.style.display=p.dataset.svcpane===slug?'':'none';
            });
            try{ localStorage.setItem('six_adv_svctab_<?php echo intval($view_client_id); ?>', slug); }catch(e){}
        }
        tabs.forEach(function(b){ b.addEventListener('click',function(){ show(b.dataset.svc); }); });
        var saved='';
        try{ saved=localStorage.getItem('six_adv_svctab_<?php echo intval($view_client_id); ?>')||''; }catch(e){}
        if(saved && document.querySelector('[data-svcpane="'+saved+'"]')) show(saved);
    })();
    </script>

    <?php
    /* One place for the task row's markup. The board is rendered twice —
       by month and by category — and two copies would drift, with the half
       nobody was looking at drifting furthest. */
    if ( ! function_exists( 'six_task_row_path' ) ) {
        function six_task_row_path() { return dirname( __DIR__ ) . '/partials/task-row.php'; }
    }
    ?>
    <!-- Services list with per-service metric management -->
    <?php foreach($svc_live as $slug => $sd_item):
        $svc_row = null;
        foreach($c_svcs as $s){ if($s->service_slug===$slug){ $svc_row=$s; break; } }
        $svc_metrics = array_filter((array)$c_metrics, function($m) use ($slug){ return $m->service_slug === $slug; });

        /* ── Every metric this service COULD show, not only the saved ones ──
           The advisor could previously see a box for each figure somebody had
           already entered, and nothing at all for the eleven more the
           integrations can measure. "We can measure this and nobody has
           turned it on" was invisible, which is why keeping a dashboard
           current was hand work.

           Saved rows first, in their own order, then the catalogue entries
           that have no row yet. A row the advisor invented is kept and
           marked custom rather than dropped for not being in the catalogue. */
        $svc_can = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::measurable($slug) : array();
        $svc_boxes = array();
        $seen_lbl  = array();
        foreach($svc_metrics as $met){
            $lbl   = (string)$met->label;
            $key   = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::key_for($lbl) : '';
            $meta  = ($key && isset($svc_can[$key])) ? $svc_can[$key] : null;
            $seen_lbl[strtolower($lbl)] = true;
            if($meta) unset($svc_can[$key]);
            $svc_boxes[] = array(
                'row'    => $met,
                'label'  => $lbl,
                'unit'   => $meta['unit'] ?? ($met->unit ?: ''),
                'source' => $meta['source_label'] ?? 'Entered by hand',
                'auto'   => $meta['auto'] ?? false,
                'custom' => class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::is_custom($lbl) : true,
                /* The column may not exist yet on a database the migration has
                   not reached. Absent means shown, which matches the default
                   and keeps a live dashboard live. */
                'published' => !isset($met->published) || (int)$met->published === 1,
            );
        }
        foreach($svc_can as $k => $meta){
            if(isset($seen_lbl[strtolower($meta['label'])])) continue;
            $svc_boxes[] = array(
                'row'    => null, 'label' => $meta['label'], 'unit' => $meta['unit'],
                'source' => $meta['source_label'], 'auto' => $meta['auto'],
                'custom' => false, 'published' => false,
            );
        }
    ?>
    <div data-svcpane="<?php echo esc_attr($slug); ?>" <?php echo $slug===$svc_first?'':'style="display:none"'; ?>>
    <div style="background:var(--dark2);border:1px solid <?php echo $sd_item['color']; ?>22;border-radius:14px;overflow:hidden;margin-bottom:16px">
        <!-- Service header -->
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
            <div style="display:flex;align-items:center;gap:10px">
                <div style="width:34px;height:34px;border-radius:9px;background:<?php echo $sd_item['color']; ?>15;display:flex;align-items:center;justify-content:center;font-size:16px"><?php echo $sd_item['icon']; ?></div>
                <div>
                    <div style="font-size:13px;font-weight:700"><?php echo esc_html($sd_item['name']); ?></div>
                    <?php if($svc_row): ?>
                    <div style="font-size:11px;color:var(--text3)">$<?php echo number_format($svc_row->budget,0); ?>/mo · <?php echo ucfirst($svc_row->status); ?></div>
                    <?php else: ?><div style="font-size:11px;color:var(--text3)">Not active</div><?php endif; ?>
                </div>
            </div>
            <div style="display:flex;gap:8px;align-items:center">
                <?php if($svc_row&&$svc_row->status==='active'): ?>
                <?php /* The "● Active" badge is gone: a tab only exists for a
                         service the client has, so the badge said what the
                         tab already said. Pull Metrics is what an advisor
                         actually comes here to press. */ ?>
                <button class="six-btn six-btn-primary six-btn-sm six-suggest-metrics" data-slug="<?php echo esc_attr($slug); ?>"
                        data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Pull Metrics</button>
                <?php if(!$svc_row->advisor_id&&$advisor_id): ?>
                <button class="six-btn six-btn-ghost six-btn-sm six-adv-assign-self" data-service-id="<?php echo $svc_row->id; ?>" style="font-size:11px">Assign to Me</button>
                <?php endif; ?>
                <button class="six-btn six-btn-ghost six-btn-sm" onclick="sixServiceWizard(<?php echo intval($svc_row->id); ?>,<?php echo intval($view_client_id); ?>,'<?php echo esc_js($slug); ?>','<?php echo esc_js($sd_item['name']); ?>',false)" style="font-size:11px">Edit Setup</button>
                <?php elseif($svc_row&&$svc_row->status==='pending'): ?>
                <button class="six-btn six-btn-primary six-btn-sm" onclick="sixApproveService(this,<?php echo intval($svc_row->id); ?>,<?php echo intval($view_client_id); ?>,'<?php echo esc_js($slug); ?>','<?php echo esc_js($sd_item['name']); ?>')">Approve &amp; Set Up</button>
                <?php else: ?>
                <span style="font-size:10px;color:var(--text3)">Not requested</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if($svc_row&&$svc_row->status==='active'): ?>
        <!-- Metrics for this service -->
        <div style="padding:14px 18px">
            <?php /* Pulled figures land here, above the boxes they are about
                     to change. They used to render below the Add/Update form,
                     which put them off the bottom of a long panel — an
                     advisor pressed Pull Metrics and saw nothing happen. */ ?>
            <div class="metric-suggest-<?php echo esc_attr($slug); ?>" style="margin-bottom:12px"></div>
            <?php if(!empty($svc_boxes)): ?>
            <div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-bottom:8px">
                <span style="font-size:11px;font-weight:700;color:var(--text1)">Metrics we can measure</span>
                <span style="font-size:10.5px;color:var(--text3)">Tick a metric to show it on the customer's dashboard. Pull Metrics refreshes every one marked auto and moves its before value on.</span>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:10px;margin-bottom:14px">
                <?php foreach($svc_boxes as $box):
                    $met = $box['row'];
                    if(!$met):
                        /* Measurable, but no figure saved yet. Shown so the
                           advisor can see what is available rather than
                           having to know the catalogue by heart. */ ?>
                <div style="background:var(--dark3);border:1px dashed var(--border);border-radius:10px;padding:12px;opacity:.72">
                    <div style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:var(--text3);margin-bottom:6px"><?php echo esc_html($box['label']); ?></div>
                    <div style="font-size:13px;color:var(--text3);margin-bottom:6px">Not pulled yet</div>
                    <div style="font-size:10px;color:var(--text3)">
                        <?php if($box['auto']): ?>Press Pull Metrics to read it from <?php echo esc_html($box['source']); ?>.
                        <?php else: ?>Entered by hand — add it below.<?php endif; ?>
                    </div>
                </div>
                    <?php continue; endif; ?>
                <?php
                    /* Same direction-aware arithmetic as the customer's page.
                       This panel had its own copy of current ÷ target, so an
                       average position of 11.3 against a target of 6 showed a
                       full bar here too. */
                    $lower = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::lower_is_better($met->label) : false;
                    $prog  = class_exists('Six_Dash_Metrics')
                        ? Six_Dash_Metrics::progress($met->current_value, $met->target_value, $lower, $met->previous_value)
                        : array('pct'=>null);
                    $pct = $prog['pct'];
                    $t_n = class_exists('Six_Dash_Metrics') ? Six_Dash_Metrics::number($met->target_value) : null;
                    $mc  = $pct===null ? 'var(--text3)' : ($pct>=75?'var(--success)':($pct>=50?$sd_item['color']:'var(--warning)'));
                ?>
                <div id="mrow-<?php echo (int)$met->id; ?>" style="background:var(--dark3);border-radius:10px;padding:12px;position:relative">
                    <div style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:var(--text3);margin-bottom:6px"><?php echo esc_html($met->label); ?></div>
                    <div style="font-size:20px;font-weight:800;font-family:var(--font-head);margin-bottom:6px;line-height:1"><?php echo esc_html($met->current_value); ?></div>
                    <?php if($t_n!==null): ?>
                    <div style="height:3px;background:rgba(255,255,255,0.06);border-radius:2px;overflow:hidden;margin-bottom:4px">
                        <div style="height:100%;width:<?php echo (int)($pct??0); ?>%;background:<?php echo $mc; ?>;border-radius:2px"></div>
                    </div>
                    <div style="font-size:10px;color:var(--text3)">Target: <?php echo esc_html($met->target_value); ?><?php echo $lower?' or lower':''; ?> · <?php echo $pct===null?'—':$pct.'%'; ?></div>
                    <?php else: ?>
                    <div style="font-size:10px;color:var(--text3);opacity:.75">No target set</div>
                    <?php endif; ?>
                    <?php /* Where it comes from, and whether anything keeps it
                             current. A custom row is called out in amber
                             because it is the one that goes stale silently:
                             it sits beside six live figures looking exactly
                             like them and nothing refreshes it. */ ?>
                    <div style="margin-top:8px;padding-top:7px;border-top:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                        <?php if($box['custom'] || !$box['auto']): ?>
                        <span style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--warning);background:rgba(217,164,65,.14);padding:2px 6px;border-radius:4px">Manual</span>
                        <span style="font-size:10px;color:var(--text3)"><?php echo $box['custom'] ? 'Your own metric' : esc_html($box['source']); ?> &middot; update by hand</span>
                        <?php else: ?>
                        <span style="font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--success);background:rgba(26,157,92,.14);padding:2px 6px;border-radius:4px">Auto</span>
                        <span style="font-size:10px;color:var(--text3)"><?php echo esc_html($box['source']); ?></span>
                        <?php endif; ?>
                    </div>
                    <label style="margin-top:7px;display:flex;align-items:center;gap:7px;cursor:pointer;font-size:10.5px;color:var(--text2)">
                        <input type="checkbox" class="six-metric-pub" data-id="<?php echo (int)$met->id; ?>"
                               <?php checked($box['published']); ?> style="width:14px;height:14px;accent-color:var(--success)">
                        Show on the customer's dashboard
                    </label>
                    <!-- Edit/Delete -->
                    <div style="position:absolute;top:8px;right:8px;display:flex;gap:4px">
                        <button class="six-btn six-btn-ghost" style="padding:2px 6px;font-size:10px;color:var(--cyan)" onclick="populateMetricForm(<?php echo $met->id; ?>,'<?php echo esc_js($met->label); ?>','<?php echo esc_js($met->current_value); ?>','<?php echo esc_js($met->previous_value); ?>','<?php echo esc_js($met->target_value); ?>','<?php echo esc_js($met->service_slug); ?>')">Edit</button>
                        <button class="six-btn six-btn-ghost six-delete-metric" style="padding:2px 6px;font-size:10px;color:var(--danger)" data-id="<?php echo (int)$met->id; ?>">Delete</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php
            // Which services can pull live from a connected source. Google Ads is
            // wired now; GA4/Meta slugs will join as those integrations land.
            $auto_sources = array( 'google-ads' => 'Google Ads' );
            $auto_on = get_user_meta( $view_client_id, 'six_metric_auto_' . $slug, true ) === '1';
            ?>
            <?php if( isset($auto_sources[$slug]) ): ?>
            <!-- Auto-from-source: pull this service's metrics straight from the live account -->
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;padding:10px 12px;background:var(--dark4);border:1px solid var(--border);border-radius:10px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:12px;font-weight:600;color:var(--text1)">
                    <input type="checkbox" class="six-metric-auto" data-slug="<?php echo esc_attr($slug); ?>" data-client="<?php echo $view_client_id; ?>" <?php checked($auto_on); ?> style="width:16px;height:16px;accent-color:var(--cyan)">
                    Auto-from-source (<?php echo esc_html($auto_sources[$slug]); ?>)
                </label>
                <span style="font-size:10.5px;color:var(--text3)">On: current + last month pull automatically each visit. Off: enter numbers by hand below.</span>
                <span class="six-metric-auto-msg-<?php echo esc_attr($slug); ?>" style="font-size:11px;margin-left:auto"></span>
            </div>
            <?php endif; ?>

            <?php
            /* ── Waiting for you: figures a Claude session read ───────────
               Two sources of truth meet here. Numbers pulled from a connected
               account, and numbers a Claude session read while doing the work.
               The second kind never reaches the customer on its own — it waits
               until you accept it and set a target. That review is the design,
               not a formality. */
            $pending = class_exists('Six_Tracking') ? Six_Tracking::proposals($view_client_id, 'pending', $slug) : array();
            if ( $pending ): ?>
            <div style="border:1px solid var(--pink);border-radius:10px;overflow:hidden;margin-bottom:12px">
                <div style="padding:9px 12px;background:rgba(255,102,153,0.08);display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <span style="font-size:11.5px;font-weight:700;color:var(--pink)"><?php echo count($pending); ?> figure<?php echo count($pending)===1?'':'s'; ?> waiting for you</span>
                    <span style="font-size:10.5px;color:var(--text3)">Read by a Claude session. The customer does not see these until you accept them.</span>
                </div>
                <div style="display:grid;grid-template-columns:1.6fr 1fr 1fr 1fr auto;gap:6px;padding:7px 12px;border-top:1px solid var(--border);font-size:9.5px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text3)">
                    <div>Metric &amp; where it came from</div>
                    <div>Before</div>
                    <div>Now</div>
                    <div>Target</div>
                    <div></div>
                </div>
                <?php foreach($pending as $pp): ?>
                <div class="prop-row" data-id="<?php echo (int)$pp['id']; ?>" style="display:grid;grid-template-columns:1.6fr 1fr 1fr 1fr auto;gap:6px;align-items:start;padding:9px 12px;border-top:1px solid var(--border)">
                    <div style="min-width:0">
                        <input class="six-input prop-label" value="<?php echo esc_attr($pp['label'] ?: $pp['metric_key']); ?>" style="font-size:12px;padding:6px 8px;width:100%">
                        <div style="font-size:10px;color:var(--text3);margin-top:3px;line-height:1.45">
                            <?php echo esc_html($pp['source'] ?: 'source not stated'); ?>
                            <?php if($pp['period_label']): ?><br><strong style="color:var(--text2)"><?php echo esc_html($pp['period_label']); ?></strong><?php endif; ?>
                            <?php if($pp['note']): ?><br><?php echo esc_html($pp['note']); ?><?php endif; ?>
                        </div>
                    </div>
                    <div><input class="six-input prop-prev" value="<?php echo esc_attr($pp['previous_value']); ?>" placeholder="—" style="font-size:12px;padding:6px 8px;width:100%"></div>
                    <div><input class="six-input prop-cur" value="<?php echo esc_attr($pp['current_value']); ?>" style="font-size:12px;padding:6px 8px;width:100%"></div>
                    <div>
                        <input class="six-input prop-tgt" value="<?php echo esc_attr($pp['suggested_target']); ?>" placeholder="set one" style="font-size:12px;padding:6px 8px;width:100%">
                        <?php if($pp['suggested_target']): ?><div style="font-size:9.5px;color:var(--text3);margin-top:2px">suggested</div><?php endif; ?>
                    </div>
                    <div style="display:flex;gap:4px;align-items:flex-start">
                        <button class="six-btn six-btn-primary six-btn-sm prop-accept" data-client="<?php echo $view_client_id; ?>" style="font-size:11px;padding:7px 10px">Accept</button>
                        <button class="six-btn six-btn-ghost six-btn-sm prop-dismiss" style="font-size:11px;padding:7px 8px;color:var(--text3)" title="Discard this figure">✕</button>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="prop-msg-<?php echo esc_attr($slug); ?>" style="font-size:11px;padding:0 12px 9px"></div>
            </div>
            <?php endif; ?>

            <!-- Reads the connected accounts. Nothing here is generated or
                 estimated by a model: every row comes back with the account it
                 was read from, and if nothing is connected you get told that
                 rather than a plausible-looking number. -->
            <?php
            /* Three things an advisor does to a service, as three equal
               buttons rather than three stacked panels. Everything below the
               metric boxes used to be open at once, so the panel ran to
               several screens and the work log and the task board lived on a
               different tab entirely — which is why they were never used. */
            ?>
            <div class="six-svc-actions" data-slug="<?php echo esc_attr($slug); ?>"
                 style="display:grid;grid-template-columns:repeat(3,1fr);gap:0;border:1px solid var(--border);border-radius:10px;overflow:hidden;margin:4px 0 12px">
                <button type="button" class="six-svc-act" data-act="metrics" data-slug="<?php echo esc_attr($slug); ?>"
                    style="background:transparent;border:0;border-right:1px solid var(--border);color:var(--text2);font-family:inherit;font-size:12px;font-weight:700;padding:11px 8px;cursor:pointer">Add / Update metrics</button>
                <button type="button" class="six-svc-act" data-act="work" data-slug="<?php echo esc_attr($slug); ?>"
                    style="background:transparent;border:0;border-right:1px solid var(--border);color:var(--text2);font-family:inherit;font-size:12px;font-weight:700;padding:11px 8px;cursor:pointer">Log work</button>
                <button type="button" class="six-svc-act" data-act="todo" data-slug="<?php echo esc_attr($slug); ?>"
                    style="background:transparent;border:0;color:var(--text2);font-family:inherit;font-size:12px;font-weight:700;padding:11px 8px;cursor:pointer">To do<?php
                        if(class_exists('Six_Tasks')){
                            $svc_open = 0;
                            foreach(Six_Tasks::all($view_client_id, array('service_slug'=>$slug)) as $st){
                                if($st['status'] !== 'complete') $svc_open++;
                            }
                            if($svc_open) echo ' <span style="font-size:10px;background:rgba(255,102,153,.14);color:var(--pink);padding:1px 7px;border-radius:20px">'.intval($svc_open).'</span>';
                        }
                    ?></button>
            </div>
            <div style="font-size:10.5px;color:var(--text3);margin-bottom:10px">Nothing is connected? Set the account up under <a href="<?php echo $base_url; ?>&ctab=datasources" style="color:var(--cyan)">Data Sources</a> first — GA4 is the most accurate source for visitor numbers on every service.</div>

            <!-- Add metric form for this service -->
            <div class="six-svc-panel" data-panel="metrics" data-slug="<?php echo esc_attr($slug); ?>" style="display:none;background:var(--dark4);border-radius:10px;padding:14px" id="metric-form-<?php echo esc_attr($slug); ?>">
                <div style="font-size:11px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:4px">+ Add / Update Metric</div>
                <div style="font-size:10.5px;color:var(--text3);margin-bottom:10px">Both periods must be the same length, or the comparison flatters. For a metric where lower is better — average position, page load, on-page issues — the target is the number you want to get <em>down</em> to.</div>
                <input type="hidden" class="metric-svc-slug" value="<?php echo esc_attr($slug); ?>">
                <?php /* Every cell carries the same two-line caption under its
                         input, so the four inputs sit on one baseline. Label
                         had no caption, so align-items:end pushed it a line
                         above the others. */ ?>
                <div style="display:grid;grid-template-columns:2fr 1fr 1fr 1fr auto;gap:8px;align-items:end">
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Label</div>
                        <input class="six-input metric-label-<?php echo esc_attr($slug); ?>" placeholder="e.g. Monthly Traffic" style="font-size:12px;padding:7px 10px;width:100%;box-sizing:border-box">
                        <div style="font-size:9.5px;color:var(--text3);margin-top:3px">what the customer sees</div>
                    </div>
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Before</div>
                        <input class="six-input metric-prev-<?php echo esc_attr($slug); ?>" placeholder="310" style="font-size:12px;padding:7px 10px;width:100%;box-sizing:border-box">
                        <div style="font-size:9.5px;color:var(--text3);margin-top:3px">the previous period</div>
                    </div>
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Now</div>
                        <input class="six-input metric-current-<?php echo esc_attr($slug); ?>" placeholder="420" style="font-size:12px;padding:7px 10px;width:100%;box-sizing:border-box">
                        <div style="font-size:9.5px;color:var(--text3);margin-top:3px">what it is today</div>
                    </div>
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Target</div>
                        <input class="six-input metric-target-<?php echo esc_attr($slug); ?>" placeholder="600" style="font-size:12px;padding:7px 10px;width:100%;box-sizing:border-box">
                        <div style="font-size:9.5px;color:var(--text3);margin-top:3px">from the strategy</div>
                    </div>
                    <button class="six-btn six-btn-primary six-btn-sm six-add-metric-svc"
                            data-slug="<?php echo esc_attr($slug); ?>"
                            data-client="<?php echo $view_client_id; ?>"
                            style="font-size:11px;padding:8px 12px">Save</button>
                </div>
                <div class="metric-result-<?php echo esc_attr($slug); ?>" style="font-size:11px;margin-top:6px"></div>
            </div>


            <?php
            /* Log work, per service.
             *
             * It lived under Reports for exactly one release, which was the
             * wrong call: an advisor finishing a service's metrics is the
             * person who knows what was done to that service, and sending
             * them to another tab to record it meant it was not recorded.
             * The entries still roll up into one record per client; this is
             * just where the form is. */
            $wl_proof   = class_exists('Six_Tracking') ? Six_Tracking::proof($view_client_id, $slug) : array();
            $wl_recent  = class_exists('Six_Tracking') ? Six_Tracking::work_log($view_client_id, array('service_slug'=>$slug,'limit'=>12)) : array();
            ?>
            <div class="six-svc-panel" data-panel="work" data-slug="<?php echo esc_attr($slug); ?>" style="display:none;background:var(--dark4);border-radius:10px;padding:14px">
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:4px">
                    <div style="font-size:11px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px">Log work done</div>
                    <?php if($wl_proof): ?>
                    <div style="font-size:10.5px;color:var(--text3)"><?php echo number_format(array_sum(array_column($wl_proof,'deployed'))); ?> live across <?php echo count($wl_proof); ?> categor<?php echo count($wl_proof)===1?'y':'ies'; ?></div>
                    <?php endif; ?>
                </div>
                <div style="font-size:10.5px;color:var(--text3);margin-bottom:10px">Appears on the customer's dashboard under Optimization proof, in this service. Anything Claude changed is already logged — this is for work you or a developer did by hand.</div>
                <input type="hidden" class="wl-slug" value="<?php echo esc_attr($slug); ?>">
                <div style="display:grid;grid-template-columns:1.3fr 2fr 70px auto;gap:8px;align-items:end">
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Category</div>
                        <input class="six-input wl-category" list="wl-cats-<?php echo esc_attr($slug); ?>" placeholder="Title Tags" style="font-size:12px;padding:7px 10px">
                        <datalist id="wl-cats-<?php echo esc_attr($slug); ?>">
                            <?php foreach($wl_proof as $wc): ?><option value="<?php echo esc_attr($wc['category']); ?>"><?php endforeach; ?>
                            <option value="Title Tags"><option value="Meta Descriptions"><option value="Schema Markup">
                            <option value="Page Content"><option value="Internal Links"><option value="Image Alt Text">
                            <option value="Technical Fixes"><option value="Ad Copy"><option value="Negative Keywords">
                            <option value="GBP Posts"><option value="Citations"><option value="Backlinks">
                        </datalist>
                    </div>
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">What you did</div>
                        <input class="six-input wl-title" placeholder="Rewrote the bail hearing page title" style="font-size:12px;padding:7px 10px">
                    </div>
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">How many</div>
                        <input class="six-input wl-count" type="number" min="1" max="500" value="1" style="font-size:12px;padding:7px 10px">
                    </div>
                    <button class="six-btn six-btn-primary six-btn-sm six-log-work" data-slug="<?php echo esc_attr($slug); ?>"
                            data-client="<?php echo $view_client_id; ?>" style="font-size:11px;padding:8px 12px">Log</button>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-top:8px">
                    <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Page or thing changed</div>
                        <input class="six-input wl-entity" placeholder="https://… or campaign name" style="font-size:12px;padding:7px 10px"></div>
                    <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Before</div>
                        <input class="six-input wl-before" placeholder="what it was" style="font-size:12px;padding:7px 10px"></div>
                    <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">After</div>
                        <input class="six-input wl-after" placeholder="what it is now" style="font-size:12px;padding:7px 10px"></div>
                </div>
                <div class="wl-result-<?php echo esc_attr($slug); ?>" style="font-size:11px;margin-top:8px"></div>

                <?php if($wl_recent): ?>
                <div style="margin-top:12px;max-height:230px;overflow:auto;border-top:1px solid var(--border)">
                    <?php foreach($wl_recent as $we): ?>
                    <div style="padding:8px 0;border-bottom:1px solid rgba(255,255,255,0.03);display:flex;gap:10px;align-items:baseline">
                        <div style="font-size:9.5px;color:var(--text3);white-space:nowrap;width:52px"><?php echo esc_html(date_i18n('j M', strtotime($we['performed_at']))); ?></div>
                        <div style="flex:1;min-width:0">
                            <div style="font-size:11.5px"><?php echo esc_html($we['title']); ?></div>
                            <div style="font-size:9.5px;color:var(--text3)">
                                <?php echo esc_html($we['category']); ?>
                                <?php if(!empty($we['entity'])): ?> &middot; <span style="word-break:break-all"><?php echo esc_html($we['entity']); ?></span><?php endif; ?>
                            </div>
                        </div>
                        <div style="font-size:9.5px;color:<?php echo $we['status']==='deployed'?'var(--success)':'var(--text3)'; ?>"><?php echo esc_html($we['status']); ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <?php
            /* The task board for this service only. The whole-engagement view
               was under Reports, which meant a twelve-month plan for three
               services arrived as one undifferentiated list. */
            $svc_tasks  = class_exists('Six_Tasks') ? Six_Tasks::all($view_client_id, array('service_slug'=>$slug)) : array();
            $svc_status = class_exists('Six_Tasks') ? Six_Tasks::STATUSES : array();
            $svc_means  = class_exists('Six_Tasks') ? Six_Tasks::STATUS_MEANS : array();
            $svc_tcol   = array('todo'=>'var(--text3)','client_review'=>'var(--warning)','implementation'=>'var(--cyan)','complete'=>'var(--success)');
            $svc_draft  = 0; foreach($svc_tasks as $st2){ if(empty($st2['published'])) $svc_draft++; }
            /* Two ways through the same rows, because an advisor asks two
               different questions of them: "what is due this month" and
               "where are we on backlinks". A year of work is ninety-odd
               rows; under one heading it is a list nobody reads. */
            $svc_bymonth = array();
            foreach($svc_tasks as $st3){ $svc_bymonth[(int)$st3['month_no']][] = $st3; }
            ksort($svc_bymonth);
            $svc_bycat = array();
            foreach($svc_tasks as $st4){ $svc_bycat[trim($st4['category']) ?: 'Other'][] = $st4; }
            uksort($svc_bycat, function($x,$y){
                if($x==='Other') return 1;
                if($y==='Other') return -1;
                return strcasecmp($x,$y);
            });

            /* What is open in the month we are actually in. This is the
               to-do half of the board: proof of work for the client, a list
               to work from for the advisor. */
            $svc_term = 12;
            $svc_cfg  = get_user_meta($view_client_id, 'six_svc_config_'.$slug, true);
            if (is_array($svc_cfg) && ($svc_cfg['plan_term'] ?? '') === '6') $svc_term = 6;
            $svc_due  = class_exists('Six_Tasks') ? Six_Tasks::month_due($view_client_id, $svc_term) : array('month'=>0,'open'=>array(),'days_left'=>0,'counts'=>array());
            $svc_due_here = array_values(array_filter($svc_due['open'], function($o) use ($slug){ return $o['service_slug'] === $slug; }));
            ?>
            <div class="six-svc-panel" data-panel="todo" data-slug="<?php echo esc_attr($slug); ?>" style="display:none;background:var(--dark4);border-radius:10px;padding:14px">
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:8px">
                    <div style="font-size:11px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px">To do &mdash; <?php echo esc_html($sd_item['name']); ?></div>
                    <?php if($svc_draft): ?>
                    <button class="six-btn six-btn-primary six-btn-sm six-publish-tasks" data-client="<?php echo $view_client_id; ?>" data-service="<?php echo esc_attr($slug); ?>" style="font-size:11px">Publish <?php echo $svc_draft; ?> draft<?php echo $svc_draft===1?'':'s'; ?></button>
                    <?php endif; ?>
                </div>
                <?php
                /* Due this month, and how long is left. A reminder appears
                   three days out — not because three days is special, but
                   because a month-end with four open rows and no warning is
                   how a plan slips a month at a time. */
                if($svc_due_here && $svc_due['days_left'] <= 3):
                    $due_cats = array();
                    foreach($svc_due_here as $o){ $c = trim($o['category']) ?: 'Other'; $due_cats[$c] = ($due_cats[$c] ?? 0) + 1; }
                ?>
                <div style="background:rgba(227,179,65,0.08);border:1px solid rgba(227,179,65,0.35);border-radius:9px;padding:11px 13px;margin-bottom:12px">
                    <div style="font-size:12px;font-weight:700;color:var(--warning);margin-bottom:3px">
                        <?php echo count($svc_due_here); ?> task<?php echo count($svc_due_here)===1?'':'s'; ?> still open in month <?php echo (int)$svc_due['month']; ?><?php
                        echo $svc_due['days_left']===0 ? ', and the month ends today' : ' — '.(int)$svc_due['days_left'].' day'.($svc_due['days_left']===1?'':'s').' left'; ?>
                    </div>
                    <div style="font-size:11px;color:var(--text2);line-height:1.5">
                        <?php
                        $bits = array();
                        foreach($due_cats as $c => $n) $bits[] = esc_html($c).' ('.$n.')';
                        echo implode(' · ', $bits);
                        ?>
                    </div>
                </div>
                <?php elseif($svc_due_here): ?>
                <div style="font-size:11px;color:var(--text3);margin-bottom:10px">
                    <?php echo count($svc_due_here); ?> open in month <?php echo (int)$svc_due['month']; ?> &middot; <?php echo (int)$svc_due['days_left']; ?> days left
                </div>
                <?php endif; ?>

                <?php if(!$svc_tasks): ?>
                <div style="font-size:11.5px;color:var(--text3);line-height:1.6">
                    No plan for this service yet. Tasks appear here once the client approves the strategy and it is turned into a plan — they arrive as a draft so you can fix the dates before anything is published.
                </div>
                <?php else: ?>
                <?php /* Month or category, remembered per service. */ ?>
                <div class="six-tgroup" data-slug="<?php echo esc_attr($slug); ?>" style="display:flex;gap:4px;margin-bottom:8px">
                    <button type="button" class="six-tgroup-btn" data-slug="<?php echo esc_attr($slug); ?>" data-by="month" aria-selected="true">By month</button>
                    <button type="button" class="six-tgroup-btn" data-slug="<?php echo esc_attr($slug); ?>" data-by="category" aria-selected="false">By category</button>
                </div>

                <div class="six-tview" data-slug="<?php echo esc_attr($slug); ?>" data-by="month">
                <?php foreach($svc_bymonth as $mn => $rows):
                    $m_done = 0; foreach($rows as $r2){ if($r2['status']==='complete') $m_done++; }
                    $is_now = ((int)$mn === (int)$svc_due['month']); ?>
                <div style="display:flex;align-items:baseline;gap:8px;margin:10px 0 4px">
                    <span style="font-size:10px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:<?php echo $is_now?'var(--warning)':'var(--text2)'; ?>">Month <?php echo (int)$mn; ?><?php echo $is_now?' · now':''; ?></span>
                    <span style="font-size:10px;color:var(--text3)"><?php echo $m_done; ?> of <?php echo count($rows); ?> done</span>
                </div>
                <?php foreach($rows as $tk): include six_task_row_path(); endforeach; ?>
                <?php endforeach; ?>
                </div>

                <div class="six-tview" data-slug="<?php echo esc_attr($slug); ?>" data-by="category" hidden>
                <?php foreach($svc_bycat as $cat => $rows):
                    $c_done = 0; foreach($rows as $r3){ if($r3['status']==='complete') $c_done++; } ?>
                <div style="display:flex;align-items:baseline;gap:8px;margin:10px 0 4px">
                    <span style="font-size:10px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:var(--text2)"><?php echo esc_html($cat); ?></span>
                    <span style="font-size:10px;color:var(--text3)"><?php echo $c_done; ?> of <?php echo count($rows); ?> done</span>
                </div>
                <?php foreach($rows as $tk): include six_task_row_path(); endforeach; ?>
                <?php endforeach; ?>
                </div>
                <?php endif; ?>


                <div style="border-top:1px solid var(--border);margin-top:12px;padding-top:10px">
                    <div style="display:grid;grid-template-columns:2.4fr 1fr 64px auto;gap:8px;align-items:end">
                        <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Add a task</div>
                            <input class="six-input tk-title" placeholder="Rewrite the bail hearing page title" style="font-size:12px;padding:7px 10px"></div>
                        <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Category</div>
                            <input class="six-input tk-cat" list="tk-cats" placeholder="On-Page" style="font-size:12px;padding:7px 10px"></div>
                        <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Month</div>
                            <input class="six-input tk-month" type="number" min="1" max="24" value="1" style="font-size:12px;padding:7px 10px"></div>
                        <button class="six-btn six-btn-primary six-btn-sm six-add-task" data-slug="<?php echo esc_attr($slug); ?>"
                                data-client="<?php echo $view_client_id; ?>" style="font-size:11px;padding:8px 12px">Add</button>
                    </div>
                    <div class="tk-result-<?php echo esc_attr($slug); ?>" style="font-size:11px;margin-top:7px"></div>
                </div>
            </div>

        </div>
        <?php endif; // active svc ?>
    </div>
    </div><!-- /service pane -->
    <?php endforeach; // one pane per live service ?>
    <?php endif; // any services at all ?>

    <!-- ═══════════════════════ CTAB: STRATEGY ═══════════════════════ -->
    <?php /* 'ai' still answers, so a link an advisor bookmarked still works. */ ?>
    <?php elseif($ctab==='strategy' || $ctab==='ai'): ?>

    <!-- ═══ AI STRATEGIST WORKSPACE ═══════════════════════════════════════ -->
    <div class="six-card" id="ai-strat" data-client="<?php echo intval($view_client_id); ?>" style="margin-bottom:20px;overflow:hidden">
        <style>
        #ai-strat :focus-visible{outline:2px solid var(--cyan);outline-offset:2px;border-radius:8px}
        .ai-inline-form{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:8px;width:100%}
        .ai-inline-form input{flex:1;min-width:160px;border:1px solid var(--border);border-radius:8px;padding:7px 10px;font-size:12.5px;background:var(--dark3);color:var(--text1)}
        </style>
        <div style="padding:14px 18px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <span style="font-size:14px;font-weight:800;color:var(--text1)">AI Strategist</span>
            <span style="font-size:10px;background:rgba(255,102,153,0.12);color:var(--pink);padding:2px 8px;border-radius:10px"><?php echo esc_html($c_biz ?: ($view_client->display_name ?? 'Client')); ?></span>
            <span style="font-size:10.5px;color:var(--text3)">Grounded in this client's data + live DataForSEO</span>
            <div style="margin-left:auto;display:flex;gap:8px;align-items:center">
                <select id="ai-thread-select" class="six-input" aria-label="Load a past conversation" style="font-size:11.5px;padding:6px 8px;max-width:180px"><option value="0">New conversation</option></select>
                <button class="six-btn six-btn-ghost six-btn-sm" id="ai-new-thread" aria-label="Start a new conversation" style="font-size:11px">+ New</button>
            </div>
        </div>

        <!-- Mode quick actions -->
        <div style="padding:12px 18px 6px;display:flex;flex-wrap:wrap;gap:6px">
            <?php
            $ai_modes = array(
                'keywords'    => 'Keyword Research',
                'gads_audit'  => 'Google Ads Audit',
                'seo_audit'   => 'SEO Audit',
                'strategy'    => '90-Day Strategy',
                'performance' => 'Performance Review',
            );
            foreach ( $ai_modes as $mk => $ml ): ?>
            <button class="six-btn six-btn-ghost six-btn-sm ai-mode-btn" data-mode="<?php echo esc_attr($mk); ?>" style="font-size:11px;padding:6px 12px"><?php echo esc_html($ml); ?></button>
            <?php endforeach; ?>
        </div>

        <!-- Transcript -->
        <div id="ai-chat-log" role="log" aria-live="polite" aria-relevant="additions text" aria-label="Conversation with the AI Strategist" style="padding:14px 18px;max-height:520px;overflow-y:auto;display:flex;flex-direction:column;gap:14px">
            <div id="ai-chat-empty" style="text-align:center;padding:26px 10px;color:var(--text3)">
                <div style="font-size:13px;font-weight:600;color:var(--text2);margin-bottom:4px">Ask anything, or pick a mode above</div>
                <div style="font-size:12px;line-height:1.6">The strategist pulls real keyword, SERP and on-page data to analyze Google Ads &amp; SEO, research keywords, and build strategy for this client.</div>
            </div>
        </div>

        <!-- Input -->
        <div style="padding:12px 18px 16px;border-top:1px solid var(--border)">
            <div style="display:flex;gap:8px;align-items:flex-end">
                <label for="ai-input" class="six-sr-only" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0">Message the AI Strategist</label>
                <textarea id="ai-input" rows="2" maxlength="4000" aria-describedby="ai-input-note" placeholder="e.g. What keywords should we target for Google Ads, and what's the budget outlook?" style="flex:1;min-width:0;border:1px solid var(--border);border-radius:10px;padding:10px 12px;font-size:13px;background:var(--dark3);color:var(--text1);resize:vertical;font-family:inherit"></textarea>
                <button class="six-btn six-btn-primary" id="ai-send" style="font-size:13px;padding:11px 18px;white-space:nowrap">Send</button>
            </div>
            <div id="ai-input-note" style="font-size:11px;color:var(--text2);margin-top:6px">Press Ctrl/⌘ + Enter to send. Answers are for you — use “Share with customer” on any answer to send it to the client’s dashboard.</div>
        </div>
    </div>

    <script>
    (function(){
        var root = document.getElementById('ai-strat');
        if(!root || root.dataset.bound) return;
        root.dataset.bound = '1';
        var clientId = parseInt(root.dataset.client,10);
        var log = document.getElementById('ai-chat-log');
        var input = document.getElementById('ai-input');
        var sendBtn = document.getElementById('ai-send');
        var threadSel = document.getElementById('ai-thread-select');
        var state = { threadId:0, mode:'chat', busy:false };

        function esc(s){ return (s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
        // AI chat markdown → HTML via the shared renderer (tables, headings,
        // bold, code, lists) so output is consistent with every other AI surface.
        function md(t){ return window.sixRenderMd ? window.sixRenderMd(t) : esc(t||'').replace(/\n/g,'<br>'); }

        function hideEmpty(){ var e=document.getElementById('ai-chat-empty'); if(e) e.style.display='none'; }

        function addUser(text){
            hideEmpty();
            var d=document.createElement('div');
            d.style.cssText='align-self:flex-end;max-width:82%;background:var(--pink);color:#fff;border-radius:12px 12px 3px 12px;padding:10px 13px;font-size:13px;line-height:1.5;white-space:pre-wrap';
            d.textContent=text;
            log.appendChild(d); log.scrollTop=log.scrollHeight;
        }
        function addTyping(){
            hideEmpty();
            var d=document.createElement('div'); d.id='ai-typing';
            d.style.cssText='align-self:flex-start;color:var(--text3);font-size:12px;padding:8px 4px';
            d.innerHTML='<span class="six-ai-spinner"></span> Analyzing — pulling live data…';
            log.appendChild(d); log.scrollTop=log.scrollHeight;
        }
        function rmTyping(){ var t=document.getElementById('ai-typing'); if(t) t.remove(); }

        function addAssistant(html, meta){
            hideEmpty();
            var wrap=document.createElement('div');
            wrap.style.cssText='align-self:flex-start;max-width:92%;background:var(--dark3);border:1px solid var(--border);border-radius:12px 12px 12px 3px;padding:12px 14px';
            var body=document.createElement('div');
            body.style.cssText='font-size:13px;color:var(--text1);line-height:1.6';
            body.innerHTML=html;
            wrap.appendChild(body);
            if(meta && meta.tools && meta.tools.length){
                var t=document.createElement('div');
                t.style.cssText='font-size:10px;color:var(--text3);margin-top:8px';
                t.textContent='Data pulled: '+meta.tools.join(', ');
                wrap.appendChild(t);
            }
            if(meta && meta.messageId){
                var bar=document.createElement('div');
                bar.style.cssText='display:flex;gap:6px;margin-top:10px;flex-wrap:wrap';
                bar.innerHTML=
                    '<button class="six-btn six-btn-ghost six-btn-sm ai-act" data-act="up" aria-label="Mark this answer helpful" title="Helpful" style="font-size:11px;min-height:36px">👍</button>'+
                    '<button class="six-btn six-btn-ghost six-btn-sm ai-act" data-act="down" aria-label="Mark this answer not helpful" title="Not helpful" style="font-size:11px;min-height:36px">👎</button>'+
                    '<button class="six-btn six-btn-ghost six-btn-sm ai-act" data-act="copy" aria-label="Copy this answer to the clipboard" style="font-size:11px;min-height:36px">Copy</button>'+
                    '<button class="six-btn six-btn-ghost six-btn-sm ai-act" data-act="playbook" aria-label="Save this answer to the playbook library" style="font-size:11px;min-height:36px">Save as playbook</button>'+
                    '<button class="six-btn six-btn-primary six-btn-sm ai-act" data-act="push" aria-label="Share this answer with the customer" style="font-size:11px;min-height:36px">Share with customer</button>'+
                    '<span class="ai-act-msg" role="status" aria-live="polite" style="font-size:11px;color:var(--text2);align-self:center"></span>';
                bar.querySelectorAll('.ai-act').forEach(function(b){
                    b.addEventListener('click',function(){ doAction(b.dataset.act, meta.messageId, bar.querySelector('.ai-act-msg'), body.innerText); });
                });
                wrap.appendChild(bar);
            }
            log.appendChild(wrap); log.scrollTop=log.scrollHeight;
        }

        // Inline, labeled mini-form (replaces native prompt() — no modal, keyboard-friendly)
        function inlineForm(bar, opts){
            if(!bar) return;
            var old=bar.querySelector('.ai-inline-form'); if(old) old.remove();
            var f=document.createElement('div'); f.className='ai-inline-form';
            var id='aif-'+Math.random().toString(36).slice(2,8);
            f.innerHTML='<label for="'+id+'" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)">'+esc(opts.label)+'</label>'+
                '<input id="'+id+'" type="text" maxlength="120" placeholder="'+esc(opts.label)+'" value="'+esc(opts.value||'')+'">'+
                '<button type="button" class="six-btn six-btn-primary six-btn-sm aif-ok" style="font-size:11px;min-height:36px">'+esc(opts.confirmLabel||'Save')+'</button>'+
                '<button type="button" class="six-btn six-btn-ghost six-btn-sm aif-cancel" style="font-size:11px;min-height:36px">Cancel</button>';
            bar.appendChild(f);
            var inp=f.querySelector('input'); inp.focus(); if(opts.value) inp.select();
            function close(){ f.remove(); }
            f.querySelector('.aif-cancel').addEventListener('click',close);
            f.querySelector('.aif-ok').addEventListener('click',function(){ var v=inp.value.trim(); if(opts.required&&!v){ inp.focus(); return; } close(); opts.onConfirm(v); });
            inp.addEventListener('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); f.querySelector('.aif-ok').click(); } else if(e.key==='Escape'){ close(); } });
        }

        function doAction(act, messageId, msgEl, plainText){
            var bar = msgEl ? msgEl.parentNode : null;
            if(act==='up'){
                post({action:'six_ai_rate',message_id:messageId,rating:1}).then(function(){ if(msgEl)msgEl.textContent='Marked helpful'; });
            } else if(act==='down'){
                inlineForm(bar,{label:'What was off? (optional — helps the strategist improve)',confirmLabel:'Send feedback',onConfirm:function(v){
                    if(msgEl)msgEl.textContent='Saving…';
                    post({action:'six_ai_rate',message_id:messageId,rating:-1,note:v}).then(function(){ if(msgEl)msgEl.textContent='Thanks — noted for improvement'; });
                }});
            } else if(act==='copy'){
                var t=plainText||'';
                if(navigator.clipboard&&navigator.clipboard.writeText){ navigator.clipboard.writeText(t).then(function(){ if(msgEl)msgEl.textContent='Copied'; },function(){ if(msgEl)msgEl.textContent='Copy failed'; }); }
                else { try{ var ta=document.createElement('textarea'); ta.value=t; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove(); if(msgEl)msgEl.textContent='Copied'; }catch(e){ if(msgEl)msgEl.textContent='Copy failed'; } }
            } else if(act==='playbook'){
                if(msgEl)msgEl.textContent='Saving…';
                post({action:'six_ai_save_playbook',message_id:messageId}).then(function(r){ if(msgEl)msgEl.textContent=(r&&r.success)?'Saved to playbook library':'Could not save'; });
            } else if(act==='push'){
                inlineForm(bar,{label:'Title shown to the customer',value:'Strategy from your advisor',confirmLabel:'Share',required:true,onConfirm:function(v){
                    if(msgEl)msgEl.textContent='Sharing…';
                    post({action:'six_ai_push_reco',client_id:clientId,message_id:messageId,title:v}).then(function(r){ if(msgEl)msgEl.textContent=(r&&r.success)?'Shared with customer ✓':'Could not share'; });
                }});
            }
        }

        function setBusy(b){
            state.busy=b; sendBtn.disabled=b;
            sendBtn.textContent=b?'Sending…':'Send';
            log.setAttribute('aria-busy', b?'true':'false');
        }
        function send(text){
            if(state.busy) return;
            text=(text||input.value||'').trim();
            if(!text) return;
            setBusy(true); input.value='';
            addUser(text); addTyping();
            var done=false;
            var timer=setTimeout(function(){
                if(done) return; done=true;
                rmTyping(); setBusy(false);
                addAssistant('<span style="color:var(--danger)">This took too long and timed out. Heavy modes (Strategy/Audit) pull a lot of live data — try again, use a lighter question, or check the Anthropic &amp; DataForSEO keys in <strong>6ix Portal → Integrations</strong>.</span>',{});
            }, 175000);
            post({action:'six_ai_send',client_id:clientId,thread_id:state.threadId,mode:state.mode,message:text}).then(function(res){
                if(done) return; done=true; clearTimeout(timer);
                rmTyping(); setBusy(false);
                if(res&&res.success){
                    state.threadId=res.data.thread_id||state.threadId;
                    addAssistant(md(res.data.reply||''),{tools:res.data.tools_used||[],messageId:res.data.message_id});
                    refreshThreads();
                } else {
                    addAssistant('<span style="color:var(--danger)">'+esc((res&&res.data&&(res.data.message||res.data))||'The strategist failed. Check the Anthropic key in 6ix Portal → Integrations.')+'</span>',{});
                }
            }).catch(function(){
                if(done) return; done=true; clearTimeout(timer);
                rmTyping(); setBusy(false);
                addAssistant('<span style="color:var(--danger)">The request failed (network or server error). If it keeps happening, confirm the Anthropic key is set in 6ix Portal → Integrations.</span>',{});
            });
        }

        var starters={
            keywords:'Do professional keyword research for this client: pull real search volumes and expansion ideas, cluster by intent, and recommend a prioritized target keyword list with rationale.',
            gads_audit:'Run a full Google Ads audit and opportunity analysis for this client using real keyword and CPC data. Cover demand, budget outlook, structure, negatives, and expected outcomes.',
            seo_audit:'Run an SEO analysis for this client: on-page signals, the keywords they and competitors rank for, content and technical gaps, prioritized by impact.',
            strategy:'Build a complete 90-day digital marketing strategy for this client, grounded in real data, with monthly milestones, channel mix, budget allocation, KPIs and expected results.',
            performance:'Review this client’s current performance and connected accounts, and recommend concrete next actions and optimizations.'
        };
        root.querySelectorAll('.ai-mode-btn').forEach(function(b){
            b.addEventListener('click',function(){
                state.mode=b.dataset.mode;
                root.querySelectorAll('.ai-mode-btn').forEach(function(x){ x.style.background=''; x.style.color=''; });
                b.style.background='linear-gradient(135deg,#FF6699,#6ACAFD)'; b.style.color='#fff';
                send(starters[b.dataset.mode]||'');
            });
        });

        sendBtn.addEventListener('click',function(){ state.mode='chat'; send(); });
        input.addEventListener('keydown',function(e){ if((e.metaKey||e.ctrlKey)&&e.key==='Enter'){ state.mode='chat'; send(); } });

        document.getElementById('ai-new-thread').addEventListener('click',function(){
            state.threadId=0; threadSel.value='0';
            log.innerHTML='<div id="ai-chat-empty" style="text-align:center;padding:26px 10px;color:var(--text3)"><div style="font-size:13px;font-weight:600;color:var(--text2)">New conversation started</div></div>';
        });

        threadSel.addEventListener('change',function(){
            var tid=parseInt(this.value,10);
            state.threadId=tid;
            if(!tid){ document.getElementById('ai-new-thread').click(); return; }
            log.innerHTML='<div style="color:var(--text3);font-size:12px;padding:10px">Loading…</div>';
            post({action:'six_ai_thread_load',thread_id:tid}).then(function(r){
                log.innerHTML='';
                if(r&&r.success&&r.data.messages){
                    r.data.messages.forEach(function(m){
                        if(m.role==='user') addUser(m.content);
                        else addAssistant(md(m.content),{tools:(m.tools_used||'').split(',').filter(Boolean),messageId:parseInt(m.id,10)});
                    });
                }
            });
        });

        function refreshThreads(){
            post({action:'six_ai_threads',client_id:clientId}).then(function(r){
                if(!(r&&r.success)) return;
                var cur=state.threadId;
                threadSel.innerHTML='<option value="0">New conversation</option>';
                (r.data.threads||[]).forEach(function(t){
                    var o=document.createElement('option'); o.value=t.id; o.textContent=(t.title||'Conversation').slice(0,40);
                    if(parseInt(t.id,10)===cur) o.selected=true;
                    threadSel.appendChild(o);
                });
            });
        }
        // post()/AJAX/NONCE are defined later in the page; defer the initial
        // load until the DOM is ready so they exist.
        if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',refreshThreads); else refreshThreads();
    })();
    </script>

    <!-- Active recommendations with edit/delete -->
    <?php if(!empty($c_ai_pending)): ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;justify-content:space-between">
            <span style="font-size:13px;font-weight:700">Active Recommendations <span style="font-size:11px;color:var(--pink);background:rgba(255,102,153,0.1);padding:2px 8px;border-radius:10px;margin-left:4px"><?php echo count($c_ai_pending); ?></span></span>
        </div>
        <?php foreach($c_ai_pending as $rec):
            $pr=$rec->priority??'medium';
            $pr_color=$pr==='high'?'var(--danger)':($pr==='medium'?'var(--warning)':'var(--success)');
        ?>
        <div id="adv-rec-<?php echo $rec->id; ?>" style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.04);min-width:0">
            <div style="display:flex;align-items:flex-start;gap:10px;flex-wrap:wrap">
                <div style="flex:1;min-width:0">
                    <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap">
                        <span style="font-size:13px;font-weight:700"><?php echo esc_html($rec->title); ?></span>
                        <span style="font-size:9px;font-weight:700;text-transform:uppercase;color:<?php echo $pr_color; ?>;background:<?php echo $pr_color; ?>15;padding:2px 7px;border-radius:8px"><?php echo esc_html($pr); ?></span>
                        <span style="font-size:10px;color:var(--text3)"><?php echo esc_html($rec->source??''); ?></span>
                    </div>
                    <div style="font-size:12px;color:var(--text2);line-height:1.65;word-wrap:break-word"><?php echo esc_html($rec->description); ?></div>
                </div>
                <div style="display:flex;gap:6px;flex-shrink:0">
                    <button class="six-btn six-btn-ghost six-btn-sm six-adv-edit-rec" data-rec-id="<?php echo $rec->id; ?>"
                            data-title="<?php echo esc_attr($rec->title); ?>"
                            data-desc="<?php echo esc_attr($rec->description); ?>"
                            style="font-size:11px;color:var(--cyan)">Edit</button>
                    <button class="six-btn six-btn-ghost six-btn-sm six-adv-delete-rec" data-rec-id="<?php echo $rec->id; ?>" style="font-size:11px;color:var(--danger)">Delete</button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Approved recs -->
    <?php if(!empty($c_ai_approved)): ?>
    <div style="background:var(--dark2);border:1px solid rgba(86,211,100,0.15);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05)">
            <span style="font-size:13px;font-weight:700;color:var(--success)">Approved by Client <span style="font-size:11px;color:var(--text3);font-weight:400">(<?php echo count($c_ai_approved); ?>)</span></span>
        </div>
        <?php foreach($c_ai_approved as $rec): ?>
        <div style="padding:12px 18px;border-bottom:1px solid rgba(255,255,255,0.04);min-width:0">
            <div style="font-size:12px;font-weight:600;margin-bottom:2px"><?php echo esc_html($rec->title); ?></div>
            <div style="font-size:11px;color:var(--text3);word-wrap:break-word"><?php echo esc_html(substr($rec->description,0,120)); ?>…</div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Add recommendation manually -->
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:16px 18px">
        <div style="font-size:12px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:12px">+ Manual Recommendation</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
            <div>
                <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Title</div>
                <input class="six-input" id="rec-title" placeholder="e.g. Increase Google Ads Budget" style="font-size:12px">
            </div>
            <div>
                <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Priority</div>
                <select class="six-input" id="rec-priority" style="font-size:12px">
                    <option value="high"> High</option>
                    <option value="medium" selected> Medium</option>
                    <option value="low"> Low</option>
                </select>
            </div>
        </div>
        <div style="margin-bottom:10px">
            <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Description</div>
            <textarea class="six-input" id="rec-desc" rows="3" placeholder="Detailed recommendation…" style="font-size:12px;resize:vertical"></textarea>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <div style="flex:1">
                <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Action Label (optional)</div>
                <input class="six-input" id="rec-action" placeholder="e.g. Approve Budget Increase" style="font-size:12px">
            </div>
            <button class="six-btn six-btn-primary six-btn-sm" id="six-add-rec-btn" data-client="<?php echo $view_client_id; ?>" style="font-size:11px;align-self:flex-end;padding:9px 16px">Send Recommendation</button>
        </div>
        <div id="rec-result" style="font-size:12px;margin-top:8px"></div>
    </div>

    <!-- ═══════════════════════ CTAB: DATA SOURCES ═══════════════════════ -->
    <?php elseif($ctab==='datasources'): ?>

    <?php
        // Connection completeness — one number so the advisor knows what's live.
        $ds_sources = array(
            'Website / domain'        => (bool) $c_domain,
            'Google Ads'              => (bool) $c_gads,
            'Google Analytics 4'      => (bool) $c_ga4_id,
            'Search Console'          => (bool) $c_gsc_site,
            'Meta Ads'                => (bool) $c_meta_account,
            'GMB' => (bool) $c_gbp_loc,
        );
        $ds_done  = count(array_filter($ds_sources));
        $ds_total = count($ds_sources);
        $ds_pct   = $ds_total ? round($ds_done / $ds_total * 100) : 0;
    ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:16px 18px;margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:10px">
            <div>
                <div style="font-size:14px;font-weight:700;color:var(--text1)">Connect this client's accounts</div>
                <div style="font-size:12px;color:var(--text3);margin-top:2px">Add each ID once — the AI Strategist, SEO tools and live analytics all read from here automatically.</div>
            </div>
            <div style="font-size:13px;font-weight:700;color:<?php echo $ds_done===$ds_total?'var(--success)':'var(--text2)'; ?>;white-space:nowrap"><?php echo $ds_done; ?> of <?php echo $ds_total; ?> connected</div>
        </div>
        <div style="height:8px;background:rgba(255,255,255,0.06);border-radius:6px;overflow:hidden">
            <div style="height:100%;width:<?php echo $ds_pct; ?>%;background:linear-gradient(90deg,#FF6699,#6ACAFD);border-radius:6px"></div>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:12px">
            <?php foreach($ds_sources as $lbl=>$ok): ?>
            <span style="font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;background:<?php echo $ok?'rgba(86,211,100,0.12)':'rgba(255,255,255,0.05)'; ?>;color:<?php echo $ok?'var(--success)':'var(--text3)'; ?>"><?php echo $ok?'●':'○'; ?> <?php echo esc_html($lbl); ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">

        <!-- Website / Domain + Target market (powers SEO + keyword tools) -->
        <div style="background:var(--dark2);border:1px solid rgba(106,202,253,0.25);border-radius:14px;overflow:hidden;grid-column:1 / -1">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:13px;font-weight:700">Website &amp; target market</span>
                <?php if($c_domain): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● Set</span><?php endif; ?>
                <span style="font-size:10px;color:var(--text3);margin-left:auto">Powers SEO analysis, competitor &amp; on-page tools, keyword research</span>
            </div>
            <div style="padding:14px 18px">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:10px">
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Website / domain</div>
                        <input class="six-input" id="ds-domain" value="<?php echo esc_attr($c_domain); ?>" placeholder="clientsite.com" style="font-size:12px;font-family:monospace">
                        <div style="font-size:10px;color:var(--text3);margin-top:3px">Bare domain — scheme and www are removed automatically.</div>
                    </div>
                    <div>
                        <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Default target market</div>
                        <input class="six-input" id="ds-tloc" value="<?php echo esc_attr($c_tloc); ?>" placeholder="Toronto, Ontario, Canada" style="font-size:12px">
                        <div style="font-size:10px;color:var(--text3);margin-top:3px">Location keyword research defaults to (falls back to United States).</div>
                    </div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="six-btn six-btn-primary six-btn-sm six-ds-adv-save" data-key="six_client_domain" data-input="ds-domain" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save domain</button>
                    <button class="six-btn six-btn-ghost six-btn-sm six-ds-adv-save" data-key="six_target_location" data-input="ds-tloc" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save market</button>
                    <?php if($c_domain): ?><button class="six-btn six-btn-ghost six-btn-sm six-ds-test" data-source="dataforseo" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Test SEO data</button><?php endif; ?>
                </div>
                <div class="six-ds-adv-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <!-- Google Ads -->
        <div style="background:var(--dark2);border:1px solid rgba(66,133,244,0.2);border-radius:14px;overflow:hidden">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:16px"></span>
                <span style="font-size:13px;font-weight:700">Google Ads</span>
                <?php if($c_gads): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● Connected</span><?php endif; ?>
            </div>
            <div style="padding:14px 18px">
                <?php if(!$mcc_configured): ?>
                <div style="font-size:12px;color:var(--text3);margin-bottom:10px"> <a href="?tab=gads" style="color:var(--warning)">Configure MCC credentials first →</a></div>
                <?php endif; ?>
                <div style="margin-bottom:10px">
                    <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Customer ID</div>
                    <input class="six-input" id="gads-cid" value="<?php echo esc_attr($c_gads); ?>" placeholder="123-456-7890" style="font-size:12px;font-family:monospace">
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                    <button class="six-btn six-btn-primary six-btn-sm" id="save-gads-cid" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save & Connect</button>
                    <?php if($c_gads): ?>
                    <button class="six-btn six-btn-ghost six-btn-sm six-ds-test" data-source="gads" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Test connection</button>
                    <?php endif; ?>
                </div>
                <?php if($c_gads): ?>
                <!-- Date-range viewer: pull live campaign metrics by calendar month / all-time -->
                <div style="margin-top:12px;padding-top:12px;border-top:1px solid rgba(255,255,255,0.05)">
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                        <select class="six-input" id="gads-range" style="font-size:11px;width:auto;padding:6px 8px">
                            <option value="THIS_MONTH">This month</option>
                            <option value="LAST_MONTH">Last month</option>
                            <option value="LAST_30_DAYS">Last 30 days</option>
                            <option value="LAST_7_DAYS">Last 7 days</option>
                            <option value="ALL_TIME">All time</option>
                            <option value="__custom">Custom range…</option>
                        </select>
                        <input type="date" class="six-input" id="gads-range-from" style="font-size:11px;width:auto;padding:6px 8px;display:none">
                        <input type="date" class="six-input" id="gads-range-to" style="font-size:11px;width:auto;padding:6px 8px;display:none">
                        <button class="six-btn six-btn-ghost six-btn-sm" id="sync-gads-now" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">↻ Refresh now</button>
                        <?php if($c_sync): ?><span style="font-size:11px;color:var(--text3);align-self:center" id="gads-last-sync">Last synced <?php echo human_time_diff(strtotime($c_sync),time()); ?> ago</span><?php endif; ?>
                    </div>
                    <div id="gads-metrics" style="margin-top:10px"></div>
                </div>
                <?php endif; ?>
                <div id="gads-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <!-- Google Analytics 4 -->
        <div style="background:var(--dark2);border:1px solid rgba(66,133,244,0.2);border-radius:14px;overflow:hidden">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:16px"></span>
                <span style="font-size:13px;font-weight:700">Google Analytics 4</span>
                <?php if($c_ga4_id): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● Connected</span><?php endif; ?>
            </div>
            <div style="padding:14px 18px">
                <div style="margin-bottom:10px">
                    <div style="font-size:10px;color:var(--text3);margin-bottom:4px">GA4 Property ID</div>
                    <input class="six-input" id="ga4-property-id" value="<?php echo esc_attr($c_ga4_id); ?>" placeholder="123456789" style="font-size:12px;font-family:monospace">
                    <div style="font-size:10px;color:var(--text3);margin-top:3px">9-digit number from GA4 Admin → Property Settings</div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="six-btn six-btn-primary six-btn-sm" id="save-ga4-id" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save Property ID</button>
                    <?php if($c_ga4_id): ?><button class="six-btn six-btn-ghost six-btn-sm six-ds-test" data-source="ga4" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Test connection</button><?php endif; ?>
                </div>
                <div id="ga4-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <!-- Meta Ads -->
        <div style="background:var(--dark2);border:1px solid rgba(24,119,242,0.2);border-radius:14px;overflow:hidden">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:16px"></span>
                <span style="font-size:13px;font-weight:700">Meta Ads</span>
                <?php if($c_meta_account): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● Connected</span><?php endif; ?>
            </div>
            <div style="padding:14px 18px">
                <div style="margin-bottom:10px">
                    <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Ad Account ID</div>
                    <input class="six-input" id="meta-account-id" value="<?php echo esc_attr($c_meta_account); ?>" placeholder="act_1234567890" style="font-size:12px;font-family:monospace">
                    <div style="font-size:10px;color:var(--text3);margin-top:3px">That's all we need — the agency System User token reads this account's insights. Found in Ads Manager (act_XXXXXXXX).</div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="six-btn six-btn-primary six-btn-sm" id="save-meta-ids" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save Meta IDs</button>
                    <?php if($c_meta_account): ?><button class="six-btn six-btn-ghost six-btn-sm six-ds-test" data-source="meta" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Test connection</button><?php endif; ?>
                </div>
                <div id="meta-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <!-- GMB -->
        <div style="background:var(--dark2);border:1px solid rgba(251,188,5,0.2);border-radius:14px;overflow:hidden">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:13px;font-weight:700">GMB</span>
                <?php if($c_gbp_loc): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● Connected</span><?php endif; ?>
            </div>
            <div style="padding:14px 18px">
                <div style="margin-bottom:10px">
                    <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Business name / Location ID</div>
                    <input class="six-input" id="gbp-location-id" value="<?php echo esc_attr($c_gbp_loc); ?>" placeholder="Provided by the client" style="font-size:12px">
                </div>
                <button class="six-btn six-btn-primary six-btn-sm six-ds-adv-save" data-key="six_gbp_location_id" data-input="gbp-location-id" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save</button>
                <div class="six-ds-adv-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <!-- BrightLocal -->
        <div style="background:var(--dark2);border:1px solid rgba(255,102,153,0.2);border-radius:14px;overflow:hidden">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:13px;font-weight:700">BrightLocal location</span>
                <?php if($c_bl_loc): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">&#9679; Connected</span><?php endif; ?>
            </div>
            <div style="padding:14px 18px">
                <div style="font-size:11px;color:var(--text3);line-height:1.5;margin-bottom:10px">
                    Pull Metrics on the Google Business service reads the local rank grid for this location. Without it there is nothing to read.
                </div>
                <div style="margin-bottom:10px">
                    <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Location ID</div>
                    <input class="six-input" id="bl-location-id" value="<?php echo esc_attr($c_bl_loc); ?>" placeholder="4201430" style="font-size:12px;font-family:monospace">
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="six-btn six-btn-primary six-btn-sm six-ds-adv-save" data-key="six_bl_location_id" data-input="bl-location-id" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save</button>
                    <?php /* Nobody should have to go and find a numeric id in
                             another product's admin. This asks BrightLocal which
                             locations the account holds and matches on the
                             client's own domain. */ ?>
                    <button class="six-btn six-btn-ghost six-btn-sm" id="bl-find" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Find this client&rsquo;s location</button>
                </div>
                <div id="bl-find-result" style="margin-top:8px;font-size:12px"></div>
                <div class="six-ds-adv-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <!-- Google Search Console -->
        <div style="background:var(--dark2);border:1px solid rgba(66,133,244,0.2);border-radius:14px;overflow:hidden">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px">
                <span style="font-size:13px;font-weight:700">Google Search Console</span>
                <?php if($c_gsc_site): ?><span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● Connected</span><?php endif; ?>
            </div>
            <div style="padding:14px 18px">
                <div style="margin-bottom:10px">
                    <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Verified site / domain</div>
                    <input class="six-input" id="gsc-site" value="<?php echo esc_attr($c_gsc_site); ?>" placeholder="yoursite.com" style="font-size:12px;font-family:monospace">
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="six-btn six-btn-primary six-btn-sm six-ds-adv-save" data-key="six_gsc_site" data-input="gsc-site" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save</button>
                    <?php if($c_gsc_site): ?><button class="six-btn six-btn-ghost six-btn-sm six-ds-test" data-source="gsc" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Test connection</button><?php endif; ?>
                    <!-- Asks Google which properties this service account can
                         actually read. A Search Console identifier is a literal
                         string, so guessing its shape is how an afternoon gets
                         lost to a 403 that means "no such property for you". -->
                    <button class="six-btn six-btn-ghost six-btn-sm" id="gsc-list" style="font-size:11px">Show properties we can read</button>
                </div>
                <div class="six-ds-adv-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

        <?php
        /* ── Daily history ───────────────────────────────────────────────
           The visitors chart and every before/after depend on this table
           having rows in it, and it is filled by a WP-Cron job — which only
           fires when somebody visits the site. On a portal nobody browses,
           the chart silently keeps its old modelled view and there is no way
           to tell a broken feature from one that has no data yet. So: say
           what is there, and give a button. */
        $trk_first = class_exists('Six_Tracking') ? Six_Tracking::measurement_started($view_client_id) : '';
        $trk_start = class_exists('Six_Tracking') ? Six_Tracking::engagement_start($view_client_id) : '';
        $trk_days  = 0; $trk_before = 0;
        if ( class_exists('Six_Tracking') ) {
            foreach ( array('gsc_clicks','organic_sessions') as $mk ) {
                $rows = Six_Tracking::daily($view_client_id, $mk, 480);
                if ( count($rows) > $trk_days ) {
                    $trk_days = count($rows);
                    $trk_before = 0;
                    foreach ( $rows as $d ) if ( $trk_start && $d['date'] < $trk_start ) $trk_before++;
                }
            }
        }
        $trk_ok = $trk_days >= 7;
        $fit_ok = class_exists('Six_Tracking') && $trk_before >= Six_Tracking::MIN_FIT_POINTS;
        ?>
        <div style="background:var(--dark2);border:1px solid <?php echo $trk_ok ? 'rgba(86,211,100,0.25)' : 'rgba(227,179,65,0.35)'; ?>;border-radius:14px;overflow:hidden;grid-column:1/-1">
            <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05);display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <span style="font-size:13px;font-weight:700">Daily history</span>
                <?php if($trk_ok): ?>
                    <span style="font-size:10px;background:rgba(86,211,100,0.1);color:var(--success);padding:2px 8px;border-radius:10px;font-weight:700">● <?php echo (int)$trk_days; ?> days recorded</span>
                <?php else: ?>
                    <span style="font-size:10px;background:rgba(227,179,65,0.12);color:var(--warning);padding:2px 8px;border-radius:10px;font-weight:700">● Not collected yet</span>
                <?php endif; ?>
                <span style="font-size:10.5px;color:var(--text3);margin-left:auto">Feeds the customer's visitors chart and every before/after comparison.</span>
            </div>
            <div style="padding:14px 18px">
                <?php if(!$trk_ok): ?>
                <div style="font-size:12px;color:var(--text2);margin-bottom:10px;line-height:1.55">
                    Nothing has been recorded day by day for this client yet, so the customer's visitors chart is still showing the old estimated view.
                    Connect Search Console or GA4 above, then run the backfill — it reaches back about 16 months, which is what makes the
                    &ldquo;where you were heading without us&rdquo; line possible at all.
                </div>
                <?php else: ?>
                <div style="font-size:12px;color:var(--text2);margin-bottom:10px;line-height:1.55">
                    <?php echo (int)$trk_days; ?> days recorded<?php if($trk_first): ?>, from <?php echo esc_html(date_i18n('j M Y', strtotime($trk_first))); ?><?php endif; ?>.
                    <?php if($trk_start): ?>Work started <?php echo esc_html(date_i18n('j M Y', strtotime($trk_start))); ?>.<?php endif; ?>
                    <br>
                    <?php if($fit_ok): ?>
                        <span style="color:var(--success)">✓ The &ldquo;without us&rdquo; comparison can be drawn — <?php echo (int)$trk_before; ?> days of history from before the work began.</span>
                    <?php else: ?>
                        <span style="color:var(--warning)">Only <?php echo (int)$trk_before; ?> day<?php echo $trk_before===1?'':'s'; ?> of history from before the work began, so the chart shows the measured line alone. <?php echo class_exists('Six_Tracking') ? Six_Tracking::MIN_FIT_POINTS : 14; ?> are needed before a trend can honestly be fitted — run the backfill if you have not.</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php
                /* The day work began. Without it there is no day to compare
                   either side of, so the customer's chart draws one line —
                   and no amount of backfilling changes that, because the
                   date used to be derived from the first reading, which
                   guaranteed nothing sat before it. One box, and it says
                   where the current date came from. */
                $es_src = class_exists('Six_Tracking') ? Six_Tracking::engagement_start_source($view_client_id) : 'none';
                ?>
                <div style="background:var(--dark4);border-radius:10px;padding:12px 14px;margin-bottom:12px">
                    <div style="font-size:10px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:var(--text3);margin-bottom:6px">Day work began</div>
                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                        <input type="date" class="six-input" id="six-start-date" value="<?php echo esc_attr($trk_start); ?>"
                               style="font-size:12px;padding:7px 10px;max-width:190px">
                        <button class="six-btn six-btn-primary six-btn-sm" id="six-save-start" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Save</button>
                        <span style="font-size:10.5px;color:var(--text3)">
                            <?php if($es_src==='manual'): ?>Set by hand. Clear the box to fall back to the approval date.
                            <?php elseif($es_src==='approval'): ?>Taken from the date the service was approved.
                            <?php else: ?><span style="color:var(--warning)">Not set — the customer's chart cannot draw the comparison line without it.</span><?php endif; ?>
                        </span>
                    </div>
                    <div id="six-start-result" style="font-size:11px;margin-top:7px"></div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="six-btn six-btn-primary six-btn-sm six-sync-tracking" data-client="<?php echo $view_client_id; ?>" data-backfill="1" style="font-size:11px">Backfill all history</button>
                    <button class="six-btn six-btn-ghost six-btn-sm six-sync-tracking" data-client="<?php echo $view_client_id; ?>" style="font-size:11px">Sync recent only</button>
                </div>
                <div class="six-ds-adv-result" style="margin-top:8px;font-size:12px"></div>
            </div>
        </div>

    </div>
    <script>
    (function(){
        var sb=document.getElementById('six-save-start');
        if(sb) sb.addEventListener('click',function(){
            var box=document.getElementById('six-start-result');
            var inp=document.getElementById('six-start-date');
            sb.disabled=true; sb.textContent='Saving…';
            post({action:'six_set_engagement_start', client_id:sb.dataset.client, date:inp?inp.value:''})
            .then(function(r){
                sb.disabled=false; sb.textContent='Save';
                if(r&&r.success){
                    var d=r.data||{};
                    box.style.color=d.ok?'var(--success)':'var(--warning)';
                    box.textContent=d.message||'Saved.';
                } else {
                    box.style.color='var(--danger)';
                    box.textContent=(r&&r.data)||'Could not save it. Nothing was changed.';
                }
            }).catch(function(){
                sb.disabled=false; sb.textContent='Save';
                box.style.color='var(--danger)';
                box.textContent='Could not reach the server. Nothing was changed.';
            });
        });
        function resultEl(btn){
            // Nearest result box within this card.
            var card=btn.closest('div[style*="border-radius:14px"]')||btn.parentNode;
            return card.querySelector('.six-ds-adv-result')||btn.parentNode.querySelector('.six-ds-adv-result');
        }
        // Backfill or refresh the daily history. Reports per source, because
        // "nothing came back" and "Search Console says you cannot read that
        // property" need different responses from the advisor.
        document.querySelectorAll('.six-sync-tracking').forEach(function(btn){
            btn.addEventListener('click',function(){
                var out=resultEl(btn), label=btn.textContent, full=btn.dataset.backfill?1:0;
                btn.disabled=true; btn.textContent=full?'Backfilling…':'Syncing…';
                if(out){out.style.color='var(--text3)';out.textContent=full?'Reaching back through Search Console and GA4. This can take a minute.':'Reading the last 30 days…';}
                post({action:'six_sync_tracking',client_id:btn.dataset.client,backfill:full}).then(function(res){
                    btn.disabled=false; btn.textContent=label;
                    if(!out) return;
                    var d=res&&res.data;
                    if(res&&res.success&&d){
                        var got=(d.daily_rows||0)+(d.page_rows||0);
                        out.style.color=got?'var(--success)':'var(--warning)';
                        var html=(d.message||'Done.');
                        if(d.fit_note) html+='<div style="color:var(--text3);margin-top:4px">'+d.fit_note+'</div>';
                        if(d.notes&&d.notes.length) html+='<div style="color:var(--text3);margin-top:4px">'+d.notes.join('<br>')+'</div>';
                        if(got) html+='<div style="color:var(--text3);margin-top:4px">Reload to see it on the chart.</div>';
                        out.innerHTML=html;
                    } else {
                        out.style.color='var(--danger)';
                        out.textContent=(d&&(d.message||d))||'Could not sync. Nothing was changed.';
                    }
                }).catch(function(){
                    btn.disabled=false; btn.textContent=label;
                    if(out){out.style.color='var(--danger)';out.textContent='Could not reach the server. Nothing was changed.';}
                });
            });
        });
        document.querySelectorAll('.six-ds-adv-save').forEach(function(btn){
            btn.addEventListener('click',function(){
                var key=btn.dataset.key, inp=document.getElementById(btn.dataset.input), out=resultEl(btn);
                btn.disabled=true; if(out){out.style.color='var(--text3)';out.textContent='Saving…';}
                post({action:'six_save_client_datasource',client_id:btn.dataset.client,key:key,value:(inp&&inp.value||'').trim()}).then(function(res){
                    btn.disabled=false;
                    if(out){ out.style.color=(res&&res.success)?'var(--success)':'var(--danger)'; out.textContent=(res&&res.success)?'Saved':((res&&res.data)||'Could not save'); }
                }).catch(function(){ btn.disabled=false; if(out){out.style.color='var(--danger)';out.textContent='Network error';} });
            });
        });
        document.querySelectorAll('.six-ds-test').forEach(function(btn){
            btn.addEventListener('click',function(){
                var out=resultEl(btn)||document.getElementById(btn.dataset.source+'-result');
                var label=btn.textContent; btn.disabled=true; btn.textContent='Testing…';
                if(out){out.style.color='var(--text3)';out.textContent='Checking live connection…';}
                post({action:'six_test_client_datasource',client_id:btn.dataset.client,source:btn.dataset.source}).then(function(res){
                    btn.disabled=false; btn.textContent=label;
                    if(out){ out.style.color=(res&&res.success)?'var(--success)':'var(--danger)'; out.textContent=(res&&((res.data&&res.data.message)||res.data))||'Test failed'; }
                }).catch(function(){ btn.disabled=false; btn.textContent=label; if(out){out.style.color='var(--danger)';out.textContent='Network error';} });
            });
        });

        // Lists the Search Console properties the service account can read,
        // and offers each one as a click so the exact identifier gets saved
        // rather than retyped. Clicking fills the box; Save still commits.
        var gscList=document.getElementById('gsc-list');
        if(gscList) gscList.addEventListener('click',function(){
            var out=resultEl(gscList); var label=this.textContent; var self=this;
            self.disabled=true; self.textContent='Asking Google…';
            if(out){out.style.color='var(--text3)';out.textContent='Listing properties…';}
            post({action:'six_gsc_list_sites'}).then(function(res){
                self.disabled=false; self.textContent=label;
                if(!out) return;
                if(!(res&&res.success)){ out.style.color='var(--danger)'; out.textContent=(res&&((res.data&&res.data.message)||res.data))||'Could not list properties.'; return; }
                var sites=(res.data&&res.data.sites)||[];
                if(!sites.length){ out.style.color='var(--warning)'; out.textContent='The service account can see no Search Console properties at all.'; return; }
                out.style.color='var(--text2)';
                out.innerHTML='<div style="margin-bottom:6px">Click one to use it — these identifiers are literal:</div>'
                    +sites.map(function(s){
                        var e=String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
                        return '<div><button type="button" class="gsc-pick" data-site="'+e+'" style="background:none;border:none;padding:2px 0;color:var(--cyan);cursor:pointer;font-family:monospace;font-size:11.5px">'+e+'</button></div>';
                    }).join('');
                out.querySelectorAll('.gsc-pick').forEach(function(b){
                    b.addEventListener('click',function(){
                        var box=document.getElementById('gsc-site');
                        if(box){ box.value=this.dataset.site; box.focus(); }
                        out.insertAdjacentHTML('beforeend','<div style="color:var(--warning);margin-top:6px">Filled in — press Save to store it.</div>');
                    });
                });
            }).catch(function(){ self.disabled=false; self.textContent=label; if(out){out.style.color='var(--danger)';out.textContent='Network error';} });
        });
    })();
    </script>

    <!-- ═══════════════════════ CTAB: CLIENT PROFILE ═══════════════════════ -->
    <?php elseif($ctab==='profile'): ?>

    <div id="adv-profile-saved" style="display:none;background:rgba(86,211,100,0.1);border:1px solid rgba(86,211,100,0.3);color:var(--success);padding:12px 16px;border-radius:8px;margin-bottom:14px;font-size:13px">Profile updated.</div>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">
        <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px">
            <div style="font-size:12px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:14px">Personal Information</div>
            <div style="display:flex;flex-direction:column;gap:10px">
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">First Name</div><input class="six-input" id="adv-prof-first" value="<?php echo esc_attr($c_checkout->first_name??$view_client->first_name??get_user_meta($view_client_id,'first_name',true)??''); ?>" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Last Name</div><input class="six-input" id="adv-prof-last" value="<?php echo esc_attr($c_checkout->last_name??$view_client->last_name??get_user_meta($view_client_id,'last_name',true)??''); ?>" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Email</div><input class="six-input" value="<?php echo esc_attr($view_client->user_email); ?>" style="font-size:12px;opacity:0.5" readonly></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Phone</div><input class="six-input" id="adv-prof-phone" value="<?php echo esc_attr(get_user_meta($view_client_id,'billing_phone',true)); ?>" style="font-size:12px"></div>
            </div>
        </div>
        <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px">
            <div style="font-size:12px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:14px">Business Information</div>
            <div style="display:flex;flex-direction:column;gap:10px">
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Business Name</div><input class="six-input" id="adv-prof-biz" value="<?php echo esc_attr($c_biz); ?>" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Website</div><input class="six-input" id="adv-prof-website" value="<?php echo esc_attr($c_website); ?>" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Industry</div><input class="six-input" id="adv-prof-industry" value="<?php echo esc_attr($c_industry); ?>" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Address</div><input class="six-input" id="adv-prof-address" value="<?php echo esc_attr($c_address?:$c_location); ?>" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Years in Business</div><input class="six-input" id="adv-prof-years" value="<?php echo esc_attr($c_years); ?>" style="font-size:12px"></div>
            </div>
        </div>
    </div>

    <!-- ── Payment Method (advisor can add a card for the customer) ──────── -->
    <?php
        $c_pm = get_user_meta($view_client_id,'six_stripe_payment_method',true);
        $c_card_brand = 'Card'; $c_card_last4 = '';
        if ($c_pm && class_exists('Six_Stripe')) {
            try { $pmd = Six_Stripe::get_payment_method_details($c_pm);
                if (is_array($pmd) && !empty($pmd['card'])) { $c_card_brand = ucfirst($pmd['card']['brand'] ?? 'Card'); $c_card_last4 = $pmd['card']['last4'] ?? ''; }
            } catch (\Throwable $e) {}
        }
        $stripe_ready = (bool) get_option('six_stripe_publishable_key','');
    ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px;margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
            <div>
                <div style="font-size:12px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px">Payment Method</div>
                <div id="adv-card-state" style="font-size:13px;color:var(--text1);margin-top:6px">
                    <?php if($c_pm): ?><span style="font-weight:600"><?php echo esc_html($c_card_brand); ?></span> <?php echo $c_card_last4 ? '•••• '.esc_html($c_card_last4) : 'on file'; ?> <span style="font-size:11px;color:var(--success);margin-left:6px">● Saved</span>
                    <?php else: ?><span style="color:var(--text3)">No card on file. Add one for clients who requested a call instead of completing checkout.</span><?php endif; ?>
                </div>
            </div>
            <?php if($stripe_ready): ?>
            <button class="six-btn six-btn-primary six-btn-sm" id="adv-add-card-btn" data-client="<?php echo $view_client_id; ?>" style="font-size:12px;white-space:nowrap"><?php echo $c_pm ? 'Update card' : '+ Add card for customer'; ?></button>
            <?php else: ?>
            <span style="font-size:11px;color:var(--warning)">Add Stripe keys in Integrations to enable.</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Onboarding Questionnaire (moved from its own tab) ──────────── -->
    <div style="font-size:12px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin:4px 0 12px">Onboarding Questionnaire</div>

    <?php
    // Helper to render a field row — only show if value is non-empty
    function adv_qrow($label, $value, $full=false){
        if(!$value||$value==='—') return;
        $style = $full ? 'grid-column:1/-1' : '';
        echo '<div style="'.$style.'">';
        echo '<div style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.6px;color:var(--text3);margin-bottom:4px">'.esc_html($label).'</div>';
        echo '<div style="font-size:13px;color:var(--text1);line-height:1.5;word-break:break-word">'.nl2br(esc_html($value)).'</div>';
        echo '</div>';
    }
    function adv_qsec($title, $icon_path=''){
        echo '<div style="display:flex;align-items:center;gap:8px;margin:0 0 14px;padding-bottom:10px;border-bottom:1px solid var(--border)">';
        if($icon_path) echo '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--cyan)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'.$icon_path.'</svg>';
        echo '<span style="font-size:12px;font-weight:700;color:var(--text1);text-transform:uppercase;letter-spacing:.5px">'.$title.'</span>';
        echo '</div>';
    }
    ?>

    <div style="display:flex;flex-direction:column;gap:16px">

    <!-- Business Basics -->
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px">
        <?php adv_qsec('Business Basics','<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>'); ?>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <?php
            adv_qrow('Business Name',    $c_biz);
            adv_qrow('Website',          $c_website);
            adv_qrow('Industry',         $c_industry);
            adv_qrow('Location',         ($c_address ?: $c_location));
            adv_qrow('Years in Business',$c_years);
            adv_qrow('Phone',            $c_checkout->phone ?? get_user_meta($view_client_id,'billing_phone',true));
            adv_qrow('Employees', $c_employees);
            adv_qrow('Monthly Revenue', $c_revenue);
            adv_qrow('Marketing Goals', $c_goal ? str_replace(',', ', ', $c_goal) : '');
            adv_qrow('Competitors', $c_comp_str, true);
            adv_qrow('CRM / Tools', $c_crm);
            adv_qrow('Reviews / Awards', $c_awards);
            adv_qrow('Additional Notes', $c_notes, true);
            // Only show empty state if there is literally nothing at all
            $basics_empty = !$c_biz && !$c_website && !$c_industry && !$c_address && !$c_location && !$c_comp_str;
            if ($basics_empty):
            ?>
            <div style="grid-column:1/-1;padding:16px;background:rgba(112,201,242,0.06);border:1px solid rgba(112,201,242,0.15);border-radius:10px;font-size:12px;color:var(--text3);line-height:1.6">
                No questionnaire answers saved yet.
                <br><span style="font-size:11px;opacity:.7">Use the fields above to fill in this client&rsquo;s details, or they&rsquo;ll appear here once the client completes onboarding.</span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if($c_ads_kw || $c_ads_loc || $c_ads_prod || $c_gads_running): ?>
    <!-- Google Ads -->
    <div style="background:var(--dark2);border:1px solid rgba(66,133,244,0.3);border-radius:14px;padding:18px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid var(--border)">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <div style="width:10px;height:10px;border-radius:50%;background:#4285F4"></div>
                <span style="font-size:12px;font-weight:700;color:var(--text1);text-transform:uppercase;letter-spacing:.5px">Google Ads</span>
                <?php if($c_gads_running==='yes'): ?><span style="font-size:11px;font-weight:700;color:#C17B1A;background:rgba(251,188,4,0.12);border:1px solid rgba(251,188,4,0.25);border-radius:20px;padding:2px 9px">Already running — audit</span><?php elseif($c_gads_running==='no'): ?><span style="font-size:11px;font-weight:700;color:#1B9E52;background:rgba(27,158,82,0.1);border:1px solid rgba(27,158,82,0.2);border-radius:20px;padding:2px 9px">New setup</span><?php endif; ?>
                <?php if($c_ads_bud>0): ?><span style="font-size:11px;font-weight:700;color:#4285F4;background:rgba(66,133,244,0.1);border:1px solid rgba(66,133,244,0.2);border-radius:20px;padding:2px 9px">$<?php echo number_format($c_ads_bud); ?>/mo</span><?php endif; ?>
            </div>
        </div>

        <?php if($c_gads_running==='yes' && $c_gads_audit): ?>
        <!-- Existing Google Ads audit answers -->
        <?php
            $gads_dur_map = array('<3m'=>'Under 3 months','3-12m'=>'3–12 months','1-2y'=>'1–2 years','2y+'=>'2+ years');
            $gads_mgr_map = array('self'=>'Self-managed','agency'=>'Agency','freelancer'=>'Freelancer');
            $ga = $c_gads_audit;
            $ga_dur = $gads_dur_map[$ga['duration']??''] ?? ($ga['duration']??'');
            $ga_mgr = $gads_mgr_map[$ga['manager']??'']  ?? ($ga['manager']??'');
            $ga_sat = isset($ga['satisfied']) ? ($ga['satisfied']==='yes'?'Satisfied':'Not satisfied') : '';
        ?>
        <div style="background:rgba(251,188,4,0.05);border:1px solid rgba(251,188,4,0.18);border-radius:10px;padding:14px;margin-bottom:14px">
            <div style="font-size:11px;font-weight:700;color:#C17B1A;text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px">Current Google Ads Audit</div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                <?php
                adv_qrow('Running For', $ga_dur);
                adv_qrow('Primary Goal', !empty($ga['goal'])?str_replace(',',', ',$ga['goal']):'');
                adv_qrow('Campaign Types', !empty($ga['campaign_types'])?str_replace(',',', ',$ga['campaign_types']):'');
                adv_qrow('Managed By', $ga_mgr);
                adv_qrow('Satisfaction', $ga_sat);
                adv_qrow('What\'s Working', $ga['working']??'', true);
                adv_qrow('What\'s Not Working', $ga['not_working']??'', true);
                adv_qrow('Biggest Challenge', $ga['challenge']??'', true);
                ?>
            </div>
            <?php if($c_gads_link || $c_gads_cid): ?>
            <div style="margin-top:12px;padding-top:12px;border-top:1px solid rgba(251,188,4,0.18);display:grid;grid-template-columns:1fr 1fr;gap:12px">
                <?php
                $link_label = $c_gads_link==='requested' ? 'Customer ID provided — send MCC access request' : ($c_gads_link==='later' ? 'Client will link on first call' : '');
                adv_qrow('Account Link', $link_label);
                adv_qrow('Google Ads Customer ID', $c_gads_cid);
                ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <?php
            adv_qrow('Target Locations', $c_ads_loc);
            adv_qrow('Ad Schedule', $c_ads_sched ?? '');
            adv_qrow('Products / Services to Promote', $c_ads_prod, true);
            adv_qrow('Keywords', $c_ads_kw ? str_replace(',', ', ', $c_ads_kw) : '', true);
            adv_qrow('Unique Selling Points', $c_ads_usp, true);
            adv_qrow('Current Promotions', $c_ads_promo, true);
            ?>
        </div>
    </div>
    <?php endif; // end ads budget ?>

    <?php if($c_seo_kw || $c_seo_pages || $c_seo_loc): ?>
    <!-- SEO -->
    <div style="background:var(--dark2);border:1px solid rgba(27,158,82,0.3);border-radius:14px;padding:18px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid var(--border)">
            <div style="display:flex;align-items:center;gap:8px">
                <div style="width:10px;height:10px;border-radius:50%;background:#1B9E52"></div>
                <span style="font-size:12px;font-weight:700;color:var(--text1);text-transform:uppercase;letter-spacing:.5px">SEO</span>
                <?php if($c_seo_bud>0): ?><span style="font-size:11px;font-weight:700;color:#1B9E52;background:rgba(27,158,82,0.1);border:1px solid rgba(27,158,82,0.2);border-radius:20px;padding:2px 9px">$<?php echo number_format($c_seo_bud); ?>/mo</span><?php endif; ?>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <?php
            adv_qrow('Target Locations', $c_seo_loc);
            adv_qrow('Google Search Console', $c_seo_gsc ? ucfirst($c_seo_gsc) : '');
            adv_qrow('Existing Blog / Content', $c_seo_blog ? ucfirst($c_seo_blog) : '');
            adv_qrow('Pages to Rank', $c_seo_pages, true);
            adv_qrow('Target Keywords', $c_seo_kw ? str_replace(',', ', ', $c_seo_kw) : '', true);
            adv_qrow('Unique Selling Points', $c_seo_usp, true);
            adv_qrow('Competitors', $c_seo_comp, true);
            adv_qrow('CRM / Tools', $c_seo_crm, true);
            adv_qrow('Reviews / Awards', $c_seo_reviews, true);
            adv_qrow('Additional Notes', $c_seo_extra, true);
            ?>
        </div>
    </div>
    <?php endif; // end seo budget ?>

    <?php if($c_gbp_name || $c_gbp_cat): ?>
    <!-- GMB -->
    <div style="background:var(--dark2);border:1px solid rgba(251,188,4,0.3);border-radius:14px;padding:18px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid var(--border)">
            <div style="display:flex;align-items:center;gap:8px">
                <div style="width:10px;height:10px;border-radius:50%;background:#FBBC04"></div>
                <span style="font-size:12px;font-weight:700;color:var(--text1);text-transform:uppercase;letter-spacing:.5px">GMB</span>
                <?php if($c_gbp_bud>0): ?><span style="font-size:11px;font-weight:700;color:#C17B1A;background:rgba(251,188,4,0.1);border:1px solid rgba(251,188,4,0.2);border-radius:20px;padding:2px 9px">$<?php echo number_format($c_gbp_bud); ?>/mo</span><?php endif; ?>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <?php
            adv_qrow('Business Name on Google', $c_gbp_name);
            adv_qrow('Primary Category', $c_gbp_cat);
            adv_qrow('Business Hours', $c_gbp_hrs ?? '');
            adv_qrow('Current Rating', $c_gbp_rating);
            adv_qrow('Services to Highlight', $c_gbp_svcs, true);
            ?>
        </div>
    </div>
    <?php endif; // end gbp budget ?>

    <?php if($c_web_goal || $c_web_pages): ?>
    <!-- Website -->
    <div style="background:var(--dark2);border:1px solid rgba(124,92,191,0.3);border-radius:14px;padding:18px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid var(--border)">
            <div style="display:flex;align-items:center;gap:8px">
                <div style="width:10px;height:10px;border-radius:50%;background:#7C5CBF"></div>
                <span style="font-size:12px;font-weight:700;color:var(--text1);text-transform:uppercase;letter-spacing:.5px">Website Development</span>
                <?php if($c_web_bud>0): ?><span style="font-size:11px;font-weight:700;color:#7C5CBF;background:rgba(124,92,191,0.1);border:1px solid rgba(124,92,191,0.2);border-radius:20px;padding:2px 9px">$<?php echo number_format($c_web_bud); ?>/mo</span><?php endif; ?>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <?php
            adv_qrow('Website Goal', $c_web_goal ? str_replace(',', ', ', $c_web_goal) : '');
            adv_qrow('Design Style', $c_web_style ? str_replace(',', ', ', $c_web_style) : '');
            adv_qrow('Existing Website to Redesign', $c_web_exist ? ucfirst($c_web_exist) : '');
            adv_qrow('Reference Sites', $c_web_refs);
            adv_qrow('Pages Needed', $c_web_pages, true);
            ?>
        </div>
    </div>
    <?php endif; // end web budget ?>

    <?php if(!$c_ads_kw && !$c_seo_kw && !$c_gbp_name && !$c_web_goal && !$c_gads_running): ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:12px;padding:28px;text-align:center;color:var(--text3)">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="margin:0 auto 12px;display:block;opacity:.4"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/></svg>
        <div style="font-size:13px;font-weight:600;margin-bottom:4px">No service questionnaire data yet</div>
        <div style="font-size:12px">This client hasn't completed the service-specific questions. Basic business info shows above.</div>
    </div>
    <?php endif; ?>

    </div><!-- /questionnaire cards -->

    <!-- Service budgets are managed in the single "Services & Budget" section
         below (all services, status, budget edit + add) — the separate
         active-only "Service Budgets" card here was removed as a duplicate. -->
    <div style="display:flex;justify-content:flex-end">
        <button class="six-btn six-btn-primary" id="adv-save-profile-btn" data-client="<?php echo $view_client_id; ?>" style="font-size:13px;padding:10px 28px"> Save Profile</button>
    </div>


    <!-- ═══════════════════════ COMPLETE ONBOARDING PANEL ═══════════════════════ -->
    <?php
    $ob_step      = intval( get_user_meta($view_client_id, 'six_checkout_step', true) ?: 0 );
    $ob_completed = intval( get_user_meta($view_client_id, 'six_checkout_completed', true) );
    $ob_sched_date = $c_checkout->schedule_call_date ?? '';
    $ob_sched_time = $c_checkout->schedule_call_time ?? '';
    ?>
    <?php if( ! $ob_completed ): ?>
    <div id="complete-onboarding" style="background:var(--dark2);border:1.5px solid var(--warning-border,#f59e0b40);border-radius:14px;padding:20px;margin-bottom:16px;scroll-margin-top:80px">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
            <div style="width:8px;height:8px;border-radius:50%;background:#f59e0b;flex-shrink:0"></div>
            <div style="font-size:13px;font-weight:700;color:var(--text1)">Onboarding Incomplete</div>
            <div style="margin-left:auto;font-size:11px;color:var(--text3)">Step <?php echo $ob_step; ?> of 5</div>
        </div>

        <?php if($ob_sched_date): ?>
        <div style="background:rgba(99,102,241,.1);border:1px solid rgba(99,102,241,.25);border-radius:10px;padding:12px 14px;margin-bottom:14px;font-size:12.5px;color:var(--text2)">
            <strong>Call requested:</strong> <?php echo esc_html($ob_sched_date); ?> &middot; <?php echo esc_html($ob_sched_time); ?>
            <?php if($c_checkout->schedule_call_notes ?? ''): ?>
            <div style="margin-top:4px;color:var(--text3)"><?php echo esc_html($c_checkout->schedule_call_notes); ?></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Complete onboarding form for advisor -->
        <div style="font-size:12px;font-weight:600;color:var(--text3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:12px">Complete Onboarding for Customer</div>

        <div style="margin-bottom:14px">
            <label style="font-size:11px;color:var(--text3);display:block;margin-bottom:8px">Services <span style="font-weight:400">(select all that apply)</span></label>
            <div style="display:flex;flex-direction:column;gap:6px" id="adv-ob-svc-list">
                <?php
                $plats = $c_checkout->platforms ?? '';
                foreach([
                    'google-ads'      => 'Google Ads',
                    'seo'             => 'SEO',
                    'google-business' => 'GMB',
                    'website'         => 'Website Development',
                ] as $slug => $label):
                    $checked = strpos($plats, $slug) !== false ? 'checked' : '';
                ?>
                <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;padding:8px 10px;border:1px solid var(--border);border-radius:8px;background:var(--dark3)">
                    <input type="checkbox" class="adv-ob-svc-check" value="<?php echo $slug;?>" <?php echo $checked;?> style="width:14px;height:14px;accent-color:var(--pink)">
                    <?php echo $label;?>
                </label>
                <?php endforeach;?>
            </div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
            <div>
                <label style="font-size:11px;color:var(--text3);display:block;margin-bottom:4px">Monthly Budget ($)</label>
                <input type="number" id="adv-ob-budget" min="0" step="100"
                    value="<?php echo intval($c_checkout->mktg_budget??0); ?>"
                    style="width:100%;border:1px solid var(--border);border-radius:8px;padding:10px;font-size:13px;background:var(--dark3);color:var(--text1)">
            </div>
            <div>
                <label style="font-size:11px;color:var(--text3);display:block;margin-bottom:4px">Payment Collected?</label>
                <select id="adv-ob-payment" style="width:100%;border:1px solid var(--border);border-radius:8px;padding:10px;font-size:12px;background:var(--dark3);color:var(--text1)">
                    <option value="0">No card on file</option>
                    <option value="offline">Collected offline</option>
                    <option value="waived">Waived by advisor</option>
                </select>
            </div>
        </div>

        <div style="margin-bottom:14px">
            <label style="font-size:11px;color:var(--text3);display:block;margin-bottom:4px">Card / Payment Details <span style="font-weight:400">(if collected offline)</span></label>
            <input type="text" id="adv-ob-card-info" placeholder="e.g. Visa ending 4242, or Interac e-Transfer confirmed"
                style="width:100%;border:1px solid var(--border);border-radius:8px;padding:10px;font-size:12.5px;background:var(--dark3);color:var(--text1);box-sizing:border-box">
        </div>

        <div style="margin-bottom:12px">
            <label style="font-size:11px;color:var(--text3);display:block;margin-bottom:4px">Advisor Notes (internal)</label>
            <textarea id="adv-ob-notes" rows="2"
                style="width:100%;border:1px solid var(--border);border-radius:8px;padding:10px;font-size:12.5px;background:var(--dark3);color:var(--text1);resize:vertical"
                placeholder="Notes about how onboarding was completed…"></textarea>
        </div>

        <label style="display:flex;align-items:flex-start;gap:8px;font-size:12.5px;cursor:pointer;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--dark3);margin-bottom:12px">
            <input type="checkbox" id="adv-ob-send-login" checked style="width:14px;height:14px;margin-top:2px;accent-color:var(--pink)">
            <span>Email the customer their login credentials<br><span style="font-size:11px;color:var(--text3)">Sets a new password and emails <?php echo esc_html($view_client->user_email ?? ''); ?> a welcome message with their email, password, and login link.</span></span>
        </label>

        <div id="adv-ob-complete-msg" style="display:none;font-size:12.5px;color:var(--success);margin-bottom:10px;padding:10px 12px;background:rgba(86,211,100,.08);border:1px solid rgba(86,211,100,.25);border-radius:8px"></div>

        <button class="six-btn six-btn-primary" style="font-size:13px;width:100%"
            onclick="advCompleteOnboarding(<?php echo $view_client_id; ?>)">
            Complete Onboarding &amp; Send Login
        </button>
    </div>
    <?php endif; ?>

    <!-- Add Service + Set Budget (always shown for any client) -->
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:20px;margin-bottom:16px">
        <div style="font-size:12px;font-weight:600;color:var(--text3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:14px">Services &amp; Budget</div>

        <!-- Current services -->
        <?php foreach($c_svcs as $svc):?>
        <div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid var(--border)">
            <div style="flex:1;font-size:13px"><?php echo esc_html($svc->service_name);?></div>
            <div style="font-size:12px;color:var(--text3)">$<?php echo number_format($svc->budget);?>/mo</div>
            <input type="number" placeholder="Budget" min="0" step="100"
                value="<?php echo intval($svc->budget);?>"
                style="width:90px;padding:5px 8px;border:1px solid var(--border);border-radius:7px;background:var(--dark3);color:var(--text1);font-size:12px"
                onchange="advUpdateServiceBudget(<?php echo $view_client_id;?>,<?php echo $svc->id;?>,this.value)">
            <span style="font-size:10px;padding:2px 8px;border-radius:20px;background:<?php echo $svc->status==='active'?'rgba(86,211,100,.1)':'rgba(255,165,0,.1)';?>;color:<?php echo $svc->status==='active'?'var(--success)':'var(--warning)';?>"><?php echo ucfirst($svc->status);?></span>
        </div>
        <?php endforeach;?>
        <?php if(empty($c_svcs)):?><div style="font-size:12px;color:var(--text3);padding:8px 0">No services yet.</div><?php endif;?>

        <!-- Add service -->
        <div style="display:flex;gap:8px;align-items:center;margin-top:12px">
            <select id="adv-add-svc-<?php echo $view_client_id;?>"
                style="flex:1;padding:8px;border:1px solid var(--border);border-radius:8px;background:var(--dark3);color:var(--text1);font-size:12px">
                <option value="">Add a service…</option>
                <option value="google-ads">Google Ads</option>
                <option value="seo">SEO</option>
                <option value="google-business">GMB</option>
                <option value="website">Website Development</option>
            </select>
            <input type="number" id="adv-add-svc-bud-<?php echo $view_client_id;?>" min="0" step="100" placeholder="Budget"
                style="width:90px;padding:8px;border:1px solid var(--border);border-radius:8px;background:var(--dark3);color:var(--text1);font-size:12px">
            <button class="six-btn six-btn-primary six-btn-sm" onclick="advAddService(<?php echo $view_client_id;?>)">Add</button>
        </div>
        <div id="adv-svc-msg-<?php echo $view_client_id;?>" style="font-size:12px;margin-top:6px"></div>
    </div>

    <?php
    /* Website build and maintenance, moved out of the metrics tab.
     *
     * Maintenance is a recurring charge with a fee, not a performance
     * metric, so it belongs beside the other services and budgets rather
     * than above the KPI editor it used to sit on. */
    ?>
<!-- ── Website build + maintenance (advisor-only controls) ── -->
    <?php
    $wp_rows  = class_exists('Six_Website_Project') ? Six_Website_Project::milestones($view_client_id) : array();
    $wp_prog  = class_exists('Six_Website_Project') ? Six_Website_Project::progress($view_client_id)   : array('percent'=>0,'done'=>0,'total'=>0);
    $wp_maint = class_exists('Six_Website_Project') && Six_Website_Project::maintenance_on($view_client_id);
    $wp_fee   = class_exists('Six_Website_Project') ? Six_Website_Project::maintenance_fee($view_client_id) : 0;
    ?>
    <div style="background:var(--dark3);border:1px solid var(--border);border-radius:12px;padding:20px;margin-bottom:20px" id="wp-panel" data-client="<?php echo intval($view_client_id); ?>">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;gap:12px;flex-wrap:wrap">
            <div>
                <div style="font-size:14px;font-weight:700;color:var(--text1)">Website Build &amp; Maintenance</div>
                <div style="font-size:11px;color:var(--text3);margin-top:2px;max-width:520px">
                    Milestones drive the progress bar on the client's dashboard. Maintenance is a recurring add-on only you can switch on — the client can't buy it themselves.
                </div>
            </div>
            <div style="font-family:var(--font-head);font-size:20px;font-weight:800;color:var(--text1)" id="wp-pct"><?php echo intval($wp_prog['percent']); ?>%</div>
        </div>

        <!-- Maintenance toggle -->
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;background:var(--dark2);border:1px solid var(--border);border-radius:10px;padding:12px 14px;margin-bottom:16px">
            <label style="display:flex;align-items:center;gap:9px;font-size:12.5px;color:var(--text1);cursor:pointer">
                <input type="checkbox" id="wp-maint" <?php checked($wp_maint); ?> style="width:16px;height:16px;accent-color:var(--pink);cursor:pointer">
                Website maintenance active
            </label>
            <div style="display:flex;align-items:center;gap:6px;font-size:12px;color:var(--text3)">
                <span>$</span>
                <input class="ob-input" type="number" min="0" step="1" id="wp-fee" value="<?php echo $wp_fee ? esc_attr(number_format($wp_fee,0,'.','')) : ''; ?>" placeholder="0" style="width:90px;font-size:12px;padding:6px 10px">
                <span>/mo</span>
            </div>
            <span id="wp-maint-msg" style="font-size:11px;color:var(--success)"></span>
        </div>

        <!-- Milestones -->
        <div id="wp-list" style="display:flex;flex-direction:column;gap:6px;margin-bottom:12px"></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <input class="ob-input" type="text" id="wp-new" placeholder="Add a milestone — e.g. Content handover" style="flex:1;min-width:220px;font-size:12px;padding:8px 12px">
            <button class="six-btn six-btn-primary six-btn-sm" id="wp-add" style="font-size:11px">Add</button>
            <button class="six-btn six-btn-ghost six-btn-sm" id="wp-seed" style="font-size:11px">Use standard milestones</button>
        </div>
    </div>
    <script>
    (function(){
      var panel=document.getElementById('wp-panel'); if(!panel) return;
      var CLIENT=panel.getAttribute('data-client');
      var list=document.getElementById('wp-list');
      var rows=<?php echo wp_json_encode(array_map(function($r){
          return array('id'=>intval($r->id),'title'=>$r->title,'status'=>$r->status);
      }, (array)$wp_rows)); ?>;

      function post(data){
        return fetch(sixPortal.ajax_url,{method:'POST',credentials:'same-origin',
          headers:{'Content-Type':'application/x-www-form-urlencoded'},
          body:new URLSearchParams(Object.assign({nonce:sixPortal.nonce,client_id:CLIENT},data))
        }).then(function(r){return r.json();});
      }
      function pct(){
        if(!rows.length) return 0;
        var done=rows.filter(function(r){return r.status==='done';}).length;
        return Math.round(done/rows.length*100);
      }
      function render(){
        document.getElementById('wp-pct').textContent=pct()+'%';
        if(!rows.length){
          list.innerHTML='<div style="font-size:12px;color:var(--text3);padding:6px 0">No milestones yet — add one, or start from the standard set.</div>';
          return;
        }
        list.innerHTML=rows.map(function(r){
          var done=r.status==='done';
          return '<div style="display:flex;align-items:center;gap:10px;background:var(--dark2);border:1px solid var(--border);border-radius:8px;padding:9px 12px">'
            +'<input type="checkbox" data-ms="'+r.id+'"'+(done?' checked':'')+' style="width:15px;height:15px;accent-color:var(--success);cursor:pointer">'
            +'<span style="flex:1;font-size:12.5px;color:'+(done?'var(--text3)':'var(--text1)')+';'+(done?'text-decoration:line-through':'')+'">'+
              r.title.replace(/[<>&]/g,function(c){return {'<':'&lt;','>':'&gt;','&':'&amp;'}[c];})+'</span>'
            +'<button data-del="'+r.id+'" title="Remove" style="background:none;border:0;color:var(--text3);cursor:pointer;font-size:15px;line-height:1;padding:2px 4px">&times;</button>'
          +'</div>';
        }).join('');
      }
      list.addEventListener('change',function(e){
        var id=e.target.getAttribute('data-ms'); if(!id) return;
        post({action:'six_website_milestone_toggle',milestone_id:id}).then(function(r){
          if(r&&r.success){ rows=r.data.milestones.map(function(m){return {id:+m.id,title:m.title,status:m.status};}); render(); }
        });
      });
      list.addEventListener('click',function(e){
        var id=e.target.getAttribute('data-del'); if(!id) return;
        if(!confirm('Remove this milestone?')) return;
        post({action:'six_website_milestone_delete',milestone_id:id}).then(function(r){
          if(r&&r.success){ rows=r.data.milestones.map(function(m){return {id:+m.id,title:m.title,status:m.status};}); render(); }
        });
      });
      document.getElementById('wp-add').addEventListener('click',function(){
        var i=document.getElementById('wp-new'); var t=(i.value||'').trim(); if(!t) return;
        post({action:'six_website_milestone_add',title:t}).then(function(r){
          if(r&&r.success){ i.value=''; rows=r.data.milestones.map(function(m){return {id:+m.id,title:m.title,status:m.status};}); render(); }
        });
      });
      document.getElementById('wp-seed').addEventListener('click',function(){
        post({action:'six_website_milestone_add',title:''}).then(function(r){
          if(r&&r.success){ rows=r.data.milestones.map(function(m){return {id:+m.id,title:m.title,status:m.status};}); render(); }
          else alert((r&&r.data)||'Could not set up milestones.');
        });
      });
      function saveMaint(){
        var on=document.getElementById('wp-maint').checked;
        var fee=document.getElementById('wp-fee').value||0;
        post({action:'six_website_maintenance_set',enabled:on?1:0,fee:fee}).then(function(r){
          var m=document.getElementById('wp-maint-msg');
          m.textContent=(r&&r.success)?'Saved':'Could not save';
          m.style.color=(r&&r.success)?'var(--success)':'var(--danger,#D93B3B)';
          setTimeout(function(){m.textContent='';},2500);
        });
      }
      document.getElementById('wp-maint').addEventListener('change',saveMaint);
      document.getElementById('wp-fee').addEventListener('change',saveMaint);
      render();
    })();
    </script>


    <!-- ── Danger zone: delete customer ─────────────────────────────────── -->
    <div style="background:var(--dark2);border:1.5px solid rgba(220,38,38,0.35);border-radius:14px;padding:20px;margin-top:16px">
        <div style="font-size:12px;font-weight:700;color:var(--danger,#dc2626);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:10px">Danger zone</div>
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap">
            <div style="max-width:560px">
                <div style="font-size:13px;font-weight:600;color:var(--text1)">Delete this customer</div>
                <div style="font-size:12px;color:var(--text3);margin-top:4px;line-height:1.6">Permanently removes <strong><?php echo esc_html($view_client->display_name); ?></strong>'s account and all portal data — onboarding, services, KPIs, metrics, recommendations, AI strategy history, appointments, reports and messages. Their record in <strong>Odoo is kept</strong>. This cannot be undone.</div>
            </div>
            <button class="six-btn six-btn-sm" id="six-delete-client-btn"
                data-client="<?php echo $view_client_id; ?>"
                data-name="<?php echo esc_attr($view_client->display_name); ?>"
                style="font-size:12px;background:rgba(220,38,38,0.12);color:var(--danger,#dc2626);border:1px solid rgba(220,38,38,0.4);white-space:nowrap">Delete customer</button>
        </div>
    </div>

    <!-- Delete confirmation modal -->
    <div id="six-del-modal" role="dialog" aria-modal="true" aria-labelledby="six-del-title" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.6);align-items:center;justify-content:center;padding:20px">
        <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;max-width:440px;width:100%;padding:22px">
            <div id="six-del-title" style="font-size:15px;font-weight:700;color:var(--text1);margin-bottom:8px">Delete customer?</div>
            <div style="font-size:13px;color:var(--text2);line-height:1.6;margin-bottom:14px">This permanently deletes <strong id="six-del-name"></strong> and all of their portal data. Their Odoo record is not affected. <strong style="color:var(--danger,#dc2626)">This cannot be undone.</strong></div>
            <div style="font-size:12px;color:var(--text3);margin-bottom:6px">Type the customer's name to confirm:</div>
            <input class="six-input" id="six-del-confirm" autocomplete="off" style="font-size:13px;width:100%;margin-bottom:8px">
            <div id="six-del-msg" style="font-size:12px;min-height:16px;margin-bottom:10px"></div>
            <div style="display:flex;gap:8px;justify-content:flex-end">
                <button class="six-btn six-btn-ghost six-btn-sm" id="six-del-cancel" style="font-size:12px">Cancel</button>
                <button class="six-btn six-btn-sm" id="six-del-confirm-btn" disabled style="font-size:12px;background:var(--danger,#dc2626);color:#fff;opacity:0.5">Delete permanently</button>
            </div>
        </div>
    </div>

    <script>
    function advSearchClients(q){
    q=q.toLowerCase().trim();
    var rows=document.querySelectorAll('#adv-client-table tbody tr[data-name]');
    var visible=0;
    rows.forEach(function(r){
        var name=(r.dataset.name||'').toLowerCase();
        var email=(r.dataset.email||'').toLowerCase();
        var phone=(r.dataset.phone||'').toLowerCase();
        var show=!q||name.includes(q)||email.includes(q)||phone.includes(q);
        r.style.display=show?'':'none';
        if(show)visible++;
    });
    var cnt=document.getElementById('adv-search-count');
    if(cnt)cnt.textContent=q?visible+' result'+(visible!==1?'s':''):'';
}

function advUpdateServiceBudget(clientId,svcId,budget){
    var msg=document.getElementById('adv-svc-msg-'+clientId);
    if(msg){msg.style.color='var(--text3)';msg.textContent='Saving…';}
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({action:'six_adv_update_service_budget',nonce:NONCE,client_id:clientId,service_id:svcId,budget:budget})
    }).then(r=>r.json()).then(d=>{
        if(d&&d.success){ if(msg){msg.style.color='var(--success)';msg.textContent='Budget updated — $'+parseInt(budget||0,10).toLocaleString()+'/mo.';setTimeout(function(){msg.textContent='';},2500);} }
        else{ if(msg){msg.style.color='var(--danger)';msg.textContent=(d&&d.data)||'Error updating budget';} }
    });
}

function advAddService(clientId){
    var slug=document.getElementById('adv-add-svc-'+clientId).value;
    var budget=document.getElementById('adv-add-svc-bud-'+clientId).value||0;
    var msg=document.getElementById('adv-svc-msg-'+clientId);
    if(!slug){if(msg)msg.textContent='Please select a service.';return;}
    if(msg)msg.textContent='Saving…';
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({action:'six_adv_add_client_service',nonce:NONCE,client_id:clientId,service_slug:slug,budget:budget})
    }).then(r=>r.json()).then(d=>{
        if(d.success){if(msg)msg.textContent='Service added.';setTimeout(()=>location.reload(),800);}
        else{if(msg)msg.textContent=d.data||'Error';}
    });
}

function advCompleteOnboarding(clientId){
        var btn = event.target;
        var services = Array.from(document.querySelectorAll('.adv-ob-svc-check:checked')).map(o=>o.value).join(',');
        var budget   = document.getElementById('adv-ob-budget').value;
        var payment  = document.getElementById('adv-ob-payment').value;
        var notes    = document.getElementById('adv-ob-notes').value;
        var sendLogin= document.getElementById('adv-ob-send-login')&&document.getElementById('adv-ob-send-login').checked?'1':'0';
        if(!services){alert('Please select at least one service.');return;}
        btn.textContent='Completing…';btn.disabled=true;
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({
                action:'six_advisor_complete_onboarding',
                nonce:NONCE,
                client_id:clientId,
                services:services,
                budget:budget,
                payment_method:payment,
                card_info:(document.getElementById('adv-ob-card-info')||{}).value||'',
                notes:notes,
                send_login:sendLogin,
            })
        }).then(r=>r.json()).then(d=>{
            btn.textContent='Complete Onboarding & Send Login';btn.disabled=false;
            if(d.success){
                var box=document.getElementById('adv-ob-complete-msg');
                box.style.display='block';
                var html='✓ '+(d.data&&d.data.message?d.data.message:'Onboarding completed.');
                if(d.data&&d.data.login_sent&&d.data.password){
                    html+='<br><span style="color:var(--text2)">Temporary password (share if the email doesn\'t arrive): <strong style="font-family:monospace;color:var(--text1)">'+d.data.password+'</strong></span>';
                }
                html+='<br><span style="color:var(--text3);font-size:11px">Refreshing…</span>';
                box.innerHTML=html;
                setTimeout(()=>location.reload(),d.data&&d.data.login_sent?4500:1600);
            } else {
                alert(d.data||'Error completing onboarding');
            }
        });
    }

    // ── Delete customer (with typed confirmation) ─────────────────────────
    (function(){
        var openBtn=document.getElementById('six-delete-client-btn');
        if(!openBtn) return;
        var modal=document.getElementById('six-del-modal');
        var input=document.getElementById('six-del-confirm');
        var okBtn=document.getElementById('six-del-confirm-btn');
        var msg=document.getElementById('six-del-msg');
        var expected='', clientId=0;
        function close(){ modal.style.display='none'; input.value=''; msg.textContent=''; okBtn.disabled=true; okBtn.style.opacity='0.5'; okBtn.textContent='Delete permanently'; }
        openBtn.addEventListener('click',function(){
            expected=openBtn.dataset.name||''; clientId=openBtn.dataset.client;
            document.getElementById('six-del-name').textContent=expected;
            input.placeholder=expected;
            modal.style.display='flex'; setTimeout(function(){input.focus();},50);
        });
        document.getElementById('six-del-cancel').addEventListener('click',close);
        modal.addEventListener('click',function(e){ if(e.target===modal) close(); });
        document.addEventListener('keydown',function(e){ if(e.key==='Escape'&&modal.style.display==='flex') close(); });
        input.addEventListener('input',function(){
            var match=expected!=='' && input.value.trim().toLowerCase()===expected.trim().toLowerCase();
            okBtn.disabled=!match; okBtn.style.opacity=match?'1':'0.5';
        });
        okBtn.addEventListener('click',function(){
            if(okBtn.disabled) return;
            okBtn.disabled=true; okBtn.textContent='Deleting…'; msg.style.color='var(--text3)'; msg.textContent='Removing all data…';
            post({action:'six_delete_client',client_id:clientId,confirm_name:input.value.trim()}).then(function(r){
                if(r&&r.success){ msg.style.color='var(--success)'; msg.textContent='Deleted. Redirecting…'; setTimeout(function(){ location.href=(r.data&&r.data.redirect)||'?tab=clients'; },900); }
                else { okBtn.disabled=false; okBtn.textContent='Delete permanently'; msg.style.color='var(--danger)'; msg.textContent=(r&&r.data&&(r.data.message||r.data))||'Could not delete.'; }
            }).catch(function(){ okBtn.disabled=false; okBtn.textContent='Delete permanently'; msg.style.color='var(--danger)'; msg.textContent='Network error.'; });
        });
    })();
    </script>
    <!-- ═══════════════════════ CTAB: REPORTS ═══════════════════════ -->
    <?php elseif($ctab==='reports'): ?>

    <?php /* The task board and the work log moved into the service tabs.
             A twelve-month plan for three services arrived here as one
             undifferentiated list, and an advisor finishing a service's
             metrics had to change tab to record what they had done — so
             neither got used. Each service now carries its own To do and
             Log work panel under its metric boxes. Reports is reports. */ ?>
    <div style="background:rgba(106,202,253,0.05);border:1px solid rgba(106,202,253,0.18);border-radius:12px;padding:13px 16px;margin-bottom:20px;font-size:11.5px;color:var(--text2);line-height:1.55">
        Tasks and the work log live under <a href="<?php echo $base_url; ?>&ctab=services" style="color:var(--cyan)">Services</a> now — each service has its own, grouped by category.
    </div>

    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:20px">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05)">
            <span style="font-size:13px;font-weight:700">Upload Report</span>
        </div>
        <div style="padding:16px 18px">
            <?php /* The client used to see a filename and a date and nothing
                     else — not which service it covered, not what period it
                     measured, not whether it was worth opening before the
                     call. */ ?>
            <div style="display:grid;grid-template-columns:1.6fr 1fr 1fr;gap:10px;align-items:end;margin-bottom:10px">
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Report title</div><input class="six-input" id="rpt-title" placeholder="e.g. March performance" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">What it is</div>
                    <select class="six-input" id="rpt-kind" style="font-size:12px">
                        <option value="monthly">Monthly performance</option>
                        <option value="audit">SEO audit</option>
                        <option value="strategy">Strategy document</option>
                        <option value="implementation">Implementation log</option>
                        <option value="other">Something else</option>
                    </select>
                </div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Service</div>
                    <select class="six-input" id="rpt-service" style="font-size:12px">
                        <option value="">All services</option>
                        <?php foreach($svc_def as $rs => $rsd): ?>
                        <option value="<?php echo esc_attr($rs); ?>"><?php echo esc_html($rsd['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">Period covered — from</div><input type="date" class="six-input" id="rpt-from" style="font-size:12px"></div>
                <div><div style="font-size:10px;color:var(--text3);margin-bottom:4px">to</div><input type="date" class="six-input" id="rpt-to" style="font-size:12px"></div>
            </div>
            <div style="margin-bottom:10px">
                <div style="font-size:10px;color:var(--text3);margin-bottom:4px">One line on what is in it</div>
                <input class="six-input" id="rpt-summary" maxlength="200" placeholder="What the client will find inside, in a sentence." style="font-size:12px">
            </div>
            <div style="margin-bottom:10px">
                <div style="font-size:10px;color:var(--text3);margin-bottom:4px">Upload File (PDF, PNG, JPG — max 10MB)</div>
                <input type="file" id="rpt-file" accept=".pdf,.png,.jpg,.jpeg" class="six-input" style="font-size:12px;padding:6px">
            </div>
            <button class="six-btn six-btn-primary six-btn-sm" id="upload-report-btn" data-client="<?php echo $view_client_id; ?>" style="font-size:12px">Upload Report</button>
            <div id="rpt-result" style="margin-top:8px;font-size:12px"></div>
        </div>
    </div>

    <!-- Past reports -->
    <?php if(!empty($c_reports)): ?>
    <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;overflow:hidden">
        <div style="padding:14px 18px;border-bottom:1px solid rgba(255,255,255,0.05)"><span style="font-size:13px;font-weight:700">Uploaded Reports</span></div>
        <?php foreach($c_reports as $rep): ?>
        <div style="padding:12px 18px;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;align-items:center;gap:12px">
            <span style="font-size:18px"></span>
            <div style="flex:1;min-width:0">
                <div style="font-size:12px;font-weight:600"><?php echo esc_html($rep->title); ?></div>
                <div style="font-size:10px;color:var(--text3)"><?php echo date('M j, Y',strtotime($rep->created_at)); ?></div>
            </div>
            <?php if($rep->file_url): ?><a href="<?php echo esc_url($rep->file_url); ?>" target="_blank" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px">↓ View</a><?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; // end ctab chain ?>

    <?php else: // Client list view ?>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px">
            <h1 class="six-page-title">Clients</h1>
        </div>
        <?php if(empty($all_client_ids)): ?>
        <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:48px;text-align:center">
            <div style="margin-bottom:14px;color:var(--text3)"><?php echo class_exists('Six_Icon')?Six_Icon::get('leads','','36px'):''; ?></div>
            <div style="font-size:15px;font-weight:600;margin-bottom:8px">No clients assigned yet</div>
            <p style="font-size:13px;color:var(--text3)">Clients are assigned by an admin. Contact your manager to get clients assigned.</p>
        </div>
        <?php else: ?>
        <?php
        // Full assigned-client list for instant client-side filtering (no reload).
        $list_clients = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT u.ID, u.display_name, u.user_email FROM {$wpdb->prefix}six_assignments a
             INNER JOIN {$wpdb->prefix}users u ON a.client_id=u.ID
             WHERE a.advisor_id=%d ORDER BY u.display_name ASC",
            $advisor_id
        ));
        ?>
        <!-- Search bar — filters the list live, client-side (keeps focus while typing) -->
        <div style="display:flex;gap:10px;align-items:center;margin-bottom:14px">
            <div style="position:relative;flex:1">
                <svg style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--text3);pointer-events:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="text" id="adv-client-search"
                    value="<?php echo esc_attr($client_search); ?>"
                    placeholder="Search by name, email or phone&hellip;"
                    autocomplete="off"
                    style="width:100%;padding:10px 12px 10px 34px;border:1px solid var(--border);border-radius:9px;background:var(--dark3);color:var(--text1);font-size:14px;box-sizing:border-box;outline:none"
                    oninput="advFilterClients(this.value)">
            </div>
            <span id="adv-search-count" style="font-size:12px;color:var(--text3);white-space:nowrap"></span>
            <span style="font-size:12px;color:var(--text3);white-space:nowrap"><?php echo count($list_clients); ?> total</span>
        </div>

        <!-- No-results (toggled by JS) -->
        <div id="adv-client-noresults" style="display:none;background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:44px;text-align:center">
            <div style="font-size:14px;font-weight:600;margin-bottom:6px">No clients match your search</div>
            <p style="font-size:13px;color:var(--text3)">Try a different name, business, email or phone number.</p>
        </div>

        <!-- Desktop table (hidden on mobile) -->
        <div class="six-client-table-wrap" id="adv-client-table-wrap" style="overflow-x:auto">
        <table class="six-table six-client-desktop" id="adv-client-table">
            <thead><tr><th>Client</th><th>Health</th><th>Services</th><th>MRR</th><th>Last Active</th><th></th></tr></thead>
            <tbody>
            <?php foreach($list_clients as $cl):
                $cl_svcs=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'",$cl->ID));
                $cl_mrr =array_sum(array_column($cl_svcs,'budget'));
                $cl_h   =class_exists('Six_Health_Score')?Six_Health_Score::calculate($cl->ID):0;
                $cl_last=$wpdb->get_var($wpdb->prepare("SELECT MAX(created_at) FROM {$wpdb->prefix}six_recommendations WHERE client_id=%d",$cl->ID));
                $cl_co  =$wpdb->get_row($wpdb->prepare("SELECT business_name FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d",$cl->ID));
                $cl_name = esc_html($cl_co->business_name??$cl->display_name);
                $cl_color = $cl_h>=70?'var(--success)':($cl_h>=40?'var(--warning)':'var(--danger)');
            ?>
            <tr data-name="<?php echo esc_attr(strtolower($cl->display_name.' '.($cl_co->business_name??''))); ?>" data-email="<?php echo esc_attr(strtolower($cl->user_email??'')); ?>" data-phone="<?php echo esc_attr(get_user_meta($cl->ID,'billing_phone',true)); ?>">
                <td>
                    <div style="font-weight:600;font-size:13px"><?php echo $cl_name; ?></div>
                    <div style="font-size:11px;color:var(--text3)"><?php echo esc_html($cl->user_email); ?></div>
                </td>
                <td><span style="font-size:12px;font-weight:700;color:<?php echo $cl_color; ?>"><?php echo $cl_h; ?>%</span></td>
                <td><?php foreach($cl_svcs as $s): $sd2=$svc_def[$s->service_slug]??array('icon'=>'','color'=>'var(--pink)'); ?><span title="<?php echo esc_attr($s->service_name); ?>" style="margin-right:4px"><?php echo $sd2['icon']; ?></span><?php endforeach; ?></td>
                <td style="font-weight:700;color:var(--cyan)">$<?php echo number_format($cl_mrr,0); ?>/mo</td>
                <td style="font-size:11px;color:var(--text3)"><?php echo $cl_last?human_time_diff(strtotime($cl_last),time()).' ago':'Never'; ?></td>
                <td><a href="?tab=clients&client=<?php echo $cl->ID; ?>" class="six-btn six-btn-primary six-btn-sm" style="font-size:11px">Open &rarr;</a></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <!-- Mobile card list (hidden on desktop) -->
        <div class="six-client-cards" id="adv-client-cards">
            <?php foreach($list_clients as $cl):
                $cl_svcs2=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}six_client_services WHERE client_id=%d AND status='active'",$cl->ID));
                $cl_mrr2 =array_sum(array_column($cl_svcs2,'budget'));
                $cl_h2   =class_exists('Six_Health_Score')?Six_Health_Score::calculate($cl->ID):0;
                $cl_co2  =$wpdb->get_row($wpdb->prepare("SELECT business_name FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d",$cl->ID));
                $cl_name2 = esc_html($cl_co2->business_name??$cl->display_name);
                $cl_color2 = $cl_h2>=70?'var(--success)':($cl_h2>=40?'var(--warning)':'var(--danger)');
                $initials2 = strtoupper(substr($cl->display_name,0,1).substr(strrchr($cl->display_name,' '),1,1));
            ?>
            <a href="?tab=clients&client=<?php echo $cl->ID; ?>" class="six-client-card"
               data-name="<?php echo esc_attr(strtolower($cl->display_name.' '.($cl_co2->business_name??''))); ?>"
               data-email="<?php echo esc_attr(strtolower($cl->user_email??'')); ?>"
               data-phone="<?php echo esc_attr(get_user_meta($cl->ID,'billing_phone',true)); ?>"
               style="text-decoration:none;color:inherit">
                <div class="six-client-card-avatar"><?php echo esc_html($initials2); ?></div>
                <div class="six-client-card-info">
                    <div class="six-client-card-name"><?php echo $cl_name2; ?></div>
                    <div class="six-client-card-email"><?php echo esc_html($cl->user_email); ?></div>
                    <div class="six-client-card-meta">
                        <?php foreach($cl_svcs2 as $s2): $sd3=$svc_def[$s2->service_slug]??array('icon'=>''); ?>
                        <span style="font-size:12px"><?php echo $sd3['icon']; ?></span>
                        <?php endforeach; ?>
                        <?php if($cl_mrr2>0): ?>
                        <span class="six-client-card-mrr">$<?php echo number_format($cl_mrr2,0); ?>/mo</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="six-client-card-health" style="color:<?php echo $cl_color2; ?>"><?php echo $cl_h2; ?>%</div>
                <div class="six-client-card-arrow">&rarr;</div>
            </a>
            <?php endforeach; ?>
        </div>

        <script>
        function advFilterClients(q){
            q=(q||'').toLowerCase().trim();
            var visible=0;
            document.querySelectorAll('#adv-client-table tbody tr[data-name]').forEach(function(el){
                var hay=(el.dataset.name||'')+' '+(el.dataset.email||'')+' '+(el.dataset.phone||'');
                var show=!q||hay.indexOf(q)>-1; el.style.display=show?'':'none'; if(show)visible++;
            });
            document.querySelectorAll('#adv-client-cards [data-name]').forEach(function(el){
                var hay=(el.dataset.name||'')+' '+(el.dataset.email||'')+' '+(el.dataset.phone||'');
                el.style.display=(!q||hay.indexOf(q)>-1)?'':'none';
            });
            var nr=document.getElementById('adv-client-noresults'); if(nr)nr.style.display=(visible===0)?'block':'none';
            var cnt=document.getElementById('adv-search-count'); if(cnt)cnt.textContent=q?(visible+' result'+(visible!==1?'s':'')):'';
        }
        (function(){var s=document.getElementById('adv-client-search'); if(s&&s.value) advFilterClients(s.value);})();
        </script>

        <?php endif; // end empty(all_client_ids) if/else ?>
    <?php endif; // end view_client if($view_client) ?>

        <?php /* ════════════ MESSAGES ════════════ */ elseif($active_tab==='messages'):
        $selected_id = isset($_GET['with']) ? intval($_GET['with']) : 0;
        // Get all threads
        $threads = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT u.ID, u.display_name, u.user_email,
                (SELECT COUNT(*) FROM {$wpdb->prefix}six_messages WHERE receiver_id=%d AND sender_id=u.ID AND is_read=0) AS unread,
                (SELECT message FROM {$wpdb->prefix}six_messages WHERE (sender_id=u.ID AND receiver_id=%d) OR (sender_id=%d AND receiver_id=u.ID) ORDER BY created_at DESC LIMIT 1) AS last_msg,
                (SELECT created_at FROM {$wpdb->prefix}six_messages WHERE (sender_id=u.ID AND receiver_id=%d) OR (sender_id=%d AND receiver_id=u.ID) ORDER BY created_at DESC LIMIT 1) AS last_time
             FROM {$wpdb->prefix}six_assignments a
             INNER JOIN {$wpdb->prefix}users u ON a.client_id=u.ID
             WHERE a.advisor_id=%d ORDER BY last_time DESC",
            $advisor_id,$advisor_id,$advisor_id,$advisor_id,$advisor_id,$advisor_id
        ));
        if(!$selected_id && !empty($threads)) $selected_id=$threads[0]->ID;
        $sel_user = $selected_id ? get_userdata($selected_id) : null;
        $conv = ($selected_id&&class_exists('Six_Messaging')) ? Six_Messaging::get_conversation($advisor_id,$selected_id) : array();
    ?>
        <div class="six-page-header"><div><h1 class="six-page-title">Messages</h1></div></div>
        <div style="display:grid;grid-template-columns:260px 1fr;gap:16px;height:calc(100vh - 180px);min-height:420px">

            <!-- Thread list sidebar -->
            <div class="six-card" style="overflow-y:auto;margin-bottom:0;display:flex;flex-direction:column">
                <div class="six-card-header"><span class="six-card-title">Conversations</span></div>
                <div style="flex:1;overflow-y:auto">
                <?php if(empty($threads)):?>
                <div style="padding:20px;text-align:center;color:var(--text3);font-size:12px">No conversations yet.</div>
                <?php else:?>
                <?php foreach($threads as $t):$active=$t->ID===$selected_id;?>
                <a href="?tab=messages&with=<?php echo $t->ID;?>" style="display:flex;align-items:center;gap:10px;padding:12px 14px;text-decoration:none;border-bottom:1px solid var(--border);background:<?php echo $active?'rgba(255,102,153,0.07)':'transparent';?>">
                    <div class="six-client-initials" style="width:34px;height:34px;font-size:11px;flex-shrink:0"><?php echo esc_html(six_get_initials($t->display_name));?></div>
                    <div style="min-width:0;flex:1">
                        <div style="font-size:12px;font-weight:<?php echo $t->unread>0?'700':'600';?>;color:var(--text1);display:flex;justify-content:space-between;align-items:center">
                            <?php echo esc_html($t->display_name);?>
                            <?php if($t->unread>0):?><span class="six-badge"><?php echo $t->unread;?></span><?php endif;?>
                        </div>
                        <?php if($t->last_msg):?><div style="font-size:11px;color:var(--text3);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:160px;margin-top:1px"><?php echo esc_html(wp_trim_words($t->last_msg,6));?></div><?php endif;?>
                    </div>
                </a>
                <?php endforeach;?>
                <?php endif;?>
                </div>
                <!-- Compose new -->
                <div style="padding:12px;border-top:1px solid var(--border)">
                    <div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px">New conversation</div>
                    <select class="six-input" id="compose-to" style="font-size:11px;padding:6px 8px;margin-bottom:6px">
                        <option value="">Select client…</option>
                        <?php foreach($clients as $c):?><option value="<?php echo $c->ID;?>"><?php echo esc_html($c->display_name);?></option><?php endforeach;?>
                    </select>
                    <button class="six-btn six-btn-primary six-btn-sm" id="compose-go" style="width:100%;justify-content:center">Start Chat</button>
                </div>
            </div>

            <!-- Conversation pane -->
            <div class="six-card" style="display:flex;flex-direction:column;margin-bottom:0;overflow:hidden">
                <?php if($sel_user):?>
                <div class="six-card-header" style="flex-shrink:0">
                    <div style="display:flex;align-items:center;gap:10px">
                        <div class="six-client-initials" style="width:32px;height:32px;font-size:11px"><?php echo esc_html(six_get_initials($sel_user->display_name));?></div>
                        <div><strong style="font-size:13px"><?php echo esc_html($sel_user->display_name);?></strong><div style="font-size:11px;color:var(--text3)"><?php echo esc_html($sel_user->user_email);?></div></div>
                    </div>
                </div>
                <div id="six-msg-thread" class="six-msg-thread" style="flex:1;height:auto;border-radius:0;margin:0;overflow-y:auto;padding:16px">
                    <?php if(empty($conv)):?><div style="text-align:center;padding:30px;color:var(--text3)">No messages yet — say hello!</div><?php else:?>
                    <?php foreach($conv as $msg):$is_mine=intval($msg->sender_id)===$advisor_id;?>
                    <div class="six-msg <?php echo $is_mine?'mine':'';?>">
                        <div class="six-msg-avatar" style="background:<?php echo $is_mine?'linear-gradient(135deg,var(--pink),#8781BA)':'linear-gradient(135deg,var(--blue),var(--cyan))';?>"><?php echo esc_html(six_get_initials($msg->sender_name));?></div>
                        <div><div class="six-msg-bubble"><?php echo esc_html($msg->message);?></div><div class="six-msg-time"><?php echo human_time_diff(strtotime($msg->created_at),time()).' ago';?></div></div>
                    </div>
                    <?php endforeach;?><?php endif;?>
                </div>
                <div class="six-msg-input-row" style="padding:12px;border-top:1px solid var(--border);flex-shrink:0">
                    <input class="six-msg-input" id="six-msg-input" placeholder="Type a message to <?php echo esc_attr($sel_user->first_name?:$sel_user->display_name);?>…" data-receiver="<?php echo $selected_id;?>">
                    <button class="six-btn six-btn-primary" id="six-msg-send">Send →</button>
                </div>
                <?php else:?>
                <div class="six-card-body" style="text-align:center;padding:60px;color:var(--text3)"><div style="font-size:30px;margin-bottom:12px"></div>Select a conversation or start a new one.</div>
                <?php endif;?>
            </div>
        </div>

    <?php /* ════════════ NOTIFICATIONS ════════════ */ elseif($active_tab==='notifications'):?>
        <?php
        $notif_filter = sanitize_key($_GET['ntype'] ?? 'all');
        $notif_page   = max(1, intval($_GET['npage'] ?? 1));
        $notif_per    = 20;
        $all_notifs   = class_exists('Six_Notifications') ? Six_Notifications::get_for_user($advisor_id, 300) : array();
        $unread_ct    = count(array_filter($all_notifs, fn($n) => !$n->is_read));
        $type_map     = array('all'=>'All','unread'=>'Unread','service'=>'Services','message'=>'Messages','approval'=>'Approvals','activity'=>'Activity');
        $filtered = $notif_filter==='all'    ? $all_notifs :
                   ($notif_filter==='unread' ? array_values(array_filter($all_notifs, fn($n)=>!$n->is_read)) :
                    array_values(array_filter($all_notifs, fn($n)=>($n->type??'activity')===$notif_filter)));
        $total_pages = max(1, ceil(count($filtered)/$notif_per));
        $page_items  = array_slice($filtered, ($notif_page-1)*$notif_per, $notif_per);
        ?>
        <div class="six-page-header">
            <div><h1 class="six-page-title">Notifications</h1>
            <p class="six-page-sub"><?php echo count($all_notifs); ?> total &middot; <?php echo $unread_ct; ?> unread</p></div>
            <?php if($unread_ct>0):?>
            <button class="six-btn six-btn-secondary six-btn-sm" id="mark-all-read">Mark all read</button>
            <?php endif;?>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:16px">
            <?php foreach($type_map as $k=>$lbl): $active_k=$notif_filter===$k; $badge=($k==='unread'&&$unread_ct)?'('.$unread_ct.')':''; ?>
            <a href="?tab=notifications&ntype=<?php echo $k;?>"
               style="display:inline-flex;align-items:center;padding:5px 14px;border-radius:20px;font-size:12px;font-weight:500;text-decoration:none;
                      <?php echo $active_k?'background:var(--pink);color:#fff;':'background:var(--dark3);color:var(--text2);border:1px solid var(--border);';?>">
               <?php echo $lbl.($badge?' '.$badge:''); ?></a>
            <?php endforeach;?>
        </div>
        <div class="six-card">
        <div class="six-card-body" style="padding:0">
        <?php if(empty($page_items)):?>
        <div style="text-align:center;padding:48px 24px;color:var(--text3)">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" width="32" height="32" style="display:block;margin:0 auto 12px;opacity:.4"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
            No notifications<?php echo $notif_filter!=='all'?' here':'';?>.
        </div>
        <?php else: foreach($page_items as $n):
            $nt = $n->type??'activity';
            $icons = array('service'=>'<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
                           'message'=>'<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
                           'approval'=>'<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
                           'activity'=>'<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>');
            $colors = array('service'=>'#4285F4','message'=>'var(--cyan)','approval'=>'var(--pink)','activity'=>'var(--text3)');
            $ipath  = $icons[$nt]??$icons['activity']; $icolor=$colors[$nt]??'var(--text3)';
        ?>
        <div style="display:flex;align-items:flex-start;gap:14px;padding:14px 18px;border-bottom:1px solid var(--border);<?php echo !$n->is_read?'background:rgba(255,102,153,0.03);':'';?>"
             data-notif-id="<?php echo intval($n->id??0);?>">
            <div style="width:34px;height:34px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0;
                        background:<?php echo $n->is_read?'var(--dark3)':'rgba(255,102,153,0.08)';?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="<?php echo $icolor;?>" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="14" height="14"><?php echo $ipath;?></svg>
            </div>
            <div style="flex:1;min-width:0">
                <div style="font-size:13px;font-weight:<?php echo $n->is_read?'400':'600';?>;color:var(--text1);margin-bottom:2px"><?php echo esc_html($n->title??'');?></div>
                <div style="font-size:12px;color:var(--text2);line-height:1.5;margin-bottom:4px"><?php echo esc_html($n->message??'');?></div>
                <div style="font-size:11px;color:var(--text3)"><?php echo isset($n->created_at)?human_time_diff(strtotime($n->created_at)).' ago':'';?></div>
            </div>
            <?php if(!$n->is_read):?>
            <button onclick="markNotifRead(<?php echo intval($n->id??0);?>,this)"
                    style="flex-shrink:0;background:none;border:none;color:var(--text3);font-size:11px;cursor:pointer;padding:4px 8px;border-radius:6px;white-space:nowrap">Mark read</button>
            <?php endif;?>
        </div>
        <?php endforeach; endif;?>
        </div></div>
        <?php if($total_pages>1):?>
        <div style="display:flex;align-items:center;justify-content:center;gap:6px;margin-top:14px">
            <?php if($notif_page>1):?><a href="?tab=notifications&ntype=<?php echo $notif_filter;?>&npage=<?php echo $notif_page-1;?>" class="six-btn six-btn-ghost six-btn-sm">&larr;</a><?php endif;?>
            <?php for($pg=max(1,$notif_page-2);$pg<=min($total_pages,$notif_page+2);$pg++):?>
            <a href="?tab=notifications&ntype=<?php echo $notif_filter;?>&npage=<?php echo $pg;?>"
               style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;font-size:12px;text-decoration:none;<?php echo $pg===$notif_page?'background:var(--pink);color:#fff;':'background:var(--dark3);color:var(--text2);border:1px solid var(--border);';?>"><?php echo $pg;?></a>
            <?php endfor;?>
            <?php if($notif_page<$total_pages):?><a href="?tab=notifications&ntype=<?php echo $notif_filter;?>&npage=<?php echo $notif_page+1;?>" class="six-btn six-btn-ghost six-btn-sm">&rarr;</a><?php endif;?>
        </div>
        <?php endif;?>
        <script>
        function markNotifRead(id,btn){
            // Action + param must match the registered handler (six_mark_notif_read / notif_id);
            // the old six_mark_notification_read action didn't exist, so nothing happened.
            fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
                body:new URLSearchParams({action:'six_mark_notif_read',nonce:NONCE,notif_id:id})
            }).then(r=>r.json()).then(d=>{if(d&&d.success){var row=btn.closest('[data-notif-id]');if(row){row.style.background='';var dot=row.querySelector('div');}btn.remove();}});
        }
        var _mar=document.getElementById('mark-all-read');
        if(_mar)_mar.addEventListener('click',function(){
            fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
                body:new URLSearchParams({action:'six_mark_all_notifications_read',nonce:NONCE})
            }).then(r=>r.json()).then(d=>{if(d.success)location.reload();});
        });
        </script>


    <?php /* ════════════ APPROVALS ════════════ */ elseif($active_tab==='approvals'):?>
        <div class="six-page-header"><div><h1 class="six-page-title">Approvals</h1><p class="six-page-sub"><?php echo $total_pending;?> pending</p></div></div>

        <!-- Scheduled Calls & Requests (unified appointments) -->
        <?php
        $cal_appts = class_exists('Six_Appointments')
            ? ( Six_Appointments::get_upcoming_for_advisor($advisor_id, 60) ?: array() )
            : array();
        ?>
        <?php if(!empty($cal_appts)):?>
        <div class="six-card" style="margin-bottom:16px;border-color:rgba(99,102,241,.3)">
            <div class="six-card-header" style="background:rgba(99,102,241,.06)">
                <span class="six-card-title" style="display:flex;align-items:center;gap:8px">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    Scheduled Calls &amp; Requests
                </span>
                <span class="six-badge" style="background:rgba(99,102,241,.15);color:#6366f1"><?php echo count($cal_appts);?></span>
            </div>
            <div class="six-card-body" style="padding:0">
                <?php foreach($cal_appts as $cr):
                    $cr_user = get_userdata(intval($cr->client_id));
                    $cr_name = $cr_user ? $cr_user->display_name : 'Client #'.intval($cr->client_id);
                    $cr_biz  = $cr_user ? get_user_meta($cr_user->ID,'billing_company',true) : '';
                    $cr_req  = ($cr->status ?? '')==='requested';
                    if(!empty($cr->start_datetime)){
                        $cr_ts=strtotime($cr->start_datetime);
                        $cr_when=date('D, M j, Y',$cr_ts).' · '.($cr->time_window ?: date('g:i A',$cr_ts));
                    } else { $cr_when=($cr->time_window ?: 'Time to confirm'); }
                ?>
                <div style="display:flex;align-items:center;gap:14px;padding:12px 18px;border-bottom:1px solid var(--border)">
                    <div class="six-client-initials" style="flex-shrink:0"><?php echo strtoupper(substr($cr_name,0,1)); ?></div>
                    <div style="flex:1;min-width:0">
                        <div style="font-size:13px;font-weight:600"><?php echo esc_html($cr_name);?>
                            <span style="font-size:9.5px;font-weight:700;padding:2px 7px;border-radius:20px;margin-left:6px;<?php echo $cr_req?'background:rgba(99,102,241,.15);color:#6366f1':'background:rgba(86,211,100,.14);color:#1a7a2e';?>"><?php echo $cr_req?'Requested':'Scheduled';?></span>
                        </div>
                        <div style="font-size:11px;color:var(--text3);margin-top:2px">
                            <strong><?php echo esc_html($cr_when);?></strong>
                            <?php if(!empty($cr->notes)):?> &middot; <?php echo esc_html(mb_substr($cr->notes,0,80));?><?php endif;?>
                        </div>
                    </div>
                    <?php if(!empty($cr->meet_link)):?><a href="<?php echo esc_url($cr->meet_link);?>" target="_blank" class="six-btn six-btn-ghost six-btn-sm" style="color:var(--cyan)">Join Meet</a><?php endif;?>
                    <a href="?tab=clients&client=<?php echo intval($cr->client_id);?>" class="six-btn six-btn-ghost six-btn-sm">Profile</a>
                </div>
                <?php endforeach;?>
            </div>
        </div>
        <?php endif;?>

        <!-- Pending Service Approvals -->
        <?php if(!empty($pending_svcs)):?>
        <div class="six-card" style="margin-bottom:16px">
            <div class="six-card-header"><span class="six-card-title">Service Approvals <span style="font-size:11px;color:var(--warning);background:rgba(227,179,65,.12);padding:2px 8px;border-radius:10px;margin-left:4px"><?php echo count($pending_svcs);?></span></span></div>
            <div class="six-card-body" style="padding:0">
            <?php foreach($pending_svcs as $ps):
                $ps_slug = $ps->service_slug ?? '';
            ?>
            <div style="display:flex;align-items:center;gap:12px;padding:14px 18px;border-bottom:1px solid var(--border);flex-wrap:wrap">
                <div style="flex:1;min-width:180px">
                    <div style="font-size:13px;font-weight:600"><?php echo esc_html($ps->client_name);?></div>
                    <div style="font-size:11px;color:var(--text3);margin-top:2px"><?php echo esc_html($ps->service_name);?> · $<?php echo number_format(floatval($ps->budget??0),0);?>/mo · <span style="color:var(--warning)">Pending</span></div>
                </div>
                <a href="?tab=clients&client=<?php echo intval($ps->client_id);?>&ctab=services" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px">Open client</a>
                <button class="six-btn six-btn-primary six-btn-sm" onclick="sixApproveService(this,<?php echo intval($ps->id);?>,<?php echo intval($ps->client_id);?>,'<?php echo esc_js($ps_slug);?>','<?php echo esc_js($ps->service_name);?>')" style="font-size:11px">Approve &amp; Set Up</button>
            </div>
            <?php endforeach;?>
            </div>
        </div>
        <?php endif;?>

        <?php if(!empty($budget_requests)):?>
        <div class="six-card">
            <div class="six-card-header"><span class="six-card-title">Budget Change Requests</span></div>
            <div class="six-card-body" style="padding:0">
            <table class="six-table"><thead><tr><th>Client</th><th>Service</th><th>Current</th><th>Requested</th><th>Set Final & Approve</th><th></th></tr></thead><tbody>
            <?php foreach($budget_requests as $br):?>
            <tr id="breq-<?php echo $br['client_id'].'-'.$br['id'];?>">
                <td><strong><?php echo esc_html($br['client_name']);?></strong></td>
                <td><?php echo esc_html($br['service_name']);?></td>
                <td style="color:var(--text3)">$<?php echo number_format(floatval($br['budget']??0),0);?>/mo</td>
                <td style="color:var(--warning);font-weight:700">$<?php echo number_format($br['requested_budget'],0);?>/mo</td>
                <td>
                    <div style="display:flex;gap:6px;align-items:center">
                        <span style="color:var(--text3);font-size:11px">$</span>
                        <input type="number" class="six-input budget-final" value="<?php echo intval($br['requested_budget']);?>" style="width:80px;padding:4px 8px;font-size:12px">
                        <span style="color:var(--text3);font-size:11px">/mo</span>
                        <button class="six-btn six-btn-primary six-btn-sm six-approve-budget"
                                data-client="<?php echo $br['client_id'];?>" data-service="<?php echo $br['id'];?>">Approve</button>
                    </div>
                </td>
                <td><button class="six-btn six-btn-ghost six-btn-sm six-decline-budget" data-client="<?php echo $br['client_id'];?>" data-service="<?php echo $br['id'];?>" style="color:var(--danger)">Decline</button></td>
            </tr>
            <?php endforeach;?>
            </tbody></table>
            </div>
        </div>
        <?php endif;?>
        <?php if($total_pending===0):?><div class="six-card"><div class="six-card-body" style="text-align:center;padding:40px;color:var(--text3)">Nothing pending.</div></div><?php endif;?>

    <?php /* ════════════ REPORTS ════════════ */ elseif($active_tab==='reports'):?>
        <div class="six-page-header"><div><h1 class="six-page-title">Reports</h1></div></div>
        <div class="six-card"><div class="six-card-body">
            <p style="font-size:12px;color:var(--text2)">To upload reports, open a client's page: <a href="?tab=clients">Clients →</a></p>
            <?php $all_rpts=$wpdb->get_results($wpdb->prepare(
                "SELECT DISTINCT r.*,u.display_name AS cname FROM {$wpdb->prefix}six_reports r
                 INNER JOIN {$wpdb->prefix}six_assignments a ON r.client_id=a.client_id AND a.advisor_id=%d
                 INNER JOIN {$wpdb->prefix}users u ON r.client_id=u.ID ORDER BY r.created_at DESC",$advisor_id));?>
            <?php if(empty($all_rpts)):?><div style="text-align:center;padding:30px;color:var(--text3)">No reports yet.</div>
            <?php else:?>
            <table class="six-table" style="margin-top:16px"><thead><tr><th>Client</th><th>Report</th><th>Period</th><th>Date</th><th></th></tr></thead><tbody>
            <?php foreach($all_rpts as $r):?>
            <tr><td><?php echo esc_html($r->cname);?></td><td><strong><?php echo esc_html($r->title);?></strong></td><td><?php echo esc_html($r->period?:'—');?></td><td style="font-size:11px;color:var(--text3)"><?php echo date('M j, Y',strtotime($r->created_at));?></td>
            <td><?php if($r->file_url):?><a href="<?php echo esc_url($r->file_url);?>" class="six-btn six-btn-secondary six-btn-sm" target="_blank">View</a><?php endif;?></td></tr>
            <?php endforeach;?>
            </tbody></table>
            <?php endif;?>
        </div></div>

    <?php /* ════════════ GOOGLE ADS SETUP ════════════ */ elseif($active_tab==='gads'):?>
        <div class="six-page-header">
            <div><h1 class="six-page-title">Google Ads — MCC Setup</h1>
            <p class="six-page-sub">One-time configuration. After this, advisors only need to enter a Customer ID per client.</p></div>
        </div>

        <!-- Status -->
        <div class="six-card" style="margin-bottom:16px;border-color:<?php echo $mcc_configured?'rgba(86,211,100,0.35)':'rgba(227,179,65,0.35)';?>">
            <div class="six-card-body" style="display:flex;align-items:center;gap:14px">
                <div style="font-size:28px"><?php echo $mcc_configured?'':'';?></div>
                <div>
                    <div style="font-weight:700;font-size:14px;color:<?php echo $mcc_configured?'var(--success)':'var(--warning)';?>"><?php echo $mcc_configured?'MCC Account Connected':'Setup Required';?></div>
                    <div style="font-size:12px;color:var(--text2);margin-top:3px">
                        <?php if($mcc_configured):?>
                            Manager ID: <code style="background:var(--dark3);padding:1px 6px;border-radius:4px"><?php echo esc_html(get_option('six_gads_manager_id','—'));?></code>
                            &nbsp;·&nbsp;
                            <?php $exp=intval(get_option('six_gads_token_expires',0));echo $exp>time()?'Token valid for '.human_time_diff(time(),$exp):'<span style="color:var(--danger)"> Token expired — re-enter refresh token below</span>';?>
                        <?php else:?>
                            Fill in the credentials below to connect your Google Ads Manager Account.
                        <?php endif;?>
                    </div>
                </div>
            </div>
        </div>

        <div class="six-card">
                <div class="six-card-header"><span class="six-card-title">MCC Credentials</span></div>
                <div class="six-card-body">
                    <?php
                    $mask = str_repeat('•',12);
                    $fields_display = array(
                        'six_gads_developer_token' => array('label'=>'Developer Token','type'=>'password','hint'=>'From <a href="https://ads.google.com/aw/apicenter" target="_blank" style="color:var(--cyan)">Google Ads API Center</a>'),
                        'six_gads_manager_id'      => array('label'=>'Manager Account ID (MCC)','type'=>'text','hint'=>'Your top-level manager account ID'),
                        'six_gads_client_id'       => array('label'=>'OAuth Client ID','type'=>'text','hint'=>'From <a href="https://console.cloud.google.com/apis/credentials" target="_blank" style="color:var(--cyan)">Google Cloud Console</a> → OAuth 2.0 Client IDs'),
                        'six_gads_client_secret'   => array('label'=>'OAuth Client Secret','type'=>'password','hint'=>'Your OAuth client secret'),
                        'six_gads_refresh_token'   => array('label'=>'MCC Refresh Token','type'=>'password','hint'=>'You already generated this — paste it here. Does NOT expire unless revoked.'));
                    foreach($fields_display as $key=>$f):
                        $has_val=!empty(get_option($key));
                    ?>
                    <div class="six-form-group">
                        <label class="six-label"><?php echo $f['label'];?></label>
                        <input class="six-input gads-field" type="<?php echo $f['type'];?>" id="<?php echo $key;?>"
                               value="<?php echo $has_val?esc_attr($f['type']==='text'?get_option($key):$mask):'';?>"
                               placeholder="<?php echo $f['type']==='password'?'Enter value…':get_option($key,'');?>"
                               style="<?php echo $f['type']==='password'&&$has_val?'letter-spacing:2px':'';?>">
                        <?php if($f['hint']):?><div style="font-size:11px;color:var(--text3);margin-top:3px"><?php echo $f['hint'];?></div><?php endif;?>
                    </div>
                    <?php endforeach;?>
                    <button class="six-btn six-btn-primary" id="save-mcc" style="margin-top:4px"> Save & Verify Connection</button>
                    <div id="mcc-result" style="margin-top:12px;font-size:12px"></div>
                </div>
            </div>
        </div>

    <?php /* ════════════ CALENDAR ════════════ */ elseif($active_tab==='calendar'):
        // Re-read these fresh — token may have just been saved by the callback handler
        $gcal_connected    = ! empty( get_user_meta($advisor_id,'six_gcal_refresh_token',true) );
        $gcal_email        = get_user_meta($advisor_id,'six_gcal_email',true);
        $oauth_url         = home_url('/advisor-portal/?tab=calendar&gcal_auth=1');
        $disconnect_url    = home_url('/advisor-portal/?tab=calendar&gcal_disconnect=1');

        // Show success banner if just connected
        if ( isset($_GET['gcal_success']) ) {
            echo '<div style="background:rgba(86,211,100,0.1);border:1px solid rgba(86,211,100,0.3);border-radius:8px;padding:12px 16px;margin-bottom:16px;font-size:13px;color:var(--success)"> Google Calendar connected successfully!</div>';
        }
        if ( isset($_GET['gcal_error']) ) {
            echo '<div style="background:rgba(255,107,107,0.1);border:1px solid var(--danger);border-radius:8px;padding:12px 16px;margin-bottom:16px;font-size:13px;color:var(--danger)"> Connection error: '.esc_html($_GET['gcal_error']).' — please try again.</div>';
        }

        // OAuth callback is handled by six_handle_gcal_oauth_callback() in admin-settings.php
        // It intercepts GET /advisor-portal/gcal/ at template_redirect priority 0,
        // exchanges the code for tokens, saves them, then redirects here with gcal_success=1.

        // Fetch upcoming events (next 7 days)
        $upcoming_events = array();
        if ($gcal_connected && class_exists('Six_Google_Calendar')) {
            $upcoming_events = Six_Google_Calendar::get_upcoming_events($advisor_id, 14) ?: array();
        }
        // Merge portal-booked meetings (six_appointments) — these already show on
        // the Overview but were never added to the Calendar tab. Works even when
        // Google Calendar isn't connected.
        if ( class_exists('Six_Appointments') ) {
            foreach ( ( Six_Appointments::get_upcoming_for_advisor($advisor_id, 30) ?: array() ) as $ap ) {
                if ( empty($ap->start_datetime) ) continue;
                $ap_ts = strtotime($ap->start_datetime);
                $ap_u  = get_userdata( intval($ap->client_id) );
                $upcoming_events[] = array(
                    'start'       => date('c', $ap_ts),
                    'end'         => date('c', $ap_ts + 1800),
                    'title'       => ( ($ap->status ?? '') === 'requested' ) ? 'Consultation (requested)' : 'Consultation call',
                    'client_name' => $ap_u ? $ap_u->display_name : ( 'Client #' . intval($ap->client_id) ),
                    'description' => $ap->notes ?? '',
                    'meet_link'   => $ap->meet_link ?? '',
                );
            }
            usort( $upcoming_events, function ( $a, $b ) { return strtotime($a['start']) - strtotime($b['start']); } );
        }

        // Group events by date
        $events_by_date = array();
        foreach ($upcoming_events as $ev) {
            $day = date('Y-m-d', strtotime($ev['start']));
            $events_by_date[$day][] = $ev;
        }
    ?>
        <div class="six-page-header" style="margin-bottom:24px">
            <div>
                <h1 class="six-page-title">Google Calendar</h1>
                <p class="six-page-sub">Your upcoming meetings and availability</p>
            </div>
            <?php if($gcal_connected):?>
            <a href="<?php echo esc_url($disconnect_url);?>" class="six-btn six-btn-ghost six-btn-sm" onclick="return confirm('Disconnect Google Calendar?')" style="color:var(--danger)">Disconnect</a>
            <?php endif;?>
        </div>

        <?php if(!$gcal_connected && empty($upcoming_events)): ?>
        <!-- Connect screen (only when there are no portal meetings to show either) -->
        <div style="max-width:480px;margin:60px auto;text-align:center">
            <div style="width:80px;height:80px;border-radius:50%;background:var(--dark3);border:1px solid var(--border);display:flex;align-items:center;justify-content:center;font-size:36px;margin:0 auto 24px"></div>
            <h2 style="font-family:var(--font-head);font-size:22px;font-weight:700;margin-bottom:12px">Connect Google Calendar</h2>
            <p style="font-size:14px;color:var(--text2);line-height:1.7;margin-bottom:32px">
                Sign in with Google to see your upcoming meetings, client calls, and availability directly in your advisor dashboard.
            </p>
            <?php if(get_option('six_google_client_id')):?>
            <a href="<?php echo esc_url($oauth_url);?>" class="six-btn six-btn-primary" style="font-size:15px;padding:14px 32px;display:inline-flex;align-items:center;gap:10px">
                <svg width="18" height="18" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.2l6.8-6.8C35.7 2.2 30.2 0 24 0 14.7 0 6.8 5.4 2.9 13.3l7.9 6.1C12.7 13.1 17.9 9.5 24 9.5z"/><path fill="#4285F4" d="M46.9 24.5c0-1.7-.1-3-.4-4.5H24v8.5h13.1c-.6 3-2.4 5.5-5 7.2l7.8 6c4.6-4.2 7-10.5 7-17.2z"/><path fill="#FBBC05" d="M10.8 28.6A14.6 14.6 0 0 1 9.5 24c0-1.6.3-3.1.7-4.6l-7.9-6.1A23.8 23.8 0 0 0 0 24c0 3.9.9 7.5 2.5 10.8l8.3-6.2z"/><path fill="#34A853" d="M24 48c6.2 0 11.5-2 15.3-5.5l-7.8-6c-2 1.4-4.6 2.2-7.5 2.2-6.1 0-11.3-3.6-13.2-9l-8.3 6.2C6.8 42.6 14.7 48 24 48z"/></svg>
                Sign in with Google
            </a>
            <?php else:?>
            <div style="background:rgba(227,179,65,0.1);border:1px solid rgba(227,179,65,0.3);border-radius:10px;padding:16px;font-size:13px;color:var(--warning)">
                 Google OAuth not configured. Go to <a href="<?php echo admin_url('admin.php?page=six-portal-settings');?>" style="color:var(--cyan)">WP Admin → 6ix Portal → Integrations</a> and add your Google OAuth Client ID and Secret.
            </div>
            <?php endif;?>
        </div>

        <?php else: ?>
        <!-- Connected — show calendar -->
        <div style="display:grid;grid-template-columns:1fr 300px;gap:20px;align-items:start">

            <!-- Upcoming meetings -->
            <div class="six-card">
                <div class="six-card-header">
                    <span class="six-card-title">Upcoming Meetings</span>
                    <?php if($gcal_email):?><span style="font-size:11px;color:var(--text3)"> <?php echo esc_html($gcal_email);?></span><?php endif;?>
                </div>
                <div class="six-card-body" style="padding:0">
                <?php if(empty($upcoming_events)):?>
                    <div style="padding:40px;text-align:center;color:var(--text3)">
                        <div style="font-size:32px;margin-bottom:12px"></div>
                        No meetings in the next 14 days.
                    </div>
                <?php else:?>
                    <?php
                    $today_str    = date('Y-m-d');
                    $tomorrow_str = date('Y-m-d',strtotime('+1 day'));
                    foreach ($events_by_date as $day => $events):
                        $day_label = $day===$today_str ? 'Today' : ($day===$tomorrow_str ? 'Tomorrow' : date('l, M j',$ts=strtotime($day)));
                        $day_color = $day===$today_str ? 'var(--pink)' : 'var(--text3)';
                    ?>
                    <div style="padding:12px 20px;background:var(--dark4);border-bottom:1px solid var(--border)">
                        <span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:<?php echo $day_color;?>"><?php echo esc_html($day_label);?></span>
                    </div>
                    <?php foreach($events as $ev):
                        $start_ts = strtotime($ev['start']);
                        $end_ts   = isset($ev['end']) ? strtotime($ev['end']) : 0;
                        $dur      = $end_ts ? round(($end_ts-$start_ts)/60) : 0;
                        $is_now   = $start_ts<=time() && $end_ts>=time();
                    ?>
                    <div style="display:flex;gap:16px;padding:14px 20px;border-bottom:1px solid rgba(255,255,255,0.04);<?php echo $is_now?'background:rgba(255,102,153,0.06)':'';?>">
                        <div style="min-width:58px;text-align:right;padding-top:2px">
                            <div style="font-size:13px;font-weight:700;color:<?php echo $is_now?'var(--pink)':'var(--text1)';?>"><?php echo date('g:i',$start_ts);?></div>
                            <div style="font-size:10px;color:var(--text3)"><?php echo date('A',$start_ts);?></div>
                        </div>
                        <div style="flex:1">
                            <div style="font-size:13px;font-weight:600;margin-bottom:3px">
                                <?php if($is_now):?><span style="font-size:9px;background:var(--pink);color:white;padding:2px 6px;border-radius:4px;margin-right:6px;font-weight:700">LIVE</span><?php endif;?>
                                <?php echo esc_html($ev['title']??'Meeting');?>
                            </div>
                            <?php if(!empty($ev['client_name'])): ?>
                            <div style="font-size:11px;color:var(--text3);margin-bottom:4px"><?php echo esc_html($ev['client_name']);?><?php if($dur): ?> · <?php echo $dur;?> min<?php endif;?></div>
                            <?php elseif($dur): ?>
                            <div style="font-size:11px;color:var(--text3);margin-bottom:4px"><?php echo $dur;?> min</div>
                            <?php endif;?>
                            <?php if(!empty($ev['description'])): ?>
                            <div style="font-size:11px;color:var(--text3)"><?php echo esc_html(substr($ev['description'],0,80));?><?php echo strlen($ev['description'])>80?'…':'';?></div>
                            <?php endif;?>
                            <?php if(!empty($ev['meet_link'])): ?>
                            <a href="<?php echo esc_url($ev['meet_link']);?>" target="_blank" class="six-btn six-btn-primary" style="font-size:11px;padding:5px 12px;margin-top:8px;display:inline-flex;align-items:center;gap:5px">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="white"><path d="M17 10.5V7a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-3.5l4 4v-11l-4 4z"/></svg>
                                Join Meet
                            </a>
                            <?php endif;?>
                        </div>
                    </div>
                    <?php endforeach;?>
                    <?php endforeach;?>
                <?php endif;?>
                </div>
            </div>

            <!-- Right: quick stats + connect info -->
            <div style="display:flex;flex-direction:column;gap:14px">
                <div class="six-card">
                    <div class="six-card-body" style="padding:16px">
                        <div style="font-size:11px;color:var(--text3);font-weight:600;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:12px">This Week</div>
                        <?php
                        $week_start = strtotime('monday this week');
                        $week_end   = strtotime('sunday this week 23:59:59');
                        $this_week  = array_filter($upcoming_events, function($e) use ($week_start,$week_end){ return strtotime($e['start'])>=$week_start&&strtotime($e['start'])<=$week_end; });
                        $today_ev   = array_filter($upcoming_events, function($e) use ($today_str){ return date('Y-m-d',strtotime($e['start']))=== $today_str; });
                        ?>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                            <div style="text-align:center;padding:12px;background:var(--dark4);border-radius:8px">
                                <div style="font-size:24px;font-weight:800;font-family:var(--font-head);color:var(--pink)"><?php echo count($today_ev);?></div>
                                <div style="font-size:10px;color:var(--text3);margin-top:2px">Today</div>
                            </div>
                            <div style="text-align:center;padding:12px;background:var(--dark4);border-radius:8px">
                                <div style="font-size:24px;font-weight:800;font-family:var(--font-head);color:var(--cyan)"><?php echo count($this_week);?></div>
                                <div style="font-size:10px;color:var(--text3);margin-top:2px">This Week</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="six-card" style="border-color:rgba(86,211,100,0.25)">
                    <div class="six-card-body" style="padding:14px 16px;display:flex;align-items:center;gap:10px">
                        <span style="font-size:22px"></span>
                        <div>
                            <div style="font-size:12px;font-weight:600;color:var(--success)">Calendar Connected</div>
                            <?php if($gcal_email):?><div style="font-size:11px;color:var(--text3);margin-top:2px"><?php echo esc_html($gcal_email);?></div><?php endif;?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php endif; // gcal_connected ?>


    <?php /* ════════════ INTELLIGENCE ════════════ */ elseif($active_tab==='intelligence'):
        // ── Onboarding drop-off funnel ────────────────────────────────────
        // Group every assigned client by the onboarding stage they stalled at,
        // so advisors can see exactly where and who is dropping out.
        $funnel_stages = array(
            1 => 'Account & Business',
            2 => 'Services Selected',
            3 => 'Questionnaire',
            4 => 'AI Strategy',
            5 => 'Agreement & Payment',
        );
        $stage_clients     = array(1=>array(),2=>array(),3=>array(),4=>array(),5=>array());
        $completed_clients = array();
        $odoo_base = rtrim( get_option('six_odoo_url',''), '/' );

        foreach ( ($all_client_ids ?: array()) as $cid ) {
            $cu = get_userdata($cid);
            if ( ! $cu ) continue;
            $row  = $wpdb->get_row($wpdb->prepare(
                "SELECT step, business_name, completed, updated_at FROM {$wpdb->prefix}six_checkout_progress WHERE user_id=%d", $cid));
            $done = get_user_meta($cid,'six_checkout_completed',true) || ($row && intval($row->completed)===1);
            $lead = get_user_meta($cid,'six_odoo_lead_id',true);
            $info = array(
                'id'    => $cid,
                'name'  => $cu->display_name ?: $cu->user_email,
                'email' => $cu->user_email,
                'biz'   => $row->business_name ?? '',
                'lead'  => $lead,
                'when'  => $row->updated_at ?? '',
            );
            if ( $done ) { $completed_clients[] = $info; continue; }
            $s = $row ? intval(preg_replace('/[^0-9]/','',(string)$row->step)) : 1;
            $s = max(1, min(5, $s ?: 1));
            $stage_clients[$s][] = $info;
        }
        $total_tracked = count($all_client_ids ?: array());
        $completed_ct  = count($completed_clients);
        $dropped_ct    = $total_tracked - $completed_ct;
        $conv_rate     = $total_tracked > 0 ? round(($completed_ct / $total_tracked) * 100) : 0;
        ?>

        <div class="six-page-header">
            <div>
                <h1 class="six-page-title">Onboarding Drop-off Funnel</h1>
                <p class="six-page-sub">See exactly where and who stalls during onboarding, and re-engage them.</p>
            </div>
        </div>

        <?php if($total_tracked === 0): ?>
        <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:48px;text-align:center;color:var(--text3)">
            No clients are assigned to you yet, so there is no funnel data to show.
        </div>
        <?php else: ?>

        <!-- Summary -->
        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:22px">
            <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px">
                <div style="font-size:12px;color:var(--text3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px">Completed</div>
                <div style="font-size:28px;font-weight:800;color:var(--success)"><?php echo $completed_ct; ?></div>
                <div style="font-size:12px;color:var(--text3);margin-top:2px"><?php echo $conv_rate; ?>% conversion</div>
            </div>
            <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px">
                <div style="font-size:12px;color:var(--text3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px">In Progress / Dropped</div>
                <div style="font-size:28px;font-weight:800;color:var(--warning)"><?php echo $dropped_ct; ?></div>
                <div style="font-size:12px;color:var(--text3);margin-top:2px">Not yet completed</div>
            </div>
            <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:18px">
                <div style="font-size:12px;color:var(--text3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px">Total Tracked</div>
                <div style="font-size:28px;font-weight:800;color:var(--text1)"><?php echo $total_tracked; ?></div>
                <div style="font-size:12px;color:var(--text3);margin-top:2px">Assigned to you</div>
            </div>
        </div>

        <!-- Funnel: each stage expands to the customers stalled there -->
        <div style="background:var(--dark2);border:1px solid var(--border);border-radius:14px;padding:20px">
            <div style="font-size:15px;font-weight:700;color:var(--text1);margin-bottom:16px">Where clients are stalling</div>
            <div style="display:flex;flex-direction:column;gap:10px">
            <?php foreach($funnel_stages as $sn => $slabel):
                $group = $stage_clients[$sn];
                $cnt   = count($group);
                $pct   = $dropped_ct > 0 ? round(($cnt / $dropped_ct) * 100) : 0;
            ?>
                <details style="border:1px solid var(--border);border-radius:10px;overflow:hidden" <?php echo $cnt>0?'':'aria-disabled="true"'; ?>>
                    <summary style="list-style:none;cursor:<?php echo $cnt>0?'pointer':'default'; ?>;padding:12px 14px;display:flex;align-items:center;gap:12px;background:var(--dark3)">
                        <span style="font-size:12px;color:var(--text3);min-width:150px">Step <?php echo $sn; ?> · <?php echo esc_html($slabel); ?></span>
                        <span style="flex:1;background:rgba(128,128,128,0.12);border-radius:5px;height:9px;overflow:hidden">
                            <span style="display:block;width:<?php echo $pct; ?>%;height:100%;background:<?php echo $cnt>0?'var(--warning)':'var(--border)'; ?>;border-radius:5px"></span>
                        </span>
                        <span style="font-size:14px;font-weight:700;color:var(--text1);min-width:30px;text-align:right"><?php echo $cnt; ?></span>
                    </summary>
                    <?php if($cnt>0): ?>
                    <div style="padding:6px 14px 12px">
                        <?php foreach($group as $g):
                            $odoo_link = ($odoo_base && $g['lead']) ? $odoo_base.'/web#id='.intval($g['lead']).'&model=crm.lead&view_type=form' : '';
                        ?>
                        <div style="display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--border)">
                            <div style="flex:1;min-width:0">
                                <div style="font-size:13px;font-weight:600;color:var(--text1)"><?php echo esc_html($g['biz'] ?: $g['name']); ?></div>
                                <div style="font-size:12px;color:var(--text3)"><?php echo esc_html($g['email']); ?><?php echo $g['when']?' · last active '.esc_html(human_time_diff(strtotime($g['when']),time())).' ago':''; ?></div>
                            </div>
                            <a href="?tab=clients&client=<?php echo intval($g['id']); ?>" class="six-btn six-btn-secondary six-btn-sm">View Profile</a>
                            <?php if($odoo_link): ?>
                            <a href="<?php echo esc_url($odoo_link); ?>" target="_blank" rel="noopener" class="six-btn six-btn-ghost six-btn-sm" style="gap:6px">Open in Odoo<?php echo class_exists('Six_Icon')?Six_Icon::get('external','','13px'):''; ?></a>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
            </div>
        </div>

        <?php endif; // end total_tracked ?>

    <?php /* ════════════ AI PLAYBOOKS & OUTCOMES ════════════ */ elseif($active_tab==='playbooks'): ?>

    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;flex-wrap:wrap;gap:12px">
        <div>
            <h1 class="six-page-title" style="margin:0">AI Playbooks &amp; Outcomes</h1>
            <p class="six-page-sub" style="margin:4px 0 0">Your reusable winning strategies and their measured results — the memory that makes the AI Strategist sharper over time.</p>
        </div>
    </div>

    <!-- Proven outcomes summary -->
    <div class="six-card" style="margin-bottom:20px">
        <div class="six-card-header"><span class="six-card-title">Measured Results (all clients)</span></div>
        <div class="six-card-body" id="oc-summary" style="font-size:13px;color:var(--text3)">Loading…</div>
    </div>

    <!-- Playbook library -->
    <div class="six-card" style="margin-bottom:20px">
        <div class="six-card-header">
            <span class="six-card-title">Playbook Library</span>
            <span id="pb-count" class="six-badge" style="background:rgba(255,102,153,.15);color:var(--pink)">0</span>
        </div>
        <div class="six-card-body" id="pb-list" style="display:flex;flex-direction:column;gap:12px">
            <div style="color:var(--text3);font-size:13px">Loading…</div>
        </div>
    </div>

    <!-- Tracked outcomes -->
    <div class="six-card">
        <div class="six-card-header">
            <span class="six-card-title">Tracked Outcomes</span>
            <span style="font-size:11px;color:var(--text3)">Baselines are captured when you share a strategy with a customer</span>
        </div>
        <div class="six-card-body" id="oc-list" style="padding:0">
            <div style="color:var(--text3);font-size:13px;padding:16px">Loading…</div>
        </div>
    </div>

    <script>
    (function(){
        var root=document.getElementById('pb-list');
        if(!root) return;
        function esc(s){ return (s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

        function liftChips(liftJson){
            var lift; try{ lift=JSON.parse(liftJson||'{}'); }catch(e){ lift={}; }
            var keys=Object.keys(lift||{}); if(!keys.length) return '<span style="color:var(--text3)">—</span>';
            var label={'gads.conversions':'Ads conv.','gads.clicks':'Ads clicks','ga4.conversions':'GA4 conv.','ga4.sessions':'Sessions','gsc.clicks':'Organic clicks','gsc.impressions':'Impressions','meta.leads':'Meta leads','meta.purchases':'Meta purch.','meta.clicks':'Meta clicks','meta.spend':'Meta spend'};
            return keys.slice(0,4).map(function(k){
                var v=lift[k], up=v>=0;
                return '<span style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:20px;margin-right:5px;background:'+(up?'rgba(86,211,100,.14)':'rgba(220,38,38,.12)')+';color:'+(up?'#1a7a2e':'#b91c1c')+'">'+(label[k]||k)+' '+(up?'+':'')+v+'%</span>';
            }).join('');
        }

        function loadErr(el,label,r){
            var msg=(r&&r.data&&(r.data.message||r.data))||'Request failed';
            el.innerHTML='<div style="color:var(--danger,#dc2626);font-size:12.5px;padding:4px 0">Couldn’t load '+label+': '+esc(String(msg))+'. Try refreshing.</div>';
        }
        function loadPlaybooks(){
            post({action:'six_ai_playbooks_list'}).then(function(r){
                if(!(r&&r.success)){ loadErr(root,'playbooks',r); document.getElementById('pb-count').textContent='0'; return; }
                root.innerHTML='';
                var pbs=(r.data.playbooks)||[];
                document.getElementById('pb-count').textContent=pbs.length;
                if(!pbs.length){ root.innerHTML='<div style="color:var(--text3);font-size:13px">No playbooks yet. In a client’s AI Strategy chat, click <strong>Save as playbook</strong> on a strong answer to build your library.</div>'; return; }
                pbs.forEach(function(p){
                    var d=document.createElement('div');
                    d.style.cssText='border:1px solid var(--border);border-radius:12px;padding:14px 16px';
                    d.innerHTML=
                        '<div style="display:flex;align-items:flex-start;gap:10px;flex-wrap:wrap">'
                        +'<div style="flex:1;min-width:0">'
                          +'<div style="font-size:14px;font-weight:700;color:var(--text1)">'+esc(p.title)+'</div>'
                          +'<div style="font-size:11px;color:var(--text3);margin-top:2px">'+esc(p.industry||'any industry')+' · '+esc(p.service||'general')+' · used '+p.uses+'×</div>'
                        +'</div>'
                        +'<button class="six-btn six-btn-ghost six-btn-sm pb-edit" style="font-size:11px;color:var(--cyan)">Edit</button>'
                        +'<button class="six-btn six-btn-ghost six-btn-sm pb-del" style="font-size:11px;color:var(--danger)">Delete</button>'
                        +'</div>'
                        +'<div class="pb-body" style="font-size:12.5px;color:var(--text2);line-height:1.6;margin-top:8px;white-space:pre-wrap;max-height:120px;overflow:hidden">'+esc((p.content||'').slice(0,600))+'</div>'
                        +'<div class="pb-editform" style="display:none;margin-top:10px">'
                          +'<div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:8px;margin-bottom:8px">'
                            +'<input class="six-input pb-f-title" value="'+esc(p.title)+'" placeholder="Title" style="font-size:12px">'
                            +'<input class="six-input pb-f-ind" value="'+esc(p.industry)+'" placeholder="Industry" style="font-size:12px">'
                            +'<input class="six-input pb-f-svc" value="'+esc(p.service)+'" placeholder="Service/mode" style="font-size:12px">'
                          +'</div>'
                          +'<textarea class="six-input pb-f-content" rows="6" style="font-size:12px;width:100%;resize:vertical">'+esc(p.content)+'</textarea>'
                          +'<div style="margin-top:8px;display:flex;gap:8px"><button class="six-btn six-btn-primary six-btn-sm pb-save" style="font-size:11px">Save</button><button class="six-btn six-btn-ghost six-btn-sm pb-cancel" style="font-size:11px">Cancel</button><span class="pb-msg" style="font-size:11px;align-self:center;color:var(--text3)"></span></div>'
                        +'</div>';
                    d.querySelector('.pb-edit').addEventListener('click',function(){ d.querySelector('.pb-editform').style.display='block'; d.querySelector('.pb-body').style.display='none'; });
                    d.querySelector('.pb-cancel').addEventListener('click',function(){ d.querySelector('.pb-editform').style.display='none'; d.querySelector('.pb-body').style.display='block'; });
                    d.querySelector('.pb-del').addEventListener('click',function(){ if(!confirm('Delete this playbook?'))return; post({action:'six_ai_playbook_delete',id:p.id}).then(function(){ d.remove(); }); });
                    d.querySelector('.pb-save').addEventListener('click',function(){
                        var msg=d.querySelector('.pb-msg'); msg.textContent='Saving…';
                        post({action:'six_ai_playbook_update',id:p.id,
                            title:d.querySelector('.pb-f-title').value,
                            industry:d.querySelector('.pb-f-ind').value,
                            service:d.querySelector('.pb-f-svc').value,
                            content:d.querySelector('.pb-f-content').value
                        }).then(function(r){ msg.textContent=(r&&r.success)?'Saved':'Error'; if(r&&r.success) setTimeout(loadPlaybooks,600); });
                    });
                    root.appendChild(d);
                });
            }).catch(function(){ loadErr(root,'playbooks',null); document.getElementById('pb-count').textContent='0'; });
        }

        function summarize(sum){
            var el=document.getElementById('oc-summary');
            if(!sum||!sum.measured_clients){ el.innerHTML='No measured outcomes yet. Share strategies with customers, then click <strong>Measure</strong> after a few weeks to build your track record.'; return; }
            var avg=sum.avg_lift||{}; var keys=Object.keys(avg);
            var label={'gads.conversions':'Google Ads conversions','gads.clicks':'Google Ads clicks','ga4.conversions':'GA4 conversions','ga4.sessions':'Website sessions','gsc.clicks':'Organic clicks','gsc.impressions':'Search impressions','meta.leads':'Meta leads','meta.purchases':'Meta purchases','meta.clicks':'Meta clicks','meta.spend':'Meta spend'};
            var html='<div style="margin-bottom:8px">Across <strong>'+sum.measured_clients+'</strong> measured client'+(sum.measured_clients>1?'s':'')+':</div><div style="display:flex;flex-wrap:wrap;gap:8px">';
            keys.forEach(function(k){ var v=avg[k].avg_lift_pct, up=v>=0;
                html+='<span style="font-size:12px;font-weight:700;padding:4px 10px;border-radius:20px;background:'+(up?'rgba(86,211,100,.14)':'rgba(220,38,38,.12)')+';color:'+(up?'#1a7a2e':'#b91c1c')+'">'+(label[k]||k)+': '+(up?'+':'')+v+'% avg</span>';
            });
            html+='</div>';
            el.innerHTML=html;
        }

        function loadOutcomes(){
            post({action:'six_ai_outcomes_list'}).then(function(r){
                var list=document.getElementById('oc-list');
                var ocs=(r&&r.success&&r.data.outcomes)||[];
                summarize(r&&r.data&&r.data.summary);
                if(!ocs.length){ list.innerHTML='<div style="color:var(--text3);font-size:13px;padding:16px">No tracked outcomes yet.</div>'; return; }
                list.innerHTML='';
                ocs.forEach(function(o){
                    var row=document.createElement('div');
                    row.style.cssText='display:flex;align-items:center;gap:12px;padding:12px 16px;border-bottom:1px solid var(--border);flex-wrap:wrap';
                    var measured=o.status==='measured';
                    row.innerHTML=
                        '<div style="flex:1;min-width:180px">'
                          +'<div style="font-size:13px;font-weight:600;color:var(--text1)">'+esc(o.client_name)+' · '+esc(o.title)+'</div>'
                          +'<div style="font-size:11px;color:var(--text3);margin-top:2px">'+esc(o.industry||'—')+' · baseline '+esc((o.baseline_at||'').slice(0,10))+(measured?' · measured '+esc((o.result_at||'').slice(0,10)):'')+'</div>'
                        +'</div>'
                        +'<div style="flex:1;min-width:160px">'+(measured?liftChips(o.lift_json):'<span style="font-size:11px;color:var(--text3)">Tracking — not yet measured</span>')+'</div>'
                        +'<button class="six-btn six-btn-primary six-btn-sm oc-measure" style="font-size:11px">'+(measured?'Re-measure':'Measure')+'</button>';
                    row.querySelector('.oc-measure').addEventListener('click',function(){
                        var b=this; b.textContent='Measuring…'; b.disabled=true;
                        post({action:'six_ai_measure_outcome',outcome_id:o.id}).then(function(r){ b.disabled=false; b.textContent='Re-measure'; if(r&&r.success){ loadOutcomes(); } else { b.textContent='Retry'; alert((r&&r.data)||'Could not measure — check that the client’s accounts are connected.'); } });
                    });
                    list.appendChild(row);
                });
            }).catch(function(){ document.getElementById('oc-list').innerHTML='<div style="color:var(--danger,#dc2626);font-size:12.5px;padding:16px">Couldn’t load outcomes — the server returned an error. Try refreshing.</div>'; });
        }

        function init(){ loadPlaybooks(); loadOutcomes(); }
        if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',init); else init();
    })();
    </script>
    <?php /* ════════════ FORM SUBMISSIONS ════════════ */ elseif($active_tab==='form-submissions'):
        include SIX_PLUGIN_DIR . 'templates/advisor-tab-form-submissions.php';
    /* ════════════ PRIORITY LEADS ════════════ */ elseif($active_tab==='priority-leads'):
        include SIX_PLUGIN_DIR . 'templates/advisor-tab-priority-leads.php';
    /* ════════════ CONNECT CLAUDE ════════════ */ elseif($active_tab==='claude'):
        include SIX_PLUGIN_DIR . 'templates/advisor-tab-claude.php';
    endif;?>
    </main>
</div>

<script>
// Global vars + helpers accessible by all script blocks (AI chat, playbooks,
// outcomes and messaging each run in their own IIFE and share post() from here).
var AJAX = '<?php echo esc_js($ajax_url);?>';
var NONCE = '<?php echo esc_js($nonce);?>';
var INI = '<?php echo esc_js($initials);?>';
function post(data){ return fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(Object.assign({nonce:NONCE},data))}).then(function(r){ return r.json(); }); }

// ── Edit a tracked metric: load its values into that service's form ──────
// (Called from an inline onclick, so it must be global.) The save handler
// upserts by client+service+label, so re-saving the same label updates it.
function populateMetricForm(id, label, current, previous, target, slug){
    var form=document.getElementById('metric-form-'+slug);
    if(!form) return;

    // Edit has to open the panel the fields are in. The three panels under a
    // service are collapsed by default, so clicking Edit filled boxes nobody
    // could see, scrolled to a closed panel, and focused a hidden input —
    // which reads as a button that does nothing.
    var act=document.querySelector('.six-svc-act[data-slug="'+slug+'"][data-act="metrics"]');
    if(act && act.getAttribute('aria-expanded')!=='true') act.click();

    // And the service's own tab, if the advisor is looking at another one.
    var tab=document.querySelector('.six-svctab[data-svc="'+slug+'"]');
    if(tab){
        var pane=document.querySelector('[data-svcpane="'+slug+'"]');
        if(pane && pane.style.display==='none') tab.click();
    }

    var set=function(sel,val){ var el=document.querySelector(sel); if(el) el.value=(val==null?'':String(val)); };
    set('.metric-label-'+slug, label);
    set('.metric-current-'+slug, current);
    set('.metric-prev-'+slug, previous);
    set('.metric-target-'+slug, target);
    try{ form.scrollIntoView({behavior:'smooth',block:'center'}); }catch(e){}
    var cur=document.querySelector('.metric-current-'+slug); if(cur) cur.focus();
    form.style.transition='box-shadow .2s'; form.style.boxShadow='0 0 0 2px var(--cyan)';
    setTimeout(function(){ form.style.boxShadow=''; },1200);
}

// ── Advisor: add / update a client's card (inline Stripe Elements) ───────
function sixLoadStripe(cb){
    if(window.Stripe){cb();return;}
    var s=document.createElement('script');s.src='https://js.stripe.com/v3/';
    s.onload=function(){cb();};s.onerror=function(){cb(new Error('Could not load Stripe.'));};
    document.head.appendChild(s);
}
function sixCardFlow(opts){
    opts=opts||{}; var params=opts.params||{};
    var ov=document.createElement('div'); ov.className='six-modal-ov';
    ov.style.cssText='position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;padding:20px';
    ov.innerHTML='<div style="background:var(--dark2,#161B22);border:1px solid var(--border,#30363D);border-radius:14px;max-width:440px;width:100%;padding:22px;color:var(--text1,#F0F4F8)">'
        +'<div style="font-size:15px;font-weight:700;margin-bottom:4px">'+(opts.title||'Add card for customer')+'</div>'
        +'<div style="font-size:12px;color:var(--text3,#8B96A3);margin-bottom:14px">The card is sent straight to Stripe and saved to the customer’s account — enter it with the customer’s consent.</div>'
        +'<div id="six-cardflow-el" style="background:#fff;border:1px solid var(--border,#30363D);border-radius:10px;padding:12px 14px;min-height:44px"></div>'
        +'<div id="six-cardflow-err" style="font-size:12px;color:var(--danger,#FF6B6B);margin-top:8px;min-height:16px"></div>'
        +'<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:14px">'
        +'<button type="button" id="six-cardflow-cancel" class="six-btn six-btn-ghost six-btn-sm">Cancel</button>'
        +'<button type="button" id="six-cardflow-save" class="six-btn six-btn-primary six-btn-sm" disabled style="opacity:.6">Save card</button>'
        +'</div></div>';
    document.body.appendChild(ov);
    var errEl=ov.querySelector('#six-cardflow-err'), saveBtn=ov.querySelector('#six-cardflow-save');
    function close(){ ov.remove(); }
    ov.querySelector('#six-cardflow-cancel').addEventListener('click',close);
    ov.addEventListener('click',function(e){ if(e.target===ov) close(); });
    errEl.textContent='Loading secure form…';
    sixLoadStripe(function(loadErr){
        if(loadErr){ errEl.textContent=loadErr.message; return; }
        post(Object.assign({action:opts.setupAction},params)).then(function(r){
            if(!(r&&r.success&&r.data&&r.data.client_secret&&r.data.pk)){ errEl.textContent=(r&&r.data&&(r.data.message||r.data))||'Could not start card setup.'; return; }
            var secret=r.data.client_secret, stripe=Stripe(r.data.pk), elements=stripe.elements();
            var card=elements.create('card',{hidePostalCode:true,style:{base:{fontSize:'15px',color:'#0F1923','::placeholder':{color:'#8B96A3'}}}});
            card.mount('#six-cardflow-el'); errEl.textContent='';
            card.on('change',function(ev){ errEl.textContent=ev.error?ev.error.message:''; saveBtn.disabled=!ev.complete; saveBtn.style.opacity=ev.complete?'1':'.6'; });
            saveBtn.addEventListener('click',function(){
                saveBtn.disabled=true; saveBtn.textContent='Saving…'; errEl.style.color='var(--text3,#8B96A3)'; errEl.textContent='Confirming with Stripe…';
                stripe.confirmCardSetup(secret,{payment_method:{card:card}}).then(function(res){
                    if(res.error){ errEl.style.color='var(--danger,#FF6B6B)'; errEl.textContent=res.error.message; saveBtn.disabled=false; saveBtn.textContent='Save card'; return; }
                    post(Object.assign({action:opts.saveAction,payment_method_id:res.setupIntent.payment_method},params)).then(function(sr){
                        if(sr&&sr.success){ errEl.style.color='var(--success,#56D364)'; errEl.textContent='Card saved. Refreshing…'; setTimeout(function(){ location.reload(); },900); }
                        else { errEl.style.color='var(--danger,#FF6B6B)'; errEl.textContent=(sr&&sr.data&&(sr.data.message||sr.data))||'Could not save the card.'; saveBtn.disabled=false; saveBtn.textContent='Save card'; }
                    }).catch(function(){ errEl.textContent='Network error saving card.'; saveBtn.disabled=false; saveBtn.textContent='Save card'; });
                });
            });
        }).catch(function(){ errEl.textContent='Network error starting card setup.'; });
    });
}
(function(){
    var b=document.getElementById('adv-add-card-btn');
    if(b) b.addEventListener('click',function(){
        sixCardFlow({ setupAction:'six_admin_stripe_setup', saveAction:'six_admin_save_card',
            title:'Add card for customer', params:{client_id:b.dataset.client} });
    });
})();
</script>
<script>
(function(){
'use strict';
// AJAX, NONCE, INI and post() defined globally above.

// ── Messaging ───────────────────────────────────────────────────────────────
var msgSend = document.getElementById('six-msg-send');
var msgIn   = document.getElementById('six-msg-input');
if(msgSend && msgIn){
    var doSend = function(){
        var msg = msgIn.value.trim(), receiver = msgIn.dataset.receiver;
        if(!msg||!receiver) return;
        post({action:'six_send_message',receiver_id:receiver,message:msg}).then(function(res){
            if(res.success){
                var t=document.getElementById('six-msg-thread');
                var d=document.createElement('div'); d.className='six-msg mine';
                d.innerHTML='<div class="six-msg-avatar" style="background:linear-gradient(135deg,var(--pink),#8781BA)">'+INI+'</div><div><div class="six-msg-bubble">'+msg.replace(/</g,'&lt;')+'</div><div class="six-msg-time">just now</div></div>';
                t.appendChild(d); t.scrollTop=t.scrollHeight; msgIn.value='';
            }
        });
    };
    msgSend.addEventListener('click',doSend);
    msgIn.addEventListener('keydown',function(e){if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();doSend();}});
}
var thread=document.getElementById('six-msg-thread');
if(thread) thread.scrollTop=thread.scrollHeight;
var composeGo=document.getElementById('compose-go');
if(composeGo) composeGo.addEventListener('click',function(){var id=document.getElementById('compose-to').value;if(id)window.location.href='?tab=messages&with='+id;});

// ── Approve Service ─────────────────────────────────────────────────────────
// Exposed on window because the button uses an inline onclick, which can only
// reach global functions (this whole block runs inside an IIFE).
// Approve now opens the guided setup wizard (advisor enters service info +
// metrics, then activates). Callers without a slug fall back to direct approve.
window.sixApproveService = sixApproveService;
function sixApproveService(btn, serviceId, clientId, slug, name) {
    if (!serviceId) { alert('Missing service ID'); return; }
    if (slug) { sixServiceWizard(serviceId, clientId, slug, name || 'Service', true); return; }
    sixDirectApprove(btn, serviceId, clientId);
}
function sixDirectApprove(btn, serviceId, clientId) {
    btn.textContent = 'Approving…';
    btn.disabled = true;
    btn.style.opacity = '0.7';
    var currentNonce = (typeof NONCE !== 'undefined') ? NONCE : '';
    fetch(AJAX, {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({ action:'six_approve_service', nonce:currentNonce, service_id:String(serviceId), client_id:String(clientId||0) })
    })
    .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
    .then(function(res){
        if (res.success) {
            btn.textContent = '✓ Approved';
            btn.style.background = 'var(--success)'; btn.style.borderColor = 'var(--success)';
            setTimeout(function(){ location.reload(); }, 800);
        } else {
            btn.textContent = 'Approve Service'; btn.disabled = false; btn.style.opacity = '1';
            alert('Error: ' + (res.data || 'Could not approve service'));
        }
    })
    .catch(function(err){
        btn.textContent = 'Approve Service'; btn.disabled = false; btn.style.opacity = '1';
        alert('Network error — please try again'); console.error('Approve error:', err);
    });
}

// ── Guided service-activation wizard ────────────────────────────────────────
// Per-service fields the advisor fills in. Keys matching a data-source meta
// name (six_gads_customer_id, six_ga4_property_id, six_gsc_site,
// six_gbp_location_id, six_meta_ad_account_id) auto-connect the client's live
// data when saved.
/**
 * Service setup fields.
 *
 * `g` groups each field:
 *   'int'  — an integration the advisor has to connect. These are the only
 *            things this step genuinely needs from them, and they are what
 *            makes live metrics work.
 *   'ans'  — something the client already answered at onboarding. Prefilled
 *            from their profile and shown for confirmation, not asked afresh.
 *   'note' — free text.
 *
 * The split exists because the wizard used to ask an SEO client for their
 * target keywords, cities and competitors a second time, having already
 * collected all three during signup.
 */
var SIX_SVC_FIELDS = {
  'google-ads': [
    {k:'six_gads_customer_id', label:'Google Ads Account ID (Customer ID)', ph:'123-456-7890', g:'int'},
    {k:'six_ga4_property_id', label:'GA4 Property ID', ph:'e.g. 312345678', g:'int'},
    {k:'six_gtm_container_id', label:'Google Tag / GTM Container ID', ph:'GTM-XXXXXXX', g:'int'},
    {k:'six_meta_ad_account_id', label:'Meta Ad Account ID', ph:'act_1234567890', g:'int'},
    {k:'landing_url', label:'Landing page URL', ph:'https://…', g:'int'},
    {k:'objective', label:'Primary objective', ph:'Leads / Calls / Sales', g:'ans'},
    {k:'target_locations', label:'Target locations', ph:'Toronto, Mississauga, GTA', g:'ans'},
    {k:'notes', label:'Setup notes', ph:'Anything the team should know', ta:true, g:'note'}
  ],
  'seo': [
    {k:'website_url', label:'Website URL', ph:'https://…', g:'int'},
    {k:'six_gsc_site', label:'Search Console property', ph:'https://example.com/ or sc-domain:example.com', g:'int'},
    {k:'six_ga4_property_id', label:'GA4 Property ID', ph:'e.g. 312345678', g:'int'},
    {k:'six_gtm_container_id', label:'Google Tag / GTM Container ID', ph:'GTM-XXXXXXX', g:'int'},
    {k:'six_gbp_location_id', label:'GMB ID', ph:'Place ID or listing name', g:'int'},
    {k:'target_keywords', label:'Target keywords', ph:'plumber toronto, emergency plumber…', ta:true, g:'ans'},
    {k:'target_cities', label:'Target cities', ph:'Toronto, Vaughan, Markham', g:'ans'},
    {k:'competitors', label:'Competitor sites', ph:'competitor1.com, competitor2.com', g:'ans'},
    {k:'notes', label:'Setup notes', ph:'', ta:true, g:'note'}
  ],
  'google-business': [
    {k:'six_gbp_location_id', label:'GBP Location / Listing ID', ph:'Place ID or listing name', g:'int'},
    {k:'website_url', label:'Website URL', ph:'https://…', g:'int'},
    {k:'primary_category', label:'Primary category', ph:'e.g. Plumber', g:'ans'},
    {k:'service_areas', label:'Service areas', ph:'Toronto, GTA', g:'ans'},
    {k:'notes', label:'Setup notes', ph:'', ta:true, g:'note'}
  ],
  'website': [
    {k:'domain', label:'Domain', ph:'example.com', g:'int'},
    {k:'six_ga4_property_id', label:'GA4 Property ID', ph:'e.g. 312345678', g:'int'},
    {k:'scope', label:'Project scope / pages', ph:'Home, Services, About, Contact…', ta:true, g:'ans'},
    {k:'timeline', label:'Target timeline', ph:'e.g. 4 weeks', g:'ans'},
    {k:'notes', label:'Setup notes', ph:'', ta:true, g:'note'}
  ]
};

window.sixServiceWizard = sixServiceWizard;
function sixServiceWizard(serviceId, clientId, slug, name, activateMode){
  var W = { step:1, activate:!!activateMode, config:{}, metrics:[], catalog:[], kpis:{}, budget:0 };
  var esc=function(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');};
  var fields = SIX_SVC_FIELDS[slug] || [{k:'account_id',label:'Account / Reference ID',ph:''},{k:'notes',label:'Setup notes',ph:'',ta:true}];

  var ov=document.getElementById('six-wiz-ov'); if(ov) ov.remove();
  ov=document.createElement('div'); ov.id='six-wiz-ov'; ov.className='six-modal-ov';
  ov.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px';
  ov.innerHTML='<div style="background:var(--dark2,#15151c);border:1px solid var(--border,#2a2a35);border-radius:16px;width:100%;max-width:560px;max-height:90vh;display:flex;flex-direction:column;overflow:hidden">'
    +'<div style="padding:18px 20px;border-bottom:1px solid var(--border,#2a2a35);display:flex;align-items:center;justify-content:space-between;gap:10px">'
      +'<div><div style="font-size:14px;font-weight:700">'+(W.activate?'Activate ':'Set up ')+esc(name)+'</div>'
      +'<div id="wiz-steps" style="font-size:11px;color:var(--text3,#8a8a99);margin-top:3px"></div></div>'
      +'<button id="wiz-x" style="background:none;border:none;color:var(--text3,#8a8a99);font-size:24px;cursor:pointer;line-height:1">&times;</button>'
    +'</div>'
    +'<div id="wiz-body" style="padding:20px;overflow-y:auto;flex:1"><div style="font-size:12px;color:var(--text3,#8a8a99)">Loading…</div></div>'
    +'<div style="padding:14px 20px;border-top:1px solid var(--border,#2a2a35);display:flex;align-items:center;gap:10px">'
      +'<button id="wiz-back" class="six-btn six-btn-ghost six-btn-sm" style="font-size:12px">Back</button>'
      +'<div id="wiz-msg" style="font-size:11px;color:var(--text3,#8a8a99);flex:1;text-align:center"></div>'
      +'<button id="wiz-next" class="six-btn six-btn-primary six-btn-sm" style="font-size:12px">Next</button>'
    +'</div></div>';
  document.body.appendChild(ov);
  var body=ov.querySelector('#wiz-body'), stepsEl=ov.querySelector('#wiz-steps'),
      backBtn=ov.querySelector('#wiz-back'), nextBtn=ov.querySelector('#wiz-next'), msgEl=ov.querySelector('#wiz-msg');
  ov.querySelector('#wiz-x').onclick=function(){ ov.remove(); };
  ov.addEventListener('click',function(e){ if(e.target===ov) ov.remove(); });

  post({action:'six_get_service_setup',client_id:clientId,service_slug:slug}).then(function(r){
    if(r&&r.success&&r.data){
      if(r.data.config) W.config=r.data.config||{};
      W.answered = r.data.answered || [];
      // The metrics the customer's cards are actually built from, and what the
      // advisor has already confirmed for each.
      W.catalog = r.data.catalog || [];
      W.kpis    = r.data.kpis || {};
      W.budget  = r.data.budget || 0;
      if(r.data.metrics&&r.data.metrics.length) W.metrics=r.data.metrics.map(function(m){return {label:m.label,unit:m.unit,previous:m.previous,current:m.current,target:m.target};});
    }
    render();
  }).catch(render);

  function collectStep1(){
    body.querySelectorAll('[data-ck]').forEach(function(el){ W.config[el.dataset.ck]=el.value; });
    var b=body.querySelector('#wiz-budget');
    if(b) W.budget = b.value===''? '' : parseFloat(b.value);
    var term=body.querySelector('input[name="wiz-term"]:checked');
    if(term) W.config.plan_term = term.value;
  }
  function collectStep2(){
    // The catalog rows go to the customer's stat cards; the free rows go to
    // the service's detail table. Two different homes, collected separately.
    body.querySelectorAll('.wiz-krow').forEach(function(row){
      W.kpis[row.dataset.key] = {
        current:  row.querySelector('.k-cur').value,
        previous: row.querySelector('.k-prev').value,
        target:   row.querySelector('.k-tgt').value
      };
    });
    W.metrics=[];
    body.querySelectorAll('.wiz-mrow').forEach(function(row){
      var l=(row.querySelector('.m-label').value||'').trim(); if(!l) return;
      W.metrics.push({label:l,previous:row.querySelector('.m-prev').value,current:row.querySelector('.m-cur').value,target:row.querySelector('.m-tgt').value,unit:row.querySelector('.m-unit').value});
    });
  }

  function render(){
    var titles={1:'Service details',2:'Performance metrics',3:'Review'};
    stepsEl.textContent='Step '+W.step+' of 3 · '+titles[W.step];
    backBtn.style.visibility = W.step>1 ? 'visible':'hidden';
    nextBtn.textContent = W.step<3 ? 'Next' : (W.activate?'Activate service':'Save setup');
    nextBtn.disabled=false; msgEl.textContent='';
    if(W.step===1) renderStep1(); else if(W.step===2) renderStep2(); else renderStep3();
  }
  function renderStep1(){
    var answered = W.answered || [];
    function fieldHtml(f){
      var v=esc(W.config[f.k]||'');
      var known = answered.indexOf(f.k) > -1 && v !== '';
      return '<div style="margin-bottom:12px">'
        +'<label style="display:flex;align-items:center;gap:7px;font-size:11px;font-weight:600;color:var(--text2,#b5b5c5);margin-bottom:5px">'
          +esc(f.label)
          +(known?'<span style="font-size:9px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#56D364;background:rgba(86,211,100,.12);border:1px solid rgba(86,211,100,.3);border-radius:4px;padding:1px 5px">From their answers</span>':'')
        +'</label>'
        +(f.ta? '<textarea class="six-input" data-ck="'+f.k+'" rows="2" placeholder="'+esc(f.ph||'')+'" style="width:100%;font-size:12px;padding:8px 10px;resize:vertical">'+v+'</textarea>'
              : '<input class="six-input" data-ck="'+f.k+'" value="'+v+'" placeholder="'+esc(f.ph||'')+'" style="width:100%;font-size:12px;padding:8px 10px">')
        +'</div>';
    }
    function group(g){ return fields.filter(function(f){ return (f.g||'note')===g; }); }
    function head(t,sub){
      return '<div style="margin:2px 0 10px"><div style="font-size:11px;font-weight:800;letter-spacing:.7px;text-transform:uppercase;color:var(--text1,#fff)">'+t+'</div>'
        +(sub?'<div style="font-size:11px;color:var(--text3,#8a8a99);margin-top:3px;line-height:1.5">'+sub+'</div>':'')+'</div>';
    }

    var h='';
    var ints=group('int'), ans=group('ans'), notes=group('note');

    if(ints.length){
      h+=head('Connect their data','Account IDs the team needs. Each one you fill in starts pulling that client’s live numbers — which is what the metrics step below reads from.');
      ints.forEach(function(f){ h+=fieldHtml(f); });
    }
    if(ans.length){
      h+='<div style="height:10px"></div>'
        +head('From their onboarding answers','Already collected when they signed up. Confirm or correct — you do not need to re-enter anything that looks right.');
      ans.forEach(function(f){ h+=fieldHtml(f); });
    }
    if(notes.length){
      h+='<div style="height:10px"></div>';
      notes.forEach(function(f){ h+=fieldHtml(f); });
    }
    // The budget. What the client picked at signup was a guess made before
    // anyone had looked at their site; the advisor sets the real figure here.
    h+='<div style="height:10px"></div>'
      +head('Monthly budget','What they will actually be billed for this service. The figure they selected during signup is prefilled — change it to what you have quoted them. Changing it emails them the new amount.')
      +'<div style="display:flex;align-items:center;gap:8px">'
        +'<span style="font-size:13px;color:var(--text2,#b5b5c5)">$</span>'
        +'<input class="six-input" id="wiz-budget" type="number" min="0" step="1" value="'+esc(W.budget||'')+'" style="width:140px;font-size:12px;padding:8px 10px">'
        +'<span style="font-size:12px;color:var(--text3,#8a8a99)">per month</span>'
      +'</div>';

    // The engagement length. This is not an admin detail: it decides what the
    // strategy document commits to. A twelve-month plan and a six-month plan
    // are different deliverables — fewer pages, fewer links a month, and the
    // premium extras only on the year — so the plan has to be built for the
    // one they bought, not trimmed afterwards.
    h+='<div style="height:14px"></div>'
      +head('Plan length','Decides what the strategy document commits to. A Claude session reads this before it builds the plan, so the deliverables match what they were sold.')
      +'<div style="display:flex;gap:8px;flex-wrap:wrap">'
        +'<label style="display:flex;align-items:center;gap:7px;border:1px solid var(--border,#2a2a35);border-radius:9px;padding:9px 13px;cursor:pointer;font-size:12px">'
          +'<input type="radio" name="wiz-term" value="12" '+((W.config.plan_term||'12')==='12'?'checked':'')+'> 12 months'
          +'<span style="font-size:10.5px;color:var(--text3,#8a8a99)">full programme</span></label>'
        +'<label style="display:flex;align-items:center;gap:7px;border:1px solid var(--border,#2a2a35);border-radius:9px;padding:9px 13px;cursor:pointer;font-size:12px">'
          +'<input type="radio" name="wiz-term" value="6" '+((W.config.plan_term||'')==='6'?'checked':'')+'> 6 months'
          +'<span style="font-size:10.5px;color:var(--text3,#8a8a99)">reduced scope</span></label>'
      +'</div>';

    body.innerHTML=h;
  }
  function renderStep2(){
    body.innerHTML='<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:12px;flex-wrap:wrap">'
      +'<div style="font-size:12px;color:var(--text3,#8a8a99)">The numbers on their dashboard. Leave one blank and the card shows a dash and names the account to connect.</div>'
      +'<button id="wiz-suggest" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px;color:var(--pink,#ff4d8d)">Read current figures</button></div>'
      +'<div id="wiz-sources" style="display:none;font-size:11px;line-height:1.6;color:var(--text3,#8a8a99);background:var(--dark3,#1c1c24);border:1px solid var(--border,#2a2a35);border-radius:8px;padding:9px 11px;margin-bottom:10px"></div>'
      +'<div id="wiz-kpis"></div>'
      +'<div style="font-size:11px;font-weight:800;letter-spacing:.7px;text-transform:uppercase;color:var(--text1,#fff);margin:18px 0 4px">Anything else worth showing</div>'
      +'<div style="font-size:11px;color:var(--text3,#8a8a99);margin-bottom:10px;line-height:1.5">Extra rows appear in the service’s detail table, not on the four cards above.</div>'
      +'<div id="wiz-metrics"></div>'
      +'<button id="wiz-addm" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px;margin-top:8px">+ Add metric row</button>';

    // ── The cards' own metrics: fixed rows, named and with their unit stated,
    //    because "1,240" with no unit is a number the customer cannot read and
    //    a number the advisor can enter wrong.
    var klist=body.querySelector('#wiz-kpis');
    // Four columns now. The target used to be missing entirely here, so a
    // figure read during activation arrived on the customer's dashboard with
    // nothing to measure it against — which is why a card could sit at 0%
    // for ever with "Target: –". And every row can be cleared: an advisor
    // could edit a pulled number but had no way to say "do not show this one".
    var KGRID='display:grid;grid-template-columns:1fr 104px 104px 104px 26px;gap:8px;align-items:center';
    if((W.catalog||[]).length){
      var head=document.createElement('div');
      head.style.cssText=KGRID+';margin-bottom:6px';
      var th='font-size:9.5px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:var(--text3,#8a8a99)';
      head.innerHTML='<div></div>'
        +'<div style="'+th+'">Before</div>'
        +'<div style="'+th+'">Now</div>'
        +'<div style="'+th+'">Target</div><div></div>';
      var hint=document.createElement('div');
      hint.style.cssText='font-size:10.5px;color:var(--text3,#8a8a99);margin-bottom:8px;line-height:1.5';
      hint.textContent='Every figure here can be edited after it is read, and the × empties a row — '
        + 'an empty row means that card does not appear on the customer\'s dashboard at all.';
      klist.appendChild(hint);
      klist.appendChild(head);
    }
    (W.catalog||[]).forEach(function(c){
      var have=W.kpis[c.key]||{};
      var row=document.createElement('div'); row.className='wiz-krow'; row.dataset.key=c.key;
      row.style.cssText=KGRID+';margin-bottom:8px';
      var cell='width:100%;min-width:0;font-size:12px;padding:6px 8px';
      row.innerHTML='<div><div style="font-size:12px;font-weight:600;color:var(--text1,#fff)">'+esc(c.label)
          +(c.lower_better?' <span style="font-size:9.5px;font-weight:600;color:var(--text3,#8a8a99)">· lower is better</span>':'')+'</div>'
          +'<div style="font-size:10.5px;color:var(--text3,#8a8a99);margin-top:2px">'+esc(c.unit||'')+'</div></div>'
        +'<input class="six-input k-prev" value="'+esc(have.previous||'')+'" placeholder="—" style="'+cell+'">'
        +'<input class="six-input k-cur" value="'+esc(have.current||'')+'" placeholder="—" style="'+cell+'">'
        +'<input class="six-input k-tgt" value="'+esc(have.target||'')+'" placeholder="—" style="'+cell+'">'
        +'<button class="k-clr" title="Remove this metric — emptying the row takes the card off the customer\'s dashboard" style="background:none;border:none;color:var(--text3,#8a8a99);cursor:pointer;font-size:16px;line-height:1">&times;</button>';
      row.querySelector('.k-clr').onclick=function(){
        row.querySelectorAll('input').forEach(function(i){ i.value=''; });
        row.style.outline='none';
      };
      klist.appendChild(row);
    });
    if(!(W.catalog||[]).length) klist.innerHTML='<div style="font-size:12px;color:var(--text3,#8a8a99)">This service has no dashboard cards — it is tracked by delivery milestones instead.</div>';

    var list=body.querySelector('#wiz-metrics');
    function addRow(m){ m=m||{}; var row=document.createElement('div'); row.className='wiz-mrow';
      // min-width:0 on every cell, because a grid track is min-content wide by
      // default and an <input>'s min-content is its whole size attribute —
      // five of them in a 560px modal silently push the last two off the edge.
      var cell='font-size:12px;padding:6px 8px;min-width:0';
      row.style.cssText='display:grid;grid-template-columns:1.5fr 1.3fr .75fr .75fr .75fr auto;gap:6px;align-items:center;margin-bottom:6px';
      row.innerHTML='<input class="six-input m-label" placeholder="Metric" value="'+esc(m.label||'')+'" style="'+cell+'">'
        +'<input class="six-input m-unit" placeholder="per month" value="'+esc(m.unit||'')+'" style="'+cell+'">'
        +'<input class="six-input m-prev" placeholder="prev" value="'+esc(m.previous||'')+'" style="'+cell+'">'
        +'<input class="six-input m-cur" placeholder="now" value="'+esc(m.current||'')+'" style="'+cell+'">'
        +'<input class="six-input m-tgt" placeholder="target" value="'+esc(m.target||'')+'" style="'+cell+'">'
        +'<button class="m-del" title="Remove" style="background:none;border:none;color:var(--text3,#8a8a99);cursor:pointer;font-size:16px">&times;</button>';
      row.querySelector('.m-del').onclick=function(){ row.remove(); };
      list.appendChild(row);
    }
    if(W.metrics.length) W.metrics.forEach(addRow); else addRow();
    body.querySelector('#wiz-addm').onclick=function(){ addRow(); };
    body.querySelector('#wiz-suggest').onclick=function(){
      var sb=this; sb.disabled=true; sb.textContent='Reading…';
      var srcEl=body.querySelector('#wiz-sources');
      post({action:'six_suggest_metrics',client_id:clientId,service_slug:slug}).then(function(r){
        sb.disabled=false; sb.textContent='Read current figures';
        if(r&&r.success&&r.data&&r.data.metrics&&r.data.metrics.length){
          // Replace rather than append: reading twice should not leave two
          // copies of every metric for the advisor to clean up.
          collectStep2();
          // A measurement that matches one of the cards fills that card's own
          // box. Reading live figures that then sat in a free-text row the
          // dashboard never looks at was the whole problem.
          var keyed = {};
          r.data.metrics.forEach(function(n){ if(n.key) keyed[n.key]=n; });
          body.querySelectorAll('.wiz-krow').forEach(function(row){
            var n=keyed[row.dataset.key]; if(!n) return;
            if(n.current!=='' && n.current!=null) row.querySelector('.k-cur').value=n.current;
            if(n.previous) row.querySelector('.k-prev').value=n.previous;
            if(n.target) row.querySelector('.k-tgt').value=n.target;
            // The window each figure covers, under the row — Search Console
            // reports 28 days, GA4 reports 30, a page check is one moment, and
            // they were all arriving in a column headed "Now".
            if(n.period){
              var lbl=row.querySelector('div > div:nth-child(2)');
              if(lbl) lbl.innerHTML=esc(n.unit||lbl.textContent)+' · <span style="color:var(--text2,#b5b5c5)">'+esc(n.period)+'</span>';
            }
            row.style.outline='1px solid rgba(86,211,100,.45)';
            row.style.outlineOffset='3px';
          });
          var rest=r.data.metrics.filter(function(n){ return !n.key; });
          var keep=W.metrics.filter(function(m){
            return !rest.some(function(n){ return (n.label||'')===m.label; });
          });
          list.innerHTML=''; keep.concat(rest).forEach(addRow);
          if(srcEl){
            var html='<strong style="color:var(--text2,#b5b5c5)">Read from:</strong> '+(r.data.sources||[]).map(esc).join(' · ');
            if(r.data.note) html+='<div style="margin-top:5px">'+esc(r.data.note)+'</div>';
            srcEl.innerHTML=html; srcEl.style.display='block';
          }
        } else {
          var m=(r&&r.data&&(r.data.message||r.data))||'Nothing connected to read from yet.';
          if(srcEl){ srcEl.innerHTML=esc(m); srcEl.style.display='block'; }
          msgEl.textContent='';
        }
      }).catch(function(){ sb.disabled=false; sb.textContent='Read current figures'; msgEl.textContent='Network error.'; });
    };
  }
  function renderStep3(){
    var h='<div style="font-size:12px;color:var(--text3,#8a8a99);margin-bottom:12px">Review before '+(W.activate?'activating':'saving')+'.</div>';
    h+='<div style="border:1px solid var(--border,#2a2a35);border-radius:10px;overflow:hidden;margin-bottom:14px">';
    h+='<div style="padding:8px 12px;background:var(--dark3,#1c1c24);font-size:11px;font-weight:700;color:var(--text3,#8a8a99)">Service details</div>';
    var any=false;
    fields.forEach(function(f){ var v=W.config[f.k]; if(v){ any=true; h+='<div style="display:flex;gap:10px;padding:7px 12px;border-top:1px solid var(--border,#2a2a35);font-size:12px"><div style="width:150px;color:var(--text3,#8a8a99);flex-shrink:0">'+esc(f.label)+'</div><div style="flex:1;word-break:break-word">'+esc(v)+'</div></div>'; } });
    if(W.budget!==''&&W.budget!=null){ any=true; h+='<div style="display:flex;gap:10px;padding:7px 12px;border-top:1px solid var(--border,#2a2a35);font-size:12px"><div style="width:150px;color:var(--text3,#8a8a99);flex-shrink:0">Monthly budget</div><div style="flex:1;font-weight:600">$'+esc(W.budget)+'/mo</div></div>'; }
    if(!any) h+='<div style="padding:8px 12px;font-size:12px;color:var(--text3,#8a8a99)">No details entered.</div>';
    h+='</div>';

    // The cards first, because these are the numbers the customer opens the
    // dashboard to see.
    var filled=(W.catalog||[]).filter(function(c){ var k=W.kpis[c.key]||{}; return (k.current||'')!==''; });
    h+='<div style="border:1px solid var(--border,#2a2a35);border-radius:10px;overflow:hidden;margin-bottom:14px"><div style="padding:8px 12px;background:var(--dark3,#1c1c24);font-size:11px;font-weight:700;color:var(--text3,#8a8a99)">Their dashboard cards ('+filled.length+' of '+(W.catalog||[]).length+' set)</div>';
    (W.catalog||[]).forEach(function(c){
      var k=W.kpis[c.key]||{};
      var cur=(k.current||'')!=='' ? esc(k.current) : '<span style="color:var(--warning,#e3b341)">industry benchmark</span>';
      h+='<div style="display:flex;gap:10px;padding:7px 12px;border-top:1px solid var(--border,#2a2a35);font-size:12px">'
        +'<div style="flex:1"><div style="font-weight:600">'+esc(c.label)+'</div><div style="font-size:10.5px;color:var(--text3,#8a8a99)">'+esc(c.unit||'')+'</div></div>'
        +'<div style="color:var(--text3,#8a8a99);text-align:right">'+esc(k.previous||'–')+' &rarr; '+cur+'</div></div>';
    });
    if(!(W.catalog||[]).length) h+='<div style="padding:8px 12px;font-size:12px;color:var(--text3,#8a8a99)">This service has no dashboard cards.</div>';
    h+='</div>';

    h+='<div style="border:1px solid var(--border,#2a2a35);border-radius:10px;overflow:hidden"><div style="padding:8px 12px;background:var(--dark3,#1c1c24);font-size:11px;font-weight:700;color:var(--text3,#8a8a99)">Detail table ('+W.metrics.length+')</div>';
    if(W.metrics.length) W.metrics.forEach(function(m){ h+='<div style="display:flex;gap:10px;padding:7px 12px;border-top:1px solid var(--border,#2a2a35);font-size:12px"><div style="flex:1;font-weight:600">'+esc(m.label)+(m.unit?'<span style="font-weight:400;color:var(--text3,#8a8a99)"> · '+esc(m.unit)+'</span>':'')+'</div><div style="color:var(--text3,#8a8a99)">'+esc(m.previous||'–')+' &rarr; '+esc(m.current||'–')+' &rarr; target '+esc(m.target||'–')+'</div></div>'; });
    else h+='<div style="padding:8px 12px;font-size:12px;color:var(--text3,#8a8a99)">Nothing extra — the cards above are what they see.</div>';
    h+='</div>';
    body.innerHTML=h;
  }

  backBtn.onclick=function(){ if(W.step===2) collectStep2(); if(W.step>1){ W.step--; render(); } };
  nextBtn.onclick=function(){
    if(W.step===1){ collectStep1(); W.step=2; render(); return; }
    if(W.step===2){ collectStep2(); W.step=3; render(); return; }
    nextBtn.disabled=true; nextBtn.textContent='Saving…';
    post({action:'six_save_service_setup',client_id:clientId,service_id:serviceId,service_slug:slug,activate:W.activate?1:0,
          config:JSON.stringify(W.config),metrics:JSON.stringify(W.metrics),kpis:JSON.stringify(W.kpis),
          budget:(W.budget===''||W.budget==null)?'':String(W.budget)})
    .then(function(r){
      if(r&&r.success){
        var d=r.data||{};
        // A figure that did not reach the table the customer's cards read is
        // not a save, whatever the rest of the request did.
        var bad=Object.keys(d.kpis_failed||{});
        if(bad.length){
          nextBtn.disabled=false; nextBtn.textContent=W.activate?'Activate service':'Save setup';
          msgEl.style.color='var(--danger,#D93B3B)';
          msgEl.textContent=(d.kpis_failed._removed||d.kpis_failed._table
                            ||(bad.length+' dashboard figure(s) could not be saved.'));
          return;
        }
        nextBtn.textContent=W.activate?'Activated ✓':'Saved ✓';
        // Removals are reported, because the × used to look like it worked
        // and change nothing: the save only ever upserted, so a row the
        // advisor took off the list stayed on the customer's dashboard.
        if(d.metrics_removed){
          msgEl.style.color='var(--text3,#8a8a99)';
          msgEl.textContent=d.metrics_removed+' metric'+(d.metrics_removed===1?'':'s')+' removed from their dashboard.';
        }
        // When activating we report what else happened rather than reloading
        // straight past it — the advisor needs the questionnaire link in
        // hand in case the client's copy of the email goes astray.
        if(W.activate && (d.questionnaire_url || d.baseline || d.budget_changed)){
          var h='<div style="padding:4px 0 2px"><div style="font-size:13px;font-weight:700;color:#56D364;margin-bottom:10px">Service activated</div>';
          if(d.budget_changed){
            h+='<div style="font-size:12px;color:var(--text2,#b5b5c5);margin-bottom:10px">Budget set to $'+esc(String(d.budget_changed.to))+'/mo (they had selected $'+esc(String(d.budget_changed.from))+'/mo). They have been emailed the new amount.</div>';
          }
          if(d.kpis_saved){
            h+='<div style="font-size:12px;color:var(--text2,#b5b5c5);margin-bottom:10px">'+esc(String(d.kpis_saved))+' dashboard figure'+(d.kpis_saved===1?'':'s')+' saved — their cards now show your numbers.</div>';
          }
          if(d.baseline){
            h+='<div style="font-size:12px;color:var(--text2,#b5b5c5);margin-bottom:10px">Baseline snapshot taken ('+esc(String(d.baseline.metrics))+' metrics, '+esc(String(d.baseline.captured_at))+'). Every future check compares against this.</div>';
          }
          if(d.questionnaire_url){
            h+='<div style="font-size:12px;color:var(--text2,#b5b5c5);margin-bottom:6px">The strategy questionnaire has been emailed to the client. Their link, if you need to send it again:</div>'
              +'<div style="display:flex;gap:6px"><input class="six-input" id="wiz-qlink" readonly value="'+esc(d.questionnaire_url)+'" style="flex:1;font-size:11px;padding:7px 9px">'
              +'<button id="wiz-qcopy" class="six-btn six-btn-ghost six-btn-sm" style="font-size:11px">Copy</button></div>';
          }
          h+='<div style="margin-top:14px"><button id="wiz-done" class="six-btn six-btn-primary six-btn-sm" style="font-size:12px">Done</button></div></div>';
          body.innerHTML=h;
          stepsEl.textContent='';
          backBtn.style.visibility='hidden'; nextBtn.style.display='none';
          var cp=body.querySelector('#wiz-qcopy');
          if(cp) cp.onclick=function(){
            var f=body.querySelector('#wiz-qlink'); f.select();
            try{ document.execCommand('copy'); cp.textContent='Copied'; }catch(e){ cp.textContent='Select and copy'; }
          };
          body.querySelector('#wiz-done').onclick=function(){ location.reload(); };
          return;
        }
        setTimeout(function(){ location.reload(); },700);
      }
      else { nextBtn.disabled=false; nextBtn.textContent=W.activate?'Activate service':'Save setup'; msgEl.textContent=(r&&r.data)||'Error saving.'; }
    })
    .catch(function(){ nextBtn.disabled=false; nextBtn.textContent=W.activate?'Activate service':'Save setup'; msgEl.textContent='Network error.'; });
  };
}

// Legacy delegation for any old-style buttons
document.querySelectorAll('.six-approve-service').forEach(function(btn){
    btn.addEventListener('click',function(){
        var id=this.dataset.serviceId||this.dataset.id;
        var cid=this.dataset.client||0;
        sixApproveService(this, id, cid);
    });
});

// ── Budget approve ──────────────────────────────────────────────────────────
document.querySelectorAll('.six-approve-budget').forEach(function(btn){
    btn.addEventListener('click',function(){
        var row=this.closest('tr');
        var input=row?row.querySelector('.budget-final'):null;
        var budget=input?parseFloat(input.value):(parseFloat(this.dataset.budget)||0);
        this.textContent='Approving…';this.disabled=true;
        post({action:'six_approve_budget_change',client_id:this.dataset.client,service_id:this.dataset.service,budget}).then(function(res){
            if(res.success)setTimeout(function(){location.reload();},600);
        });
    });
});
document.querySelectorAll('.six-decline-budget').forEach(function(btn){
    btn.addEventListener('click',function(){
        var row=this.closest('tr');
        post({action:'six_decline_budget_change',client_id:this.dataset.client,service_id:this.dataset.service}).then(function(res){if(res.success)row&&row.remove();});
    });
});

// ── Metric edit ─────────────────────────────────────────────────────────────
document.querySelectorAll('.six-edit-metric').forEach(function(btn){
    btn.addEventListener('click',function(){
        document.getElementById('metric-edit-id').value=this.dataset.id;
        document.getElementById('metric-svc').value=this.dataset.svc;
        document.getElementById('metric-label').value=this.dataset.label;
        document.getElementById('metric-prev').value=this.dataset.prev;
        document.getElementById('metric-cur').value=this.dataset.cur;
        document.getElementById('metric-target').value=this.dataset.target;
        document.getElementById('metric-form-heading').textContent=' Edit Metric';
        document.getElementById('cancel-metric').style.display='';
        document.getElementById('metric-card').scrollIntoView({behavior:'smooth',block:'center'});
    });
});
var cancelMetric=document.getElementById('cancel-metric');
if(cancelMetric) cancelMetric.addEventListener('click',function(){
    document.getElementById('metric-edit-id').value='';
    document.getElementById('metric-form-heading').textContent='+ Add Metric';
    this.style.display='none';
    ['metric-label','metric-prev','metric-cur','metric-target'].forEach(function(id){var el=document.getElementById(id);if(el)el.value='';});
});
var saveMetric=document.getElementById('save-metric');
if(saveMetric) saveMetric.addEventListener('click',function(){
    var client=this.dataset.client;
    post({action:'six_add_metric',client_id:client,
        metric_id:document.getElementById('metric-edit-id').value,
        service:document.getElementById('metric-svc').value,
        label:document.getElementById('metric-label').value,
        previous:document.getElementById('metric-prev').value,
        current:document.getElementById('metric-cur').value,
        target:document.getElementById('metric-target').value,
    }).then(function(res){
        document.getElementById('metric-result').innerHTML=res.success?'<span style="color:var(--success)">Saved!</span>':'<span style="color:var(--danger)">Error</span>';
        if(res.success)setTimeout(function(){location.reload();},900);
    });
});

// ── Metric delete ────────────────────────────────────────────────────────────
//
// The button carried class six-del-metric and data-metric-id while this
// listener looked for .six-delete-metric and dataset.id, so Delete had never
// worked — and because nothing reported a failure, it looked like a delete
// that simply had not redrawn.
document.querySelectorAll('.six-delete-metric').forEach(function(btn){
    btn.addEventListener('click',function(){
        if(!confirm('Delete this metric? The customer stops seeing it immediately.'))return;
        var id=this.dataset.id, self=this, old=self.textContent;
        self.disabled=true; self.textContent='…';
        post({action:'six_delete_metric',metric_id:id}).then(function(res){
            if(res&&res.success){
                var row=document.getElementById('mrow-'+id);
                if(row){row.style.opacity='0.3';setTimeout(function(){row.remove();},300);}
            } else {
                self.disabled=false; self.textContent=old;
                alert((res&&res.data&&(res.data.message||res.data))||'Could not delete it. Nothing was changed.');
            }
        }).catch(function(){
            self.disabled=false; self.textContent=old;
            alert('Could not reach the server. Nothing was changed.');
        });
    });
});

// ── Recommendation edit ──────────────────────────────────────────────────────
document.querySelectorAll('.six-edit-rec').forEach(function(btn){
    btn.addEventListener('click',function(){
        document.getElementById('rec-edit-id').value=this.dataset.id;
        document.getElementById('rec-title').value=this.dataset.title;
        document.getElementById('rec-desc').value=this.dataset.desc;
        document.getElementById('rec-action').value=this.dataset.action;
        document.getElementById('rec-form-heading').textContent=' Edit Recommendation';
        document.getElementById('cancel-rec').style.display='';
        document.getElementById('rec-title').scrollIntoView({behavior:'smooth',block:'center'});
    });
});
var cancelRec=document.getElementById('cancel-rec');
if(cancelRec) cancelRec.addEventListener('click',function(){
    document.getElementById('rec-edit-id').value='';
    document.getElementById('rec-form-heading').textContent='+ New Recommendation';
    this.style.display='none';
    ['rec-title','rec-desc','rec-action'].forEach(function(id){var el=document.getElementById(id);if(el)el.value='';});
});
// Bind to the actual button (six-add-rec-btn). The old code targeted a
// non-existent id ("save-rec") and read a non-existent field ("rec-edit-id"),
// which threw before sending — so "Send Recommendation" did nothing.
var saveRec=document.getElementById('six-add-rec-btn');
if(saveRec) saveRec.addEventListener('click',function(){
    var client=this.dataset.client;
    var titleEl=document.getElementById('rec-title'), descEl=document.getElementById('rec-desc'),
        actEl=document.getElementById('rec-action'), editEl=document.getElementById('rec-edit-id'),
        resEl=document.getElementById('rec-result');
    var title=((titleEl&&titleEl.value)||'').trim(), desc=((descEl&&descEl.value)||'').trim();
    if(!title||!desc){ if(resEl)resEl.innerHTML='<span style="color:var(--danger)">Enter a title and a description.</span>'; return; }
    var self=this; self.textContent='Sending…'; self.disabled=true;
    post({action:'six_add_recommendation',client_id:client,rec_id:(editEl?editEl.value:'')||0,
        title:title,description:desc,action_label:(actEl?actEl.value:'')})
    .then(function(res){
        self.textContent='Send Recommendation'; self.disabled=false;
        if(resEl)resEl.innerHTML=res&&res.success
            ?'<span style="color:var(--success)">'+((res.data&&res.data.updated)?'Updated!':'Sent to client ✓')+'</span>'
            :'<span style="color:var(--danger)">'+((res&&res.data)||'Error')+'</span>';
        if(res&&res.success)setTimeout(function(){location.reload();},900);
    });
});

// ── Recommendation delete ────────────────────────────────────────────────────
document.querySelectorAll('.six-delete-rec').forEach(function(btn){
    btn.addEventListener('click',function(){
        if(!confirm('Delete this recommendation?'))return;
        var id=this.dataset.id;
        post({action:'six_delete_recommendation',rec_id:id}).then(function(res){
            if(res.success){var row=document.getElementById('arec-'+id);if(row){row.style.opacity='0';setTimeout(function(){row.remove();},300);}}
        });
    });
});

// ── Report upload — binds to the actual button (upload-report-btn) and the
// fields that exist (rpt-title, rpt-file, rpt-result). The old handler targeted
// ids that were never rendered, so the button did nothing.
var uploadReportBtn=document.getElementById('upload-report-btn');
if(uploadReportBtn) uploadReportBtn.addEventListener('click',function(){
    var res=document.getElementById('rpt-result');
    var title=(document.getElementById('rpt-title')||{}).value||'';
    if(!title.trim()){ if(res)res.innerHTML='<span style="color:var(--danger)">Enter a report title.</span>'; return; }
    var files=(document.getElementById('rpt-file')||{}).files;
    if(!files||!files[0]){ if(res)res.innerHTML='<span style="color:var(--danger)">Choose a file to upload.</span>'; return; }
    var fd=new FormData();
    fd.append('action','six_upload_report'); fd.append('nonce',NONCE);
    fd.append('client_id',this.dataset.client); fd.append('title',title);
    // What it is, which service and which period — so the client's list says
    // something more than a filename and a date.
    ['kind','service','from','to','summary'].forEach(function(f){
        var el=document.getElementById('rpt-'+f);
        if(el) fd.append({kind:'kind',service:'service_slug',from:'period_start',to:'period_end',summary:'summary'}[f], el.value||'');
    });
    fd.append('report_file',files[0]);
    var self=this; self.textContent='Uploading…'; self.disabled=true; if(res)res.textContent='';
    fetch(AJAX,{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(d){
        self.textContent='Upload Report'; self.disabled=false;
        if(d&&d.success){ if(res)res.innerHTML='<span style="color:var(--success)">Report published — the customer has been notified.</span>'; setTimeout(function(){location.reload();},900); }
        else if(res){ res.innerHTML='<span style="color:var(--danger)">'+((d&&d.data)||'Upload failed')+'</span>'; }
    }).catch(function(){ self.textContent='Upload Report'; self.disabled=false; if(res)res.innerHTML='<span style="color:var(--danger)">Network error.</span>'; });
});

// ── Google Ads: save Customer ID ─────────────────────────────────────────────
var saveCid=document.getElementById('save-gads-cid');
if(saveCid) saveCid.addEventListener('click',function(){
    var btn=this;btn.textContent='Saving…';btn.disabled=true;
    post({action:'six_save_client_gads',client_id:btn.dataset.client,six_gads_customer_id:(document.getElementById('gads-cid')||{}).value||''}).then(function(res){
        document.getElementById('gads-result').innerHTML=res.success?'<span style="color:var(--success)">'+(res.data.message||'Saved')+'</span>':'<span style="color:var(--danger)">'+(res.data||'Error')+'</span>';
        btn.textContent='Save Customer ID';btn.disabled=false;
    });
});
// Show/hide the custom date inputs when "Custom range…" is picked
var gadsRangeSel=document.getElementById('gads-range');
if(gadsRangeSel) gadsRangeSel.addEventListener('change',function(){
    var custom=this.value==='__custom';
    var f=document.getElementById('gads-range-from'), t=document.getElementById('gads-range-to');
    if(f) f.style.display=custom?'':'none';
    if(t) t.style.display=custom?'':'none';
});
// Resolve the chosen date range into an API token
function gadsResolveRange(){
    var sel=document.getElementById('gads-range');
    if(!sel) return 'THIS_MONTH';
    if(sel.value==='__custom'){
        var f=(document.getElementById('gads-range-from')||{}).value,
            t=(document.getElementById('gads-range-to')||{}).value;
        if(f&&t) return f+':'+t;
        return 'THIS_MONTH';
    }
    return sel.value;
}
// Render a compact metrics grid from the aggregated response
function gadsRenderMetrics(m,range){
    var box=document.getElementById('gads-metrics'); if(!box) return;
    if(!m||!m.campaigns){ box.innerHTML='<div style="font-size:12px;color:var(--text3)">No active-campaign data for this range.</div>'; return; }
    var labels={THIS_MONTH:'This month',LAST_MONTH:'Last month',ALL_TIME:'All time',LAST_30_DAYS:'Last 30 days',LAST_7_DAYS:'Last 7 days'};
    var title=labels[range]||(range||'').replace(':',' → ');
    var cells=[
        ['Ad Spend','$'+(m.cost!=null?Number(m.cost).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}):'0.00')],
        ['Clicks',Number(m.clicks||0).toLocaleString()],
        ['Impressions',Number(m.impressions||0).toLocaleString()],
        ['Conversions',Number(m.conversions||0).toLocaleString()],
        ['Avg CPC','$'+(m.avg_cpc||0)],
        ['CTR',(m.ctr||0)+'%'],
        ['Conv. Rate',(m.conversion_rate||0)+'%'],
        ['Campaigns',m.campaigns||0]
    ];
    var html='<div style="font-size:10px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">'+title+'</div>';
    html+='<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(90px,1fr));gap:6px">';
    cells.forEach(function(c){
        html+='<div style="background:var(--dark3);border:1px solid var(--border);border-radius:8px;padding:8px"><div style="font-size:9px;color:var(--text3);text-transform:uppercase;letter-spacing:.4px">'+c[0]+'</div><div style="font-size:14px;font-weight:700;color:var(--text1);margin-top:2px">'+c[1]+'</div></div>';
    });
    html+='</div>';
    box.innerHTML=html;
}
var syncNow=document.getElementById('sync-gads-now');
if(syncNow) syncNow.addEventListener('click',function(){
    var btn=this;btn.textContent='Loading…';btn.disabled=true;
    var range=gadsResolveRange();
    post({action:'six_sync_client_gads',client_id:btn.dataset.client,date_range:range,force:1}).then(function(res){
        if(res.success){
            document.getElementById('gads-result').innerHTML='<span style="color:var(--success)">Updated ✓</span>';
            gadsRenderMetrics(res.data.metrics,res.data.date_range);
            var ls=document.getElementById('gads-last-sync'); if(ls) ls.textContent='Last synced just now';
        } else {
            document.getElementById('gads-result').innerHTML='<span style="color:var(--danger)">'+(res.data||'Sync failed')+'</span>';
        }
        btn.textContent='↻ Refresh now';btn.disabled=false;
    }).catch(function(){document.getElementById('gads-result').innerHTML='<span style="color:var(--danger)">Network error.</span>';btn.textContent='↻ Refresh now';btn.disabled=false;});
});
// Auto-load current-month metrics on first paint (uses cache, no daily entry needed)
if(document.getElementById('gads-metrics')){
    (function(){
        var box=document.getElementById('gads-metrics');
        var cid=(document.getElementById('sync-gads-now')||{}).dataset;
        if(!cid||!cid.client) return;
        box.innerHTML='<div style="font-size:12px;color:var(--text3)">Loading this month…</div>';
        post({action:'six_sync_client_gads',client_id:cid.client,date_range:'THIS_MONTH'}).then(function(res){
            if(res.success) gadsRenderMetrics(res.data.metrics,res.data.date_range);
            else box.innerHTML='<div style="font-size:12px;color:var(--text3)">'+(res.data||'Could not load metrics.')+'</div>';
        }).catch(function(){box.innerHTML='';});
    })();
}

// ── MCC Credentials ──────────────────────────────────────────────────────────
var saveMcc=document.getElementById('save-mcc');
if(saveMcc) saveMcc.addEventListener('click',function(){
    var btn=this; btn.textContent='Saving & Verifying…'; btn.disabled=true;
    var data={action:'six_save_mcc_credentials'};
    document.querySelectorAll('.gads-field').forEach(function(el){data[el.id]=el.value;});
    post(data).then(function(res){
        document.getElementById('mcc-result').innerHTML=res.success
            ?'<span style="color:var(--success)"> '+(res.data.message||'Connected')+'</span>'
            :'<span style="color:var(--danger)">'+(res.data||'Verification failed')+'</span>';
        btn.textContent=' Save & Verify Connection'; btn.disabled=false;
        if(res.success) setTimeout(function(){location.reload();},1500);
    });
});

// ── Mark all notifications read ───────────────────────────────────────────────
var markAll=document.getElementById('mark-all-read');
if(markAll) markAll.addEventListener('click',function(){
    post({action:'six_mark_all_notifications_read'}).then(function(){location.reload();});
});


// Intelligence Tab: Approve / Decline opportunity
document.querySelectorAll('.six-approve-intel-opp').forEach(function(btn){
    btn.addEventListener('click', function(){
        var recId = this.dataset.recId;
        var row   = document.getElementById('intel-opp-' + recId);
        this.textContent = 'Approving...'; this.disabled = true;
        var self = this;
        post({action:'six_approve_opportunity', rec_id:recId})
        .then(function(d){
            if(d && d.success){
                if(row){
                    row.style.transition = 'opacity 0.4s';
                    row.style.opacity    = '0.4';
                    var ab = row.querySelector('.six-btn.six-btn-primary');
                    if(ab) ab.closest('div').innerHTML = '<span style="font-size:12px;color:var(--success);font-weight:600">&#10003; Approved &mdash; client notified &amp; Odoo task created</span>';
                }
            } else {
                self.textContent = '&#10003; Approve Strategy';
                self.disabled    = false;
                alert(d && d.data ? d.data : 'Error approving strategy.');
            }
        })
        .catch(function(){ self.textContent='&#10003; Approve Strategy'; self.disabled=false; });
    });
});

document.querySelectorAll('.six-dismiss-intel-opp').forEach(function(btn){
    btn.addEventListener('click', function(){
        var recId = this.dataset.recId;
        var row   = document.getElementById('intel-opp-' + recId);
        this.textContent = '...'; this.disabled = true;
        post({action:'six_dismiss_recommendation', rec_id:recId})
        .then(function(){
            if(row){
                row.style.transition = 'opacity 0.3s';
                row.style.opacity    = '0';
                setTimeout(function(){ row.remove(); }, 320);
            }
        });
    });
});



// ─── AI Suggestion Generator (Client Profile) ────────────────────────────────
// AJAX and NONCE are global (defined above main script block)

document.querySelectorAll('.six-ai-suggest-btn').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var prompt  = this.dataset.prompt;
        var type    = this.dataset.type;
        var output  = document.getElementById('ai-suggest-output');
        var loading = document.getElementById('ai-suggest-loading');
        var placeholder = document.getElementById('ai-suggest-placeholder');
        var textEl  = document.getElementById('ai-suggest-text');
        var titleEl = document.getElementById('ai-suggest-title');

        if (!prompt) return;

        // Highlight active button
        document.querySelectorAll('.six-ai-suggest-btn').forEach(function(b){ b.style.borderColor=''; b.style.color=''; });
        this.style.borderColor = 'var(--pink)'; this.style.color = 'var(--pink)';

        if (output)      output.style.display      = 'none';
        if (loading)     loading.style.display      = 'block';
        if (placeholder) placeholder.style.display  = 'none';

        fetch(AJAX, {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: new URLSearchParams({action:'six_ai_insight', nonce:NONCE, prompt:prompt})
        })
        .then(function(r){ return r.json(); })
        .then(function(d){
            if (loading) loading.style.display = 'none';
            if (d && d.success && d.data && d.data.text) {
                // Shared renderer → tables, headings, bold, lists (consistent with AI chat).
                var text = window.sixRenderMd ? window.sixRenderMd(d.data.text)
                    : String(d.data.text).replace(/\*\*(.*?)\*\*/g,'<strong>$1</strong>').replace(/\n/g,'<br>');
                if (textEl)  textEl.innerHTML = text;
                if (titleEl) titleEl.value = type.replace(/_/g,' ').replace(/\b\w/g,function(l){return l.toUpperCase();});
                if (output)  output.style.display = 'block';
            } else {
                if (loading) loading.style.display = 'none';
                if (placeholder) { placeholder.style.display = 'block'; placeholder.innerHTML = '<div style="text-align:center;padding:16px;color:var(--danger);font-size:12px">Could not generate — try again.</div>'; }
            }
        })
        .catch(function() {
            if (loading) loading.style.display = 'none';
            if (placeholder) placeholder.style.display = 'block';
        });
    });
});

// Cancel button
var cancelBtn = document.getElementById('ai-suggest-cancel');
if (cancelBtn) {
    cancelBtn.addEventListener('click', function() {
        var output = document.getElementById('ai-suggest-output');
        if (output) output.style.display = 'none';
        var result = document.getElementById('ai-suggest-result');
        if (result) result.innerHTML = '';
    });
}

// Send recommendation to client
var sendBtn = document.getElementById('ai-suggest-send');
if (sendBtn) {
    sendBtn.addEventListener('click', function() {
        var clientId = this.dataset.client || '<?php echo intval($view_client_id); ?>';
        var type     = this.dataset.type || 'advisor_ai';
        var titleEl  = document.getElementById('ai-suggest-title');
        var msgEl    = document.getElementById('ai-suggest-msg');
        var resultEl = document.getElementById('ai-suggest-result');
        var title    = titleEl ? titleEl.value.trim() : '';
        var msg      = msgEl   ? msgEl.value.trim()   : '';

        if (!title || !msg) {
            if (resultEl) resultEl.innerHTML = '<span style="color:var(--danger)">Please fill in both title and message.</span>';
            return;
        }

        this.textContent = 'Sending...'; this.disabled = true;
        var self = this;

        fetch(AJAX, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action:      'six_advisor_push_suggestion',
                nonce:       NONCE,
                client_id:   clientId,
                type:        type,
                title:       title,
                description: msg
            })
        })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            self.textContent = 'Send to Client'; self.disabled = false;
            if (d && d.success) {
                if (resultEl) resultEl.innerHTML = '<span style="color:var(--success)">Sent — client will see this in their portal and can approve or dismiss.</span>';
                if (titleEl)  titleEl.value = '';
                if (msgEl)    msgEl.value   = '';
                setTimeout(function() {
                    var output = document.getElementById('ai-suggest-output');
                    if (output) output.style.display = 'none';
                }, 2500);
            } else {
                if (resultEl) resultEl.innerHTML = '<span style="color:var(--danger)">' + (d && d.data ? d.data : 'Error sending.') + '</span>';
            }
        })
        .catch(function() {
            self.textContent = 'Send to Client'; self.disabled = false;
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
  var btn = document.getElementById('six-menu-toggle');
  var sidebar = document.querySelector('.six-sidebar');
  var overlay = document.getElementById('six-overlay');
  if(!btn || !sidebar) return;
  function openMenu(){
    sidebar.style.display='block'; // ensure visible in case CSS hid it
    // Force reflow before adding class (ensures transition fires)
    sidebar.getBoundingClientRect();
    sidebar.classList.add('open');
    var ov=document.getElementById('six-overlay');
    if(ov){ ov.style.display='block'; ov.classList.add('open'); }
    document.body.style.overflow='hidden';
  }
  function closeMenu(){
    sidebar.classList.remove('open');
    var ov=document.getElementById('six-overlay');
    if(ov){ ov.style.display='none'; ov.classList.remove('open'); }
    document.body.style.overflow='';
  }
  btn.addEventListener('click', function(){ sidebar.classList.contains('open') ? closeMenu() : openMenu(); });
  if(overlay) overlay.addEventListener('click', closeMenu);
  // Close on nav link click (mobile UX)
  sidebar.querySelectorAll('.six-nav-item').forEach(function(a){
    a.addEventListener('click', function(){ if(window.innerWidth<=768) closeMenu(); });
  });
// ── Per-service metric add ─────────────────────────────────────────────
document.querySelectorAll('.six-add-metric-svc').forEach(function(btn){
    btn.addEventListener('click',function(){
        var slug    = this.dataset.slug;
        var client  = this.dataset.client;
        var label   = document.querySelector('.metric-label-'+slug);
        var current = document.querySelector('.metric-current-'+slug);
        var prev    = document.querySelector('.metric-prev-'+slug);
        var target  = document.querySelector('.metric-target-'+slug);
        var result  = document.querySelector('.metric-result-'+slug);
        if(!label||!label.value.trim()){if(result)result.innerHTML='<span style="color:var(--danger)">Label required.</span>';return;}
        this.textContent='Saving…';this.disabled=true;var self=this;
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({action:'six_add_metric',nonce:NONCE,client_id:client,
                service_slug:slug,label:label.value,current_value:current?current.value:'',
                previous_value:prev?prev.value:'',target_value:target?target.value:''})})
        .then(function(r){return r.json();})
        .then(function(d){
            self.textContent='Save';self.disabled=false;
            if(d&&d.success){
                if(result)result.innerHTML='<span style="color:var(--success)">Saved</span>';
                if(label)label.value='';if(current)current.value='';if(prev)prev.value='';if(target)target.value='';
                setTimeout(function(){location.reload();},800);
            } else {
                if(result)result.innerHTML='<span style="color:var(--danger)">'+(d.data||'Error')+'</span>';
            }
        });
    });
});

// ── Auto-from-source toggle (Tab 2) ─────────────────────────────────────
document.querySelectorAll('.six-metric-auto').forEach(function(box){
    box.addEventListener('change',function(){
        var slug=this.dataset.slug, client=this.dataset.client, on=this.checked?1:0, self=this;
        var msg=document.querySelector('.six-metric-auto-msg-'+slug);
        if(msg){msg.style.color='var(--text3)';msg.textContent=on?'Pulling live data…':'Saving…';}
        post({action:'six_toggle_metric_auto',client_id:client,service_slug:slug,enabled:on}).then(function(r){
            if(r&&r.success){
                if(msg){msg.style.color='var(--success)';msg.textContent=on?(r.data.message||'On — metrics pulled ✓'):'Off — manual entry';}
                if(on) setTimeout(function(){location.reload();},900);
            } else {
                self.checked=!on;
                if(msg){msg.style.color='var(--danger)';msg.textContent=(r&&r.data)||'Could not update.';}
            }
        }).catch(function(){self.checked=!on;if(msg){msg.style.color='var(--danger)';msg.textContent='Network error.';}});
    });
});

// ── The publish checkbox ───────────────────────────────────────────────
//
// Reverted on failure. A tick that stayed ticked while the write failed is
// an advisor believing a metric is live when the customer cannot see it.
document.querySelectorAll('.six-metric-pub').forEach(function(cb){
    cb.addEventListener('change',function(){
        var self=this, on=this.checked?1:0;
        self.disabled=true;
        post({action:'six_set_metric_published',metric_id:self.dataset.id,published:on})
          .then(function(r){
            self.disabled=false;
            if(!(r&&r.success)){ self.checked=!on; alert((r&&r.data)||'Could not save that. Nothing was changed.'); }
          }).catch(function(){ self.disabled=false; self.checked=!on; alert('Network error. Nothing was changed.'); });
    });
});

// ── Pull Metrics ───────────────────────────────────────────────────────
//
// Writes. It used to render a review list the advisor had to copy figures
// out of, which is the hand work this replaces: every metric an integration
// can measure is refreshed in one press, the old "now" becomes "before", and
// targets are left alone because they come from the strategy.
document.querySelectorAll('.six-suggest-metrics').forEach(function(btn){
    btn.addEventListener('click',function(ev){
        ev.stopImmediatePropagation();
        var slug=this.dataset.slug, client=this.dataset.client, self=this;
        var box=document.querySelector('.metric-suggest-'+slug);
        self.disabled=true; self.textContent='Pulling…';
        if(box) box.innerHTML='<div style="font-size:12px;color:var(--text3);padding:4px 0">Reading the connected accounts…</div>';
        post({action:'six_pull_service_metrics',client_id:client,service_slug:slug}).then(function(r){
            self.disabled=false; self.textContent='Pull Metrics';
            if(!(r&&r.success)){
                if(box) box.innerHTML='<div style="font-size:12px;color:var(--danger)">'+((r&&r.data)||'Nothing came back from the connected accounts.')+'</div>';
                return;
            }
            var d=r.data||{}, esc=function(x){return String(x==null?'':x).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');};
            var bits=[];
            if((d.updated||[]).length) bits.push('<div style="font-size:12px;color:var(--success)">Updated: '+d.updated.map(esc).join(', ')+'</div>');
            if((d.created||[]).length) bits.push('<div style="font-size:12px;color:var(--cyan)">New, not yet shown to the customer: '+d.created.map(esc).join(', ')+'</div>');
            // Named, never swallowed. A figure that did not reach the table is
            // not a figure the advisor should believe is current.
            var fk=Object.keys(d.failed||{});
            if(fk.length) bits.push('<div style="font-size:12px;color:var(--danger)">Could not write: '+fk.map(function(k){return esc(k)+' ('+esc(d.failed[k])+')';}).join('; ')+'</div>');
            if((d.sources||[]).length) bits.push('<div style="font-size:10.5px;color:var(--text3);margin-top:4px">'+d.sources.map(esc).join(' · ')+'</div>');
            if(box) box.innerHTML=bits.join('')||'<div style="font-size:12px;color:var(--text3)">Nothing changed.</div>';
            if((d.updated||[]).length||(d.created||[]).length) setTimeout(function(){location.reload();},1600);
        }).catch(function(){
            self.disabled=false; self.textContent='Pull Metrics';
            if(box) box.innerHTML='<div style="font-size:12px;color:var(--danger)">Could not reach the connected accounts. Nothing was changed — try again.</div>';
        });
    });
});

// The review-list version of Pull Metrics was here. It rendered the
// pulled figures as a table the advisor copied into the metric rows by
// hand, which is the work the handler above now does in one press:
// every auto metric written, the old "now" moved into "before",
// targets untouched. Two listeners on one button is a bug waiting to
// happen, so it is gone rather than disabled.

// ── Accept or dismiss a figure a Claude session proposed ───────────────
//
// Accepting writes to both tables: six_client_kpis feeds the customer's stat
// cards, six_metrics feeds the service page's detail rows. Filling only one
// is how an advisor's number used to stop at the advisor's own screen.
document.querySelectorAll('.prop-accept').forEach(function(btn){
    btn.addEventListener('click',function(){
        var row = this.closest('.prop-row');
        var box = row.parentElement.querySelector('[class^="prop-msg-"]');
        var self = this;
        self.disabled = true; self.textContent = 'Saving…';
        post({action:'six_accept_proposal', client_id:this.dataset.client,
              proposal_id:row.dataset.id,
              label:row.querySelector('.prop-label').value,
              previous_value:row.querySelector('.prop-prev').value,
              current_value:row.querySelector('.prop-cur').value,
              target_value:row.querySelector('.prop-tgt').value})
        .then(function(r){
            if(r && r.success){
                row.style.opacity = '.45';
                row.querySelectorAll('input,button').forEach(function(el){ el.disabled = true; });
                self.textContent = 'Accepted';
                if(box) box.innerHTML = '<span style="color:'+((r.data&&r.data.partial)?'var(--warning)':'var(--success)')+'">'
                    + ((r.data && r.data.message) || 'Saved. The customer sees this now.') + '</span>';
                setTimeout(function(){ location.reload(); }, 1200);
            } else {
                self.disabled = false; self.textContent = 'Accept';
                if(box) box.innerHTML = '<span style="color:var(--danger)">'
                    + ((r && r.data && (r.data.message||r.data)) || 'Could not save it. Nothing was changed.') + '</span>';
            }
        }).catch(function(){
            self.disabled = false; self.textContent = 'Accept';
            if(box) box.innerHTML = '<span style="color:var(--danger)">Could not reach the server. Nothing was changed.</span>';
        });
    });
});
document.querySelectorAll('.prop-dismiss').forEach(function(btn){
    btn.addEventListener('click',function(){
        var row = this.closest('.prop-row'); var self = this;
        self.disabled = true;
        post({action:'six_dismiss_proposal', proposal_id:row.dataset.id})
        .then(function(r){
            if(r && r.success){ row.style.opacity='.3'; row.querySelectorAll('input,button').forEach(function(el){el.disabled=true;}); }
            else { self.disabled = false; }
        }).catch(function(){ self.disabled = false; });
    });
});

// ── Log work done by hand ──────────────────────────────────────────────
// One form now, under Reports, rather than one per service panel.
document.querySelectorAll('.six-log-work').forEach(function(btn){
    btn.addEventListener('click',function(){
        var client = this.dataset.client, self = this;
        var slug  = this.dataset.slug;
        var scope = this.closest('.six-svc-panel') || document;
        var box   = document.querySelector('.wl-result-'+slug);
        var q = function(c){ var el = scope.querySelector(c); return el ? el.value : ''; };
        var title = (q('.wl-title')||'').trim();
        if(!title){ if(box) box.innerHTML='<span style="color:var(--danger)">Give it a title — one line somebody reading the dashboard would understand.</span>'; return; }
        self.disabled = true; self.textContent = 'Logging…';
        post({action:'six_log_work', client_id:client, service_slug:slug,
              category:q('.wl-category'), title:title, entity:q('.wl-entity'),
              before_value:q('.wl-before'), after_value:q('.wl-after'),
              count:q('.wl-count')||1, status:'deployed'})
        .then(function(r){
            self.disabled = false; self.textContent = 'Log';
            if(r && r.success){
                if(box) box.innerHTML='<span style="color:var(--success)">'+((r.data&&r.data.message)||'Logged.')+'</span>';
                ['.wl-title','.wl-entity','.wl-before','.wl-after'].forEach(function(c){ var el=scope.querySelector(c); if(el) el.value=''; });
                setTimeout(function(){ location.reload(); }, 900);
            } else {
                if(box) box.innerHTML='<span style="color:var(--danger)">'+((r&&r.data&&(r.data.message||r.data))||'Nothing was logged.')+'</span>';
            }
        }).catch(function(){
            self.disabled = false; self.textContent = 'Log';
            if(box) box.innerHTML='<span style="color:var(--danger)">Could not reach the server. Nothing was logged.</span>';
        });
    });
});

// ── Add / Update metrics · Log work · To do ────────────────────────────
// One open at a time, per service, remembered per client. All three used to
// be open at once below the metric boxes, which made the panel several
// screens long — and the work log and task board lived on a different tab
// entirely, which is why neither was used.
(function(){
  document.querySelectorAll('.six-svc-act').forEach(function(btn){
    btn.addEventListener('click', function(){
      var slug = btn.dataset.slug, act = btn.dataset.act;
      var group = document.querySelectorAll('.six-svc-act[data-slug="'+slug+'"]');
      var panes = document.querySelectorAll('.six-svc-panel[data-slug="'+slug+'"]');
      var already = btn.getAttribute('aria-expanded') === 'true';
      group.forEach(function(b){
        b.setAttribute('aria-expanded','false');
        b.style.background = 'transparent';
        b.style.color = 'var(--text2)';
      });
      panes.forEach(function(p){ p.style.display = 'none'; });
      if (already) { try { localStorage.removeItem('six_svc_act_'+slug); } catch(e){} return; }
      btn.setAttribute('aria-expanded','true');
      btn.style.background = 'rgba(255,102,153,.12)';
      btn.style.color = 'var(--text1)';
      var pane = document.querySelector('.six-svc-panel[data-panel="'+act+'"][data-slug="'+slug+'"]');
      if (pane) pane.style.display = '';
      try { localStorage.setItem('six_svc_act_'+slug, act); } catch(e){}
    });
  });
  // Reopen whatever they had open.
  document.querySelectorAll('.six-svc-actions').forEach(function(bar){
    var slug = bar.dataset.slug, want = '';
    try { want = localStorage.getItem('six_svc_act_'+slug) || ''; } catch(e){}
    if (!want) return;
    var btn = document.querySelector('.six-svc-act[data-slug="'+slug+'"][data-act="'+want+'"]');
    if (btn) btn.click();
  });
})();

// ── By month, or by category ───────────────────────────────────────────
// The same rows seen from two angles, because an advisor asks two different
// questions of a board: what is due this month, and where are we on
// backlinks. Remembered per service.
(function(){
  function show(slug, by){
    document.querySelectorAll('.six-tgroup-btn[data-slug="'+slug+'"]').forEach(function(b){
      var on = b.dataset.by === by;
      b.setAttribute('aria-selected', on ? 'true' : 'false');
      b.style.background = on ? 'rgba(255,102,153,.12)' : 'transparent';
      b.style.color = on ? 'var(--text1)' : 'var(--text3)';
    });
    document.querySelectorAll('.six-tview[data-slug="'+slug+'"]').forEach(function(v){
      v.hidden = v.dataset.by !== by;
    });
    try { localStorage.setItem('six_tgroup_'+slug, by); } catch(e){}
  }
  document.querySelectorAll('.six-tgroup-btn').forEach(function(b){
    b.style.cssText = 'appearance:none;border:1px solid var(--border);border-radius:7px;'
      + 'font-family:inherit;font-size:11px;font-weight:700;padding:5px 11px;cursor:pointer;'
      + 'background:transparent;color:var(--text3)';
    b.addEventListener('click', function(){ show(b.dataset.slug, b.dataset.by); });
  });
  document.querySelectorAll('.six-tgroup').forEach(function(bar){
    var slug = bar.dataset.slug, want = 'month';
    try { want = localStorage.getItem('six_tgroup_'+slug) || 'month'; } catch(e){}
    show(slug, want);
  });
})();

// ── The task board ─────────────────────────────────────────────────────
// Every handler reports what the server actually did. A status select that
// snaps back to its old value is the honest answer when a write fails; one
// that stays put while the database rejected it is the bug this codebase
// keeps rediscovering.
document.querySelectorAll('.six-task-status').forEach(function(sel){
    sel.dataset.was = sel.value;
    sel.addEventListener('change',function(){
        var self = this, was = this.dataset.was;
        self.disabled = true;
        post({action:'six_update_task', client_id:self.dataset.client, task_id:self.dataset.id, status:self.value})
        .then(function(r){
            self.disabled = false;
            if(r && r.success){
                self.dataset.was = self.value;
                self.style.borderColor = 'rgba(86,211,100,0.55)';
                setTimeout(function(){ location.reload(); }, 500);
            } else {
                self.value = was;
                alert((r && r.data) ? r.data : 'The status did not save. Nothing was changed.');
            }
        }).catch(function(){
            self.disabled = false; self.value = was;
            alert('Could not reach the server. Nothing was changed.');
        });
    });
});

document.querySelectorAll('.six-delete-task').forEach(function(btn){
    btn.addEventListener('click',function(){
        var self = this, id = this.dataset.id;
        if(!confirm('Remove this task from the plan?')) return;
        self.disabled = true;
        post({action:'six_delete_task', client_id:self.dataset.client, task_id:id})
        .then(function(r){
            if(r && r.success){
                var row = document.getElementById('task-'+id);
                if(row) row.remove();
            } else {
                self.disabled = false;
                alert((r && r.data) ? r.data : 'Could not remove it. Nothing was changed.');
            }
        }).catch(function(){
            self.disabled = false;
            alert('Could not reach the server. Nothing was changed.');
        });
    });
});

// Ask BrightLocal which location is this client's, rather than sending the
// advisor into another product to copy a number out of a URL.
(function(){
  var btn = document.getElementById('bl-find');
  if(!btn) return;
  btn.addEventListener('click', function(){
    var out = document.getElementById('bl-find-result');
    var inp = document.getElementById('bl-location-id');
    btn.disabled = true; out.textContent = 'Asking BrightLocal…'; out.style.color = 'var(--text3)';
    post({action:'six_find_bl_location', client_id: btn.dataset.client}).then(function(r){
      btn.disabled = false;
      if(!r || !r.success){ out.style.color='var(--danger)'; out.textContent = (r&&r.data)||'Could not reach BrightLocal.'; return; }
      var d = r.data;
      if(d.match){
        inp.value = d.match.id;
        out.style.color = 'var(--success)';
        out.textContent = 'Matched ' + d.match.name + ' (' + d.match.website + ') — id ' + d.match.id + '. Press Save.';
        return;
      }
      // No domain match. Offer the list rather than picking one, because the
      // wrong location reports another business's rankings as this client's.
      out.style.color = 'var(--text2)';
      out.innerHTML = 'No location matches ' + (d.host || 'this client\'s domain') + '. Pick one:';
      var wrap = document.createElement('div');
      wrap.style.cssText = 'display:flex;flex-direction:column;gap:4px;margin-top:6px';
      (d.locations||[]).forEach(function(l){
        var b = document.createElement('button');
        b.className = 'six-btn six-btn-ghost six-btn-sm';
        b.style.cssText = 'font-size:11px;text-align:left';
        b.textContent = l.name + ' · ' + l.city + ' · ' + (l.website||'no website') + ' · id ' + l.id;
        b.addEventListener('click', function(){
          inp.value = l.id;
          out.style.color='var(--success)';
          out.textContent = 'Set to ' + l.name + ' (id ' + l.id + '). Press Save.';
        });
        wrap.appendChild(b);
      });
      out.appendChild(wrap);
    }).catch(function(){ btn.disabled=false; out.style.color='var(--danger)'; out.textContent='Could not reach the server.'; });
  });
})();

document.querySelectorAll('.six-publish-tasks').forEach(function(btn){
    btn.addEventListener('click',function(){
        var self = this, un = self.dataset.unpublish ? 1 : 0;
        // The button lives inside one service's panel and is labelled with
        // that service's draft count, so it publishes that service only.
        var svc = self.dataset.service || '';
        if(un && !confirm(svc
            ? ('Unpublish the ' + svc + ' tasks? The client stops seeing them.')
            : 'Unpublish the whole plan? The client stops seeing the timeline.')) return;
        self.disabled = true; self.textContent = un ? 'Unpublishing…' : 'Publishing…';
        post({action:'six_publish_tasks', client_id:self.dataset.client, service:svc, unpublish:un})
        .then(function(r){
            if(r && r.success){ location.reload(); }
            else { self.disabled = false; alert((r && r.data) ? r.data : 'Nothing was published.'); }
        }).catch(function(){ self.disabled = false; alert('Could not reach the server.'); });
    });
});

// Per service, so a task is filed against the service it belongs to rather
// than landing in one undifferentiated list.
document.querySelectorAll('.six-add-task').forEach(function(btn){
    btn.addEventListener('click',function(){
        var slug = btn.dataset.slug;
        var pane = btn.closest('.six-svc-panel') || document;
        var box  = document.querySelector('.tk-result-'+slug);
        var q    = function(c){ var el = pane.querySelector(c); return el ? el.value : ''; };
        var title = (q('.tk-title')||'').trim();
        if(!title){ if(box) box.innerHTML = '<span style="color:var(--danger)">Give it a title — one line somebody reading the board would understand.</span>'; return; }
        btn.disabled = true; btn.textContent = 'Adding…';
        post({action:'six_add_task', client_id:btn.dataset.client, title:title,
              service_slug:slug, category:q('.tk-cat'), month_no:q('.tk-month')||1})
        .then(function(r){
            btn.disabled = false; btn.textContent = 'Add';
            if(r && r.success){ location.reload(); }
            else if(box){ box.innerHTML = '<span style="color:var(--danger)">'+((r&&r.data)||'The task was not created.')+'</span>'; }
        }).catch(function(){
            btn.disabled = false; btn.textContent = 'Add';
            if(box) box.innerHTML = '<span style="color:var(--danger)">Could not reach the server. Nothing was created.</span>';
        });
    });
});

// ── Advisor saves client profile ───────────────────────────────────────
var advSaveProfileBtn = document.getElementById('adv-save-profile-btn');
if(advSaveProfileBtn){
    advSaveProfileBtn.addEventListener('click',function(){
        var client = this.dataset.client;
        this.textContent='Saving…';this.disabled=true;var self=this;
        var savedMsg=document.getElementById('adv-profile-saved');
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({action:'six_adv_save_client_profile',nonce:NONCE,client_id:client,
                first_name:(document.getElementById('adv-prof-first')||{}).value||'',
                last_name:(document.getElementById('adv-prof-last')||{}).value||'',
                phone:(document.getElementById('adv-prof-phone')||{}).value||'',
                business_name:(document.getElementById('adv-prof-biz')||{}).value||'',
                website:(document.getElementById('adv-prof-website')||{}).value||'',
                industry:(document.getElementById('adv-prof-industry')||{}).value||'',
                location:(document.getElementById('adv-prof-location')||{}).value||'',
                goal:(document.getElementById('adv-prof-goal')||{}).value||'',
                challenge:(document.getElementById('adv-prof-challenge')||{}).value||'',
                mktg_budget:(document.getElementById('adv-prof-mktg-budget')||{}).value||'',
                competitors:(document.getElementById('adv-prof-competitors')||{}).value||''})})
        .then(function(r){return r.json();})
        .then(function(d){
            self.textContent=' Save Profile';self.disabled=false;
            if(d&&d.success&&savedMsg){savedMsg.style.display='block';setTimeout(function(){savedMsg.style.display='none';},3000);}
        });
    });
}

// ── Advisor sets service budget directly ───────────────────────────────
document.querySelectorAll('.six-adv-set-budget').forEach(function(btn){
    btn.addEventListener('click',function(){
        var svcId=this.dataset.serviceId,client=this.dataset.client;
        var input=document.querySelector('.adv-svc-budget-input[data-service-id="'+svcId+'"]');
        var budget=input?parseFloat(input.value):0;
        this.textContent='…';this.disabled=true;var self=this;
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({action:'six_adv_set_budget',nonce:NONCE,service_id:svcId,client_id:client,budget:budget})})
        .then(function(r){return r.json();})
        .then(function(d){self.textContent='Update';self.disabled=false;if(d&&d.success)self.textContent='Updated';});
    });
});

// ── Save GA4 Property ID per client ───────────────────────────────────
var saveGa4Btn=document.getElementById('save-ga4-id');
if(saveGa4Btn){saveGa4Btn.addEventListener('click',function(){
    var client=this.dataset.client,val=(document.getElementById('ga4-property-id')||{}).value||'';
    var res=document.getElementById('ga4-result');
    this.textContent='Saving…';this.disabled=true;var self=this;
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({action:'six_save_client_datasource',nonce:NONCE,client_id:client,key:'six_ga4_property_id',value:val})})
    .then(function(r){return r.json();})
    .then(function(d){self.textContent='Save Property ID';self.disabled=false;if(res)res.innerHTML=d.success?'<span style="color:var(--success)">Saved</span>':'<span style="color:var(--danger)">Error</span>';});
});}

// ── Save Meta IDs per client ───────────────────────────────────────────
var saveMetaBtn=document.getElementById('save-meta-ids');
if(saveMetaBtn){saveMetaBtn.addEventListener('click',function(){
    var client=this.dataset.client,res=document.getElementById('meta-result');
    this.textContent='Saving…';this.disabled=true;var self=this;
    var fields={six_meta_ad_account_id:(document.getElementById('meta-account-id')||{}).value||''};
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams(Object.assign({action:'six_save_client_datasources',nonce:NONCE,client_id:client},fields))})
    .then(function(r){return r.json();})
    .then(function(d){self.textContent='Save Meta IDs';self.disabled=false;if(res)res.innerHTML=d.success?'<span style="color:var(--success)">Saved</span>':'<span style="color:var(--danger)">Error</span>';});
});}

// ── Sync to Odoo ───────────────────────────────────────────────────────
var odooBtn=document.getElementById('sync-odoo-btn');
if(odooBtn){odooBtn.addEventListener('click',function(){
    var client=this.dataset.client,res=document.getElementById('odoo-sync-result');
    this.textContent='Syncing…';this.disabled=true;var self=this;
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({action:'six_sync_odoo_client',nonce:NONCE,client_id:client})})
    .then(function(r){return r.json();})
    .then(function(d){self.textContent='↻ Sync to Odoo';self.disabled=false;if(res)res.innerHTML=d.success?'<span style="color:var(--success)">Synced</span>':'<span style="color:var(--danger)">'+(d.data||'Error')+'</span>';});
});}

// ── Edit recommendation (advisor) ─────────────────────────────────────
document.querySelectorAll('.six-adv-edit-rec').forEach(function(btn){
    btn.addEventListener('click',function(){
        var recId=this.dataset.recId,title=this.dataset.title,desc=this.dataset.desc;
        var row=document.getElementById('adv-rec-'+recId);if(!row)return;
        row.querySelector('[style*="font-weight:700"]').innerHTML=
            '<input class="six-input" id="edit-rec-title-'+recId+'" value="'+title.replace(/"/g,'&quot;')+'" style="font-size:13px;margin-bottom:6px">'+
            '<textarea class="six-input" id="edit-rec-desc-'+recId+'" rows="2" style="font-size:12px">'+desc.replace(/</g,'&lt;')+'</textarea>'+
            '<div style="display:flex;gap:6px;margin-top:6px">'+
            '<button class="six-btn six-btn-primary six-btn-sm" onclick="saveRecEdit('+recId+')" style="font-size:11px">Save</button>'+
            '<button class="six-btn six-btn-ghost six-btn-sm" onclick="location.reload()" style="font-size:11px">Cancel</button></div>';
    });
});
// Exposed on window — called from an inline onclick, which only reaches globals.
window.saveRecEdit = saveRecEdit;
function saveRecEdit(recId){
    var title=(document.getElementById('edit-rec-title-'+recId)||{}).value||'';
    var desc=(document.getElementById('edit-rec-desc-'+recId)||{}).value||'';
    fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({action:'six_adv_edit_rec',nonce:NONCE,rec_id:recId,title:title,description:desc})})
    .then(function(r){return r.json();}).then(function(d){if(d&&d.success)location.reload();});
}

// ── Delete recommendation (advisor) ───────────────────────────────────
document.querySelectorAll('.six-adv-delete-rec').forEach(function(btn){
    btn.addEventListener('click',function(){
        if(!confirm('Delete this recommendation?'))return;
        var recId=this.dataset.recId,row=document.getElementById('adv-rec-'+recId);
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({action:'six_delete_recommendation',nonce:NONCE,rec_id:recId})})
        .then(function(r){return r.json();}).then(function(d){if(d&&d.success&&row){row.style.transition='opacity 0.3s';row.style.opacity='0';setTimeout(function(){row.remove();},300);}});
    });
});

// ── Approve/decline budget (from advisor overview or activity) ─────────
document.querySelectorAll('.six-adv-approve-budget').forEach(function(btn){
    btn.addEventListener('click',function(){
        var svcId=this.dataset.serviceId,budget=this.dataset.budget;
        this.textContent='…';this.disabled=true;var self=this;
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({action:'six_approve_budget_change',nonce:NONCE,service_id:svcId,new_budget:budget})})
        .then(function(r){return r.json();}).then(function(d){if(d&&d.success)location.reload();else{self.textContent='';self.disabled=false;}});
    });
});
document.querySelectorAll('.six-adv-decline-budget').forEach(function(btn){
    btn.addEventListener('click',function(){
        var svcId=this.dataset.serviceId;
        this.textContent='…';this.disabled=true;
        fetch(AJAX,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({action:'six_decline_budget_change',nonce:NONCE,service_id:svcId})})
        .then(function(r){return r.json();}).then(function(d){if(d&&d.success)location.reload();});
    });
});

// ── AI suggest clear ──────────────────────────────────────────────────
var clearBtn=document.getElementById('ai-suggest-clear');
if(clearBtn){clearBtn.addEventListener('click',function(){
    var out=document.getElementById('ai-suggest-output'),ph=document.getElementById('ai-suggest-placeholder');
    if(out)out.style.display='none';if(ph)ph.style.display='block';
    document.querySelectorAll('.six-ai-suggest-btn').forEach(function(b){b.style.borderColor='';b.style.color='';});
});}

// ── Theme toggle ─────────────────────────────────────────────────────────
(function(){
    var root=document.getElementById('six-portal-root')||document.documentElement;
    var stored=localStorage.getItem('six_theme')||'light';
    function applyTheme(t){
        if(t==='dark') root.setAttribute('data-theme','dark');
        else root.removeAttribute('data-theme');
        localStorage.setItem('six_theme',t);
        var lbl=document.getElementById('six-theme-label');
        if(lbl) lbl.textContent=t==='dark'?'Light':'Dark';
    }
    applyTheme(stored);
    var btn=document.getElementById('six-theme-btn');
    if(btn) btn.addEventListener('click',function(){
        applyTheme(root.getAttribute('data-theme')==='dark'?'light':'dark');
    });
})();
})();
</script>

<!-- ── Live toast notifications (customer activity, macOS-style) ─────────── -->
<script>
(function(){
  if(typeof post!=='function'||typeof NONCE==='undefined') return;
  var ADV=<?php echo intval($advisor_id); ?>;
  var LSK='six_notif_since_'+ADV;
  function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
  var WRAP=document.createElement('div');
  WRAP.style.cssText='position:fixed;top:16px;right:16px;z-index:99999;display:flex;flex-direction:column;gap:10px;width:340px;max-width:calc(100vw - 32px);pointer-events:none';
  document.body.appendChild(WRAP);
  function meta(t){
    var m={
      service_request:{c:'#4285F4',label:'Service request',tab:'?tab=approvals'},
      budget_change:{c:'#E3B341',label:'Budget change',tab:'?tab=approvals'},
      budget_request:{c:'#E3B341',label:'Budget change',tab:'?tab=approvals'},
      call_request:{c:'#6366f1',label:'Call requested',tab:'?tab=approvals'},
      call_requested:{c:'#6366f1',label:'Call requested',tab:'?tab=approvals'},
      meeting_booked:{c:'#6ACAFD',label:'Meeting booked',tab:'?tab=calendar'},
      message:{c:'#FF6699',label:'New message',tab:'?tab=messages'},
      report_uploaded:{c:'#56D364',label:'Report',tab:'?tab=clients'},
      onboarding_complete:{c:'#56D364',label:'New customer',tab:'?tab=clients'},
      service_approved:{c:'#56D364',label:'Service',tab:'?tab=clients'},
      data_source:{c:'#4285F4',label:'Data source',tab:'?tab=clients'},
      data_source_connected:{c:'#4285F4',label:'Data source',tab:'?tab=clients'}
    };
    return m[t]||{c:'#8a8a99',label:'Update',tab:'?tab=notifications'};
  }
  function toast(n){
    var mt=meta(n.type);
    var el=document.createElement('div');
    el.style.cssText='pointer-events:auto;background:var(--dark2,#15151c);border:1px solid var(--border,#2a2a35);border-left:3px solid '+mt.c+';border-radius:12px;padding:12px 14px;box-shadow:0 10px 34px rgba(0,0,0,.4);display:flex;gap:10px;align-items:flex-start;transform:translateX(120%);opacity:0;transition:transform .35s cubic-bezier(.2,.8,.2,1),opacity .35s;cursor:pointer';
    el.innerHTML='<div style="flex:1;min-width:0">'
      +'<div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:'+mt.c+';margin-bottom:2px">'+esc(mt.label)+'</div>'
      +'<div style="font-size:13px;font-weight:600;color:var(--text1,#fff);margin-bottom:2px">'+esc(n.title||'Update')+'</div>'
      +'<div style="font-size:12px;color:var(--text3,#8a8a99);line-height:1.45;max-height:54px;overflow:hidden">'+esc(n.message||'')+'</div></div>'
      +'<button class="tc" aria-label="Dismiss" style="background:none;border:none;color:var(--text3,#8a8a99);font-size:17px;line-height:1;cursor:pointer;flex-shrink:0;padding:0 2px">&times;</button>';
    WRAP.appendChild(el);
    requestAnimationFrame(function(){ el.style.transform='translateX(0)'; el.style.opacity='1'; });
    var done=false;
    function dismiss(mark){ if(done)return; done=true; el.style.transform='translateX(120%)'; el.style.opacity='0'; setTimeout(function(){el.remove();},350); if(mark&&n.id) post({action:'six_mark_notif_read',notif_id:n.id}); }
    el.querySelector('.tc').addEventListener('click',function(e){ e.stopPropagation(); dismiss(true); });
    el.addEventListener('click',function(){ dismiss(true); window.location.href=mt.tab; });
    setTimeout(function(){ dismiss(false); }, 9000);
  }
  function poll(){
    if(document.hidden) return;
    var had=localStorage.getItem(LSK);
    var since=parseInt(had||'0',10)||0;
    post({action:'six_poll_notifications',since_id:since}).then(function(r){
      if(!(r&&r.success&&r.data)) return;
      var items=r.data.items||[];
      if(items.length){
        localStorage.setItem(LSK,String(items[0].id));
        // Seed silently on the first visit (had===null) so we don't replay the
        // backlog; toast only genuinely new items after that (oldest first so
        // the newest ends up on top).
        if(had!=null){ items.slice().reverse().forEach(function(n){ if(!parseInt(n.is_read,10)) toast(n); }); }
      }
    }).catch(function(){});
  }
  poll();
  setInterval(poll, 30000);
  document.addEventListener('visibilitychange',function(){ if(!document.hidden) poll(); });
})();
</script>