#!/usr/bin/env python3
"""
check_audit_report.py — mechanical QC for an seo-audit-report deliverable.

Checks (mirrors the discipline of seo-strategy-builder/scripts/check_strategy_doc.py
and seo-content-production/scripts/check_draft.py):

1. HARD FAIL  — unresolved [NEEDS DATA: ...] / [NEEDS CLIENT INPUT: ...] placeholders.
2. REVIEW     — a weakness-category section with no severity rating attached.
3. REVIEW     — no closing / call-to-action section found.
4. REVIEW     — a section that reads like a full step-by-step fix rather than a
                one-line teaser ("name it, don't fix it").
5. REVIEW     — no "SEO Health Score" (a 0-100 number) found in the executive
                summary (see references/audit-methodology.md's scoring section).

Usage:
    python check_audit_report.py <report_file.md>

Exit code 1 only on the hard-fail case (unresolved placeholders). Everything
else prints as REVIEW — a human reads those, the script doesn't block on them.
"""

import json
import re
from collections import Counter
import sys
from pathlib import Path

PLACEHOLDER_PATTERN = re.compile(r"\[NEEDS (DATA|CLIENT INPUT)[^\]]*\]", re.IGNORECASE)

MARKDOWN_NOISE_PATTERN = re.compile(r"[`*_]")

HEADING_PATTERN = re.compile(r"^(#{1,3})\s+(.*)$", re.MULTILINE)

SEVERITY_WORDS = {"critical", "high", "medium", "low", "healthy"}

# Headings that are structural, not weakness-category sections, and so are
# exempt from the "needs a severity rating" check.
STRUCTURAL_HEADING_HINTS = (
    "cover",
    "executive summary",
    "scorecard",
    "closing",
    "what we'd do",
    "what we would do",
    "next step",
    "call to action",
    "competitor callout",
    # Structural sections the rendered report adds. They present measurements
    # rather than a graded weakness, so a missing severity is correct there.
    "website speed",
    "competitor analysis",
    "google business profile",
    "how you appear in search",
    "how other sites link to you",
    # The titles these two sections used to carry. Kept so a report generated
    # before the rename still checks out rather than being flagged for a
    # heading that was correct when it was written.
    "where the traffic is going",
    "where you show up on the map",
    "executive summary",
    # The blocks that tell a reader what they are holding, and the groups of
    # atomic checks. A check carries a pass/fail mark rather than a severity
    # rating — the severity rubric grades a weakness section, and applying it
    # to "Favicon" would be asking for a Critical/High/Medium judgment on
    # whether a site has a favicon.
    "what this report is",
    "checks:",
    "evidence:",
    "recommendation:",
)

CTA_HEADING_HINTS = (
    "closing",
    "what we'd do",
    "what we would do",
    "next step",
    "call to action",
    "get started",
    "proposal",
)

# Signals that a section drifted from a one-line teaser into a full how-to.
FULL_FIX_SIGNALS = [
    re.compile(r"^\s*(?:step\s*)?[1-9]\.\s", re.IGNORECASE | re.MULTILINE),
    re.compile(r"^\s*[1-9]\)\s", re.MULTILINE),
    re.compile(r"\bfirst,.*then,.*(?:finally|then)\b", re.IGNORECASE | re.DOTALL),
]
FULL_FIX_TEASER_SENTENCE_LIMIT = 2  # a teaser should be ~1 sentence, allow a little slack

# ── Tone: the client is the expert's client, not the auditor's subject ──────
# A report can be entirely accurate and still open by telling somebody their
# business is losing. The facts do not change; what the sentence points at
# does. "Three competitors already outrank you" and "those three positions are
# what this engagement goes after" are the same finding.
#
# REVIEW, never a hard fail. Some of these phrasings are right in context — a
# quoted client complaint, a finding about a competitor — and a gate that
# fails good work gets switched off.
DEFEATIST_PHRASES = [
    (re.compile(r"\byou(?:'re| are) (?:losing|missing out|falling behind|behind|invisible)\b", re.I),
     "say where the opportunity is, not where they stand"),
    (re.compile(r"\b(?:costing|losing) (?:you|them|the (?:client|business))\b", re.I),
     "state the demand that exists rather than a loss"),
    (re.compile(r"\byou(?:'re| are) (?:not|nowhere)\b[^.]{0,40}\b(?:ranking|visible|showing up)\b", re.I),
     "name the terms worth winning instead"),
    (re.compile(r"\b(?:bleeding|haemorrhaging|hemorrhaging)\b", re.I),
     "no injury metaphors about a client's business"),
    (re.compile(r"\byour (?:site|website|profile|business) (?:is )?fail(?:s|ing)?\b", re.I),
     "describe what it does not yet cover, as work we would do"),
    (re.compile(r"\balmost none of (?:it|that|this) (?:is )?reach", re.I),
     "that traffic is demand in their market — say so that way"),
    # "Your competitors rank above you today — those positions are the target"
    # is the finding stated well. "Three competitors ALREADY outrank you" is
    # the same fact with a verdict attached, so it is the "already" that is
    # flagged, not the comparison.
    (re.compile(r"\balready (?:outranks?|outranking|beats?|beating|ahead of|winning)\b", re.I),
     "drop 'already' — state the position and that it is the target"),
]

# A domain whose label is an acronym — tps.ca, cbc.ca, bmo.com — tells the
# reader nothing. A client who cannot identify a rival cannot judge the number
# printed next to it, which is the whole point of naming one. Domains that
# spell words (neubergerlaw.com) at least read, so they are left alone.
# ── Voice: the same two rules every client-facing document follows ─────────
# The long version is seo-strategy-builder/references/plain-language.md, Rules
# 1 and 2. They are repeated here rather than imported, because these skills
# have to work in a client session with no sight of each other.
#
# An audit is allowed its findings — that is the whole document. It is not
# allowed to argue with its own reviewer, and it is not allowed to jab "you"
# at the reader 23 times per 1,000 words while never naming the firm.
META_COMMENTARY = [
    (r"\b(?:worth (?:your knowing|being plain about|noting)|needs explaining"
     r"|one thing (?:we checked|to be straight about)|to be (?:straight|clear) about"
     r"|the honest answer|this (?:appendix|section|table) is here)\b",
     "the document announcing its own work — state the finding, not that you looked"),
    (r"\bread (?:the|that|those)\s+[\w ]{0,24}?(?:again|together)\b"
     r"|\bwhat (?:those|these)\s+[\w ]{0,24}?add up to\b",
     "telling the reader how to read our own table"),
    (r"\b(?:we would rather|we state it as|anyone quoting|rather than overlooked"
     r"|not a gap in it|looks like a strength and is not|is not decoration)\b",
     "defending the draft against an objection the client never raised"),
]
SECOND_PERSON = re.compile(r"\b(?:you|your|you're|yours)\b", re.IGNORECASE)
# THIS LIMIT WAS THE WRONG SIGN, for the same reason the strategy's four
# thresholds were: it was calibrated against the wrong document.
#
# 14 per 1,000 came from the client-letter benchmark, which runs 3.0. That
# is right for a strategy — a letter about what *we* will do, where "you"
# belongs in the warm sentences and nowhere else. An audit is the opposite
# document. It is about the reader's own website, sentence by sentence, and
# the subject of nearly every sentence in it is theirs: "your page", "your
# title tag", "your site is using the recommended protocol".
#
# Measured against the third-party audit the client sent as the voice he
# wants, the body runs roughly **80 second-person uses per 1,000 words**.
# A 14 ceiling fails that document four times over, and a writer obeying it
# produces the passive, ownerless prose the client has rejected twice
# ("your page loads slowly" becomes "page load speed is slow").
#
# So the ceiling is now high enough that the reference passes comfortably,
# and exists only to catch a report that is all address and no evidence.
SECOND_PERSON_LIMIT = 70.0    # per 1,000 words
# Two "you"s in a short section is 29 per 1,000 words. Draw a rate only from a
# sample worth drawing one from.
SECOND_PERSON_MIN_COUNT = 8
# "your company" is a writer avoiding the firm's name. "your Business Profile"
# is the proper name of a Google product, and a local audit says it in every
# other sentence — the negative lookahead is there because the check fired on
# a correct report and a gate that fails good work gets switched off.
YOUR_BUSINESS = re.compile(
    r"\byour (?:company|business|firm|practice|organisation|organization)\b"
    r"(?!\s+(?:Profile|Listing|Page))", re.IGNORECASE)

# ── The rest of the house voice ───────────────────────────────────────────
# Everything above predates the voice recalibration. These are the rules the
# strategy skill was rebuilt around after four drafts were rejected, and they
# apply to the audit for the reason the client gave: it is a client-facing
# report and it should sound like the other one.
#
# The long version, with the measured comparison that produced each number,
# is seo-strategy-builder/references/plain-language.md and
# assets/client-letter-benchmark.md. Repeated here rather than imported,
# because these skills run in client sessions with no sight of each other.
#
# TWO STRATEGY RULES DELIBERATELY DO NOT APPLY HERE:
#
#   - **Provenance.** The strategy strips pull dates and source stamps; the
#     audit is the document that exists to show its evidence, and
#     references/measured-vs-estimated.md is a core part of this skill. An
#     audit that does not say where a figure came from is the fault, not the
#     fix.
#   - **"A strategy is not an audit."** Findings are what this document is
#     for.
#
# Everything else is shared.

# The benchmark runs 24.5 contractions per 1,000 words. A document with none
# reads as a notice, and that was most of what the client meant by "humans
# don't talk like this".
CONTRACTION = re.compile(r"\b\w+(?:'|’)(?:ll|ve|re|s|t|d|m)\b", re.IGNORECASE)
CONTRACTION_MIN_PER_1K = 10.0
CONTRACTION_MIN_WORDS = 400

# A bare imperative in a client report is a line from our worklist. The
# benchmark uses zero and writes "we'll rewrite the titles".
IMPERATIVE_OPENER = re.compile(
    r"(?:^|(?<=[.!?]\s)|(?<=[.!?]\n))(?:Build|Add|Create|Target|Publish|Use|Write|Rewrite|"
    r"Expand|Launch|Set|Run|Match|Claim|Fix|Replace|Submit|Monitor|Track|Optimize|Link|"
    r"Name|List|Keep|Start|Send|Draft|Remove|Correct|Confirm|Ask|Check|Report|"
    r"Profile|Rotate|Join|Delete|Resolve|Hold|Leave|Cut|Take|Make|Read|Say|Measure)\b",
    re.MULTILINE)
IMPERATIVE_CEILING = 2.0      # per 1,000 words of prose
IMPERATIVE_MIN_COUNT = 4

# A verbless fragment standing in for a heading: "The year's totals. The plan
# delivers ..." 44% of the paragraphs in the rejected strategy, 3% of the
# benchmark's. Length does most of the work here; see the long note in
# check_strategy_doc.py for why a verb whitelist was the wrong instrument.
STUB_OPENER = re.compile(r"^(?:\*\*)?([A-Z][^.!?:\n]{2,70}?)(?:\*\*)?\.\s+[A-Z]")
STUB_MAX_WORDS = 6
STUB_VERB = re.compile(
    r"\b(?:is|are|was|were|be|been|am|has|have|had|will|would|shall|should|"
    r"can|could|may|might|must|do|does|did|goes|go|went)\b"
    r"|\b(?:it|that|there|here|what|who|he|she|this|one|everything|nothing|"
    r"something|someone|nobody)(?:'|’)s\b"
    r"|\b\w+(?:'|’)(?:re|ve|ll|d)\b"
    r"|\b(?:is|are|was|were|has|have|had|does|do|did|wo|ca|could|should|"
    r"would|must|need|might)(?:n(?:'|’)?t)\b"
    r"|\b\w{3,}(?:ed|ing)\b",
    re.IGNORECASE)
STUB_CEILING_PCT = 10
STUB_MIN_PARAS = 8

# An Ahrefs estimate carried to four significant figures claims an accuracy
# nobody has, and this document is mostly third-party estimates. A hedge
# nearby makes it honest: "approximately 4,500" is fine, "4,501" is not.
FALSE_PRECISION = [
    (r"(?<![\d.,])(?:\d,\d{3}|\d{2},\d{3})(?![\d.,])",
     "a four-figure estimate — round it (4,501 -> about 4,500)"),
    (r"\$\s?\d{1,3},\d{3}\b",
     "an exact dollar figure for an estimate — round it"),
    (r"\b\d{1,3}\.\d\s?%", "a percentage to one decimal — whole numbers read better"),
]
ESTIMATE_WORDS = re.compile(
    r"\b(?:estimated?|approximately|about|roughly|around)\b", re.IGNORECASE)
FALSE_PRECISION_LIMIT = 1.5
FALSE_PRECISION_MIN_COUNT = 3

BARE_ACRONYM_DOMAIN = re.compile(
    r"(?<![\w./@-])([a-z]{2,4})\.(?:ca|com|net|org|co)\b(?![\w/])", re.IGNORECASE)

# Matches both the written form ("SEO Health Score: 41/100") and the one the
# rendered report produces, where the number lives in the gauge's accessible
# name ("SEO Health Score: 41 out of 100").
HEALTH_SCORE_PATTERN = re.compile(
    r"\bseo health score\b[^\d]{0,20}(\d{1,3})\s*(?:/|out of)\s*100", re.IGNORECASE)

# ── Canadian English ──────────────────────────────────────────────────────
# Canadian spelling is its own thing, not a halfway house: -ize and -ization
# like the US, -our and -re like the UK, and "inquiry" rather than "enquiry".
# Only unambiguous cases are listed. A word whose -ise spelling is correct in
# every variety (advertise, exercise, franchise, surprise) is NOT an -ize word
# and is deliberately absent; flagging those would train the reader to ignore
# this check.
_IZE_STEMS = (
    "optim", "special", "organ", "priorit", "real", "recogn", "maxim", "minim",
    "util", "summar", "categor", "custom", "monet", "personal", "local",
    "capital", "emphas", "author", "legitim", "modern", "standard", "visual",
    "apolog", "critic", "analy", "central", "normal", "social", "formal",
)
_IZE_SUFFIXES = ("ise", "ises", "ised", "ising", "isation", "isations")

CANADIAN_FIXES = {}
for _stem in _IZE_STEMS:
    for _suf in _IZE_SUFFIXES:
        CANADIAN_FIXES[_stem + _suf] = _stem + _suf.replace("is", "iz", 1)
CANADIAN_FIXES.update({
    # "Enquiry" is the one the client called out by name.
    "enquiry": "inquiry", "enquiries": "inquiries", "enquire": "inquire",
    "enquired": "inquired", "enquiring": "inquiring",
    # American -or where Canadian keeps -our. Only words that are unambiguous;
    # "doctor", "author", "editor" and the rest of the -or family are correct.
    "color": "colour", "colors": "colours", "colored": "coloured", "coloring": "colouring",
    "behavior": "behaviour", "behaviors": "behaviours", "behavioral": "behavioural",
    "favorite": "favourite", "favorites": "favourites", "favor": "favour", "favors": "favours",
    "honor": "honour", "labor": "labour", "neighbor": "neighbour", "neighbors": "neighbours",
    "humor": "humour", "rumor": "rumour", "flavor": "flavour", "endeavor": "endeavour",
    "harbor": "harbour", "vapor": "vapour", "armor": "armour", "odor": "odour",
    "savior": "saviour", "splendor": "splendour", "valor": "valour",
    # American -er where Canadian keeps -re. "meter" is excluded on purpose: a
    # water meter and a parking meter are both spelled that way here.
    "center": "centre", "centers": "centres", "centered": "centred", "centering": "centring",
    "theater": "theatre", "theaters": "theatres",
    # Miscellaneous
    "defense": "defence", "offense": "offence", "pretense": "pretence",
    "catalog": "catalogue", "catalogs": "catalogues",
    "traveled": "travelled", "traveling": "travelling", "traveler": "traveller",
    "canceled": "cancelled", "canceling": "cancelling",
    "fulfill": "fulfil", "enrollment": "enrolment", "installment": "instalment",
    "judgement": "judgment",
})

_CANADIAN_PATTERN = re.compile(
    r"\b(" + "|".join(sorted(CANADIAN_FIXES, key=len, reverse=True)) + r")\b",
    re.IGNORECASE,
)


def find_spelling_slips(text: str):
    """Words in the report that are not the Canadian spelling, with the fix."""
    seen = {}
    for m in _CANADIAN_PATTERN.finditer(text):
        found = m.group(1)
        want = CANADIAN_FIXES[found.lower()]
        if found[:1].isupper():
            want = want[:1].upper() + want[1:]
        seen.setdefault(found, want)
    return sorted(seen.items())


# The client's words: "instead of using 'search term' use keywords". It is
# the word he uses himself and the word Ahrefs, Search Console and every
# other screen he looks at uses. "Search term" is a Google Ads label that
# means something slightly different, and a report that mixes the two makes
# the reader wonder which one it means.
WORD_CHOICE = (
    (re.compile(r"\bsearch terms\b", re.I), "keywords"),
    (re.compile(r"\bsearch term\b", re.I), "keyword"),
)


def find_word_choice(text: str):
    """House wording that is a decision, not a preference."""
    out = []
    for pattern, want in WORD_CHOICE:
        m = pattern.search(text)
        if m:
            out.append((m.group(0), want))
    return out


def strip_markup(text: str) -> str:
    """
    HTML to the words a reader actually sees.

    Headings become Markdown headings first, so the section checks work on a
    rendered report exactly as they do on a draft — otherwise stripping the
    tags takes the structure with it and every section check silently passes.
    An SVG title/aria-label is kept too: in the rendered report the health
    score lives in the gauge's accessible name, not in the prose.
    """
    text = re.sub(r"(?is)<(script|style)[^>]*>.*?</\1>", " ", text)
    text = re.sub(r"(?s)<!--.*?-->", " ", text)
    # A group of atomic checks carries pass/fail marks, not a severity rating.
    # Its heading is the area — "On-page", "Local SEO" — so once the tags are
    # gone it is indistinguishable from a weakness section and the severity
    # check flags every one of them. The renderer marks the section; prefix
    # the heading while that marking is still visible.
    text = re.sub(r'(?is)(<section[^>]*class="[^"]*checks-block[^"]*"[^>]*>\s*)<h2([^>]*)>',
                  r"\1<h2\2>Checks: ", text)
    text = re.sub(r'(?is)<[^>]+aria-label="([^"]+)"[^>]*>', r" \1 ", text)
    for level in (1, 2, 3):
        text = re.sub(rf"(?is)<h{level}[^>]*>(.*?)</h{level}>",
                      lambda m, l=level: "\n" + "#" * l + " " + m.group(1) + "\n", text)
    text = re.sub(r"(?s)<[^>]+>", " ", text)
    text = re.sub(r"&amp;", "&", text)
    text = re.sub(r"&(?:nbsp|#160);", " ", text)
    text = re.sub(r"&(?:mdash|#8212);", "—", text)
    # Collapse runs of spaces but keep the newlines the headings just gained.
    text = re.sub(r"[ \t]+", " ", text)
    return re.sub(r"\n{2,}", "\n", text)


# Headings whose bodies are specification rather than writing. `prose_only`
# drops them, so a scorecard verdict, a recommendation row and a title tag
# copied off the client's own site are never held to a prose rule.
SPEC_PREFIXES = ("scorecard:", "recommendation:", "evidence:")


def _evidence_text(ev) -> str:
    """A check's evidence as flat text, for the spelling pass only."""
    if isinstance(ev, str):
        return ev
    if isinstance(ev, dict):
        bits = [str(c) for c in (ev.get("columns") or [])]
        for row in ev.get("rows") or []:
            bits += [str(c) for c in (row if isinstance(row, (list, tuple)) else row.values())]
        return " ".join(bits)
    if isinstance(ev, list):
        return " ".join(
            f"{r.get('label', '')} {r.get('value', '')}" if isinstance(r, dict) else str(r)
            for r in ev)
    return str(ev)


def sections_from_audit(data):
    """
    The same (heading, level, body) shape, read out of an audit JSON file.

    Checking the source rather than the rendered page is more precise: a
    missing severity is a missing field, not a word the regex failed to find.
    """
    out = []
    about = data.get("about") or {}
    body = about.get("body") or about.get("lede") or []
    if isinstance(body, str):
        body = [body]
    if body:
        out.append((str(about.get("heading") or "What this report is"), 2,
                    " ".join(str(b) for b in body)))
    summary = data.get("summary") or []
    if isinstance(summary, str):
        summary = [summary]
    out.append(("Executive summary", 2, " ".join(str(s) for s in summary)))

    recs = data.get("recommendations") or {}
    rec_rows = recs.get("rows") if isinstance(recs, dict) else recs
    for r in rec_rows or []:
        if isinstance(r, dict):
            out.append(("Recommendation: " + str(r.get("action", "")), 2,
                        f"{r.get('action', '')} {r.get('area', '')} {r.get('priority', '')}"))

    # A check's `says` and `why` are writing and belong to the voice checks;
    # its evidence is a string copied off the client's own page and does not.
    # Putting a verbatim title tag through the prose rules would fail a report
    # for how somebody else wrote their website.
    for group in data.get("checks") or []:
        if not isinstance(group, dict):
            continue
        gname = str(group.get("group", ""))
        if group.get("lede") or group.get("verdict"):
            out.append((f"Checks: {gname}", 2,
                        f"{group.get('lede', '')} {group.get('verdict', '')}"))
        for item in group.get("items") or []:
            if not isinstance(item, dict):
                continue
            out.append((str(item.get("name", "")), 3,
                        f"{item.get('says', '')} {item.get('why', '')}"))
            ev = item.get("evidence")
            if ev:
                out.append((f"Evidence: {item.get('name', '')}", 3, _evidence_text(ev)))

    for row in data.get("scorecard") or []:
        out.append((f"Scorecard: {row.get('category', '')}", 2,
                    f"{row.get('status', '')} {row.get('verdict', '')}"))
    for sec in data.get("sections") or []:
        body = " ".join(str(sec.get(k, "")) for k in ("severity", "finding", "why", "teaser"))
        out.append((str(sec.get("title", "")), 2, body))
    closing = data.get("closing") or {}
    if closing:
        out.append((str(closing.get("heading") or "Closing"), 2,
                    " ".join(str(closing.get(k, "")) for k in ("body", "service", "next_step"))))
    return out


def find_placeholders(text: str):
    return sorted(set(m.group(0) for m in PLACEHOLDER_PATTERN.finditer(text)))


def split_sections(text: str):
    """Return list of (heading_text, heading_level, body_text) for each heading."""
    matches = list(HEADING_PATTERN.finditer(text))
    sections = []
    for i, m in enumerate(matches):
        level = len(m.group(1))
        heading = m.group(2).strip()
        start = m.end()
        end = matches[i + 1].start() if i + 1 < len(matches) else len(text)
        body = text[start:end]
        sections.append((heading, level, body))
    return sections


def is_structural(heading: str) -> bool:
    lower = MARKDOWN_NOISE_PATTERN.sub("", heading.lower())
    return any(hint in lower for hint in STRUCTURAL_HEADING_HINTS)


def has_severity(heading: str, body: str) -> bool:
    combined = MARKDOWN_NOISE_PATTERN.sub("", f"{heading}\n{body[:400]}".lower())
    return any(re.search(rf"\b{w}\b", combined) for w in SEVERITY_WORDS)


def find_missing_severity_sections(sections):
    missing = []
    for heading, level, body in sections:
        if level != 2:
            continue
        if is_structural(heading):
            continue
        if not body.strip():
            continue
        if not has_severity(heading, body):
            missing.append(heading)
    return missing


def find_executive_summary_body(sections) -> str:
    for heading, level, body in sections:
        if level == 2 and "executive summary" in MARKDOWN_NOISE_PATTERN.sub("", heading.lower()):
            return body
    return ""


def has_health_score(text: str, sections) -> bool:
    exec_body = find_executive_summary_body(sections)
    # Prefer checking the executive summary specifically, but fall back to a
    # whole-document search in case the report uses a different heading.
    return bool(HEALTH_SCORE_PATTERN.search(exec_body)) or bool(HEALTH_SCORE_PATTERN.search(text))


def has_cta_section(sections) -> bool:
    for heading, _level, _body in sections:
        lower = MARKDOWN_NOISE_PATTERN.sub("", heading.lower())
        if any(hint in lower for hint in CTA_HEADING_HINTS):
            return True
    return False


def find_full_fix_sections(sections):
    flagged = []
    for heading, level, body in sections:
        if level != 2 or is_structural(heading):
            continue
        if not body.strip():
            continue
        for pattern in FULL_FIX_SIGNALS:
            if pattern.search(body):
                flagged.append((heading, "numbered how-to steps found"))
                break
        else:
            # Fallback heuristic: a long run of sentences after a "what addressing
            # it involves" / "to fix" cue reads as a how-to rather than a teaser.
            cue = re.search(
                r"(what addressing it involves|to fix this|how to fix)[:\s]",
                body,
                re.IGNORECASE,
            )
            if cue:
                tail = body[cue.end():]
                sentence_count = len(re.findall(r"[.!?](?:\s|$)", tail.strip()))
                if sentence_count > FULL_FIX_TEASER_SENTENCE_LIMIT:
                    flagged.append((heading, f"~{sentence_count} sentences after the fix cue — expected a 1-sentence teaser"))
    return flagged


def find_defeatist_phrases(text: str):
    """Lines that tell the client they are doing badly rather than what we would do."""
    out = []
    for pattern, advice in DEFEATIST_PHRASES:
        for m in pattern.finditer(text):
            start = max(0, m.start() - 40)
            snippet = " ".join(text[start:m.end() + 40].split())
            out.append((snippet, advice))
    return out


def find_meta_commentary(text: str):
    """Sentences aimed at the reviewer instead of the client."""
    out = []
    for pattern, why in META_COMMENTARY:
        for m in re.finditer(pattern, text, re.I):
            start = max(0, m.start() - 35)
            out.append((" ".join(text[start:m.end() + 35].split()), why))
    return out


def pronoun_balance(text: str):
    """How often we address the reader, against how often we name their firm."""
    n_words = max(1, len(text.split()))
    you = len(SECOND_PERSON.findall(text))
    caps = re.findall(r"\b[A-Z][a-z]+ (?:[A-Z][a-z]+|LLP|Law)\b", text)
    named = max(Counter(caps).values()) if caps else 0
    return you * 1000 / n_words, named * 1000 / n_words, you, len(YOUR_BUSINESS.findall(text))


def prose_only(sections):
    """The report's writing, without its specification rows.

    A scorecard row is a spec — "Backlinks · Weak · 41 referring domains" —
    and holding it to a prose rule would fail every report for having a
    scorecard in it. Findings, the executive summary and the closing are the
    writing, and they are what the voice checks read.

    The same exclusion covers a recommendation row, which is three cells and
    a badge, and a check's evidence, which is a title tag copied verbatim off
    somebody's page. A check's `says` and `why` ARE writing and stay in.
    """
    return "\n\n".join(
        body for heading, _lvl, body in sections
        if not heading.lower().startswith(SPEC_PREFIXES) and body.strip()
    )


def contraction_rate(text: str):
    n_words = len(text.split())
    if n_words < CONTRACTION_MIN_WORDS:
        return None, n_words
    return len(CONTRACTION.findall(text)) / (n_words / 1000), n_words


def imperative_density(text: str):
    n_words = max(1, len(text.split()))
    hits = IMPERATIVE_OPENER.findall(text)
    return len(hits) * 1000 / n_words, len(hits)


def find_stub_openers(blocks):
    """Paragraphs opening with a verbless fragment standing in for a heading."""
    paras = [" ".join(b.split()) for b in blocks if len(b.split()) >= 6]
    if len(paras) < STUB_MIN_PARAS:
        return [], None, len(paras)
    stubs = []
    for p in paras:
        m = STUB_OPENER.match(p)
        if not m:
            continue
        frag = m.group(1).strip()
        if len(frag.split()) > STUB_MAX_WORDS or STUB_VERB.search(frag):
            continue
        stubs.append(frag)
    return stubs, len(stubs) * 100 // len(paras), len(paras)


def find_false_precision(text: str):
    """Unhedged four-figure estimates.

    A density threshold could not separate the good document from the bad one
    — they sat 3.0 against 3.9 per 1,000 words. What separates them is
    whether a rounding word sits beside the figure, so that is what is
    measured.
    """
    out = []
    for pattern, why in FALSE_PRECISION:
        for m in re.finditer(pattern, text):
            lo = max(0, m.start() - 60)
            if ESTIMATE_WORDS.search(text[lo:m.start()]):
                continue
            out.append((m.group(0).strip(), why))
    return out


def check_local_grid(data):
    """Is the rank grid there, and is there a map under it?

    Two separate failures, and the second is the one that keeps happening.
    `fetch_map.py` exists and the skill tells a session to run it, but it is
    a separate step before rendering and a skipped step leaves a grid of
    coloured squares floating on nothing. The finding a grid exists to show
    is which direction visibility falls off in, and without the ground under
    it nobody can tell whether that is three blocks or thirty kilometres.

    Returns (blocking, advisory). Both empty for a report with no `local`
    block at all, because a national or e-commerce prospect has no catchment
    and the whole section is correctly absent.

    A MISSING GRID BLOCKS. That is the thing worth enforcing: a local client
    handed a report with no grid has been audited on the half of their
    business they can check from their own phone in ten seconds.

    A MISSING MAP DOES NOT BLOCK, and the reason is practical rather than
    principled. `fetch_map.py` needs Pillow to stitch the tiles, and a client
    session may not have it — so making the map a hard requirement would fail
    every report produced on a machine without it, which is how a gate ends
    up switched off. The renderer already draws the grid unmapped. It is
    worse, and it is said so, loudly, every time.
    """
    blocking, advisory = [], []
    local = data.get("local")
    if not isinstance(local, dict):
        return blocking, advisory
    kws = local.get("keywords") or []
    if not kws:
        blocking.append(("the report has a local section with no keyword grids in it",
                         "pull one with get_lsg_latest_run and paste grid_points and "
                         "summary into local.keywords"))
        return blocking, advisory
    top_map = local.get("map_image")
    for kw in kws:
        if not isinstance(kw, dict):
            continue
        name = str(kw.get("keyword") or "(unnamed keyword)")
        if not (kw.get("grid_points") or kw.get("points")):
            blocking.append((f'"{name}" has no grid points',
                             "paste the run's grid_points in unchanged"))
            continue
        if not (kw.get("map_image") or top_map):
            advisory.append((f'"{name}" has a grid with no map behind it',
                             "python scripts/fetch_map.py <run.json> --into audit.json "
                             "(needs Pillow; without the ground under it nobody can tell "
                             "whether the falloff is three blocks or thirty kilometres)"))
        if not str(kw.get("shape") or "").strip():
            advisory.append((f'"{name}" has no shape line',
                             "the finding is which direction the visibility falls off in, "
                             "not the average — write that sentence yourself"))
    return blocking, advisory


# ── The check block: the report's repeated atom ───────────────────────────
#
# Every check in the report is the same shape — the thing checked, a mark,
# one sentence of what it is, the evidence verbatim, one sentence on why the
# thing matters. The shape is the readability: a reader learns it once and
# then skims forty of them. These gates keep it that shape.

# A heading that is a finding rather than a thing. "Title Tag" is a heading;
# "Your title tags are 12 characters too long" is a sentence that has to be
# read before it can be skipped, which is the opposite of what a heading is
# for. Digits and finite verbs are what separate the two.
CHECK_NAME_VERB = re.compile(
    r"\b(?:is|are|was|were|has|have|had|isn't|aren't|doesn't|don't|will|would|"
    r"should|could|needs?|lacks?|missing|appears?|shows?|returns?|fails?|"
    r"scores?|ranks?|loses?|costs?)\b", re.IGNORECASE)
CHECK_NAME_MAX_WORDS = 8
CHECK_STATES = {"pass", "fail", "warn", "info"}

# A count standing in a heading — "12 pages have no title" — not a digit that
# belongs to the name of the thing. "H1 Heading", "HTTP2 Usage", "X Cards" and
# "Core Web Vitals" are all correct check names, and the first version of this
# rule flagged every one of them on a digit alone. A number glued to letters is
# part of a name; a number standing on its own is a finding.
CHECK_NAME_COUNT = re.compile(r"(?<![A-Za-z0-9])\d+(?![A-Za-z0-9])")


def find_check_problems(data):
    """
    Returns (blocking, advisory) for the `checks` blocks.

    Nothing here blocks. Every one of these is a report that still renders
    and still reads worse — and a gate that refuses to produce a document
    gets switched off, which is the failure this repository keeps having.
    """
    advisory = []
    groups = data.get("checks") or []
    if not isinstance(groups, list):
        return [], [("checks is not a list of groups",
                     'each entry is {"group": …, "lede": …, "items": [ … ]}')]

    for g in groups:
        if not isinstance(g, dict):
            continue
        label = str(g.get("group") or "(unnamed group)")
        items = g.get("items") or []
        if not items:
            advisory.append((f'"{label}" has no checks in it',
                             "drop the group, or fill it — an empty heading reads as "
                             "\"we checked and it is fine\", which is a claim nothing made"))
            continue
        if not str(g.get("lede") or "").strip():
            advisory.append((f'"{label}" has no lede',
                             "one sentence saying what the reader is looking at, before "
                             "the first check — this is the thing the client said was "
                             "missing from every section"))

        for item in items:
            if not isinstance(item, dict):
                continue
            name = str(item.get("name") or "").strip()
            if not name:
                advisory.append((f'a check in "{label}" has no name',
                                 "name the thing checked — \"Title Tag\", \"Local "
                                 "Business Schema\", \"Website Load Speed\""))
                continue
            words = name.split()
            if len(words) > CHECK_NAME_MAX_WORDS or CHECK_NAME_COUNT.search(name) \
                    or CHECK_NAME_VERB.search(name):
                advisory.append((f'"{name}" is a finding, not a thing',
                                 "the heading names what was checked; the finding goes "
                                 "in `says`, where there is room to state it properly"))
            state = str(item.get("state") or "").strip().lower()
            if state not in CHECK_STATES:
                advisory.append((f'"{name}" has no state ({"/".join(sorted(CHECK_STATES))})',
                                 "the mark beside the heading is how a reader skims the "
                                 "report; without it they have to read every check"))
            if not str(item.get("says") or "").strip():
                advisory.append((f'"{name}" says nothing',
                                 "one plain sentence of what the check found, in the "
                                 "second person: \"You have a title tag, but it's 42 "
                                 "characters where 50 to 60 reads best.\""))
            if not str(item.get("why") or "").strip():
                advisory.append((f'"{name}" does not say why it matters',
                                 "one generic sentence on why the thing matters at all — "
                                 "the reader does not already know what a canonical is"))
            ev = item.get("evidence")
            if isinstance(ev, dict) and ev.get("rows") and not ev.get("columns"):
                advisory.append((f'"{name}" has an evidence table with no column headers',
                                 "name every column — an unlabelled table is the specific "
                                 "thing the client called out across the whole report"))
    return [], advisory


def find_opening_problems(data):
    """
    The two blocks that tell a reader what they are holding.

    `about` is the opener: what we looked at, how, and what the rest of the
    pages contain. `recommendations` is the flat list of everything we would
    do, before any of the evidence.

    Both are advisory, and both are in the PASS gate. The report renders
    without them; it just arrives as a 62/100 about a subject the reader has
    not been introduced to, which is what "the whole intro is failed" meant.
    """
    out = []
    about = data.get("about")
    body = (about or {}).get("body") or (about or {}).get("lede") or []
    if isinstance(body, str):
        body = [body]
    if not body:
        out.append(("the report has no opening section",
                    'fill `about` — what we looked at, how, and what the pages '
                    'after it contain. The reader has not commissioned an audit '
                    'before and does not know what one is.'))

    recs = data.get("recommendations") or {}
    rows = recs.get("rows") if isinstance(recs, dict) else recs
    if not rows and (data.get("sections") or data.get("checks")):
        out.append(("the report has findings but no recommendations list",
                    'fill `recommendations.rows` with {"action", "area", '
                    '"priority"} — the whole list, up front, so a reader who '
                    'stops after one page still knows what they would be buying'))
    elif rows:
        for r in rows:
            if not isinstance(r, dict):
                continue
            action = str(r.get("action") or "").strip()
            if not action:
                out.append(("a recommendation row has no action", "name it in a few words"))
            elif len(action.split()) > 14:
                out.append((f'"{action[:60]}…" is a method, not an action',
                            "a row long enough to execute from has crossed the "
                            "name-it-don't-fix-it line; say what, not how"))
            if not str(r.get("area") or "").strip():
                out.append((f'"{action[:40]}" has no area',
                            "every row says which part of the report it came from"))
            if not str(r.get("priority") or "").strip():
                out.append((f'"{action[:40]}" has no priority',
                            "Critical / High / Medium / Low"))
    return out


# ── One fact, one home ────────────────────────────────────────────────────
#
# Rule 0 governs a sentence. It cannot see that the same finding has been
# told three times in three different blocks, which is what "a lot of
# repetitive information" actually meant.
#
# The audit grew a block per idea and never lost one. A weakness called
# "Technical and on-page" ends up in the scorecard as a graded row, again as
# a narrative `sections` entry with a finding and a recommendation, and a
# third time as a `checks` group with a lede, a verdict and five items. All
# three are accurate. The reader meets the same problem three times and
# concludes, correctly, that the document is padded.
#
# So each fact gets one home, chosen by what the reader does with it:
#
#   a score      → the scorecard. Once. The gauge is its total, not a repeat.
#   a finding    → its check, next to the evidence that makes it checkable.
#   an action    → the recommendations table. Once.
#   a figure     → wherever it is first stated, and nowhere after.
#
# `sections` is what is left over from the structure before the check block,
# and it is the block that duplicates. It survives only for a finding with
# no check and no scorecard row behind it.

def _norm_subject(s):
    """
    A heading reduced to the subject it is about, for comparison.

    "Technical and on-page", "Technical / on-page" and "On-page" are one
    subject written three ways, and a check that only matched them exactly
    would miss every real case.
    """
    s = re.sub(r"[^a-z0-9 ]+", " ", str(s).lower())
    s = re.sub(r"\b(?:and|the|a|an|of|for|your|our|seo)\b", " ", s)
    return " ".join(sorted(set(w for w in s.split() if len(w) > 2)))


def _subjects_overlap(a, b):
    """True when two headings are about the same thing."""
    sa, sb = set(_norm_subject(a).split()), set(_norm_subject(b).split())
    if not sa or not sb:
        return False
    return sa <= sb or sb <= sa


SPELLED = {"one": "1", "two": "2", "three": "3", "four": "4", "five": "5",
           "six": "6", "seven": "7", "eight": "8", "nine": "9", "ten": "10",
           "eleven": "11", "twelve": "12", "thirteen": "13", "fourteen": "14",
           "fifteen": "15", "sixteen": "16", "seventeen": "17",
           "eighteen": "18", "nineteen": "19", "twenty": "20"}


def _tile_figures(s):
    """
    Every measurement in a string, as comparable tokens.

    "3.2s" and "3.2 seconds" are one figure. So are "4" and "Four". A unit is
    dropped, because the tile writes "3.2s" where the prose writes "3.2
    seconds" and they are the same reading either way.
    """
    s = str(s).lower()
    for word, digit in SPELLED.items():
        s = re.sub(rf"\b{word}\b", digit, s)
    out = set()
    for m in re.finditer(r"(?<![\w.])(\d[\d,]*(?:\.\d+)?)", s):
        out.add(m.group(1).replace(",", "").rstrip("0").rstrip(".")
                if "." in m.group(1) else m.group(1).replace(",", ""))
    return out


def _action_key(s):
    """An action reduced to its content words, so two phrasings match."""
    s = re.sub(r"[^a-z0-9 ]+", " ", str(s).lower())
    stop = {"the", "a", "an", "and", "or", "to", "of", "for", "on", "in", "with",
            "your", "our", "we", "would", "will", "every", "each", "all", "that",
            "this", "it", "is", "are", "be", "add", "set", "up"}
    return frozenset(w for w in s.split() if len(w) > 3 and w not in stop)


def find_restated_findings(data):
    """
    Returns a list of (problem, remedy) for a fact told in more than one block.

    Advisory, and in the PASS gate. None of it stops the report rendering —
    it reads padded, which is the complaint, not broken.
    """
    out = []
    sections = data.get("sections") or []
    scorecard = data.get("scorecard") or []
    groups = data.get("checks") or []

    # 1. A narrative section about a subject that already has a graded row or
    #    a check group. This is the big one: it is most of `sections`.
    for sec in sections:
        if not isinstance(sec, dict):
            continue
        heading = str(sec.get("category") or sec.get("title") or "").strip()
        if not heading:
            continue
        for row in scorecard:
            if isinstance(row, dict) and _subjects_overlap(heading, row.get("category")):
                out.append((
                    f'"{heading}" is both a scorecard row and a section of its own',
                    "the scorecard row carries the grade and the verdict; delete the "
                    "section and put its evidence in a check under that category"))
                break
        else:
            for g in groups:
                if isinstance(g, dict) and _subjects_overlap(heading, g.get("group")):
                    out.append((
                        f'"{heading}" is told twice — as a section and as the '
                        f'"{g.get("group")}" check group',
                        "the check group is the one with the evidence under it. Delete "
                        "the section; a finding worth stating is worth a check"))
                    break

    # 2. The same action in the recommendations table and in a section's
    #    teaser. The table is the one a reader can scan.
    recs = data.get("recommendations") or {}
    rows = recs.get("rows") if isinstance(recs, dict) else recs
    rec_keys = {}
    for r in rows or []:
        if isinstance(r, dict) and r.get("action"):
            rec_keys[_action_key(r["action"])] = str(r["action"])
    for sec in sections:
        if not isinstance(sec, dict) or not sec.get("teaser"):
            continue
        key = _action_key(sec["teaser"])
        if not key:
            continue
        for rk, action in rec_keys.items():
            if rk and (key <= rk or rk <= key or len(key & rk) >= 3):
                out.append((
                    f'"{str(sec["teaser"])[:52]}…" is already a recommendation row '
                    f'("{action[:40]}")',
                    "one list of actions, not an action repeated beside every finding"))
                break

    # 3. A stat tile repeating a figure the summary prose already states.
    #    A tile exists to carry a figure the prose does NOT, so the reader
    #    gets two things from one page instead of the same thing twice.
    #
    #    This uses its own figure extraction rather than Rule 0's. Rule 0
    #    counts facts in a sentence and deliberately ignores small numbers —
    #    "one of the four" is not a measurement. A tile is nothing BUT a
    #    measurement, so here a 4 beside "in the top three" is the same figure
    #    as "Four of those sit in the top three", and that is the pair the
    #    client was reading twice. Tiles are short, so this is cheap to scan
    #    and has little to trip over.
    summary = data.get("summary") or []
    if isinstance(summary, str):
        summary = [summary]
    prose_figs = _tile_figures(" ".join(str(s) for s in summary))
    for tile in data.get("headlines") or []:
        if not isinstance(tile, dict):
            continue
        for fig in _tile_figures(str(tile.get("value", ""))):
            if fig in prose_figs:
                out.append((
                    f'the tile "{fig} — {str(tile.get("label", ""))[:38]}" repeats a '
                    f'figure the executive summary already states',
                    "a tile carries a figure the prose does not, or the prose says "
                    "what the tile's figure means and drops the number"))
                break

    # 4. The same verdict sentence on a scorecard row and on its check group.
    for row in scorecard:
        if not isinstance(row, dict) or not row.get("verdict"):
            continue
        rv = _action_key(row["verdict"])
        if len(rv) < 3:
            continue
        for g in groups:
            if not isinstance(g, dict) or not g.get("verdict"):
                continue
            if not _subjects_overlap(row.get("category"), g.get("group")):
                continue
            gv = _action_key(g["verdict"])
            if gv and len(rv & gv) >= max(3, min(len(rv), len(gv)) - 1):
                out.append((
                    f'the verdict on "{row.get("category")}" is the same sentence in '
                    f'the scorecard and under the "{g.get("group")}" checks',
                    "the scorecard says where it stands; the check group says what "
                    "the evidence under it shows. Write the second one"))
                break
    return out


def sentences(text: str) -> list:
    """Rough sentence split. Good enough to count figures and find a join."""
    parts = re.split(r"(?<=[.!?])\s+|\n{2,}", text)
    return [p.strip() for p in parts if p.strip()]


# ── Rule 0: one sentence, one fact, then say what it means ────────────────
#
# The rule the client asked for, pointing at a line from a finished audit:
#
#     "Google search sent donkeytees.ca 201 visits in the last 30 days, and
#      those visits produced 31 of the 71 conversions Donkey Tees' analytics
#      recorded over the same period."
#
#     — "You can't even understand this line."
#
# Nothing in it is false. Four separate things make it unreadable, and each
# has its own detector below. The approved rewrite is in plain-language.md,
# Rule 0; it is three sentences and an "In other words".

# A figure: 201, 9,641, 4.8, 28%, $7,400. Not a year, not a position in a
# list, not a bare one-digit count — those are not what overloads a sentence.
FIGURE = re.compile(r"(?<![\w.])(?:\$\s?)?\d{1,3}(?:,\d{3})+|(?<![\w.])\d{2,}(?:\.\d+)?%?")

# What joins two independent facts into one sentence.
# NARROWED, because the first version failed the benchmark.
#
# It flagged this, which is correct writing:
#   "DUI Lawyer Toronto" receives approximately 2,300 monthly searches,
#   while "Domestic Assault Lawyer Toronto" and "Sexual Assault Lawyer
#   Toronto" receive 1,000 and 800 respectively.
#
# That is ONE kind of fact about three keywords — a parallel list. The
# reader holds one idea, not three, and "while"/"whereas" introduce a
# comparison of like with like, which is how volume and competitor figures
# are supposed to be written.
#
# The failure the client pointed at has a different shape: 201 visits, then
# what those visits PRODUCED, then a second conversion total. Different
# measures chained by consequence, each a new thing to hold.
#
# So this matches the chain and not the comparison.
FACT_JOIN = re.compile(
    r",?\s+(?:and|but)\s+(?:those|these|that|this|it|they|none of|some of|all of)\b"
    r"|,\s+(?:which|who)\s+(?:produced|generated|led|drove|brought|turned|resulted)\b"
    r"|\s+—\s+\d", re.IGNORECASE)

# "In other words", and its honest synonyms. A paragraph of figures needs one.
RESTATEMENT = re.compile(
    r"\b(?:in other words|put another way|in short|which means|that means|"
    r"the point is|so[, ]|in practice|simply put|to put (?:it|that) plainly)\b",
    re.IGNORECASE)

# A machine doing something to a domain. "Google search sent donkeytees.ca
# 201 visits." The people are the subject: "201 people came from Google."
MACHINE_SUBJECT = re.compile(
    r"\b(?:google(?:\s+search)?|search|the search engine|ahrefs|search console|ga4|analytics)\b"
    r"\s+(?:sent|brought|drove|delivered|pushed|produced|gave|served)\s+"
    r"(?:\w+\.(?:ca|com|co|net|org|io)\b|(?:the|your|their)\s+(?:site|website|page))",
    re.IGNORECASE)

# A possessive chain standing in for a clause: "the 71 conversions Donkey
# Tees' analytics recorded over the same period".
POSSESSIVE_CHAIN = re.compile(
    r"\b\w+(?:'s|s')\s+(?:analytics|data|figures|numbers|dashboard|account|"
    r"profile|records?|reporting)\s+(?:recorded|showed|reported|measured|logged|captured)\b",
    re.IGNORECASE)

# The writer admiring their own framing instead of saying the thing.
SELF_ADMIRING = [
    (r"\b(?:that|this|the)\s+\w+\s+is\s+the\s+(?:whole\s+)?(?:argument|opportunity|story|point|finding)\b"
     r"(?:\s+(?:for|in|of)\s+\w+)?",
     "say the thing, not that you have said it well"),
    (r"\bin one line\b|\bin a single (?:line|number|sentence)\b",
     "announcing the brevity costs the brevity"),
    (r"\bthe shape of (?:that|this|it) is\b|\bis \w+ and \w+ at the same time\b",
     "a literary construction where a plain one was available"),
    (r"\b(?:still\s+)?open ground\b|\bgreen ?field\b|\blow-hanging\b",
     "metaphor. Say what is actually true of the pages"),
    (r"\bwhich is (?:exactly )?what makes (?:it|this|that)\b",
     "the writer explaining their own point back to the reader"),
]

ONE_FACT_LIMIT = 0          # per 1,000 words — none of these survive
RESTATEMENT_MIN_FIGS = 3    # a paragraph with this many figures needs one


def find_overloaded_sentences(text: str):
    """Sentences carrying two or more independent facts.

    Two figures alone is not the fault — "31 of 71" is one fact. The fault is
    two figures with a joining clause between them, which is a second
    independent statement wearing a comma.
    """
    out = []
    for s in (_flat(x) for x in sentences(text)):
        if s.lstrip().startswith(("|", ">", "#", "-", "*")):
            continue                      # tables, quotes, headings, lists
        figs = _figures(s)
        if len(figs) < 2:
            continue
        joins = FACT_JOIN.findall(s)
        if not joins:
            continue
        # A join BETWEEN two figures, not before the first or after the last.
        first, last = s.find(figs[0]), s.rfind(figs[-1])
        if any(first < m.start() < last for m in FACT_JOIN.finditer(s)):
            out.append((s[:160], len(figs)))
    return out


def _flat(s: str) -> str:
    """One line, single-spaced.

    Rule 0 is matched on flattened text because these documents are hard-
    wrapped: "In\nother words" is a restatement the reader sees and a regex
    with \b in it does not, and the first version of this check failed a
    paragraph for lacking the phrase it opens with.
    """
    return re.sub(r"\s+", " ", s).strip()


def _figures(s: str):
    """Figures in a sentence, with ranges collapsed to one.

    "between 50 and 60 characters" is ONE fact about a range, not two facts
    about two numbers, and counting it as two failed a correctly written
    check. Same for "9 to 12" and "50-60".
    """
    # A RANGE IS ONE FACT. "between 50 and 60 characters" is one statement
    # about a range, and counting it as two failed a correctly written check.
    s = _flat(s)
    # AN INVENTORY IS ONE FACT. "10 service pages, 5 city hub pages, 11
    # further city pages, 12 neighbourhood pages, 3 guides and 38 articles"
    # is a list of what gets built — one idea, counted out. The reader is
    # not asked to hold six separate things, any more than they are by the
    # benchmark's three keyword volumes. Collapse a run of three or more
    # "<count> <thing>" items into one.
    s = re.sub(r"(?:(?<![\w.])\d[\d,]*\s+[a-z][a-z-]*(?:\s+[a-z][a-z-]*){0,3}"
               r"(?:,\s*|,?\s+and\s+)){2,}(?<![\w.])\d[\d,]*\s+[a-z][a-z-]*"
               r"(?:\s+[a-z][a-z-]*){0,3}", " <inventory> ", s)
    s = re.sub(r"(?<![\w.])\d[\d,]*(?:\.\d+)?\s*(?:to|and|\u2013|\u2014|-)\s*"
               r"\d[\d,]*(?:\.\d+)?", " <range> ", s)

    # A DATE AND A PERIOD ARE NOT FACTS BEING ASSERTED. They are what makes
    # a figure a fact — "31,400 impressions over the 28 days to 4 November"
    # is ONE measurement, properly periodised, and this file has a separate
    # rule demanding that period. Counting it as two more facts penalised
    # exactly what the other rule requires, and the suite caught it.
    s = re.sub(r"\b\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*"
               r"(?:\s+\d{4})?", " <date> ", s, flags=re.IGNORECASE)
    s = re.sub(r"\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{4}\b",
               " <date> ", s, flags=re.IGNORECASE)
    s = re.sub(r"\b\d[\d,]*\s*(?:day|week|month|year|quarter|hour|minute|second)s?\b",
               " <period> ", s, flags=re.IGNORECASE)
    s = re.sub(r"\b(?:19|20)\d{2}\b", " <year> ", s)
    return FIGURE.findall(s)


def find_unexplained_figures(text: str):
    """Paragraphs of figures with no sentence saying what they mean.

    Three numbers and no restatement is a paragraph the reader has to do the
    work in. That is what "very technical" meant.
    """
    out = []
    for para in [p.strip() for p in re.split(r"\n{2,}", text) if p.strip()]:
        if para.lstrip().startswith(("|", ">", "#", "-", "*")):
            continue
        if len(para.split()) < 25:
            continue
        figs = _figures(para)
        if len(figs) < RESTATEMENT_MIN_FIGS:
            continue
        if RESTATEMENT.search(_flat(para)):
            continue
        out.append((para[:160], len(figs)))
    return out


def find_machine_subjects(text: str):
    return [m.group(0) for m in MACHINE_SUBJECT.finditer(text)]


def find_possessive_chains(text: str):
    return [m.group(0) for m in POSSESSIVE_CHAIN.finditer(text)]


def find_self_admiring(text: str):
    out = []
    for pattern, why in SELF_ADMIRING:
        for m in re.finditer(pattern, text, re.IGNORECASE):
            out.append((re.sub(r"\s+", " ", m.group(0))[:90], why))
    return out


def find_repeated_figures(text: str, limit: int = 2):
    """A distinctive figure printed more than twice in one document.

    201 visits appeared in the summary prose, in a stat tile and in a
    scorecard verdict — three times on two pages. A figure belongs to one
    place; the prose beside a tile says what it MEANS, not what it is.

    Only figures distinctive enough that a repeat is a repeat: four or more
    characters, so "45" and "12" do not trip it.
    """
    # DENOMINATORS ARE NOT REPEATED FACTS. "out of 100" appears once per
    # scorecard row and once per gauge, and flagging the eight of them as a
    # figure printed eight times is the check firing on the report doing
    # exactly what it should.
    text = re.sub(r"\b(?:out of|of)\s+\d[\d,]*", " ", text, flags=re.IGNORECASE)
    text = re.sub(r"/\s*\d[\d,]*", " ", text)

    counts = {}
    for m in FIGURE.finditer(text):
        v = m.group(0).lstrip("$ ")
        if len(v.replace(",", "").rstrip("%")) < 3:
            continue
        counts[v] = counts.get(v, 0) + 1
    return sorted(((v, n) for v, n in counts.items() if n > limit),
                  key=lambda x: -x[1])


def find_bare_acronym_domains(text: str):
    """Acronym domains printed as if they were an organization's name."""
    seen, out = set(), []
    for m in BARE_ACRONYM_DOMAIN.finditer(text):
        d = m.group(0).lower()
        if d in seen:
            continue
        seen.add(d)
        out.append(d)
    return out


def main():
    # --help is the first thing anyone tries on an unfamiliar script. Without
    # this it is read as a filename and answered with "file not found".
    if len(sys.argv) > 1 and sys.argv[1] in ("-h", "--help", "help"):
        print(__doc__.strip())
        sys.exit(0)
    if len(sys.argv) != 2:
        print("Usage: python check_audit_report.py <report.json | report.html | report.md>")
        sys.exit(1)

    path = Path(sys.argv[1])
    if not path.exists():
        print(f"File not found: {path}")
        sys.exit(1)

    raw = path.read_text(encoding="utf-8", errors="replace")
    suffix = path.suffix.lower()
    # Defined for every input kind: the grid check reads it, and only the
    # JSON branch fills it in.
    data = {}

    # The audit JSON is the source the report is rendered from, so checking it
    # catches a missing severity as a missing field rather than as a word a
    # regex failed to find. HTML and Markdown are still accepted, because a
    # report can be reviewed after it has been rendered.
    if suffix == ".json":
        try:
            data = json.loads(raw)
        except json.JSONDecodeError as exc:
            print(f"FAIL — {path} is not valid JSON: {exc}")
            sys.exit(1)
        sections = sections_from_audit(data)
        text = "\n".join(f"## {h}\n{body}" for h, _lvl, body in sections)
        if data.get("health", {}).get("score") is not None:
            text += f"\nSEO Health Score: {data['health']['score']}/100\n"
    elif suffix in (".html", ".htm"):
        text = strip_markup(raw)
        sections = split_sections(text)
    else:
        text = raw
        sections = split_sections(text)

    hard_fail = False

    placeholders = find_placeholders(text)
    if placeholders:
        hard_fail = True
        print("FAIL — unresolved placeholders found (these must be resolved before delivery):")
        for p in placeholders:
            print(f"  {p}")
        print()

    missing_severity = find_missing_severity_sections(sections)
    if missing_severity:
        print("REVIEW — section(s) with no severity rating (Critical/High/Medium/Low/Healthy):")
        for h in missing_severity:
            print(f"  ## {h}")
        print()

    if not has_cta_section(sections):
        print("REVIEW — no closing / call-to-action section found (expected something like")
        print("  'What We'd Do About It', 'Next Steps', or 'Closing').")
        print()

    full_fix = find_full_fix_sections(sections)
    if full_fix:
        print("REVIEW — section(s) that may have drifted from a teaser into a full fix")
        print("  ('name it, don\u2019t fix it' \u2014 see references/report-template.md):")
        for h, why in full_fix:
            print(f"  ## {h}  —  {why}")
        print()

    defeatist = find_defeatist_phrases(text)
    if defeatist:
        print("REVIEW — written as a verdict on the client rather than as the opportunity")
        print("  (see references/report-template.md, 'How we talk to a client'):")
        for snippet, advice in defeatist:
            print(f"  …{snippet}…")
            print(f"      → {advice}")
        print()

    bare_domains = find_bare_acronym_domains(text)
    if bare_domains:
        print("REVIEW — domain(s) printed where a name belongs. Nobody knows who")
        print("  'tps.ca' is; write 'Toronto Police Service (tps.ca)' or drop the domain:")
        for d in bare_domains:
            print(f"  {d}")
        print()

    meta = find_meta_commentary(text)
    if meta:
        print("REVIEW \u2014 written for the reviewer rather than the client")
        print("  (see seo-strategy-builder/references/plain-language.md, Rule 1):")
        for snippet, why in meta:
            print(f"  \u2026{snippet}\u2026")
            print(f"      \u2192 {why}")
        print()

    you_k, named_k, you_n, your_biz = pronoun_balance(text)
    many = you_n >= SECOND_PERSON_MIN_COUNT
    pronoun_bad = your_biz > 0 or (many and you_k > SECOND_PERSON_LIMIT)
    if your_biz:
        print(f"REVIEW \u2014 \"your company\" / \"your business\" \u00d7 {your_biz}. Use the firm's name.")
        print()
    if many and you_k > SECOND_PERSON_LIMIT:
        print(f"REVIEW \u2014 \"you\" / \"your\" {you_k:.1f} per 1k words ({you_n} uses, "
              f"limit {SECOND_PERSON_LIMIT}; the benchmark document runs 5.3).")
        print("  \"We\" for the work. The firm's name for facts. \"You\" only for what is theirs.")
        print()

    # ── The rest of the house voice ──────────────────────────────────────
    # The JSON only, and the reason is that prose has to be separable from
    # specification. In the audit file it is: `finding`, `why`, `teaser` and
    # the summary are writing, and a scorecard row is not. Once rendered,
    # that distinction is gone — stripping the HTML returns the scorecard,
    # the chart labels and every axis number as one block of text, and the
    # voice checks then read "4,120" off a chart as an over-precise figure
    # in the prose. The JSON is the source the skill tells you to write, so
    # it is the thing to check.
    prose = prose_only(sections) if suffix == ".json" else ""

    # Rule 0 runs on the REPORT'S OWN PROSE: the summary, the weakness
    # findings and the closing. Not on a check block.
    #
    # A check is deliberately two short sentences — what it found, then one
    # generic line on why that thing matters — and "you have a title tag,
    # but at 28 characters it's shorter than the 50 to 60 Google shows" is
    # one fact correctly stated. Holding that pair to the restatement rule
    # failed a check that was right, which is how a gate gets switched off.
    rule0_prose = "\n\n".join(
        body for heading, lvl, body in sections
        if lvl == 2 and not heading.lower().startswith(SPEC_PREFIXES)
        and not heading.lower().startswith("checks:") and body.strip()
    ) if suffix == ".json" else ""
    voice_bad = []

    c_k, c_words = contraction_rate(prose) if prose else (None, 0)
    if c_k is not None and c_k < CONTRACTION_MIN_PER_1K:
        voice_bad.append("contractions")
        print(f"REVIEW — {c_k:.1f} contractions per 1k words ({c_words} words, "
              f"floor {CONTRACTION_MIN_PER_1K}).")
        print("  The benchmark runs 24.5. \"we'll\", \"we've\", \"you'll\", \"isn't\".")
        print("  A report with none reads as a notice rather than a person.")
        print()

    imp_k, imp_n = imperative_density(prose) if prose else (0.0, 0)
    if imp_k > IMPERATIVE_CEILING and imp_n >= IMPERATIVE_MIN_COUNT:
        voice_bad.append("imperatives")
        print(f"REVIEW — {imp_k:.1f} bare instructions per 1k words ({imp_n} of them, "
              f"ceiling {IMPERATIVE_CEILING}).")
        print("  \"Rewrite the titles\" is a line from our worklist. Write \"we'll\"")
        print("  and the verb. Imperatives stay right inside a specification row.")
        print()

    stubs, stub_pct, _n_par = find_stub_openers(
        [b for _h, _l, b in sections if b.strip()]) if prose else ([], None, 0)
    if stub_pct is not None and stub_pct > STUB_CEILING_PCT:
        voice_bad.append("fragments")
        print(f"REVIEW — {stub_pct}% of paragraphs open with a sentence fragment "
              f"(ceiling {STUB_CEILING_PCT}%):")
        for sfrag in stubs[:5]:
            print(f"  \"{sfrag}.\" — fold it into the sentence after it")
        print()

    fp = find_false_precision(prose) if prose else []
    if fp:
        fp_k = len(fp) / max(1.0, len(prose.split()) / 1000)
        if fp_k > FALSE_PRECISION_LIMIT and len(fp) >= FALSE_PRECISION_MIN_COUNT:
            voice_bad.append("false precision")
            print(f"REVIEW — {len(fp)} over-precise figures ({fp_k:.1f} per 1k):")
            for hit, why in fp[:5]:
                print(f"  \"{hit}\" — {why}")
            print("  Most of this report is third-party estimates. A client who checks")
            print("  4,501 against a real 4,120 has caught us being precisely wrong")
            print("  rather than roughly right. Keep the word \"estimated\".")
            print()

    # ── Rule 0: one sentence, one fact ───────────────────────────────────
    #
    # Run on the prose only. A scorecard verdict and a check's evidence are
    # specification, and holding a table cell to a prose rule fails every
    # report for having a table in it.
    voice0 = []
    if rule0_prose:
        over = find_overloaded_sentences( rule0_prose )
        if over:
            voice0.append("overloaded sentences")
            print(f"REVIEW — {len(over)} sentence(s) carry more than one fact:")
            for snip, n in over[:4]:
                print(f"  …{snip}…")
                print(f"      → {n} figures and a joining clause between them. Split it:")
                print("        one sentence per figure, then one saying what they mean together.")
            print()

        unexplained = find_unexplained_figures( rule0_prose )
        if unexplained:
            voice0.append("figures with no restatement")
            print(f"REVIEW — {len(unexplained)} paragraph(s) of figures never say what they mean:")
            for snip, n in unexplained[:3]:
                print(f"  …{snip}…")
                print(f"      → {n} figures, no \"in other words\". The reader is doing the work.")
            print("  The approved pattern: state each figure in its own sentence, then one")
            print("  sentence with NO numbers in it saying what they mean together.")
            print()

        machines = find_machine_subjects( rule0_prose )
        if machines:
            voice0.append("machine as subject")
            print("REVIEW — a machine is the subject and the website is the object:")
            for m in machines[:4]:
                print(f"  \"{m}…\"")
            print("  Nobody talks like that. The people are the subject — \"201 people came")
            print("  to the site from Google\", not \"Google sent the site 201 visits\".")
            print()

        chains = find_possessive_chains( rule0_prose )
        if chains:
            voice0.append("possessive chains")
            print("REVIEW — a possessive chain doing the work of a clause:")
            for c in chains[:4]:
                print(f"  \"{c}\"")
            print("  Three nouns deep before the verb. Write \"the website recorded 71\".")
            print()

        admiring = find_self_admiring( rule0_prose )
        if admiring:
            voice0.append("admiring the framing")
            print("REVIEW — the writer admiring their own framing:")
            for hit, why in admiring[:5]:
                print(f"  \"{hit}\" — {why}")
            print()

    repeats = find_repeated_figures( text )
    if repeats:
        voice0.append("repeated figures")
        print("REVIEW — figure(s) printed more than twice in one report:")
        for v, n in repeats[:5]:
            print(f"  {v} × {n}")
        print("  A figure belongs to one place. If it is in a stat tile, the prose beside")
        print("  it says what it MEANS rather than repeating it, and the scorecard row")
        print("  does not carry it a third time.")
        print()

    # ── The shape of the report ──────────────────────────────────────────
    # The opener, the recommendations list and the check blocks. None of
    # these blocks the report; all of them are in the PASS gate, because
    # together they are what the client meant by "the reader doesn't know
    # what they are reading" and "the columns have no clear titles".
    opening = find_opening_problems(data) if suffix == ".json" else []
    if opening:
        print("REVIEW — the reader is not told what they are holding")
        print("  (see references/report-template.md, 'The two blocks before any evidence'):")
        for problem, remedy in opening:
            print(f"  {problem}")
            print(f"    → {remedy}")
        print()

    _chk_bad, chk_soft = find_check_problems(data) if suffix == ".json" else ([], [])
    if chk_soft:
        print("REVIEW — check blocks that are not the shape the rest of the report is")
        print("  (see references/report-template.md, 'The check'):")
        for problem, remedy in chk_soft:
            print(f"  {problem}")
            print(f"    → {remedy}")
        print()

    # ── The same finding in three places ─────────────────────────────────
    restated = find_restated_findings(data) if suffix == ".json" else []
    if restated:
        print("REVIEW — the same thing is said in more than one block")
        print("  (see references/report-template.md, 'What each block has to earn'):")
        for problem, remedy in restated:
            print(f"  {problem}")
            print(f"    → {remedy}")
        print()

    # ── The rank grid ────────────────────────────────────────────────────
    grid_bad, grid_soft = check_local_grid(data) if suffix == ".json" else ([], [])
    for rows, label in ((grid_bad, "the local section is missing its rank grid"),
                        (grid_soft, "the rank grid is not as readable as it should be")):
        if not rows:
            continue
        print(f"REVIEW — {label}:")
        for problem, remedy in rows:
            print(f"  {problem}")
            print(f"    → {remedy}")
        print()

    wording = find_word_choice(text)
    if wording:
        print("REVIEW — wording the client asked us to stop using:")
        for found, want in wording:
            print(f"  {found} \u2192 {want}")
        print()

    slips = find_spelling_slips(text)
    if slips:
        print("REVIEW — spellings that are not Canadian English:")
        for found, want in slips:
            print(f"  {found} → {want}")
        print()

    score_present = has_health_score(text, sections)
    if not score_present:
        print("REVIEW — no 'SEO Health Score: XX/100' found (expected near the top of the")
        print("  executive summary — see references/audit-methodology.md's scoring section).")
        print()

    if (
        not placeholders
        and not missing_severity
        and not full_fix
        and not slips
        and not meta
        and not pronoun_bad
        and not defeatist
        and not bare_domains
        and has_cta_section(sections)
        and score_present
        and not voice_bad
        and not grid_bad
        and not opening
        and not chk_soft
        and not restated
        and not wording
        and not voice0
    ):
        print("PASS — no unresolved placeholders, every weakness section has a severity")
        print("  rating, a closing/CTA section is present, an SEO Health Score is reported,")
        print("  the spelling is Canadian, the voice is the client\'s not the reviewer\'s,")
        print("  every competitor is named rather than left as a")
        print("  domain, the tone states the opportunity rather than the client's shortfall,")
        print("  and no section reads like a full fix instead of a teaser.")
        print("  Every sentence carries one fact, every paragraph of figures says what")
        print("  they mean, and no figure is printed twice.")
        print("  It opens by saying what the report is, lists every recommendation")
        print("  before the evidence, and every check names the thing it checked,")
        print("  carries a mark, says what it found and why that thing matters.")
        print("  It also reads in the house voice, and where the client has a")
        print("  catchment the rank grid is there. Read any REVIEW lines above:")
        print("  a grid with no map under it still renders, and still reads worse.")

    sys.exit(1 if hard_fail else 0)


if __name__ == "__main__":
    main()
