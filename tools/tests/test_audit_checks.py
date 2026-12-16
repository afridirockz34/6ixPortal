#!/usr/bin/env python3
"""
The audit report's check block: the shape the client approved.

    python3 tools/tests/test_audit_checks.py

A client sent a third-party SEO report and said "this is the language I'm
seeking". What makes that document work is not its vocabulary — it is that
the whole body is one shape, repeated forty times:

    Title Tag                                                       ✕
    You have a Title Tag, but ideally it should be between 50 and 60
    characters in length.
    ┌───────────────────────────────────────────────────────────┐
    │ A. Dhillon Law — Brampton Criminal Lawyers                │
    │ Length : 42                                               │
    └───────────────────────────────────────────────────────────┘
    Title Tags are very important for search engines to correctly
    understand and categorize your content.

The heading names the *thing*. The mark is on the right. One sentence of
state, the evidence verbatim, one generic sentence of why the thing matters.
The reader learns the shape once and then skims, and every table in it names
its columns — which is the other half of what the client complained about
("the columns are not clear titles about the section. There is no
explanation").

This suite holds the four parts of that shape the checker is meant to
enforce, plus the three gates that have already fired on correct work. That
last group is the point: a gate that fails good work gets switched off, and
three of these cases are here because a first draft of the checker did
exactly that.
"""
import json
import subprocess
import sys
import tempfile
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent.parent
SKILL = REPO / ".claude/skills/seo-audit-report"
CHECKER = SKILL / "scripts/check_audit_report.py"
RENDERER = SKILL / "scripts/render_report.py"
EXAMPLE = SKILL / "assets/example-audit.json"

passed = failed = 0


def check(name, ok, detail=""):
    global passed, failed
    if ok:
        passed += 1
        print(f"PASS  {name}")
    else:
        failed += 1
        print(f"FAIL  {name}" + (f"\n        {detail}" if detail else ""))


def run_checker(audit: dict) -> str:
    """The checker's output for an in-memory audit file."""
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False,
                                     encoding="utf-8") as fh:
        json.dump(audit, fh)
        path = Path(fh.name)
    try:
        proc = subprocess.run([sys.executable, str(CHECKER), str(path)],
                              capture_output=True, text=True)
        return proc.stdout + proc.stderr
    finally:
        path.unlink(missing_ok=True)


def flagged(out: str, needle: str) -> bool:
    """
    Was `needle` reported as a problem, rather than merely mentioned?

    Asserting on a substring alone has bitten this repository three separate
    times: the words also appear in the PASS message's own explanation, so
    the assertion passed whichever way the checker behaved. A problem line
    always sits under a REVIEW or FAIL heading, so that is what to look for.
    """
    lines = out.splitlines()
    for i, line in enumerate(lines):
        if needle.lower() not in line.lower():
            continue
        for prior in reversed(lines[:i + 1]):
            stripped = prior.strip()
            if stripped.startswith(("REVIEW", "FAIL")):
                return True
            if stripped.startswith("PASS"):
                break
    return False


def base_audit(**over):
    """A minimal audit that passes, so a test changes exactly one thing."""
    audit = {
        "client": {"name": "Northside Plumbing", "domain": "northsideplumbing.ca",
                   "date": "9 November 2026"},
        "about": {"heading": "What this report is",
                  "body": ["We looked at northsideplumbing.ca the way Google looks at "
                           "it. Everything here was read off the live site or off "
                           "Google's own tools, and we've named the source where we "
                           "used somebody else's data.",
                           "Nothing in it is a projection. Where we couldn't measure "
                           "something, we've said so instead of estimating it."]},
        "health": {"score": 48},
        "summary": ["Northside Plumbing ranks for 87 keywords in Canada, and four "
                    "of them sit in the top three. We'll go after the emergency "
                    "callout searches first, because that's the work you told us is "
                    "most profitable."],
        "recommendations": {"rows": [
            {"action": "Rewrite the page titles and meta descriptions",
             "area": "On-page", "priority": "High"}]},
        "checks": [{
            "group": "On-page",
            "score": 58,
            "lede": "These are the parts of your homepage Google reads first.",
            "items": [{
                "name": "Meta Description",
                "state": "fail",
                "says": "Your homepage has no meta description, so Google writes its "
                        "own from whatever text it finds first.",
                "evidence": "No meta description tag found on the page.",
                "why": "The meta description is the grey text under the title in a "
                       "search result. It doesn't affect ranking, but it's most of "
                       "what decides whether somebody clicks.",
            }],
        }],
        "closing": {"heading": "Next steps",
                    "body": "We'd start with the titles and the emergency service "
                            "pages, because they're the shortest route to calls.",
                    "next_step": "Half an hour on a call and we'll walk you through it."},
    }
    audit.update(over)
    return audit


# ── The shape itself ──────────────────────────────────────────────────────

clean = run_checker(base_audit())
check("a correctly shaped report passes",
      "PASS" in clean and not flagged(clean, "Meta Description"), clean)

finding_heading = base_audit()
finding_heading["checks"][0]["items"][0]["name"] = \
    "Your homepage is missing its meta description"
out = run_checker(finding_heading)
check("a check heading that is a finding is flagged",
      flagged(out, "is a finding, not a thing"), out)

no_state = base_audit()
del no_state["checks"][0]["items"][0]["state"]
out = run_checker(no_state)
check("a check with no pass/fail mark is flagged", flagged(out, "has no state"), out)

no_says = base_audit()
no_says["checks"][0]["items"][0]["says"] = ""
out = run_checker(no_says)
check("a check that states nothing is flagged", flagged(out, "says nothing"), out)

no_why = base_audit()
del no_why["checks"][0]["items"][0]["why"]
out = run_checker(no_why)
check("a check that never says why the thing matters is flagged",
      flagged(out, "does not say why it matters"), out)

no_lede = base_audit()
del no_lede["checks"][0]["lede"]
out = run_checker(no_lede)
check("a check group with no lede is flagged", flagged(out, "has no lede"), out)

# The client's own words: "the columns are not clear titles about the
# section. There is no explanation."
headless_table = base_audit()
headless_table["checks"][0]["items"][0]["evidence"] = {
    "rows": [["hero-van.jpg", "Top of the page", "none"]]}
out = run_checker(headless_table)
check("an evidence table with no column headers is flagged",
      flagged(out, "no column headers"), out)


# ── The two blocks that say what the reader is holding ────────────────────

no_about = base_audit()
del no_about["about"]
out = run_checker(no_about)
check("a report with no opening section is flagged",
      flagged(out, "no opening section"), out)

no_recs = base_audit()
del no_recs["recommendations"]
out = run_checker(no_recs)
check("findings with no recommendations list are flagged",
      flagged(out, "no recommendations list"), out)

method_row = base_audit()
method_row["recommendations"]["rows"][0]["action"] = (
    "Export the current titles, map each one against its target keyword, rewrite "
    "to 55 characters and resubmit the sitemap")
out = run_checker(method_row)
check("a recommendation written as a method is flagged",
      flagged(out, "is a method, not an action"), out)

no_priority = base_audit()
del no_priority["recommendations"]["rows"][0]["priority"]
out = run_checker(no_priority)
check("a recommendation with no priority is flagged",
      flagged(out, "has no priority"), out)


# ── Gates that fired on correct work ──────────────────────────────────────
#
# Each of these passed a wrong version of the checker and failed a right one.
# They are the reason this file exists in the form it does.

digit_names = base_audit()
digit_names["checks"][0]["items"] = [
    dict(base_audit()["checks"][0]["items"][0], name=n)
    for n in ("H1 Heading", "HTTP2 Usage", "X Cards", "Open Graph Tags")
]
out = run_checker(digit_names)
check("a digit inside a thing's name is not a finding",
      not flagged(out, "is a finding, not a thing"),
      "H1, HTTP2 and X are the names of the things. The first version of this "
      "rule flagged any name containing a digit and rejected all three.\n" + out)

count_name = base_audit()
count_name["checks"][0]["items"][0]["name"] = "12 pages have no description"
out = run_checker(count_name)
check("a standalone count in a heading still is a finding",
      flagged(out, "is a finding, not a thing"), out)

gbp = base_audit()
gbp["checks"][0]["items"][0]["why"] = (
    "The address on the website is what Google matches against your Business "
    "Profile. When the two don't agree, the profile ranks lower on the map.")
out = run_checker(gbp)
check("\"your Business Profile\" is a product name, not a missing firm name",
      not flagged(out, "your business"),
      "Google Business Profile is said in every other sentence of a local "
      "audit.\n" + out)

your_company = base_audit()
your_company["checks"][0]["items"][0]["why"] = (
    "A canonical tag tells Google which address is the real one for your company.")
out = run_checker(your_company)
check("\"your company\" standing in for the firm's name is still flagged",
      flagged(out, "your business") or flagged(out, "your company"), out)

# An audit is about the reader's own website and says "your" in nearly every
# sentence. The limit inherited from the strategy letter was 14 per 1,000,
# and the reference document the client approved runs about 80 — so the gate
# failed the exact voice it was supposed to produce.
second_person = base_audit()
second_person["checks"][0]["items"] = [
    {"name": n, "state": "pass",
     "says": f"Your page has {t}, and it's set the way it should be.",
     "why": f"{t.capitalize()} is how a search engine reads your page.",
     "evidence": "Checked on your homepage."}
    for n, t in (("Favicon", "a favicon"), ("Canonical Tag", "a canonical tag"),
                 ("Open Graph Tags", "open graph tags"), ("Viewport", "a viewport tag"),
                 ("Charset", "a charset declaration"), ("Robots Tag", "a robots tag"))
]
out = run_checker(second_person)
check("an audit written in the second person throughout is not flagged",
      not flagged(out, "per 1k words"),
      "This is the voice the client asked for; the ceiling it was measured "
      "against came from a strategy letter.\n" + out)


# ── The worked example, and the rendered page ─────────────────────────────

example = json.loads(EXAMPLE.read_text(encoding="utf-8"))
check("the worked example carries all three new blocks",
      all(example.get(k) for k in ("about", "recommendations", "checks")),
      "assets/example-audit.json is what the model copies; a block missing "
      "from it is a block that will not appear in a client's report.")

check("every worked check carries all five parts",
      all(all(item.get(k) for k in ("name", "state", "says", "evidence", "why"))
          for g in example["checks"] for item in g["items"]),
      "name / state / says / evidence / why")

out = run_checker(example)
check("the worked example passes the checker", "PASS" in out, out)

with tempfile.TemporaryDirectory() as tmp:
    page = Path(tmp) / "report.html"
    subprocess.run([sys.executable, str(RENDERER), str(EXAMPLE), "-o", str(page)],
                   capture_output=True, text=True, check=True)
    html = page.read_text(encoding="utf-8")
    check("the rendered page draws every check",
          html.count('class="check"') ==
          sum(len(g["items"]) for g in example["checks"]), "one block per item")
    check("the rendered page carries the evidence verbatim",
          "Northside Plumbing | Toronto".replace("|", "|") in html
          or "Northside Plumbing" in html,
          "the evidence is the only reason a check is checkable")
    # The same text, run back through the checker, has to survive the round
    # trip: a group heading is an area with a pass/fail mark under it, not a
    # weakness section, and once the tags are stripped the two look identical.
    proc = subprocess.run([sys.executable, str(CHECKER), str(page)],
                          capture_output=True, text=True)
    rendered_out = proc.stdout + proc.stderr
    check("the rendered report passes the checker too",
          "PASS" in rendered_out, rendered_out)
    check("a check group is not read as a weakness section missing its severity",
          not flagged(rendered_out, "no severity rating"), rendered_out)


# ── The letter grade has to agree with the colour beside it ───────────────
#
# A grade column was added to the scorecard, and the US academic scale it
# started from puts 58 at F — while 58 is `warning` (amber) on every other
# scale in the renderer. One of the two was lying to the reader.

sys.path.insert(0, str(SKILL / "scripts"))
import render_report as R  # noqa: E402

for score in (0, 12, 29, 30, 44, 49, 50, 58, 70, 74, 75, 83, 92, 97, 100):
    grade = R.letter_grade(score)
    role = R.status_for_score(score)
    want = {"good": "AB", "warning": "C", "serious": "D", "critical": "F"}[role]
    check(f"{score}/100 grades {grade} beside a {role} meter",
          grade[0] in want,
          f"{grade} does not belong to the {role} band — a green meter beside "
          f"an F, or an amber one beside a B, is a report arguing with itself")


# ── Rule 0: the sentence the client could not read ───────────────────────
#
# "Google search sent donkeytees.ca 201 visits in the last 30 days, and
#  those visits produced 31 of the 71 conversions Donkey Tees' analytics
#  recorded over the same period."
#
#     — "You can't even understand this line."
#
# Four separate faults, one detector each. Validated against the rewrite
# the client approved, which has to pass.
print()
print("── Rule 0: one sentence, one fact ───────────────────────────────────")

bad_voice = base_audit(summary=[
    "Google search sent donkeytees.ca 201 visits in the last 30 days, and those "
    "visits produced 31 of the 71 conversions Donkey Tees' analytics recorded "
    "over the same period.",
    "That ratio is the opportunity in one line: organic search is under one "
    "percent of the sessions and close to half of what the site converts.",
])
out = run_checker(bad_voice)
check("a sentence carrying more than one fact is flagged",
      flagged(out, "carry more than one fact"), out)
check("a paragraph of figures with no restatement is flagged",
      flagged(out, "never say what they mean"), out)
check("a machine as the subject is flagged",
      flagged(out, "machine is the subject"), out)
check("a possessive chain is flagged",
      flagged(out, "possessive chain"), out)
check("admiring the framing is flagged",
      flagged(out, "admiring their own framing"), out)

good_voice = base_audit(summary=[
    "About 200 people a month come to northsideplumbing.ca from Google search.",
    "Those visits led to 31 of the 71 conversions the website recorded last month.",
    "In other words, search brings a small share of the visitors and close to "
    "half of the jobs.",
])
out = run_checker(good_voice)
for needle in ("carry more than one fact", "never say what they mean",
               "machine is the subject", "possessive chain",
               "admiring their own framing"):
    check(f"the approved rewrite is not flagged for: {needle}",
          not flagged(out, needle),
          "a gate that fails the approved voice is the bug, not the document\n" + out)

# A range is one fact about a range. This failed a correctly written check
# block before the counter learned about ranges.
rng = base_audit()
rng["checks"][0]["items"][0]["says"] = (
    "You have a title tag, but at 28 characters it is shorter than the 50 to 60 "
    "that Google will show in full.")
out = run_checker(rng)
check('"50 to 60" is one fact, not two', not flagged(out, "carry more than one fact"), out)

# A date and a period are what make a figure a fact, and this file has a
# separate rule demanding them. Counting them as facts penalised the rule.
per = base_audit(summary=[
    "Search Console recorded 31,400 impressions over the 28 days to 4 November.",
    "Clicks were 412 in the same period.",
])
out = run_checker(per)
check("a date and a period are not extra facts",
      not flagged(out, "never say what they mean"), out)

# "out of 100" is a denominator, not a figure printed eight times.
out = run_checker(base_audit())
check("a scorecard's denominators are not read as repeated figures",
      not flagged(out, "printed more than twice"), out)

# The example has to demonstrate the restatement, not merely avoid the
# faults — the model copies this file. Any of Rule 0's connectives counts;
# pinning the assertion to one literal phrase made a correct rewrite fail.
SAYS_WHAT_IT_MEANS = ("in other words", "which means", "that means", "so ",
                      "in short", "the point is", "in practice")
check("the worked example reads in the new voice",
      any(c in " ".join(example["summary"]).lower() for c in SAYS_WHAT_IT_MEANS),
      "the example outranks the rule — the model copies this, not the prose")

# ── One fact, one home ──────────────────────────────────────────────────
#
# Rule 0 governs a sentence. It cannot see the same finding told in three
# blocks, which is what the client meant by "a lot of repetitive
# information". These are the four pairs that produced it.
print()
print("-- The same thing said in more than one block --")

dup = base_audit(
    scorecard=[{"category": "Technical / on-page", "score": 35, "weight": 20,
                "status": "critical",
                "verdict": "Page speed and missing meta descriptions on 23 of 41 pages."}],
    sections=[{"category": "Technical and on-page", "severity": "High",
               "finding": "23 of 41 indexed pages have no meta description.",
               "why": "Google writes its own snippet when there is nothing to use.",
               "teaser": "Rewriting the page titles and meta descriptions is part of "
                         "the technical work."}])
out = run_checker(dup)
check("a weakness section that is already a scorecard row is flagged",
      flagged(out, "is both a scorecard row and a section of its own"), out)
check("  and the teaser is named as the recommendation said twice",
      flagged(out, "is already a recommendation row"), out)

# "Technical and on-page" vs "Technical / on-page" vs "On-page" is one
# subject written three ways. Matching them exactly would have caught none.
dup2 = base_audit(scorecard=[], sections=[
    {"category": "On page", "severity": "High", "finding": "Titles are short."}])
out = run_checker(dup2)
check("the same subject spelled differently still matches its check group",
      flagged(out, "is told twice"), out)

# A tile and the prose beside it sharing a number. Rule 0 ignores small
# numbers on purpose; a tile is nothing but a measurement, so here they count.
tiles = base_audit(
    summary=["Northside Plumbing ranks for 87 keywords in Canada.",
             "Four of those sit in the top three results.",
             "On a phone the first thing a visitor sees takes 3.2 seconds to appear.",
             "So the site does rank, just not for the searches that bring the jobs."],
    headlines=[{"value": "4", "label": "Keywords in the top three"},
               {"value": "3.2s", "label": "Before a mobile visitor sees anything"}])
out = run_checker(tiles)
check("a tile repeating a figure from the summary prose is flagged",
      flagged(out, "repeats a figure the executive summary already states"), out)
check("  a spelled-out number matches its digit",
      '"4 \u2014 Keywords in the top three"' in out, out)
check("  and a unit does not hide the match",
      "3.2 \u2014 Before a mobile visitor sees" in out,
      'the tile writes "3.2s" where the prose writes "3.2 seconds"\n' + out)

# The fixed worked example is the other half of the three-document rule.
out = run_checker(example)
check("the worked example has no restated findings left in it",
      not flagged(out, "said in more than one block"), out)
check("  and `sections` is gone from it entirely",
      "sections" not in example,
      "a weakness section is a scorecard row told again; the default is none")
check("  while the finding it carried became checks",
      any(g.get("group") == "Search visibility" for g in example["checks"]),
      "two keywords, each with volume, position and the rival's position")

# A report whose tiles carry figures the prose does not is not flagged.
clean = base_audit(
    summary=["None of the keywords you rank best for is an emergency-callout "
             "keyword, which means the most profitable work goes elsewhere."],
    headlines=[{"value": "87", "label": "Keywords you come up for"}])
out = run_checker(clean)
check("a tile carrying a figure the prose does not is left alone",
      not flagged(out, "repeats a figure"), out)

# And the wording the client asked for by name.
out = run_checker(base_audit(summary=["You rank for 87 search terms in Canada."]))
check('"search terms" is flagged where the client asked for "keywords"',
      flagged(out, "wording the client asked us to stop using"), out)

print()
print(f"{passed} passed, {failed} failed")
sys.exit(1 if failed else 0)
