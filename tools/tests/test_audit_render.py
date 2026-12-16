#!/usr/bin/env python3
"""
The audit report renderer and its checker.

What these are really protecting: the report's only claim is that every figure
in it is measured and checkable. A renderer that draws an arc at the wrong
angle, crops a y-axis, or silently invents a section is making a claim the
audit never made — to a reader holding the tool that would catch it.
"""
import importlib.util
import json
import math
import re
import subprocess
import sys
import tempfile
from pathlib import Path
# Resolve the skill from this file, so the suite runs from any checkout.
REPO = Path(__file__).resolve().parent.parent.parent

SKILL = REPO / ".claude/skills/seo-audit-report"


def load(name):
    spec = importlib.util.spec_from_file_location(name, SKILL / "scripts" / f"{name}.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


render = load("render_report")
check = load("check_audit_report")
speed = load("fetch_speed")

PASS = FAIL = 0
LOG = []


def ok(label, cond, detail=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        LOG.append(f"  OK  {label}")
    else:
        FAIL += 1
        LOG.append(f"FAIL  {label}" + (f"\n        {detail}" if detail else ""))


EXAMPLE = json.loads((SKILL / "assets" / "example-audit.json").read_text())

print("── The arc actually encodes the score ───────────────────────────────")


def arc_sweep(svg):
    """The drawn angle of the fill arc, read back out of the path."""
    # The track is stroked with a CSS variable and the fill with a status hex,
    # so match any stroke and take the second path: the fill.
    paths = re.findall(r'<path d="([^"]+)"[^>]*stroke="[^"]+"', svg)
    if len(paths) < 2:
        return 0.0
    d = paths[1]
    nums = [float(x) for x in re.findall(r"-?\d+\.?\d*", d)]
    x1, y1, r = nums[0], nums[1], nums[2]
    x2, y2 = nums[-2], nums[-1]
    cx = cy = 84.0  # size 168 / 2
    a1 = math.degrees(math.atan2(y1 - cy, x1 - cx))
    a2 = math.degrees(math.atan2(y2 - cy, x2 - cx))
    return (a2 - a1) % 360


for score, expect in ((25, 67.5), (50, 135.0), (75, 202.5), (100, 270.0)):
    got = arc_sweep(render.gauge(score))
    ok(f"a score of {score} draws {expect}° of the 270° dial",
       abs(got - expect) < 1.5, f"drew {got:.1f}°")

ok("a score of 0 draws no fill at all, rather than a misleading sliver",
   render.gauge(0).count("<path") == 1)
ok("a score above 100 is clamped, not drawn past the end",
   abs(arc_sweep(render.gauge(140)) - 270.0) < 1.5)
ok("a missing score renders nothing instead of a zero", render.gauge(None) == "")
ok("a non-numeric score renders nothing", render.gauge("n/a") == "")

print("\n── The gauge's colour follows the score, by one rule ────────────────")
ok("a healthy score is good", render.status_for_score(82) == "good")
ok("a middling score is a warning", render.status_for_score(60) == "warning")
ok("a poor score is serious", render.status_for_score(40) == "serious")
ok("a failing score is critical", render.status_for_score(12) == "critical")
ok("the accessible name states the score, so it is not colour-only",
   'aria-label="SEO Health Score: 41 out of 100"' in render.gauge(41, label="SEO Health Score"))

print("\n── The line chart does not flatter the client ───────────────────────")
chart = render.line_chart(EXAMPLE["competitors"])
ok("it renders", "<svg" in chart)
ok("the y-axis starts at zero, so the gap is the real gap",
   re.search(r'class="tick" text-anchor="end">0<', chart) is not None)
ok("every plotted site is direct-labelled", chart.count('class="endlabel"') == 4)
ok("  → which is what makes the low-contrast slots legal", chart.count('class="endvalue"') == 4)
ok("a legend is present for four series", chart.count('class="legend-item"') == 4)
ok("the figures do not also ship as a collapsible table",
   "table-view" not in chart and "See these figures as a table" not in chart,
   "removed: a report is read, not expanded")
ok("the source is stated, not implied", "Ahrefs" in chart)

many = json.loads(json.dumps(EXAMPLE["competitors"]))
many["series"].append({"name": "fifth.ca", "values": [1] * 12})
many["series"].append({"name": "sixth.ca", "values": [2] * 12})
chart_many = render.line_chart(many)
ok("a fifth and sixth competitor are dropped rather than given a colour nobody can tell apart",
   chart_many.count('class="endlabel"') == 4)
ok("  → and the report says how many were left out",
   "2 further competitors measured but not plotted" in chart_many)

you_first = render.line_chart(EXAMPLE["competitors"])
ok("the client's own line is drawn heavier than the rest",
   you_first.count('class="line emph"') == 1)

gapped = {"labels": ["a", "b", "c"], "metric": "x",
          "series": [{"name": "s.ca", "you": True, "values": [10, None, 30]}]}
g = render.line_chart(gapped)
ok("a month with no data is left out of the line rather than interpolated",
   g.count(",") == 1 or len(re.findall(r"\d+\.\d,\d+\.\d", g)) == 2, g[:200])

ok("a chart with no series renders nothing", render.line_chart({"labels": ["a"], "series": []}) == "")
_noyou = render.line_chart({"labels": ["a", "b"], "metric": "x",
                            "series": [{"name": "rival.ca", "values": [10, 20]}]})
ok("a competitor chart with no client line refuses to draw, and says why",
   "not drawn" in _noyou and "you" in _noyou,
   "a comparison the client cannot find themselves on is not the point")
ok("a chart whose every value is zero renders nothing rather than a flat lie",
   render.line_chart({"labels": ["a", "b"], "series": [{"name": "x", "values": [0, 0]}]}) == "")

print("\n── Labels do not collide or run off the canvas ──────────────────────")
tight = {"labels": ["a", "b"], "metric": "x", "series": [
    {"name": "one.ca", "you": True, "values": [1000, 1000]},
    {"name": "two.ca", "values": [1001, 1001]},
    {"name": "three.ca", "values": [1002, 1002]},
]}
t = render.line_chart(tight)
ys = sorted(float(y) for y in re.findall(r'class="endlabel"[^>]*y="(-?\d+\.?\d*)"', t.replace('\n', '')))
ys = sorted(float(m) for m in re.findall(r'<text x="[\d.]+" y="([\d.]+)" class="endlabel"', t))
gaps = [ys[i] - ys[i - 1] for i in range(1, len(ys))]
ok("three sites within 0.2% of each other still get three readable labels",
   len(ys) == 3 and all(g >= 30 for g in gaps), f"gaps {gaps}")

long_name = {"labels": ["a", "b"], "metric": "x", "series": [
    {"name": "a" * 60 + ".example.com", "you": True, "values": [10, 20]}]}
ln = render.line_chart(long_name)
ok("an absurdly long domain is shortened for the label", "…" in ln)
ok("  → and kept in full in the legend and table",
   ln.count("a" * 60) >= 2)

print("\n── A section with no data is absent, never invented ─────────────────")
minimal = {"client": {"name": "Bare", "domain": "bare.ca"}}
page = render.build(minimal)
ok("a report with only a client still renders", "<html" in page and "Bare" in page)
for absent in ("Scorecard", "Website speed", "Where the traffic is going"):
    ok(f"  → no {absent} section appears", absent not in page)
ok("  → and no score is implied", "out of 100" not in page)

no_bounce = render.build({"client": {"name": "X"}, "speed": {
    "source": "PSI", "score": 50,
    "bounce_rate_unavailable": "Bounce rate is measured in your own Google Analytics."}})
ok("a speed section without GA4 says bounce rate is unavailable",
   "measured in your own Google Analytics" in no_bounce)
ok("  → and shows no bounce-rate figure", "Visitors who leave" not in no_bounce)

with_bounce = render.build({"client": {"name": "X"}, "speed": {
    "source": "PSI", "score": 50, "bounce_rate": {"value": "62%", "source": "GA4"}}})
ok("a speed section with GA4 does show it", "62%" in with_bounce)

print("\n── Nothing a client types can break the page ────────────────────────")
nasty = render.build({"client": {"name": '<script>alert(1)</script>', "domain": 'a"b'},
                      "summary": ["5 < 6 & 7 > 2"]})
ok("a script tag in a client name is escaped, not executed",
   "<script>alert" not in nasty and "&lt;script&gt;" in nasty)
ok("ampersands and angle brackets survive as text", "5 &lt; 6 &amp; 7 &gt; 2" in nasty)

print("\n── The speed fetcher reads PageSpeed honestly ───────────────────────")
payload = {
    "id": "https://x.ca/",
    "lighthouseResult": {
        "fetchTime": "2026-11-09T10:00:00.000Z",
        "categories": {"performance": {"score": 0.34}},
        "audits": {
            "first-contentful-paint": {"displayValue": "3.2 s", "score": 0.21},
            "largest-contentful-paint": {"displayValue": "4.8 s", "score": 0.18},
            "cumulative-layout-shift": {"displayValue": "0.04", "score": 0.95},
            "total-blocking-time": {"displayValue": "890 ms", "score": 0.27},
        },
    },
    "loadingExperience": {"metrics": {"FIRST_CONTENTFUL_PAINT_MS": {}}},
}
built = speed.build(payload, "https://x.ca/", "mobile")
ok("the performance score is scaled to 0-100", built["score"] == 34)
ok("each metric keeps Google's own displayed value", built["metrics"][0]["value"] == "3.2 s")
by_label = {m["label"]: m for m in built["metrics"]}
ok("  → and Google's own banding, not ours",
   by_label["First Contentful Paint"]["status"] == "critical"
   and by_label["Cumulative Layout Shift"]["status"] == "good"
   and by_label["Total Blocking Time"]["status"] == "serious",
   str({k: v["status"] for k, v in by_label.items()}))
ok("a metric Google did not return is left out, not zeroed",
   all(m["label"] != "Speed Index" for m in built["metrics"]))
ok("real-user data is flagged as real-user data", built.get("field_data") is True)
ok("bounce rate is never filled in", "bounce_rate" not in built)
ok("  → but its absence is explained", "Google Analytics" in built["bounce_rate_unavailable"])

lab_only = speed.build({"lighthouseResult": payload["lighthouseResult"]}, "https://x.ca/", "mobile")
ok("a site with no field data is not claimed to have any", "field_data" not in lab_only)

print("\n── Canadian English ─────────────────────────────────────────────────")
slips = dict(check.find_spelling_slips(
    "We optimise and prioritise enquiries about the color of the catalog centre."))
for wrong, right in (("optimise", "optimize"), ("prioritise", "prioritize"),
                     ("enquiries", "inquiries"), ("color", "colour"), ("catalog", "catalogue")):
    ok(f"{wrong} → {right}", slips.get(wrong) == right, f"got {slips.get(wrong)!r}")
ok("centre is already Canadian and is left alone", "centre" not in slips)

clean = check.find_spelling_slips(
    "They advertise, exercise, franchise and surprise. The doctor, author and editor "
    "analyze the water meter and the program. We specialize in inquiries about colour.")
ok("words whose -ise or -or spelling is correct are not flagged", clean == [], str(clean))

cap = dict(check.find_spelling_slips("Enquiries are up. Optimise the page."))
ok("a capitalised slip keeps its capital in the suggestion", cap.get("Enquiries") == "Inquiries")

print("\n── Search presence, anchors and the letter grade ────────────────────")

sp = render.render_search_presence(EXAMPLE)
ok("the SERP preview shows the real title", "Plumber in Toronto" in sp)
ok("and the real meta description", "plumbing services in Toronto" in sp)
ok("the caveat that Google rewrites snippets is always shown",
   "rewrites snippets" in sp, "a custom note must not displace it")
ok("and the audit's own note is shown as well as the caveat",
   "basement is flooding" in sp)
ok("the position bands are all drawn", sp.count('class="meter"') == 6)
ok("the top band is coloured as good", render._band_role("Position 1") == "good")
ok("4-10 is a warning", render._band_role("Positions 4\u201310") == "warning")
ok("11-20 is serious", render._band_role("Positions 11\u201320") == "serious")
ok("beyond that is critical", render._band_role("Positions 51\u2013100") == "critical")
ok("the total is stated and is the sum of the bands", "87 ranking keywords" in sp,
   "1+3+12+12+31+28 = 87")
ok("and the caption says bars compare bands, not the total",
   "not with the total" in sp)
ok("no serp and no bands renders nothing", render.render_search_presence({}) == "")

an = render.render_anchors(EXAMPLE)
ok("the anchor table lists the bare-domain anchor", "northsideplumbing.ca" in an)
ok("a descriptive anchor is coloured good",
   render.STATUS["good"] in an, "kind=keyword should read as the good case")
ok("a generic anchor is coloured as a problem", render.STATUS["serious"] in an)
ok("at most ten anchors are drawn",
   render.render_anchors({"anchors": [{"anchor": f"a{i}", "links": i} for i in range(40)]})
   .count("<tr>") == 11, "ten rows plus the header")
ok("no anchors renders nothing", render.render_anchors({}) == "")

# The grades are pinned to the renderer's own status bands, not to a US
# academic scale. 41 is `serious` — amber — everywhere else in this report,
# and the scale this started from called it an F, so the meter and the letter
# beside it disagreed. tools/tests/test_audit_checks.py walks the whole range
# against status_for_score; these are the spot values.
ok("97 is an A+", render.letter_grade(97) == "A+")
ok("83 is a B", render.letter_grade(83) == "B")
ok("41 is a D, the band its amber meter is in", render.letter_grade(41) == "D")
ok("29 is an F, where the meter turns red", render.letter_grade(29) == "F")
ok("0 is still an F", render.letter_grade(0) == "F")
ok("a missing score has no grade", render.letter_grade(None) == "")
g = render.gauge(41, label="SEO Health Score")
ok("the gauge shows the grade beside the number", ">D<" in g)
ok("and still shows the number itself", ">41<" in g)
ok("a gauge out of something other than 100 gets no grade",
   ">D<" not in render.gauge(2, out_of=5),
   "a letter grade only means anything on a 0-100 scale")

print("\n── The checker reads the report the client will actually get ────────")
with tempfile.TemporaryDirectory() as tmp:
    tmp = Path(tmp)
    aj = tmp / "a.json"
    aj.write_text(json.dumps(EXAMPLE))
    ah = tmp / "a.html"
    ah.write_text(render.build(EXAMPLE))

    def run(path):
        r = subprocess.run([sys.executable, str(SKILL / "scripts" / "check_audit_report.py"), str(path)],
                           capture_output=True, text=True)
        return r.returncode, r.stdout

    code, out = run(aj)
    ok("the example audit passes as JSON", "PASS" in out and code == 0, out)
    code, out = run(ah)
    ok("and passes again once rendered to HTML", "PASS" in out and code == 0, out)

    # `sections` is normally absent now — a weakness section is a scorecard row
    # told again, and the example no longer carries one. The gates below still
    # apply to the rare legitimate entry, so each builds its own, on a subject
    # no scorecard row or check group covers.
    def with_section(**over):
        d = json.loads(json.dumps(EXAMPLE))
        sec = {"category": "Reviews on other sites", "severity": "Medium",
               "finding": "Eleven reviews across the directories that carry them.",
               "why": "A searcher comparing two plumbers reads both profiles.",
               "teaser": "Review generation runs alongside the rest of the local work."}
        sec.update(over)
        d["sections"] = [sec]
        return d

    bad = with_section(finding="We will optimise this. [NEEDS DATA: keyword volume]")
    bj = tmp / "b.json"
    bj.write_text(json.dumps(bad))
    code, out = run(bj)
    ok("an unresolved placeholder is a hard failure", code == 1 and "FAIL" in out, out)
    ok("  → and the British spelling beside it is reported too", "optimise → optimize" in out, out)

    nosev = with_section(severity="")
    nj = tmp / "c.json"
    nj.write_text(json.dumps(nosev))
    code, out = run(nj)
    ok("a weakness section with no severity is flagged", "no severity rating" in out, out)

    howto = with_section(teaser=(
        "To fix this: export the backlink list, cross-reference each URL, build a "
        "redirect map, implement it, then re-crawl and monitor for six weeks."))
    hj = tmp / "d.json"
    hj.write_text(json.dumps(howto))
    code, out = run(hj)
    ok("a teaser that turned into a how-to is flagged", "full fix" in out, out)

print("── The on-page section ──────────────────────────────────────────────")

# This is the section a reader checks against their own page source, so the
# two failures that matter are a count that is not the count and a section
# that appears when there is nothing to show.
ONPAGE = {
    "pages_read": 184,
    "links_checked": 412,
    "crawled_on": "9 November 2026",
    "findings": {
        "title_too_long": [{"url": "https://x.test/a/", "title": "A" * 80,
                            "length": 80, "suggestion": "A" * 55}],
        "meta_missing": [{"url": "https://x.test/b/"}, {"url": "https://x.test/c/"}],
        "broken_links": [{"url": "https://x.test/gone/", "status": 404,
                          "link_count": 3, "linked_from": ["https://x.test/"]}],
        "images_missing_alt": [{"url": "https://x.test/d/", "count": 4, "images": []}],
    },
    "examples": [
        {"url": "https://x.test/a/", "existing": "A" * 80, "length": 80,
         "suggestion": "Bail Hearing Lawyer in Toronto | Example Firm"},
    ],
    "verdict": "Most of the site has no meta description at all.",
}

html = render.render_onpage(ONPAGE)
ok("the section renders when there are findings", "What is on the pages" in html, html[:200])
ok("each group's count is the number of rows, not the number of groups",
   ">2<" in html.replace(",", "") and ">3<" not in html.split("Why it matters")[0],
   html)
for label in ("Page titles over 60 characters", "Pages with no meta description",
              "Broken links", "Images with no alt text"):
    ok(f"group shown: {label}", label in html)
ok("a group with no findings is not listed",
   "Duplicate page titles" not in html, "an empty group was printed as a row")
ok("the scope of the crawl is stated", "184 pages read" in html, html[:400])
ok("and the date it was read", "9 November 2026" in html)
ok("the worked examples carry the replacement we would write",
   "Bail Hearing Lawyer in Toronto" in html)

ok("nothing renders when there is no onpage block", render.render_onpage(None) == "")
ok("and nothing renders when the crawl found nothing",
   render.render_onpage({"pages_read": 12, "findings": {}}) == "",
   "an empty section would imply the checks were not run")

# A truncated crawl describes part of a site. "47 pages have no meta
# description" and "47 of the first 300 we read" are different claims.
truncated = render.render_onpage(dict(ONPAGE, crawl_limit_hit=True))
ok("a truncated crawl says its counts cover only the pages read",
   "stopped at its page limit" in truncated)
ok("and a complete crawl does not say that",
   "stopped at its page limit" not in html)

ok("a URL in a table cell is allowed to wrap",
   "word-break:break-all" in render.build(EXAMPLE) or
   ".onpage-url" in render.build(EXAMPLE),
   "a long address would push the row off the printed page")

full = render.build(dict(EXAMPLE, onpage=ONPAGE))
ok("the section appears in a rendered report", "What is on the pages" in full)
ok("an audit with no onpage block still renders",
   "What is on the pages" not in render.build(EXAMPLE))

print("── The two plans ────────────────────────────────────────────────────")

PLANS = {
    "lede": "Two ways to do this work. Both start with the same foundation.",
    "rows": [
        {"item": "Length", "twelve": "12 months", "six": "6 months"},
        {"item": "Blog posts written", "twelve": "~40", "six": "~15"},
        {"item": "Quarterly content refresh", "twelve": "Included", "six": ""},
    ],
    "note": "The technical fixes are the same on both.",
}
html = render.render_plans(PLANS)
ok("both columns are drawn", "12 months" in html and "6 months" in html, html[:200])
ok("every row appears", all(r["item"] in html for r in PLANS["rows"]))
ok("an empty cell reads as a dash, not as a blank somebody might fill in",
   ">—<" in html, html)
ok("the note is kept", "same on both" in html)

ok("no plans block renders nothing", render.render_plans(None) == "")
ok("and a block with no rows renders nothing, rather than an empty table",
   render.render_plans({"lede": "x"}) == "")

# A price in an audit is a figure somebody has to honour a year later.
ok("the template forbids a price in the block",
   "No price in this block, ever" in (SKILL / "references" / "report-template.md").read_text())

full = render.build(dict(EXAMPLE, plans=PLANS))
ok("the section appears in a rendered report", "Two ways to do this work" in full)
ok("an audit with no plans block still renders",
   "Two ways to do this work" not in render.build(EXAMPLE))

print("\n── Tone: the opportunity, not the client's shortfall ────────────────")
# A report can be entirely accurate and still open by telling a business owner
# they are losing. The facts do not change; what the sentence points at does.
def tone(s):
    return [a for _snip, a in check.find_defeatist_phrases(s)]

ok("'three competitors already outrank you' is caught",
   tone("Three named competitors already outrank you for criminal defence searches.") != [])
ok("  → but the same fact without the verdict passes",
   tone('Your three named competitors rank above you today for "criminal defence" searches '
        "in Toronto — those positions are the target.") == [],
   "it is the 'already' that makes it a mark, not the comparison")
ok("'you are losing' is caught",      tone("You are losing the searches that matter.") != [])
ok("'you're falling behind' is caught", tone("You're falling behind on local search.") != [])
ok("'costing you' is caught",         tone("That gap is costing you about 65,000 visits.") != [])
ok("'you are invisible' is caught",   tone("You are invisible for the terms that matter.") != [])
ok("'bleeding' is caught",            tone("The site is bleeding authority.") != [])
ok("'your site is failing' is caught", tone("Your site is failing for these searches.") != [])
ok("'almost none of it is reaching you' is caught",
   tone("Almost none of it is reaching the firm today.") != [])
ok("each finding carries the reframe, not just the flag",
   all(isinstance(a, str) and a for a in tone("You are losing ground.")))

ok("the rewritten versions pass clean", tone(
   'Your three named competitors rank above you today for "criminal defence" searches in '
   "Toronto — those positions are the target. Toronto Police Service draws about 67,181 "
   "visits a month from these searches. That is live demand in your market, and it is what "
   "this plan goes after. About 65,000 visits a month are on the table.") == [])
ok("ordinary audit prose is not flagged", tone(
   "47 referring domains link to pages that return a 404. Three priority searches sit on "
   "page two, at positions 12, 14 and 19.") == [])

print("\n── A domain is not a name ───────────────────────────────────────────")
bare = check.find_bare_acronym_domains
ok("tps.ca is flagged",  "tps.ca" in bare("On these searches tps.ca pulls 67,181 visits."))
ok("cbc.ca is flagged",  "cbc.ca" in bare("cbc.ca ranks first."))
ok("it is reported once however often it appears",
   bare("tps.ca and tps.ca again").count("tps.ca") == 1)
ok("a domain that spells words is left alone",
   bare("neubergerlaw.com ranks above them.") == [],
   "the complaint is about acronyms nobody can decode, not about domains as such")
ok("a URL is not a bare domain", bare("See https://tps.ca/reports for the source.") == [])
ok("an email address is not a bare domain", bare("Write to ops@tps.ca about it.") == [])
ok("the named form passes",
   bare("Toronto Police Service draws 67,181 visits a month.") == [])

ok("the worked example stays clean under both new checks",
   tone((SKILL / "assets" / "sample-weakness-section.md").read_text()) == [],
   "a gate that fails our own calibrated example is a gate that gets switched off")


print("\n── The audit speaks in the same voice as the strategy ───────────────")
# The client's instruction: the audit report is client-facing too, so it
# should sound like the strategy. Everything in check_audit_report.py
# predated the voice recalibration except Rules 1 and 2.
#
# Two strategy rules deliberately do NOT cross over, and the tests below
# assert that they do not: an audit must show its sources, and findings are
# what the document is for.
with tempfile.TemporaryDirectory() as tmp:
    tmp = Path(tmp)

    def run_json(obj, name="v.json"):
        q = tmp / name
        q.write_text(json.dumps(obj))
        r = subprocess.run([sys.executable, str(SKILL / "scripts" / "check_audit_report.py"), str(q)],
                           capture_output=True, text=True)
        return r.returncode, r.stdout

    def with_prose(text, n=1):
        """
        The example plus a block of prose, as the carrier for the voice
        checks. It goes in a `sections` entry on a subject nothing else in
        the report covers — the example no longer ships one, and a category
        that matched a scorecard row would trip the restated-findings gate
        instead of the check under test.
        """
        d = json.loads(json.dumps(EXAMPLE))
        d["sections"] = [{"category": "Reviews on other sites",
                          "severity": "Medium", "finding": text * n}]
        return d

    # Long enough to draw a rate from: the floor needs 400 words, and the
    # filler has to outweigh the example's own check prose, which contracts
    # freely. At 40 repetitions the whole document sits at 10.0 per 1k —
    # exactly on the floor — so the count is 80.
    FILLER = ("The firm ranks outside the first page for the searches that "
              "matter most to it, and that is the gap this plan closes. ")
    code, out = run_json(with_prose(FILLER, 80))
    ok("a report with no contractions is flagged",
       "contractions per 1k" in out, out[:400])

    code, out = run_json(with_prose(
        "We'll rewrite the titles and we've already mapped the pages. "
        "You'll see the first movement inside two months, and it isn't "
        "going to stop there. We're starting with the service pages. ", 40))
    ok("  and one that contracts naturally is not",
       "contractions per 1k" not in out, out[:400])

    code, out = run_json(with_prose(
        "Rewrite the page titles. Add the schema markup. Fix the duplicate "
        "blog posts. Claim the directory listings. Build the city pages. ", 20))
    ok("a report written as a worklist is flagged",
       "bare instructions per 1k" in out, out[:400])

    # An Ahrefs estimate carried to four figures, in a document that is
    # mostly third-party estimates.
    code, out = run_json(with_prose(
        "A rival draws 4,501 visits a month worth $23,655, against 1,204 "
        "for this site and 8,470 for the market leader. ", 6))
    ok("unhedged four-figure estimates are flagged",
       "over-precise figures" in out, out[:400])
    code, out = run_json(with_prose(
        "A rival draws approximately 4,500 visits a month worth about "
        "$23,600, against roughly 1,200 for this site. ", 6))
    ok("  but the same figures rounded and hedged are not",
       "over-precise figures" not in out, out[:400])

    # The two that must NOT cross over from the strategy.
    code, out = run_json(with_prose(
        "Ahrefs estimates 4,500 visits a month, measured on 21 November 2026. "
        "Search Console reports 173 clicks over the 28 days to 20 November. ", 6))
    ok("an audit may cite its sources and dates — that rule is the strategy's",
       "provenance" not in out.lower() and "pull date" not in out.lower(), out[:400])

    code, out = run_json(with_prose(
        "No page title on the site contains the word lawyer, and the services "
        "list on the profile is empty. ", 10))
    ok("and findings are what an audit is for, so they are not flagged",
       "audit finding" not in out.lower(), out[:400])

print("\n── The rank grid has to be there ────────────────────────────────────")
with tempfile.TemporaryDirectory() as tmp:
    tmp = Path(tmp)

    def run_json(obj, name="g.json"):
        q = tmp / name
        q.write_text(json.dumps(obj))
        r = subprocess.run([sys.executable, str(SKILL / "scripts" / "check_audit_report.py"), str(q)],
                           capture_output=True, text=True)
        return r.returncode, r.stdout

    # A local client handed a report with no grid has been audited on the
    # half of their business they can check from their own phone.
    d = json.loads(json.dumps(EXAMPLE))
    d["local"]["keywords"] = []
    code, out = run_json(d)
    ok("a local section with no grid blocks the pass",
       "missing its rank grid" in out and "PASS" not in out, out[:400])

    d = json.loads(json.dumps(EXAMPLE))
    d["local"]["keywords"][0].pop("grid_points", None)
    code, out = run_json(d)
    ok("  and so does a keyword with no points",
       "no grid points" in out and "PASS" not in out, out[:400])

    # A missing map is reported loudly and does not block: fetch_map.py needs
    # Pillow, and a gate that fails every report on a machine without it is a
    # gate that gets switched off.
    d = json.loads(json.dumps(EXAMPLE))
    code, out = run_json(d)
    ok("a grid with no map under it is reported",
       "no map behind it" in out, out[:400])
    ok("  but does not block, because fetch_map needs Pillow",
       "PASS" in out, out[:400])
    ok("  and the remedy names the command",
       "fetch_map.py" in out, out[:400])

    d = json.loads(json.dumps(EXAMPLE))
    d["local"]["keywords"][0]["map_image"] = "data:image/png;base64,iVBORw0KGgo="
    code, out = run_json(d)
    ok("a grid with a map is clean", "no map behind it" not in out, out[:400])

    d = json.loads(json.dumps(EXAMPLE))
    d["local"]["keywords"][0]["shape"] = ""
    code, out = run_json(d)
    ok("a grid with no shape line is reported",
       "no shape line" in out, out[:400])

    # A national prospect has no catchment, so the whole block is correctly
    # absent and must not be demanded.
    d = json.loads(json.dumps(EXAMPLE))
    d.pop("local", None)
    code, out = run_json(d)
    ok("a report with no local section at all is not asked for a grid",
       "missing its rank grid" not in out and "no map behind it" not in out
       and "PASS" in out, out[:400])

print("\n" + "\n".join(LOG))
print(f"\nPassed: {PASS}  Failed: {FAIL}")
sys.exit(1 if FAIL else 0)
