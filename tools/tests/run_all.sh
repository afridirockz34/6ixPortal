#!/usr/bin/env bash
# Every mechanical check over the SEO skills, in one command.
#
#     bash tools/tests/run_all.sh
#
# Run it after changing render_report.py, the metric catalogue, the profile
# API's stage values, or anything a skill cites by path.
set -u
cd "$(dirname "$0")/../.."
fail=0

run() {
  printf '\n\033[1m── %s\033[0m\n' "$1"; shift
  "$@" || fail=$((fail + 1))
}

run "Skills are usable cold"        python3 tools/check_seo_skills.py
run "Skills match the portal code"  php     tools/check_skill_drift.php
run "Audit renderer + checker"      python3 tools/tests/test_audit_render.py
run "Audit check blocks"            python3 tools/tests/test_audit_checks.py
run "On-page crawler"               python3 tools/tests/test_crawl_onpage.py
run "Rank grid"                     python3 tools/tests/test_rank_grid.py
run "Competitors on the grid"       python3 tools/tests/test_rivals.py
run "GA4 / Search Console"          php     tools/tests/test_ga4.php
run "Pull metrics precedence"       php     tools/tests/test_pull_metrics.php
run "MCP live integration reads"    php     tools/tests/test_mcp_live_metrics.php
run "Search Console paging + sort"  php     tools/tests/test_gsc_paging.php
run "GMB metrics read for real"     php     tools/tests/test_gmb_metrics.php
run "Abandon limits + alerts"       php     tools/tests/test_abandon_and_alerts.php
run "Tracking: fit, labels, writes" php     tools/tests/test_tracking.php
run "Overview chart data"           php     tools/tests/test_visitor_series.php
run "Progress bars + trend arrows" php     tools/tests/test_metric_math.php
run "CSS reaches the tab using it" php     tools/tests/test_css_reach.php
run "MCP work log + proposals"      php     tools/tests/test_mcp_tracking_tools.php
run "Advisor accepts a figure"      php     tools/tests/test_proposal_accept.php
run "Deleting + clearing metrics"   php     tools/tests/test_metric_editing.php
run "Task board + Reports"          php     tools/tests/test_tasks.php
run "Questionnaire scope + clear"   php     tools/tests/test_questionnaire_scope.php
run "Onboarding fields + tone"      php     tools/tests/test_onboarding_ui.php
run "Portal reads in house voice"   python3 tools/tests/test_portal_voice.py
run "Reports say what they are"     php     tools/tests/test_reports_meta.php
run "Advisor client layout"         php     tools/tests/test_advisor_layout.php
run "Dashboard detail + folds"      php     tools/tests/test_dashboard_detail.php
run "Engagement plans: 12 vs 6"     php     tools/tests/test_engagement_plans.php
run "Content publish gate"          python3 tools/tests/test_content_gate.py
run "Keyword / topic set shape"      python3 tools/tests/test_keyword_set.py
run "Strategy readability gate"      python3 tools/tests/test_strategy_language.py
run "Page section budgets"           python3 tools/tests/test_section_budget.py
run "Client-facing figures"          python3 tools/tests/test_client_figures.py

if [ "$fail" -ne 0 ]; then
  printf '\n\033[31m%s suite(s) failed.\033[0m\n' "$fail"; exit 1
fi
printf '\n\033[32mAll suites passed.\033[0m\n'
