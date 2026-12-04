#!/usr/bin/env python3
"""
render_report.py — turn an audit's findings into the client-facing HTML report.

Why a script rather than writing the HTML by hand: the numbers in this report
are the whole product. Hand-drawn SVG drifts — an arc that is 3% short, a line
chart whose y-axis starts at something other than zero, a bar that encodes the
wrong field — and every one of those misstates a measurement to a client who
can check it. Here the geometry is computed once, from the data, and the only
thing the audit supplies is facts.

    python render_report.py audit.json -o report.html

The input contract is documented in references/report-template.md and shown
worked-through in assets/example-audit.json. Every section is optional except
`client`: an audit that could not measure page speed simply omits `speed`, and
the section does not appear. Nothing here invents a value to fill a gap.

Output is one self-contained .html file — no external CSS, fonts, scripts or
images — so it opens anywhere, survives being emailed, and prints to PDF with
Ctrl+P.

Colours are the validated palette from the dataviz skill (light and dark steps
each checked against their own surface for lightness band, chroma, colour-vision
separation and contrast). Do not substitute hexes here without re-running that
validator: the aqua competitor slot sits below 3:1 on the light surface, which
is permitted only because every series is direct-labelled and a table view of
the chart ships with it. There is no pink in here and there is not to be -
see the note above SERIES_LIGHT for what was tried and why it failed.
"""

import argparse
import html
import json
import math
import re
import sys
from pathlib import Path

# ── Palette ───────────────────────────────────────────────────────────────
# Validated as a set; see the module docstring before changing any value.
# Slot 1 is the client, 2-4 are competitors. Slot 1 used to be #FF6699, the
# portal's interface pink, and it is out of every client-facing document by
# instruction. Violet was the obvious replacement and FAILED the validator
# against the blue beside it (CVD deutan dE 4.4, normal-vision 11.7 against a
# floor of 15) - which is the reason the rule is "run the script, do not
# reason about it".
#
# Red, yellow and green each passed the separation checks and each collide
# with the reserved STATUS palette below, which a series colour may never
# reuse. So the order is the dataviz reference instance's own first three
# hues plus violet, re-validated in both modes:
#
#   light  node validate_palette.js "#257de0,#eb6834,#1baf7a,#6a4ce2" --mode light
#   dark   node validate_palette.js "#338ced,#d95926,#199e70,#9887ef" --mode dark --surface "#191919"
#
# Both report ALL CHECKS PASS. Light carries one contrast WARN on the aqua
# competitor slot, which is permitted here because every series is direct-
# labelled and a table view ships with the chart.
SERIES_LIGHT = ["#257de0", "#eb6834", "#1baf7a", "#6a4ce2"]
SERIES_DARK  = ["#338ced", "#d95926", "#199e70", "#9887ef"]

STATUS = {
    "good":     "#0ca30c",
    "warning":  "#fab219",
    "serious":  "#ec835a",
    "critical": "#d03b3b",
}
# Severity words the audit uses, mapped onto those four status roles.
SEVERITY_STATUS = {
    "healthy":  "good",
    "low":      "good",
    "medium":   "warning",
    "high":     "serious",
    "critical": "critical",
}

MAX_SERIES = 4          # one client + three competitors; see the series cap
LABEL_MAX  = 28         # characters in a direct label before it is shortened
GAUGE_TRACK_LIGHT = "#e8e6e0"
GAUGE_TRACK_DARK  = "#2f2f2c"


def esc(value):
    """Everything that reaches the page goes through here."""
    return html.escape(str(value if value is not None else ""), quote=True)


def status_for_score(score):
    """A 0-100 score to a status role. One rule, used by every gauge."""
    try:
        score = float(score)
    except (TypeError, ValueError):
        return "warning"
    if score >= 75:
        return "good"
    if score >= 50:
        return "warning"
    if score >= 30:
        return "serious"
    return "critical"


def letter_grade(score):
    """
    A 0-100 score as a letter.

    Not a replacement for the number — the number is what the scorecard is
    weighted on and what a later audit is compared against. It sits beside it
    because a client reads "C" in no time at all and has to stop and think
    about "52".

    THE BANDS ARE NOT THE SCHOOL ONES. A US academic scale puts 58 at F, and
    58 is a `warning` on every other scale in this renderer — so the meter
    beside it is amber while the letter says the category failed outright.
    One of them is lying to the reader, and the status bands are the ones the
    severity rubric is built on. The letters are pinned to those bands
    instead: B- at the `good` floor of 75, C- at the `warning` floor of 50,
    D- at the `serious` floor of 30, F below it.
    """
    s = num(score)
    if s is None:
        return ""
    for floor, letter in ((97, "A+"), (93, "A"), (90, "A-"), (85, "B+"), (80, "B"),
                          (75, "B-"), (67, "C+"), (58, "C"), (50, "C-"), (43, "D+"),
                          (36, "D"), (30, "D-"), (0, "F")):
        if s >= floor:
            return letter
    return "F"


def status_for(item):
    """A scorecard row's status: what it declared, else derived from its score."""
    declared = str(item.get("status", "")).strip().lower()
    if declared in STATUS:
        return declared
    if declared in SEVERITY_STATUS:
        return SEVERITY_STATUS[declared]
    return status_for_score(item.get("score"))


def num(value):
    """A number, or None — never a guess."""
    if value is None or value is True or value is False:
        return None
    try:
        out = float(value)
    except (TypeError, ValueError):
        return None
    return None if math.isnan(out) or math.isinf(out) else out


def compact(value):
    """1284 → 1,284 · 12900 → 12.9K. Readable at a glance, exact under 10k."""
    n = num(value)
    if n is None:
        return "—"
    if abs(n) >= 1_000_000:
        return f"{n / 1_000_000:.1f}M".replace(".0M", "M")
    if abs(n) >= 10_000:
        return f"{n / 1_000:.1f}K".replace(".0K", "K")
    if n == int(n):
        return f"{int(n):,}"
    return f"{n:,.1f}"


# ── SVG pieces ────────────────────────────────────────────────────────────

def arc_path(cx, cy, r, start_deg, end_deg):
    """An SVG arc from start to end, measured clockwise from the 12 o'clock."""
    def point(deg):
        rad = math.radians(deg - 90)
        return cx + r * math.cos(rad), cy + r * math.sin(rad)

    x1, y1 = point(start_deg)
    x2, y2 = point(end_deg)
    large = 1 if (end_deg - start_deg) % 360 > 180 else 0
    return f"M {x1:.2f} {y1:.2f} A {r} {r} 0 {large} 1 {x2:.2f} {y2:.2f}"


def gauge(score, size=168, label=None, out_of=100, caption=None):
    """
    The score as an arc, with the number itself as the hero.

    A 270° arc rather than a full ring, so the gap reads as the bottom of a
    dial and the eye can find where the fill stops. The track is a quiet step
    of the same ramp, so "how much is missing" is visible as well as "how much
    is there".
    """
    value = num(score)
    if value is None:
        return ""
    value = max(0.0, min(float(out_of), value))
    frac = value / float(out_of) if out_of else 0.0

    sweep = 270.0
    start = 225.0                      # bottom-left, going clockwise
    r = size / 2 - 16
    cx = cy = size / 2
    stroke = 13

    track = arc_path(cx, cy, r, start, start + sweep)
    # An arc of exactly 0 draws nothing, which is the honest rendering of a
    # zero score; nudging it to a visible sliver would overstate it.
    fill = arc_path(cx, cy, r, start, start + sweep * frac) if frac > 0 else ""
    role = status_for_score(value if out_of == 100 else frac * 100)

    shown = f"{value:g}"
    parts = [
        f'<svg class="gauge" viewBox="0 0 {size} {size}" width="{size}" height="{size}" '
        f'role="img" aria-label="{esc(label or "Score")}: {esc(shown)} out of {esc(out_of)}">',
        f'<path d="{track}" fill="none" stroke="var(--gauge-track)" '
        f'stroke-width="{stroke}" stroke-linecap="round"/>',
    ]
    if fill:
        parts.append(
            f'<path d="{fill}" fill="none" stroke="{STATUS[role]}" '
            f'stroke-width="{stroke}" stroke-linecap="round"/>'
        )
    parts.append(
        f'<text x="{cx}" y="{cy + 4}" class="gauge-value" text-anchor="middle">{esc(shown)}</text>'
    )
    parts.append(
        f'<text x="{cx}" y="{cy + 26}" class="gauge-of" text-anchor="middle">out of {esc(out_of)}</text>'
    )
    grade = letter_grade(value) if out_of == 100 else ""
    if grade:
        parts.append(
            f'<text x="{cx}" y="{cy - 30}" class="gauge-grade" text-anchor="middle" '
            f'fill="{STATUS[role]}">{esc(grade)}</text>'
        )
    parts.append("</svg>")

    block = ['<div class="gauge-wrap">', "".join(parts)]
    if label:
        block.append(f'<div class="gauge-label">{esc(label)}</div>')
    if caption:
        block.append(f'<div class="gauge-caption">{esc(caption)}</div>')
    block.append("</div>")
    return "".join(block)


def meter_row(name, ratio, figure, role, note=None):
    """
    One named row, its bar, and its figure — the form for several ratios that
    each have their own limit. A dial per row would be four dials to read
    where one aligned column of bars reads in a glance.
    """
    pct = 0.0 if ratio is None else max(0.0, min(1.0, float(ratio))) * 100
    return (
        '<div class="meter">'
        f'<div class="meter-name">{esc(name)}'
        + (f'<span class="meter-note">{esc(note)}</span>' if note else "")
        + "</div>"
        f'<div class="meter-track"><div class="meter-fill" style="width:{pct:.1f}%;'
        f'background:{STATUS[role]}"></div></div>'
        f'<div class="meter-figure">{esc(figure)}</div>'
        "</div>"
    )


def rank_role(rank):
    """
    A grid point's rank to a status role, using BrightLocal's own bucket
    boundaries so the cells and the counts beneath them can never disagree.

    `rank` 0 (or None) is not rank zero — it means the business did not appear
    at that point at all. It gets its own role so the *shape* of the grid stays
    readable, but it is counted with 11+ below, which is how BrightLocal counts
    it and so how the client will see it in any report they check this against.
    """
    r = num(rank)
    if r is None or r <= 0:
        return "absent"
    if r <= 3:
        return "good"
    if r <= 10:
        return "warning"
    return "serious"


RANK_LEGEND = [
    ("good",     "1–3",    "in the local pack"),
    ("warning",  "4–10",   "on page one, below the pack"),
    ("serious",  "11+",    "found, but nobody scrolls that far"),
    ("absent",   "—",      "not showing at all"),
]


def grid_matrix(points):
    """
    BrightLocal hands back a flat list of points with coordinates, not rows.
    Lay them out as they sit on the map — north at the top, west on the left —
    because the finding on a rank grid is which direction the visibility falls
    off in, and a grid laid out in list order cannot show that.

    Returns (rows, oriented). `oriented` is False when the points do not form a
    clean lattice, in which case they are chunked in the order supplied and the
    caption says so rather than implying a compass direction that isn't there.
    """
    pts = [p for p in (points or []) if isinstance(p, dict)]
    if not pts:
        return [], False

    def coord(p, *keys):
        for k in keys:
            if k in p:
                v = num(p[k])
                if v is not None:
                    return round(v, 5)
        return None

    lats = [coord(p, "latitude", "lat") for p in pts]
    lons = [coord(p, "longitude", "lng", "lon") for p in pts]

    if None not in lats and None not in lons:
        uniq_lat = sorted(set(lats), reverse=True)   # north first
        uniq_lon = sorted(set(lons))                 # west first
        cell = {}
        for p, la, lo in zip(pts, lats, lons):
            cell[(la, lo)] = p
        # Place every point on its own lat/lon row and column and leave the
        # rest of the rectangle empty.
        #
        # This used to require a perfect rectangle — rows times columns equal
        # to the point count — and fall back to chunking the list in order
        # when that failed. BrightLocal grids are routinely NOT rectangles:
        # a report can exclude individual points (`excluded_points`), and a
        # custom shape drawn around a service area has holes by design. Those
        # grids were being drawn as a list of squares in arrival order, which
        # is not a map and cannot show the thing a grid exists to show.
        if len(cell) == len(pts) and len(uniq_lat) > 1 and len(uniq_lon) > 1:
            rows = [[cell.get((la, lo)) for lo in uniq_lon] for la in uniq_lat]
            # A lattice this sparse is not a grid that was drawn on a map; it
            # is more likely scattered points, where a rectangle would be
            # mostly holes and imply a shape that is not there.
            if len(pts) >= 0.25 * len(uniq_lat) * len(uniq_lon):
                return rows, True

    side = max(1, int(round(math.sqrt(len(pts)))))
    return [pts[i:i + side] for i in range(0, len(pts), side)], False


def keyword_matrix(obj):
    """A grid holder (a keyword, or one rival) to (matrix, oriented)."""
    if not isinstance(obj, dict):
        return [], False
    rows = obj.get("rows")
    if rows:
        # null in an explicit row is a hole in a custom-shaped grid — a place
        # nothing was measured — and stays None so nothing is drawn there.
        return ([[None if c is None else (c if isinstance(c, dict) else {"rank": c})
                  for c in r] for r in rows],
                bool(obj.get("oriented", True)))
    return grid_matrix(obj.get("grid_points") or obj.get("points"))


def point_key(p):
    """What makes two grid points the same place. Coordinates, not list order."""
    la, lo = num(p.get("latitude", p.get("lat"))), num(p.get("longitude", p.get("lng")))
    return None if la is None or lo is None else (round(la, 5), round(lo, 5))


def align_grids(client_pts, rival_pts):
    """
    Pair the client's points with a rival's, by coordinate.

    Returns None when they cannot be paired — a different grid, a different
    run, or points with no coordinates. Every comparison below is a claim about
    *the same place*, so a comparison that could not be aligned is not printed
    at all rather than printed against whatever happened to be at the same
    index in both lists.
    """
    ckeys = [point_key(p) for p in client_pts]
    rkeys = [point_key(p) for p in rival_pts]
    if None in ckeys or None in rkeys:
        return None
    rmap = dict(zip(rkeys, rival_pts))
    if len(rmap) != len(rkeys) or len(set(ckeys)) != len(ckeys):
        return None
    if not set(ckeys) <= set(rmap):
        return None
    return [(num(c.get("rank")) or 0, num(rmap[k].get("rank")) or 0)
            for c, k in zip(client_pts, ckeys)]


def versus_line(rival_name, pairs):
    """
    The comparison, stated as something the prospect can go and check.

    Only counts are reported — no modelled difference, no 'you are losing N
    customers'. Who is in the pack where, is a fact; what it is worth is not.
    """
    n = len(pairs)
    you_pack = sum(1 for c, _ in pairs if 1 <= c <= 3)
    they_pack = sum(1 for _, r in pairs if 1 <= r <= 3)
    they_pack_you_absent = sum(1 for c, r in pairs if 1 <= r <= 3 and c <= 0)
    out = (f"{esc(rival_name)} is in the top three at <strong>{they_pack}</strong> of "
           f"the {n} points, against your <strong>{you_pack}</strong>.")
    if they_pack_you_absent:
        out += (f" At {they_pack_you_absent} of those points you do not come up "
                "at all.")
    return f'<p class="vs-finding">{out}</p>'


def grid_caption(oriented):
    """What the layout is, in the one case and in the other."""
    return ("North at the top, west on the left — the grid as it sits on the map."
            if oriented else
            "Points in the order the rank tracker returned them; this layout is not "
            "a map, so read the counts rather than the direction.")


def rank_grid(rows, oriented, box=250, caption=True, map_image=None):
    """
    One keyword's grid of points, as the map lays it out.

    `map_image` is a background the squares sit on — a data URI or URL of the
    same ground the grid covers. Without it the grid is a coloured abstraction
    nobody can place; with it, "strong at the shop, gone past Eglinton" is
    something the reader can see rather than take on trust.
    """
    if not rows:
        return ""
    cols = max(len(r) for r in rows)
    n = max(cols, len(rows))
    gap = 3 if n <= 9 else 2
    cell = max(10, min(36, (box - gap * (n - 1)) // n))
    show_numbers = cell >= 22
    gw = cols * cell + (cols - 1) * gap
    gh = len(rows) * cell + (len(rows) - 1) * gap
    # With a map behind it, the grid is inset so the surrounding streets show
    # around the measured area. Without that margin the squares cover the map
    # almost completely and it may as well not be there — the point of the map
    # is the ground the grid sits on, not a texture under it.
    pad = int(round(max(gw, gh) * 0.1)) if map_image else 0
    w, h = gw + pad * 2, gh + pad * 2
    live = sum(1 for r in rows for c in r if c is not None)

    svg = [f'<svg class="rgrid" viewBox="0 0 {w} {h}" width="{w}" height="{h}" '
           f'role="img" aria-label="Rank at each of {live} '
           f'points across the service area">']
    if map_image:
        # Decoration for the squares on top of it, so it is hidden from
        # assistive tech rather than described twice.
        svg.append(f'<image href="{esc(map_image)}" x="0" y="0" width="{w}" height="{h}" '
                   'preserveAspectRatio="xMidYMid slice" aria-hidden="true"/>'
                   f'<rect x="0" y="0" width="{w}" height="{h}" fill="#ffffff" '
                   'opacity="0.12" aria-hidden="true"/>')
    for ri, row in enumerate(rows):
        for ci, p in enumerate(row):
            # A hole in a custom-shaped grid: no point was measured here, so
            # nothing is drawn. Drawing a square would invent a measurement.
            if p is None:
                continue
            rank = p.get("rank") if isinstance(p, dict) else p
            role = rank_role(rank)
            x, y = pad + ci * (cell + gap), pad + ri * (cell + gap)
            fill = "#e4e2dc" if role == "absent" else STATUS[role]
            r_num = num(rank)
            shown = "—" if role == "absent" else f"{int(r_num)}"
            # Not "not in the top 20": BrightLocal reports positions well past
            # 20 — a grid routinely carries ranks in the 90s — so naming a
            # cutoff the data does not use states something untrue about every
            # square that has one.
            title = ("Did not appear here" if role == "absent"
                     else f"Position {int(r_num)} here")
            # Let the map read through a little where there is one.
            op = (' opacity="0.88" stroke="#ffffff" stroke-width="0.75"'
                  if map_image else "")
            svg.append(f'<g><title>{esc(title)}</title>'
                       f'<rect x="{x}" y="{y}" width="{cell}" height="{cell}" rx="4" '
                       f'fill="{fill}"{op}/>')
            if show_numbers:
                svg.append(f'<text x="{x + cell / 2:.1f}" y="{y + cell / 2 + 4:.1f}" '
                           f'class="rcell {"rcell-absent" if role == "absent" else ""}" '
                           f'text-anchor="middle">{esc(shown)}</text>')
            svg.append("</g>")
    svg.append("</svg>")

    if not caption:
        return "".join(svg)
    return (f'<figure class="rgrid-figure">{"".join(svg)}'
            f'<figcaption class="chart-note">{esc(grid_caption(oriented))}'
            "</figcaption></figure>")


def render_local(local):
    """
    Where the business actually shows up on the map — the one finding a local
    client can check against their own phone in ten seconds, which is exactly
    why nothing here is computed from anything other than the run itself.

    Two rules, both from references/local-and-gmb.md and both verified against
    a real run: the average is quoted as the tool reported it and never
    recomputed (recomputing it over raw values counts the invisible points as
    rank 0 and flatters the grid by about 20%), and the 11+ bucket includes
    every point where the business did not appear, so it is labelled that way.
    """
    if not local:
        return ""
    keywords = [k for k in (local.get("keywords") or []) if isinstance(k, dict)]
    if not keywords:
        return ""

    out = ['<section class="block"><h2>'
           + esc(local.get("heading") or "Google Business Profile") + "</h2>"]

    bits = [b for b in (local.get("source") or "BrightLocal Local Search Grid",
                        local.get("area"), local.get("fetched")) if b]
    lede = esc(local["lede"]) if local.get("lede") else (
        "Every square is one place somebody could be standing when they search. "
        "The number in it is where " + esc(local.get("business") or "the business")
        + " came up for them.")
    out.append(f'<p class="lede">{lede}'
               + (f' Measured with {esc(" · ".join(bits))}.' if bits else "")
               + "</p>")

    out.append('<div class="legend rgrid-legend">')
    for role, label, meaning in RANK_LEGEND:
        sw = ("background:var(--gauge-track);border:1px solid var(--border)"
              if role == "absent" else f"background:{STATUS[role]}")
        out.append(f'<span class="legend-item"><span class="swatch" style="{sw}"></span>'
                   f'<strong>{esc(label)}</strong>&nbsp;{esc(meaning)}</span>')
    out.append("</div>")

    shown, overflow = keywords[:6], keywords[6:]
    out.append('<div class="grids">')
    for kw in shown:
        matrix, oriented = keyword_matrix(kw)
        if not matrix:
            continue

        # The ground the grid covers. Per keyword if given, else the section's
        # own, since every keyword in one report shares the same grid. Only
        # drawn when the layout really is a map — behind a list of squares in
        # arrival order it would imply a geography that is not there.
        map_image = kw.get("map_image") or local.get("map_image") or ""
        if not oriented:
            map_image = ""

        flat = [c for r in matrix for c in r if c is not None]
        total = len(flat)
        summary = kw.get("summary") or {}
        high = summary.get("num_high_ranking_points")
        med = summary.get("num_med_ranking_points")
        low = summary.get("num_low_ranking_points")
        if high is None or med is None or low is None:
            # Count them ourselves, by BrightLocal's rule: 11+ and unranked
            # land in the same bucket, so a client comparing this against their
            # own BrightLocal view sees the same three numbers.
            roles = [rank_role(c.get("rank")) for c in flat]
            high = roles.count("good")
            med = roles.count("warning")
            low = roles.count("serious") + roles.count("absent")

        # At most two rivals: three grids is the most a reader can hold side by
        # side, and a fourth column shrinks every cell below readable.
        rivals = [r for r in (kw.get("rivals") or []) if isinstance(r, dict)][:2]
        rival_grids = []
        for rv in rivals:
            rmat, _ = keyword_matrix(rv)
            if rmat:
                rival_grids.append((rv, rmat))

        out.append(f'<div class="grid-card{" compare" if rival_grids else ""}">')
        out.append(f'<h3 class="grid-kw">{esc(kw.get("keyword", ""))}</h3>')

        if rival_grids:
            box = 220 if len(rival_grids) == 1 else 178
            out.append('<div class="versus">')
            out.append(
                '<figure class="vs-col"><figcaption class="vs-name">'
                + esc(local.get("business") or "This business")
                + '<span class="you-tag">you</span></figcaption>'
                + rank_grid(matrix, oriented, box=box, caption=False,
                            map_image=map_image) + "</figure>")
            for rv, rmat in rival_grids:
                out.append('<figure class="vs-col"><figcaption class="vs-name">'
                           + esc(rv.get("name", "Competitor"))
                           + "</figcaption>"
                           + rank_grid(rmat, oriented, box=box, caption=False)
                           + "</figure>")
            out.append("</div>")
            out.append(f'<p class="chart-note">{esc(grid_caption(oriented))} '
                       'Every map here is the same points, measured in the same run.</p>')
        else:
            out.append(rank_grid(matrix, oriented, map_image=map_image))

        out.append('<div class="meters grid-meters">')
        for role, label, count in (
            ("good",    "Positions 1–3", high),
            ("warning", "Positions 4–10", med),
            ("serious", "Position 11+ or not showing", low),
        ):
            c = num(count)
            out.append(meter_row(label, None if c is None or not total else c / total,
                                 "—" if c is None else f"{int(c)} of {total}", role))
        out.append("</div>")

        avg = num(summary.get("avg_rank") if summary else kw.get("avg_rank"))
        if avg is not None:
            out.append(
                f'<p class="grid-avg"><strong>{avg:g}</strong> average position across all '
                f'{total} points, counting the ones where you don\'t appear at all. '
                'The shape above matters more than this number.</p>')
        # The comparison, one line per rival, only where the two grids could be
        # matched point for point.
        if rival_grids:
            client_pts = [c for r in matrix for c in r if c is not None]
            unaligned = []
            for rv, rmat in rival_grids:
                pairs = align_grids(client_pts,
                                    [c for r in rmat for c in r if c is not None])
                name = rv.get("name", "The competitor")
                if pairs:
                    out.append(versus_line(name, pairs))
                else:
                    unaligned.append(str(name))
            if unaligned:
                out.append(
                    '<p class="chart-note">Shown side by side only: '
                    + esc(", ".join(unaligned))
                    + (" was" if len(unaligned) == 1 else " were")
                    + " measured on a different set of points, so a point-by-point "
                      "comparison would not be comparing the same places.</p>")

        if kw.get("shape"):
            out.append(f'<p class="verdict">{esc(kw["shape"])}</p>')
        url = kw.get("grid_url") or kw.get("map_url")
        if url and str(url).startswith(("https://", "http://")):
            out.append(f'<p class="map-link"><a href="{esc(url)}" rel="noopener">'
                       'Open the live map for this search</a></p>')
        out.append("</div>")
    out.append("</div>")

    if overflow:
        out.append(f'<p class="chart-note">{len(overflow)} further search'
                   + ("es were" if len(overflow) > 1 else " was")
                   + " measured on the same grid; "
                   + esc(", ".join(str(k.get("keyword", "")) for k in overflow if k.get("keyword")))
                   + ". Full results on request.</p>")

    if local.get("verdict"):
        out.append(f'<p class="verdict">{esc(local["verdict"])}</p>')
    out.append("</section>")
    return "".join(out)


def line_chart(data, width=720, height=300):
    """
    The client against the competitors they are actually losing to.

    Rules this follows and why: one y-axis only, starting at zero, so the gap
    is the real gap and not a cropped one; at most four series, because a
    fifth cannot be told from a fourth by colour; every series direct-labelled
    at its endpoint, which is what lets the two low-contrast slots be used at
    all; and a table of the same numbers underneath, so nothing here is
    readable only by someone who can see colour.
    """
    series = [s for s in (data.get("series") or []) if s.get("values")]
    labels = data.get("labels") or []
    if not series or not labels:
        return ""

    # The client first, then the biggest competitors. A series beyond the cap
    # is dropped rather than given a colour that cannot be distinguished.
    series.sort(key=lambda s: (0 if s.get("you") else 1, -max(num(v) or 0 for v in s["values"])))
    dropped = max(0, len(series) - MAX_SERIES)
    series = series[:MAX_SERIES]

    # The right margin has to hold the longest site name, or the direct labels
    # — the thing that makes the two low-contrast slots usable at all — get
    # clipped by the viewBox. Roughly 6.7px per character at 12px. A very long
    # domain is shortened for the label only; the legend and the table under
    # the chart both carry it in full, so nothing is lost.
    for s in series:
        name = str(s.get("name", ""))
        s["_label"] = name if len(name) <= LABEL_MAX else name[: LABEL_MAX - 1] + "…"
    longest = max((len(s["_label"]) for s in series), default=0)
    pad_l, pad_t, pad_b = 54, 18, 34
    pad_r = max(132, int(longest * 6.7) + 26)
    # Widen the canvas rather than squeeze the plot: the SVG scales to its
    # container, so a wider viewBox costs a little size, not a clipped label.
    width = max(width, pad_l + pad_r + 320)
    plot_w = width - pad_l - pad_r
    plot_h = height - pad_t - pad_b

    peak = 0.0
    for s in series:
        for v in s["values"]:
            n = num(v)
            if n is not None:
                peak = max(peak, n)
    if peak <= 0:
        return ""

    # A competitor chart with no client line is a chart about other people.
    # It is the most persuasive section in the report precisely because the
    # reader can find themselves on it, so refuse to draw it rather than
    # quietly ship a comparison with one party missing.
    if not any(s.get("you") for s in series):
        return ('<p class="gap-note">This chart was not drawn: none of the series is marked '
                'as the client\'s own, so there would be no line for them to find themselves '
                'on. Add <code>"you": true</code> to their series.</p>')

    # A round ceiling, so the gridline figures are numbers a reader recognises.
    step = 10 ** max(0, len(str(int(peak))) - 2)
    top = math.ceil(peak / step) * step if step else peak
    ticks = [top * i / 4 for i in range(5)]

    n_points = max(len(labels), max(len(s["values"]) for s in series))

    def x_at(i):
        return pad_l + (plot_w * i / (n_points - 1) if n_points > 1 else plot_w / 2)

    def y_at(v):
        return pad_t + plot_h - (plot_h * (v / top))

    out = [
        f'<svg class="chart" viewBox="0 0 {width} {height}" width="{width}" height="{height}" '
        f'role="img" aria-label="{esc(data.get("metric") or "Comparison")} over time, '
        f'{esc(len(series))} sites. The same figures are in the table below.">'
    ]

    # Hairline grid, one shade off the surface, solid — a dashed grid reads as
    # a threshold that is not there.
    for t in ticks:
        y = y_at(t)
        out.append(
            f'<line x1="{pad_l}" y1="{y:.1f}" x2="{pad_l + plot_w}" y2="{y:.1f}" class="grid"/>'
        )
        out.append(f'<text x="{pad_l - 10}" y="{y + 4:.1f}" class="tick" text-anchor="end">{esc(compact(t))}</text>')

    every = max(1, n_points // 7)
    for i, lab in enumerate(labels[:n_points]):
        if i % every and i != n_points - 1:
            continue
        out.append(
            f'<text x="{x_at(i):.1f}" y="{height - 10}" class="tick" text-anchor="middle">{esc(lab)}</text>'
        )

    endpoints = []
    for idx, s in enumerate(series):
        colour = f"var(--series-{idx + 1})"
        pts, last = [], None
        for i, v in enumerate(s["values"][:n_points]):
            n = num(v)
            if n is None:
                continue                       # a gap stays a gap
            pts.append(f"{x_at(i):.1f},{y_at(n):.1f}")
            last = (x_at(i), y_at(n), n)
        if not pts:
            continue
        emphasis = " emph" if s.get("you") else ""
        out.append(
            f'<polyline class="line{emphasis}" points="{" ".join(pts)}" fill="none" stroke="{colour}"/>'
        )
        if last:
            out.append(f'<circle cx="{last[0]:.1f}" cy="{last[1]:.1f}" r="5" fill="{colour}" class="dot"/>')
            endpoints.append({
                "x": last[0], "y": last[1], "value": last[2],
                "name": s.get("_label") or s.get("name", ""),
                "full": s.get("name", ""),
                "you": bool(s.get("you")),
            })

    # Two sites whose traffic is close put their labels on top of each other,
    # which turns the one thing holding the chart together — knowing which line
    # is whose — into a smudge. Push them apart, keeping their order.
    endpoints.sort(key=lambda e: e["y"])
    gap = 34
    for i in range(1, len(endpoints)):
        if endpoints[i]["y"] - endpoints[i - 1]["y"] < gap:
            endpoints[i]["y"] = endpoints[i - 1]["y"] + gap
    overshoot = (endpoints[-1]["y"] if endpoints else 0) - (pad_t + plot_h)
    if overshoot > 0:
        for e in endpoints:
            e["y"] -= overshoot

    for e in endpoints:
        weight = "700" if e["you"] else "600"
        # A leader line where the label had to move, so it still reads as
        # belonging to its own line rather than to whichever is now nearest.
        if abs(e["y"] - y_at(e["value"])) > 2:
            out.append(
                f'<line x1="{e["x"] + 6:.1f}" y1="{y_at(e["value"]):.1f}" '
                f'x2="{e["x"] + 10:.1f}" y2="{e["y"]:.1f}" class="leader"/>'
            )
        out.append(
            f'<text x="{e["x"] + 13:.1f}" y="{e["y"] + 4:.1f}" class="endlabel" '
            f'style="font-weight:{weight}"><title>{esc(e["full"])}</title>{esc(e["name"])}</text>'
        )
        out.append(
            f'<text x="{e["x"] + 13:.1f}" y="{e["y"] + 19:.1f}" class="endvalue">{esc(compact(e["value"]))}</text>'
        )

    out.append("</svg>")

    legend = ['<div class="legend">']
    for idx, s in enumerate(series):
        mark = "You" if s.get("you") else ""
        legend.append(
            f'<span class="legend-item"><span class="swatch" style="background:var(--series-{idx + 1})"></span>'
            f'{esc(s.get("name", ""))}' + (f' <span class="you-tag">{mark}</span>' if mark else "") + "</span>"
        )
    legend.append("</div>")

    note = ""
    if dropped:
        note = (f'<p class="chart-note">Showing the {MAX_SERIES} sites with the most traffic; '
                f'{dropped} further competitor{"s" if dropped > 1 else ""} measured but not plotted.</p>')

    source = data.get("source")
    src = f'<p class="chart-note">Source: {esc(source)}</p>' if source else ""

    return (
        '<figure class="chart-figure">'
        + "".join(out)
        + "".join(legend)
        + note
        + src
        + "</figure>"
    )


# ── Sections ──────────────────────────────────────────────────────────────

def render_headlines(items):
    if not items:
        return ""
    tiles = []
    for it in items:
        direction = str(it.get("direction", "")).lower()
        arrow = "↓" if direction == "down" else ("↑" if direction == "up" else "")
        good = it.get("good")
        tone = "" if good is None else (" good" if good else " bad")
        tiles.append(
            f'<div class="tile{tone}">'
            f'<div class="tile-value">{esc(arrow)}{esc(it.get("value", "—"))}</div>'
            f'<div class="tile-label">{esc(it.get("label", ""))}</div>'
            + (f'<div class="tile-note">{esc(it.get("note"))}</div>' if it.get("note") else "")
            + "</div>"
        )
    return f'<div class="tiles">{"".join(tiles)}</div>'


def render_scorecard(rows):
    """
    One table: category, status, verdict, score.

    A table rather than a column of bars because this is the part a skimming
    reader actually reads in full, and a verdict that has to stand on its own
    belongs on the same line as the thing it is judging.
    """
    if not rows:
        return ""
    out = ['<section class="block"><h2>Scorecard</h2>',
           '<p class="lede">Every area we checked, scored out of 100. The sections '
           'after this one are the evidence behind each row.</p>',
           '<table class="scorecard"><thead><tr>'
           '<th scope="col">Category</th><th scope="col">Status</th>'
           '<th scope="col">What we found</th>'
           '<th scope="col" class="num">Grade</th>'
           '<th scope="col" class="num">Score</th>'
           "</tr></thead><tbody>"]
    for r in rows:
        score = num(r.get("score"))
        role  = status_for(r)
        # The scorecard's vocabulary is the severity rubric — Critical, High,
        # Medium, Low, Healthy — not the renderer's internal colour roles. An
        # audit that declares `"status": "warning"` means Medium; printing the
        # role name leaks an implementation detail into the client's document.
        role_word = {"good": "Healthy", "warning": "Medium",
                     "serious": "High", "critical": "Critical"}[role]
        declared  = str(r.get("status", "")).strip()
        sev = declared if declared.lower() in SEVERITY_STATUS else role_word
        figure = f"{score:g}" if score is not None else "—"
        verdict = r.get("verdict") or ("Not checked in this audit." if score is None else "")
        out.append(
            f'<tr><th scope="row">{esc(r.get("category", ""))}</th>'
            f'<td><span class="sev" style="background:{STATUS[role]};'
            f'color:{"#0b0b0b" if role in ("warning", "good") else "#fff"}">{esc(sev)}</span></td>'
            f'<td class="verdict-cell">{esc(verdict)}</td>'
            f'<td class="num">{esc(letter_grade(score) if score is not None else "—")}</td>'
            f'<td class="num">{esc(figure)}</td></tr>'
        )
    out.append("</tbody></table></section>")
    return "".join(out)


def render_speed(speed):
    """
    What the site's own pages do when somebody opens one.

    Deliberately silent where it has nothing: a report that prints a bounce
    rate for a prospect whose analytics we have never seen has invented it,
    and this is a document whose only value is being checkable.
    """
    if not speed:
        return ""
    out = ['<section class="block"><h2>Website speed</h2>']

    score = num(speed.get("score"))
    body = ['<div class="speed-grid">']
    if score is not None:
        body.append(gauge(score, size=150, label="Speed score",
                          caption=speed.get("score_note")))
    metrics = speed.get("metrics") or []
    if metrics:
        body.append('<div class="meters speed-meters">')
        for m in metrics:
            ratio = num(m.get("ratio"))
            role = status_for(m) if m.get("status") else status_for_score(
                None if ratio is None else ratio * 100)
            body.append(meter_row(m.get("label", ""), ratio, m.get("value", "—"), role,
                                  m.get("note")))
        body.append("</div>")
    body.append("</div>")
    out.append("".join(body))

    bounce = speed.get("bounce_rate")
    if bounce and bounce.get("value"):
        out.append(
            f'<div class="tile wide"><div class="tile-value">{esc(bounce["value"])}</div>'
            f'<div class="tile-label">Visitors who leave without going further</div>'
            + (f'<div class="tile-note">{esc(bounce.get("source"))}</div>' if bounce.get("source") else "")
            + "</div>"
        )
    elif speed.get("bounce_rate_unavailable"):
        out.append(f'<p class="gap-note">{esc(speed["bounce_rate_unavailable"])}</p>')

    if speed.get("verdict"):
        out.append(f'<p class="verdict">{esc(speed["verdict"])}</p>')
    out.append("</section>")
    return "".join(out)


# The on-page issue groups, in the order a reader cares about them, with the
# one-line reason each matters. Keyed to what crawl_onpage.py emits.
ONPAGE_GROUPS = [
    ("broken_links", "Broken links",
     "Links that go nowhere. An internal one wastes a visitor; an external one dates the page."),
    ("redirect_chains", "Redirect chains",
     "A link that goes through two or more hops before it arrives."),
    ("title_missing", "Pages with no title tag",
     "The line Google shows in the result. Without one it writes its own."),
    ("title_duplicate", "Duplicate page titles",
     "Two pages claiming the same search result."),
    ("title_too_long", "Page titles over 60 characters",
     "Cut off in the result, usually mid-phrase."),
    ("title_same_as_h1", "Page titles identical to the page heading",
     "The heading speaks to somebody already reading; the title has to win the click."),
    ("title_too_short", "Page titles under 30 characters",
     "Room left unused in the one line that wins the click."),
    ("meta_missing", "Pages with no meta description",
     "Google writes its own, and rarely picks the sentence that would persuade."),
    ("meta_duplicate", "Duplicate meta descriptions",
     "The same sentence under several results."),
    ("meta_too_long", "Meta descriptions over 155 characters", "Truncated in the result."),
    ("h1_missing", "Pages with no H1", "No heading saying what the page is."),
    ("h1_multiple", "Pages with more than one H1",
     "Two headings each claiming to be the subject."),
    ("h1_duplicate", "Duplicate H1s", "Several pages with the same heading."),
    ("canonical_missing", "Pages with no canonical tag",
     "Nothing saying which address is the real one for this page."),
    ("canonical_elsewhere", "Canonicals pointing elsewhere",
     "The page asks Google to index a different address. Sometimes deliberate."),
    ("noindex", "Pages marked noindex", "Deliberately kept out of Google — worth confirming each."),
    ("images_missing_alt", "Images with no alt text",
     "Invisible to a screen reader and to image search."),
    ("too_deep", "Pages more than three clicks from the homepage",
     "Harder for Google to reach and for a visitor to find."),
    ("thin", "Pages under 300 words", "Too little to answer a search with."),
    ("orphans", "Pages in the sitemap that nothing links to",
     "The site says these matter and gives no way to reach them."),
]


def render_onpage(onpage):
    """
    What is actually on the pages, read from the site itself.

    This is the one section a reader can check in thirty seconds by opening
    their own page source, which is why it carries counts and real addresses
    rather than a paragraph about best practice.

    `examples` is a short list of worked rows — the existing title, its
    length, and the title we would write. Three of those prove the work can
    be done; the whole sheet is the work, and it is not given away here.
    """
    if not onpage:
        return ""
    findings = onpage.get("findings") or {}
    rows = [(label, why, len(findings.get(key) or []))
            for key, label, why in ONPAGE_GROUPS if findings.get(key)]
    if not rows and not onpage.get("examples"):
        return ""

    out = ['<section class="block"><h2>What is on the pages</h2>']

    read = num(onpage.get("pages_read"))
    if read is not None:
        scope = f"{int(read):,} pages read"
        if num(onpage.get("links_checked")) is not None:
            scope += f", {int(onpage['links_checked']):,} link targets checked"
        if onpage.get("crawled_on"):
            scope += f", {onpage['crawled_on']}"
        out.append(f'<p class="lede">{esc(scope)}.</p>')

    if rows:
        out.append('<table class="scorecard"><thead><tr>'
                   '<th scope="col">What we found</th>'
                   '<th scope="col" class="num">Pages</th>'
                   '<th scope="col">Why it matters</th></tr></thead><tbody>')
        for label, why, count in rows:
            out.append(f"<tr><td>{esc(label)}</td>"
                       f'<td class="num">{count:,}</td>'
                       f'<td class="verdict-cell">{esc(why)}</td></tr>')
        out.append("</tbody></table>")

    examples = onpage.get("examples") or []
    if examples:
        out.append("<h3>Three of them, with what we would write instead</h3>")
        out.append('<table class="scorecard"><thead><tr>'
                   '<th scope="col">Page</th><th scope="col">What is there now</th>'
                   '<th scope="col" class="num">Length</th>'
                   '<th scope="col">What we would write</th></tr></thead><tbody>')
        for ex in examples[:5]:
            length = ex.get("length")
            out.append(
                f'<tr><td class="onpage-url">{esc(ex.get("url", ""))}</td>'
                f'<td>{esc(ex.get("existing", ""))}</td>'
                f'<td class="num">{esc(length) if length else "—"}</td>'
                f'<td>{esc(ex.get("suggestion", ""))}</td></tr>')
        out.append("</tbody></table>")

    if onpage.get("verdict"):
        out.append(f'<p class="verdict">{esc(onpage["verdict"])}</p>')
    # A crawl that stopped early describes part of a site. Saying so is the
    # difference between "47 pages have no meta description" and "47 of the
    # first 300 pages we read have no meta description".
    if onpage.get("crawl_limit_hit"):
        out.append('<p class="gap-note">The crawl stopped at its page limit, so these '
                   "counts cover the pages read, not the whole site.</p>")
    out.append("</section>")
    return "".join(out)


def render_plans(plans):
    """
    The two engagements, side by side.

    Identical in every audit, and deliberately so: the prospect sees what
    they are choosing between before anybody quotes them, and the strategy
    document is then built for whichever they bought. No price goes in here
    — a figure written into an audit is one somebody has to honour a year
    later, and what a plan costs is a conversation.
    """
    if not plans:
        return ""
    rows = plans.get("rows") or []
    if not rows:
        return ""

    out = ['<section class="block"><h2>', esc(plans.get("heading") or "Two ways to do this work"), "</h2>"]
    if plans.get("lede"):
        out.append(f'<p class="lede">{esc(plans["lede"])}</p>')

    out.append('<table class="scorecard"><thead><tr>'
               '<th scope="col"></th>'
               '<th scope="col">12 months</th>'
               '<th scope="col">6 months</th></tr></thead><tbody>')
    for r in rows:
        twelve = r.get("twelve", "")
        six = r.get("six", "")
        out.append(
            f'<tr><th scope="row">{esc(r.get("item", ""))}</th>'
            f"<td>{esc(twelve) if twelve else '—'}</td>"
            f"<td>{esc(six) if six else '—'}</td></tr>")
    out.append("</tbody></table>")

    if plans.get("note"):
        out.append(f'<p class="verdict">{esc(" ".join(str(plans["note"]).split()))}</p>')
    out.append("</section>")
    return "".join(out)


def render_search_presence(data):
    """
    How this site actually turns up in a search result — the snippet a person
    sees, and the spread of positions behind it.

    Both are things the client can check in a browser in thirty seconds, which
    is exactly why they land: the report is describing something they can go
    and look at rather than a number only we can see.
    """
    serp = data.get("serp") or {}
    pos  = data.get("positions") or {}
    rows = pos.get("bands") or []
    if not serp and not rows:
        return ""

    out = ['<section class="block"><h2>'
           + esc(data.get("heading") or "How you appear in search") + "</h2>"]
    if data.get("lede"):
        out.append(f'<p class="lede">{esc(data["lede"])}</p>')

    if serp.get("title") or serp.get("description"):
        out.append('<div class="serp">')
        if serp.get("site") or serp.get("url"):
            out.append('<div class="serp-crumb">'
                       + esc(serp.get("site") or "")
                       + (f'<span>{esc(serp["url"])}</span>' if serp.get("url") else "")
                       + "</div>")
        if serp.get("title"):
            out.append(f'<div class="serp-title">{esc(serp["title"])}</div>')
        if serp.get("description"):
            out.append(f'<div class="serp-desc">{esc(serp["description"])}</div>')
        out.append("</div>")
        # The caveat is ours and always shown: it is a fact about what this
        # preview is, not commentary, and a custom note must not displace it
        # or the client is looking at a mock-up they think is a screenshot.
        caveat = ("Built from your own title and meta description. Google rewrites "
                  "snippets sometimes, so treat this as the starting point.")
        note = serp.get("note")
        out.append(f'<p class="chart-note">{esc(caveat)}</p>')
        if note:
            out.append(f'<p class="verdict">{esc(note)}</p>')

    if rows:
        total = sum(int(num(r.get("count")) or 0) for r in rows)
        peak  = max((int(num(r.get("count")) or 0) for r in rows), default=0)
        out.append('<h3 class="sub-head">Where those rankings sit</h3>')
        out.append('<div class="meters posbands">')
        for r in rows:
            n = int(num(r.get("count")) or 0)
            label = str(r.get("band", ""))
            role = r.get("status") or _band_role(label)
            share = (n / peak) if peak else 0
            out.append(meter_row(label, share, f"{n:,}", role,
                                 r.get("note")))
        out.append("</div>")
        if total:
            out.append(f'<p class="chart-note">{total:,} ranking keywords in total'
                       + (f' · {esc(pos["source"])}' if pos.get("source") else "")
                       + ". The bars compare the bands with each other, not with "
                         "the total.</p>")
        if pos.get("verdict"):
            out.append(f'<p class="verdict">{esc(pos["verdict"])}</p>')
    out.append("</section>")
    return "".join(out)


def _band_role(label):
    """A position band to a colour, by where the clicks actually go."""
    digits = [int(d) for d in re.findall(r"\d+", str(label))] or [999]
    first = digits[0]
    if first <= 3:
        return "good"
    if first <= 10:
        return "warning"
    if first <= 20:
        return "serious"
    return "critical"


def render_anchors(data):
    """
    The words other sites use when they link here.

    Worth a section because anchor text is the one off-page signal a client
    has some influence over, and because the usual finding — almost every link
    says the bare domain name — is both true and fixable.
    """
    rows = [r for r in (data.get("anchors") or []) if isinstance(r, dict)]
    if not rows:
        return ""
    rows = rows[:10]
    peak = max((int(num(r.get("links")) or 0) for r in rows), default=0)
    out = ['<section class="block"><h2>How other sites link to you</h2>']
    if data.get("anchors_lede"):
        out.append(f'<p class="lede">{esc(data["anchors_lede"])}</p>')
    out.append('<table class="anchors"><thead><tr><th scope="col">Anchor text</th>'
               '<th scope="col">Share</th><th scope="col" class="num">Links</th>'
               "</tr></thead><tbody>")
    for r in rows:
        n = int(num(r.get("links")) or 0)
        pct = (n / peak * 100) if peak else 0
        kind = str(r.get("kind", "")).strip().lower()
        role = {"branded": "warning", "bare": "warning", "url": "warning",
                "keyword": "good", "generic": "serious"}.get(kind, "warning")
        out.append(
            f'<tr><th scope="row">{esc(r.get("anchor", ""))}</th>'
            f'<td class="bar-cell"><span class="bar" style="width:{pct:.0f}%;'
            f'background:{STATUS[role]}"></span></td>'
            f'<td class="num">{n:,}</td></tr>'
        )
    out.append("</tbody></table>")
    if data.get("anchors_verdict"):
        out.append(f'<p class="verdict">{esc(data["anchors_verdict"])}</p>')
    out.append("</section>")
    return "".join(out)


def render_sections(sections):
    if not sections:
        return ""
    out = []
    for s in sections:
        sev = str(s.get("severity", "")).strip()
        role = SEVERITY_STATUS.get(sev.lower(), "warning")
        out.append('<section class="block finding">')
        # The heading names the area audited — "Organic keyword visibility",
        # "Backlink profile" — and the finding goes in the first paragraph
        # where there is room to say it properly. A heading that is itself a
        # finding ("Only one of your five priority searches makes your top
        # 15") has to be decoded before it can be read, and a report whose
        # headings need decoding does not look like one that knows its subject.
        heading = s.get("category") or s.get("title", "")
        out.append(
            f'<h2>{esc(heading)}'
            + (f'<span class="sev" style="background:{STATUS[role]};'
               f'color:{"#0b0b0b" if role == "warning" else "#fff"}">{esc(sev)}</span>' if sev else "")
            + "</h2>"
        )
        for key in ("finding", "why"):
            if s.get(key):
                out.append(f"<p>{esc(s[key])}</p>")
        # What we would do about it. This is 6ix speaking rather than
        # reporting, so it is set as a statement in its own right — not a
        # quotation hanging off a coloured rule, which reads like a footnote
        # apologising for itself.
        if s.get("teaser"):
            out.append(f'<p class="action"><span class="action-label">Our recommendation</span>'
                       f'{esc(s["teaser"])}</p>')
        out.append("</section>")
    return "".join(out)


# ── The three blocks that make the report readable ────────────────────────
#
# A reader who does not know what they are holding reads every section
# twice. These are the parts that stop that happening, and they are at the
# top of the document for the same reason.


def render_about(about):
    """
    What this document is, said before the first finding.

    The audit used to open on an executive summary, which assumes the reader
    already knows what an SEO audit is and what we did to produce one. They
    do not. Three or four plain sentences — what we looked at, how, and what
    the rest of the pages contain — cost a third of a page and remove the
    question the reader otherwise carries through the whole report.
    """
    if not about:
        return ""
    body = about.get("body") or about.get("lede") or []
    if isinstance(body, str):
        body = [body]
    out = ['<section class="block about"><h2>'
           + esc(about.get("heading") or "What this report is") + "</h2>"]
    for para in body:
        out.append(f"<p>{esc(para)}</p>")
    covers = about.get("covers") or []
    if covers:
        out.append('<ul class="covers">')
        for row in covers:
            if isinstance(row, dict):
                what = row.get("section") or row.get("what") or ""
                says = row.get("says") or row.get("note") or ""
                out.append(f"<li><strong>{esc(what)}</strong>"
                           + (f" — {esc(says)}" if says else "") + "</li>")
            else:
                out.append(f"<li>{esc(row)}</li>")
        out.append("</ul>")
    out.append("</section>")
    return "".join(out)


# Critical, High and Medium take the severity colours. Low does not: green
# beside a thing we are telling the client to do reads as "this is fine",
# which is the opposite of what the row says. It gets a neutral grey, which
# is also how the reference report sets its least urgent rows.
PRIORITY_ROLE = {"critical": "critical", "high": "serious", "medium": "warning"}
PRIORITY_NEUTRAL = "#8b8a83"


def render_recommendations(rows, lede=None):
    """
    Everything we would do, as a flat list, before any of the evidence.

    Three columns and nothing else: what we'd do, which area it belongs to,
    how urgent it is. A reader who stops after this page still knows what
    they would be buying, and a reader who carries on now knows what each
    later section is building towards.

    It is not a how-to. Each row is the action named, not the method — the
    `name it, don't fix it` line in references/report-template.md is the
    same line here, and a row long enough to execute from has crossed it.
    """
    if not rows:
        return ""
    out = ['<section class="block"><h2>What we would do</h2>']
    out.append(f'<p class="lede">{esc(lede)}</p>' if lede else
               '<p class="lede">Every recommendation in this report, in one list. '
               'The pages after it are the evidence behind each one.</p>')
    out.append('<table class="scorecard recs"><thead><tr>'
               '<th scope="col">What we would do</th>'
               '<th scope="col">Area</th>'
               '<th scope="col">Priority</th></tr></thead><tbody>')
    for r in rows:
        pri = str(r.get("priority", "")).strip()
        role = PRIORITY_ROLE.get(pri.lower())
        bg = STATUS[role] if role else PRIORITY_NEUTRAL
        ink = "#0b0b0b" if role == "warning" else "#fff"
        out.append(
            f'<tr><th scope="row">{esc(r.get("action", ""))}</th>'
            f'<td class="verdict-cell">{esc(r.get("area", ""))}</td>'
            + (f'<td><span class="sev" style="background:{bg};color:{ink}">'
               f'{esc(pri)} priority</span></td>' if pri else "<td></td>")
            + "</tr>"
        )
    out.append("</tbody></table></section>")
    return "".join(out)


# A check's outcome, as a mark the reader reads without a legend.
CHECK_MARKS = {
    "pass": ("✓", "good"),
    "fail": ("✕", "critical"),
    "warn": ("!", "warning"),
    "info": ("i", "info"),
}


def render_evidence(evidence):
    """
    The actual thing we read off the site, in a box, verbatim.

    This is the part that makes a check checkable. "Your title is too long"
    is an assertion; the title itself, with its character count beside it,
    is something the reader can confirm in their own page source — and a
    reader who confirms one finding believes the next forty.

    Three shapes, because the evidence comes in three shapes:
      "A string"                       → one line
      [{"label": …, "value": …}, …]    → a label/value list
      {"columns": [...], "rows": [[…]]} → a table, headers and all
    """
    if not evidence:
        return ""
    if isinstance(evidence, str):
        return f'<div class="evidence"><p class="ev-line">{esc(evidence)}</p></div>'

    if isinstance(evidence, dict) and evidence.get("columns"):
        cols = evidence["columns"]
        head = "".join(f'<th scope="col">{esc(c)}</th>' for c in cols)
        body = []
        for row in evidence.get("rows") or []:
            cells = row if isinstance(row, (list, tuple)) else [row.get(c, "") for c in cols]
            body.append("<tr>" + "".join(f"<td>{esc(c)}</td>" for c in cells) + "</tr>")
        return ('<div class="evidence"><table class="ev-table"><thead><tr>'
                + head + "</tr></thead><tbody>" + "".join(body) + "</tbody></table></div>")

    rows = evidence if isinstance(evidence, list) else [evidence]
    out = ['<div class="evidence"><dl class="ev-list">']
    for row in rows:
        if isinstance(row, dict):
            out.append(f'<dt>{esc(row.get("label", ""))}</dt>'
                       f'<dd>{esc(row.get("value", ""))}</dd>')
        else:
            out.append(f'<dd class="ev-line solo">{esc(row)}</dd>')
    out.append("</dl></div>")
    return "".join(out)


def render_check(item):
    """One check: the thing, the mark, what it is, the evidence, why it matters."""
    state = str(item.get("state", "info")).strip().lower()
    mark, role = CHECK_MARKS.get(state, CHECK_MARKS["info"])
    colour = STATUS.get(role, "#6f6e68") if role != "info" else "#6f6e68"
    out = ['<div class="check">',
           '<div class="check-head">',
           f'<h3>{esc(item.get("name", ""))}</h3>',
           f'<span class="mark" style="color:{colour}" '
           f'aria-label="{esc(state)}">{mark}</span>',
           "</div>"]
    if item.get("says"):
        out.append(f'<p class="check-says">{esc(item["says"])}</p>')
    out.append(render_evidence(item.get("evidence")))
    if item.get("why"):
        out.append(f'<p class="check-why">{esc(item["why"])}</p>')
    out.append("</div>")
    return "".join(out)


def render_checks(groups):
    """
    The body of the report: every check we ran, grouped by area.

    One shape, repeated. The heading names the thing checked — "Title Tag",
    "Local Business Schema", "Website Load Speed" — never the finding, so
    the reader can scan the left edge for the subject and the right edge for
    the mark, and stop at the ones that matter to them. A heading that is
    itself a finding ("Your title tags are too long on 12 pages") has to be
    read before it can be skipped, which is the opposite of what a heading
    is for.
    """
    if not groups:
        return ""
    out = []
    for g in groups:
        if not isinstance(g, dict):
            continue
        items = [i for i in (g.get("items") or []) if isinstance(i, dict)]
        if not items:
            continue
        out.append('<section class="block checks-block">')
        score = num(g.get("score"))
        grade = letter_grade(score) if score is not None else ""
        out.append(f'<h2>{esc(g.get("group", ""))}'
                   + (f'<span class="grade-chip" style="border-color:{STATUS[status_for_score(score)]}">'
                      f'{esc(grade)}</span>' if grade else "")
                   + "</h2>")
        if g.get("lede"):
            out.append(f'<p class="lede">{esc(g["lede"])}</p>')
        out.append('<div class="checks">')
        for item in items:
            out.append(render_check(item))
        out.append("</div>")
        if g.get("verdict"):
            out.append(f'<p class="verdict">{esc(g["verdict"])}</p>')
        out.append("</section>")
    return "".join(out)


STYLE = """
/* A report, not a web page.
   White only, on purpose: this is printed, emailed and turned into a PDF, and
   a dark background is wrong in every one of those. No cards either — boxed
   sections make a document look like a dashboard, and a dashboard does not
   read as a considered opinion. Sections are separated by space and a rule,
   the way a report is. */
:root{
  color-scheme: light;
  --page:#ffffff; --surface:#ffffff; --ink:#111111; --ink-2:#44443f; --muted:#6f6e68;
  --grid:#e4e2dc; --axis:#b9b7ad; --border:#ddd9cf; --rule:#111111; --gauge-track:#eceae4;
  --series-1:#257de0; --series-2:#eb6834; --series-3:#1baf7a; --series-4:#6a4ce2;
}
*{box-sizing:border-box}
html{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{margin:0;background:var(--page);color:var(--ink);
  font:16px/1.7 -apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;
  -webkit-font-smoothing:antialiased}
.sheet{max-width:780px;margin:0 auto;padding:56px 32px 64px}

/* ── cover ── */
header.cover{margin-bottom:44px}
.eyebrow{font-size:11px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:var(--muted)}
h1{font-size:clamp(30px,5vw,42px);line-height:1.12;margin:14px 0 10px;letter-spacing:-.025em;font-weight:700}
.sub{color:var(--ink-2);font-size:15px;margin:0}
.cover-rule{height:3px;background:var(--rule);margin:22px 0 0;width:64px}

/* ── sections: rule, heading, prose ── */
.block{margin:0 0 40px;padding:0;background:none;border:0}
.block + .block{border-top:1px solid var(--border);padding-top:34px}
h2{font-size:21px;margin:0 0 16px;letter-spacing:-.015em;font-weight:700;
  display:flex;align-items:center;gap:12px;flex-wrap:wrap;line-height:1.3}
h3{font-size:15px;margin:0 0 10px;font-weight:700}
.lede{color:var(--ink-2);font-size:14.5px;margin:0 0 18px}
p{margin:0 0 14px}
p:last-child{margin-bottom:0}
.verdict{color:var(--ink-2);font-size:14.5px;margin:12px 0 0}
.sev{font-size:10.5px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;
  padding:3px 9px;border-radius:3px;white-space:nowrap}

/* What we would do: our recommendation, stated plainly. */
.action{margin:16px 0 0;padding:16px 18px;background:#f7f6f3;border-left:3px solid var(--rule)}
.action-label{display:block;font-size:10.5px;font-weight:700;letter-spacing:1.2px;
  text-transform:uppercase;color:var(--muted);margin-bottom:5px}

/* ── score ── */
.score-row{display:flex;gap:32px;align-items:center;flex-wrap:wrap}
.score-row .prose{flex:1 1 320px;min-width:280px}
.gauge-wrap{text-align:center;flex:0 0 auto}
.gauge-value{font-size:40px;font-weight:700;fill:var(--ink)}
.gauge-of{font-size:11px;fill:var(--muted);letter-spacing:.4px}
.gauge-label{font-size:13px;font-weight:600;margin-top:2px}
.gauge-caption{font-size:11.5px;color:var(--muted);max-width:190px;margin:2px auto 0;line-height:1.45}

/* ── tiles ── */
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:0;margin-bottom:34px;
  border-top:1px solid var(--border);border-bottom:1px solid var(--border)}
.tile{padding:18px 20px 18px 0}
.tile + .tile{padding-left:20px;border-left:1px solid var(--border)}
.tile.wide{margin-top:14px;border:0;padding-left:0}
.tile-value{font-size:30px;font-weight:700;line-height:1.05;letter-spacing:-.02em}
.tile.bad .tile-value{color:#c0392b}
.tile.good .tile-value{color:#0a8a0a}
.tile-label{font-size:13px;color:var(--ink-2);margin-top:6px;line-height:1.45}
.tile-note{font-size:11.5px;color:var(--muted);margin-top:5px}

/* ── scorecard table ── */
table.scorecard{width:100%;border-collapse:collapse;font-size:14px}
table.scorecard th,table.scorecard td{text-align:left;padding:11px 12px 11px 0;
  border-bottom:1px solid var(--border);vertical-align:top}
table.scorecard thead th{font-size:10.5px;letter-spacing:1px;text-transform:uppercase;
  color:var(--muted);font-weight:700;border-bottom:2px solid var(--rule);padding-bottom:8px}
table.scorecard th[scope=row]{font-weight:700;width:30%}
table.scorecard .verdict-cell{color:var(--ink-2);font-size:13.5px;line-height:1.6}
table.scorecard .num{text-align:right;font-variant-numeric:tabular-nums;font-weight:700;
  padding-right:0;width:64px}
/* A URL in a table cell: long, unbreakable, and it will push the row off the
   page unless it is told it may wrap mid-string. */
table.scorecard .onpage-url{font-size:12px;color:var(--muted);word-break:break-all;
  max-width:230px}

/* ── meters (speed only) ── */
.meters{display:flex;flex-direction:column;gap:2px}
.meter{display:grid;grid-template-columns:1fr 170px 92px;gap:14px;align-items:center;padding:9px 0}
.meter-name{font-size:14px;font-weight:600}
.meter-note{display:block;font-size:11.5px;font-weight:400;color:var(--muted)}
.meter-track{height:8px;border-radius:5px;background:var(--gauge-track);overflow:hidden}
.meter-fill{height:100%;border-radius:5px}
.meter-figure{font-size:14px;font-weight:700;text-align:right;font-variant-numeric:tabular-nums}
.speed-grid{display:flex;gap:32px;align-items:center;flex-wrap:wrap}
.speed-meters{flex:1 1 360px;min-width:300px}
.gap-note{font-size:13px;color:var(--ink-2);background:#f7f6f3;border-left:3px solid var(--border);
  padding:12px 14px;margin-top:14px}

/* ── rank grid ── */
.rgrid-legend{margin:0 0 20px;gap:10px 18px;font-size:12px}
.rgrid-legend strong{color:var(--ink);font-variant-numeric:tabular-nums}
.grids{display:grid;grid-template-columns:repeat(auto-fit,minmax(272px,1fr));gap:26px}
.grid-card{min-width:0;max-width:430px}
.grid-card.compare{max-width:none;grid-column:1/-1}
.grid-card.compare .grid-meters{max-width:460px}
.versus{display:flex;gap:24px;flex-wrap:wrap;align-items:flex-start;margin-bottom:4px}
.vs-col{margin:0;min-width:0}
.vs-name{font-size:12.5px;font-weight:700;margin-bottom:7px;display:flex;align-items:center;gap:7px}
.vs-finding{font-size:13.5px;color:var(--ink-2);margin:12px 0 0}
.vs-finding strong{color:var(--ink);font-variant-numeric:tabular-nums}
.grid-kw{font-size:14.5px;margin:0 0 10px;letter-spacing:-.01em}
.grid-kw::before{content:"“"}
.grid-kw::after{content:"”"}
.rgrid-figure{margin:0 0 10px}
.rgrid{max-width:100%;height:auto;display:block;border:1px solid var(--border);border-radius:6px}
.rcell{font-size:11px;font-weight:700;fill:#0b0b0b;font-variant-numeric:tabular-nums}
.rcell-absent{fill:var(--ink-2);font-weight:400}
.grid-meters .meter{grid-template-columns:1fr 100px 74px;gap:10px;padding:5px 0}
.grid-meters .meter-name{font-size:12.5px;font-weight:500}
.grid-meters .meter-figure{font-size:12.5px}
/* ── search presence ── */
.sub-head{font-size:14px;font-weight:700;margin:26px 0 12px}
.serp{border:1px solid var(--border);border-radius:8px;padding:16px 18px;background:#fbfaf8;
  max-width:600px}
.serp-crumb{font-size:12.5px;color:var(--ink-2);margin-bottom:3px}
.serp-crumb span{display:block;color:var(--muted);font-size:11.5px}
.serp-title{font-size:19px;color:#1a0dab;line-height:1.3;margin:2px 0 4px}
.serp-desc{font-size:13px;color:#4d5156;line-height:1.58}
.posbands .meter{grid-template-columns:118px 1fr 74px;gap:14px}
.posbands .meter-name{font-variant-numeric:tabular-nums}
/* ── anchors ── */
table.anchors{width:100%;border-collapse:collapse;font-size:13.5px}
table.anchors th,table.anchors td{text-align:left;padding:9px 12px 9px 0;
  border-bottom:1px solid var(--border);vertical-align:middle}
table.anchors thead th{font-size:10.5px;letter-spacing:1px;text-transform:uppercase;
  color:var(--muted);font-weight:700;border-bottom:2px solid var(--rule)}
table.anchors th[scope=row]{font-weight:600;width:46%;word-break:break-word}
table.anchors .num{text-align:right;font-variant-numeric:tabular-nums;font-weight:700;
  width:68px;padding-right:0}
.bar-cell{width:34%}
.bar{display:block;height:9px;border-radius:5px;min-width:3px}
.gauge-grade{font-size:22px;font-weight:700;letter-spacing:.5px}
.grid-avg{font-size:12.5px;color:var(--ink-2);margin:12px 0 0}
.grid-avg strong{font-size:15px;color:var(--ink);font-variant-numeric:tabular-nums}
.map-link{font-size:12.5px;margin:8px 0 0}
.map-link a{color:var(--series-2)}

/* ── what this report is ── */
.about p{font-size:15px}
ul.covers{margin:14px 0 0;padding:0;list-style:none}
ul.covers li{font-size:14px;color:var(--ink-2);padding:7px 0 7px 0;
  border-top:1px solid var(--border);line-height:1.55}
ul.covers li strong{color:var(--ink)}

/* ── the recommendations list ── */
table.recs th[scope=row]{width:54%;font-weight:600;line-height:1.5}
table.recs td:last-child{width:120px;text-align:right;padding-right:0}

/* ── checks: the repeated atom ──
   Heading left, mark right, one sentence of state, the evidence verbatim,
   one sentence on why the thing matters. Same shape every time, so the
   reader learns it once and then skims. */
.checks{display:block}
.check{padding:18px 0;border-top:1px solid var(--border)}
.check:first-child{border-top:0;padding-top:4px}
.check-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px}
.check-head h3{margin:0;font-size:15.5px;font-weight:700;letter-spacing:-.01em}
.mark{font-size:20px;line-height:1;font-weight:700;flex:0 0 auto;padding-top:1px}
.check-says{margin:7px 0 0;font-size:14.5px;color:var(--ink-2);line-height:1.6}
.check-why{margin:10px 0 0;font-size:13px;color:var(--muted);line-height:1.6}
.evidence{margin:12px 0 0;border:1px solid var(--border);border-radius:6px;
  background:#fbfaf8;padding:10px 14px;overflow-x:auto}
.ev-line{margin:0;font-size:13px;line-height:1.55;word-break:break-word}
dl.ev-list{margin:0;display:grid;grid-template-columns:auto 1fr;gap:4px 18px;font-size:13px}
dl.ev-list dt{color:var(--muted);white-space:nowrap}
dl.ev-list dd{margin:0;color:var(--ink);word-break:break-word;
  font-variant-numeric:tabular-nums}
dl.ev-list dd.solo{grid-column:1/-1}
table.ev-table{width:100%;border-collapse:collapse;font-size:12.5px}
table.ev-table th{text-align:left;font-size:10px;letter-spacing:.9px;text-transform:uppercase;
  color:var(--muted);font-weight:700;padding:2px 14px 6px 0;border-bottom:1px solid var(--border)}
table.ev-table td{padding:6px 14px 6px 0;vertical-align:top;line-height:1.5;
  border-bottom:1px solid var(--border)}
table.ev-table tr:last-child td{border-bottom:0}
.grade-chip{font-size:14px;font-weight:700;letter-spacing:.5px;padding:2px 10px;
  border:2px solid var(--border);border-radius:14px;line-height:1.5}

/* ── chart ── */
.chart-figure{margin:0}
.chart{max-width:100%;height:auto;display:block}
.grid{stroke:var(--grid);stroke-width:1}
.tick{font-size:11px;fill:var(--muted)}
.line{stroke-width:2;stroke-linejoin:round;stroke-linecap:round}
.line.emph{stroke-width:3.5}
.dot{stroke:#ffffff;stroke-width:2}
.endlabel{font-size:12px;fill:var(--ink)}
.endvalue{font-size:11px;fill:var(--muted);font-variant-numeric:tabular-nums}
.leader{stroke:var(--axis);stroke-width:1}
.legend{display:flex;flex-wrap:wrap;gap:14px;margin-top:12px;font-size:12.5px;color:var(--ink-2)}
.legend-item{display:inline-flex;align-items:center;gap:6px}
.swatch{width:11px;height:11px;border-radius:2px;display:inline-block}
.you-tag{font-size:10px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:var(--muted)}
.chart-note{font-size:11.5px;color:var(--muted);margin:8px 0 0}

@media print{
  .sheet{max-width:none;padding:0}
  .block,.tile,.grid-card{break-inside:avoid}
  h2{break-after:avoid}
  .block{margin-bottom:30px}
}
@media (max-width:620px){
  .sheet{padding:36px 16px 48px}
  .meter{grid-template-columns:1fr 84px;row-gap:6px}
  .meter-track{grid-column:1/-1;order:3}
  .grid-meters .meter{grid-template-columns:1fr 74px;row-gap:6px}
  .posbands .meter{grid-template-columns:1fr 64px;row-gap:4px}
  table.anchors th[scope=row]{width:auto}
  .bar-cell{display:none}
  .tile + .tile{padding-left:0;border-left:0;border-top:1px solid var(--border)}
  table.scorecard th[scope=row]{width:auto}
  table.recs th[scope=row]{width:auto}
  dl.ev-list{grid-template-columns:1fr}
  dl.ev-list dt{margin-top:6px}
}
"""


def build(data):
    client = data.get("client") or {}
    name = client.get("name") or client.get("domain") or "This site"
    title = f"SEO audit — {name}"

    parts = [
        "<!doctype html><html lang=\"en-CA\"><head><meta charset=\"utf-8\">",
        '<meta name="viewport" content="width=device-width,initial-scale=1">',
        f"<title>{esc(title)}</title>",
        f"<style>{STYLE}</style>",
        "</head><body><div class=\"sheet\">",
        '<header class="cover">',
        f'<div class="eyebrow">SEO Audit · {esc(client.get("prepared_by") or "6ix Developers")}</div>',
        f"<h1>{esc(name)}</h1>",
        '<p class="sub">'
        + esc(" · ".join([b for b in (client.get("domain"), client.get("market")) if b]))
        + "</p>"
        + (f'<p class="sub">Prepared {esc(client["date"])}</p>' if client.get("date") else "")
        + '<div class="cover-rule"></div></header>',
    ]

    # Before anything is scored: what this document is. The reader has not
    # commissioned an audit before and does not know what one contains, and
    # a report that opens on a 62/100 asks them to judge a number whose
    # subject they have not been told yet.
    parts.append(render_about(data.get("about")))

    # Executive summary, led by the score, because it is the one number a
    # skimming reader takes away.
    health = data.get("health") or {}
    summary = data.get("summary") or []
    if health.get("score") is not None or summary:
        parts.append('<section class="block"><h2>Executive summary</h2><div class="score-row">')
        if health.get("score") is not None:
            parts.append(gauge(health["score"], label="SEO Health Score",
                               caption=health.get("note")))
        parts.append('<div class="prose">')
        for para in (summary if isinstance(summary, list) else [summary]):
            parts.append(f"<p>{esc(para)}</p>")
        parts.append("</div></div></section>")

    parts.append(render_headlines(data.get("headlines")))

    # Everything we would do, in one list, before any of the evidence. A
    # reader who stops here still knows what they would be buying.
    recs = data.get("recommendations") or {}
    if isinstance(recs, list):
        recs = {"rows": recs}
    parts.append(render_recommendations(recs.get("rows"), recs.get("lede")))

    parts.append(render_scorecard(data.get("scorecard")))

    parts.append(render_search_presence(data))

    comp = data.get("competitors")
    if comp:
        chart = line_chart(comp)
        if chart:
            parts.append('<section class="block"><h2>Competitor Analysis</h2>')
            if comp.get("lede"):
                parts.append(f'<p class="lede">{esc(comp["lede"])}</p>')
            parts.append(chart)
            if comp.get("verdict"):
                parts.append(f'<p class="verdict">{esc(comp["verdict"])}</p>')
            parts.append("</section>")

    parts.append(render_local(data.get("local")))
    parts.append(render_speed(data.get("speed")))
    parts.append(render_onpage(data.get("onpage")))
    parts.append(render_anchors(data))
    parts.append(render_checks(data.get("checks")))
    parts.append(render_sections(data.get("sections")))
    # The two plans sit at the bottom, immediately before the closing. They
    # are what the reader chooses between once they have read the findings;
    # placed earlier they interrupt the evidence with a price list that has
    # no prices in it.
    parts.append(render_plans(data.get("plans")))

    closing = data.get("closing") or {}
    if closing:
        parts.append('<section class="block"><h2>'
                     + esc(closing.get("heading") or "What we would do about it")
                     + "</h2>")
        for key in ("body", "service", "next_step"):
            if closing.get(key):
                cls = ' class="teaser"' if key == "next_step" else ""
                parts.append(f"<p{cls}>{esc(closing[key])}</p>")
        parts.append("</section>")

    if data.get("footer"):
        parts.append("<footer>" + esc(data["footer"]) + "</footer>")

    parts.append("</div></body></html>")
    return "".join(p for p in parts if p)


def main():
    ap = argparse.ArgumentParser(description="Render an audit JSON file as a self-contained HTML report.")
    ap.add_argument("audit", help="Path to the audit JSON file.")
    ap.add_argument("-o", "--out", help="Where to write the HTML (default: alongside the JSON).")
    args = ap.parse_args()

    src = Path(args.audit)
    try:
        data = json.loads(src.read_text(encoding="utf-8"))
    except FileNotFoundError:
        print(f"No such file: {src}", file=sys.stderr)
        return 2
    except json.JSONDecodeError as exc:
        print(f"{src} is not valid JSON: {exc}", file=sys.stderr)
        return 2

    if not isinstance(data, dict) or not data.get("client"):
        print("The audit file needs at least a `client` object (name, domain, date).", file=sys.stderr)
        return 2

    out = Path(args.out) if args.out else src.with_suffix(".html")
    out.write_text(build(data), encoding="utf-8")
    print(f"Wrote {out} ({out.stat().st_size:,} bytes)")

    missing = [k for k in ("health", "scorecard", "sections", "closing") if not data.get(k)]
    if missing:
        print("Sections absent from the audit file, so absent from the report: "
              + ", ".join(missing))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
