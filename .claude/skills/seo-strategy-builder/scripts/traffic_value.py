#!/usr/bin/env python3
"""
What the traffic this plan targets would cost to buy.

    python scripts/traffic_value.py keywords.csv --clicks 300
    python scripts/traffic_value.py keywords.csv --clicks 300 --priority 1

WHY THIS IS A SCRIPT AND NOT A SENTENCE YOU WRITE.

The objectives section is where a client decides whether a year of work was
worth thirty thousand dollars, and a count of keywords does not answer that.
What answers it is the one price they already know: what Google Ads charges
for the same clicks.

But a dollar figure is the most dangerous number in the document. A strategy
has already gone out of this repository claiming a ranking nobody measured;
a made-up money figure is worse, because it is the number a client takes to
their accountant. So the figure is computed here, from the keyword set's own
CPC column, and `check_strategy_doc.py` refuses a cost claim that is not
accompanied by the words that make it checkable.

THE ARITHMETIC, AND WHY IT IS THIS AND NOT SOMETHING CLEVERER.

    monthly cost = (clicks this plan targets) x (volume-weighted CPC)

That is deliberately the simplest defensible form. The obvious alternative
models a click-through rate per ranking position and multiplies out the
search volume — and every version of that invents a CTR curve, which is a
second unverifiable number stacked on the first. The click target is already
in the objectives table and is already something we are held to. Using it
means the cost figure rests on a commitment we have made rather than on a
model of how search results behave.

WHAT THIS IS NOT. It is not revenue, not leads, not a return, and not a
projection about the client's business. It is a market price: what the
advertising auction currently charges for a click on these keywords. That
distinction is the whole reason it is allowed at all under the no-ROI rule
in seo-content-production/references/house-standards.md section 12. Say
"would cost", never "is worth" and never "would earn".
"""
import argparse
import csv
import math
import sys
from pathlib import Path


def money(raw):
    """A CPC cell to a float, or None. '$1.42', '1.42', '' and 'n/a' all work."""
    if raw is None:
        return None
    s = str(raw).strip().replace("$", "").replace(",", "")
    if not s or s.lower() in {"n/a", "na", "-", "—", "none"}:
        return None
    try:
        v = float(s)
    except ValueError:
        return None
    return v if v >= 0 else None


def volume(raw):
    if raw is None:
        return None
    s = str(raw).strip().replace(",", "").replace("~", "")
    s = s.split()[0] if s else s
    try:
        v = float(s)
    except ValueError:
        return None
    return v if v >= 0 else None


def column(header, *names):
    low = [h.strip().lower() for h in header]
    for want in names:
        for i, h in enumerate(low):
            if h == want or h.replace(".", "") == want.replace(".", ""):
                return i
    # Looser: a header that merely contains the word.
    for want in names:
        for i, h in enumerate(low):
            if want in h:
                return i
    return None


def round_money(v):
    """
    Round hard, and upward in significance, never to a false precision.

    $7,412.88 prints as $7,400. The input is an estimate of an auction
    price; four significant figures claims an accuracy nobody has, and
    `check_strategy_doc.py` flags that separately as false precision.
    """
    if v is None:
        return None
    if v >= 10000:
        return int(round(v / 500.0) * 500)
    if v >= 1000:
        return int(round(v / 100.0) * 100)
    if v >= 100:
        return int(round(v / 10.0) * 10)
    return int(round(v))


def main():
    ap = argparse.ArgumentParser(
        description="What the clicks this plan targets would cost through Google Ads.")
    ap.add_argument("csv", help="The website keyword set, with a CPC column.")
    ap.add_argument("--clicks", type=float, required=True,
                    help="Monthly clicks the objectives table targets.")
    ap.add_argument("--priority", default="",
                    help="Only count keywords at this priority (e.g. 1).")
    ap.add_argument("--currency", default="$")
    args = ap.parse_args()

    path = Path(args.csv)
    if not path.exists():
        print(f"No such file: {path}", file=sys.stderr)
        return 2

    with path.open(newline="", encoding="utf-8-sig") as fh:
        rows = list(csv.reader(fh))
    if len(rows) < 2:
        print(f"{path} has no rows under its header.", file=sys.stderr)
        return 2

    header, body = rows[0], rows[1:]
    i_kw = column(header, "keyword", "search term")
    i_cpc = column(header, "cpc", "cost per click")
    i_vol = column(header, "est. msv", "est msv", "msv", "monthly searches", "volume")
    i_pri = column(header, "priority")

    if i_cpc is None:
        print("No CPC column in " + str(path) + ".", file=sys.stderr)
        print(file=sys.stderr)
        print("Add one from Ahrefs Keywords Explorer and re-run. Without it there is "
              "no cost figure, and a cost figure is not something to estimate by hand "
              "— see the note at the top of this script.", file=sys.stderr)
        return 2
    if i_vol is None:
        print("No search-volume column in " + str(path) + ". The CPC has to be "
              "weighted by volume, or one obscure expensive keyword sets the price "
              "for the whole plan.", file=sys.stderr)
        return 2

    kept, skipped_pri, no_cpc = [], 0, []
    for r in body:
        if not r or len(r) <= max(i_cpc, i_vol):
            continue
        if args.priority and i_pri is not None and len(r) > i_pri:
            if str(r[i_pri]).strip() != str(args.priority).strip():
                skipped_pri += 1
                continue
        cpc, vol = money(r[i_cpc]), volume(r[i_vol])
        name = r[i_kw].strip() if i_kw is not None and len(r) > i_kw else "(unnamed)"
        if vol is None or vol <= 0:
            continue
        if cpc is None:
            # Counted and named, never quietly treated as free. A keyword with
            # no CPC pulls the average DOWN if it is scored as zero, which
            # makes the plan look cheaper to buy than it is — an error in the
            # direction that flatters us.
            no_cpc.append(name)
            continue
        kept.append((name, vol, cpc))

    if not kept:
        print("No keyword in that file has both a volume and a CPC.", file=sys.stderr)
        return 2

    total_vol = sum(v for _n, v, _c in kept)
    weighted = sum(v * c for _n, v, c in kept) / total_vol
    cost = args.clicks * weighted

    cur = args.currency
    print(f"Keywords counted:        {len(kept)}"
          + (f"  (priority {args.priority} only)" if args.priority else ""))
    if skipped_pri:
        print(f"Skipped, other priority: {skipped_pri}")
    if no_cpc:
        print(f"Skipped, no CPC:         {len(no_cpc)}  "
              f"({', '.join(no_cpc[:4])}{', …' if len(no_cpc) > 4 else ''})")
        print("                         Counting these as free would make the plan "
              "look cheaper to buy than it is.")
    print(f"Combined monthly searches: {int(round(total_vol)):,}")
    print(f"Volume-weighted CPC:       {cur}{weighted:.2f}")
    print(f"Clicks targeted per month: {int(round(args.clicks)):,}")
    print()
    print(f"COST TO BUY THE SAME TRAFFIC: about {cur}{round_money(cost):,} a month")
    print(f"                              about {cur}{round_money(cost * 12):,} a year")
    print()
    print("Write it as a cost, never as a return. The sentence this supports:")
    print()
    print(f"  Reaching the {int(round(args.clicks)):,} clicks a month this plan targets")
    print(f"  would cost approximately {cur}{round_money(cost):,} a month through Google")
    print(f"  Ads, at the advertised cost per click for these keywords.")
    print()
    print("Rules on that sentence, from document-assembly.md:")
    print("  * It is an estimate, it says so, and it is rounded. Done above.")
    print("  * It is the cost of BUYING the traffic. Not revenue, not leads, not a")
    print("    return — those are projections about the client's business and we")
    print("    do not make them.")
    print("  * It appears once, in the objectives section. Not in the summary too.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
