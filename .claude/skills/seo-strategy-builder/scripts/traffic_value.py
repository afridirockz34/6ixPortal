#!/usr/bin/env python3
"""
What the traffic is worth in Google Ads money — Ahrefs' figure, not ours.

    python scripts/traffic_value.py --today 1306 --rival 1830000 \
        --rival-name "T-Shirt Elephant"

THE NUMBER COMES FROM AHREFS. `site-explorer-metrics` returns `org_cost`:
what a site's current organic traffic would cost to buy through Google Ads.
It is in USD CENTS, which is the only thing about it that catches people out.

    mcp__Ahrefs__site-explorer-metrics(target="donkeytees.ca",
                                       mode="subdomains", country="ca",
                                       date="<today>")
    -> {"org_cost": 1306, ...}        = $13.06 a month

Run it for the client and for one named competitor. That is the whole
calculation: two numbers Ahrefs already computed, divided by a hundred.

WHY THIS SCRIPT STOPPED DOING ARITHMETIC. It used to take the keyword set's
CPC column, weight it by search volume, and multiply by a click target. All
of that was defensible and none of it was necessary — the client's words
were "I don't want any complicated numbers", and he is right twice over. A
figure we computed is a figure we have to defend; a figure Ahrefs computed
is one the client can check in Ahrefs. The less of it is ours, the better.

WHAT IT IS NOT. Not revenue, not leads, not a return, not a projection about
their business. It is what the advertising auction charges for the same
visits. Say "would cost to buy", never "is worth" and never "would earn" —
check_strategy_doc.py refuses the second kind.
"""
import argparse


def dollars(cents):
    return (cents or 0) / 100.0


def rounded(v):
    """Round hard. Nobody can defend the cents on an estimate of an auction."""
    if v >= 10000:
        return f"${int(round(v / 500.0) * 500):,}"
    if v >= 1000:
        return f"${int(round(v / 100.0) * 100):,}"
    if v >= 100:
        return f"${int(round(v / 10.0) * 10):,}"
    if v >= 10:
        return f"${int(round(v)):,}"
    return f"${v:.2f}"


def main():
    ap = argparse.ArgumentParser(
        description="Turn Ahrefs org_cost into the sentence the objectives use.")
    ap.add_argument("--today", type=float, required=True,
                    help="The client's org_cost from site-explorer-metrics, IN CENTS.")
    ap.add_argument("--rival", type=float,
                    help="A named competitor's org_cost, in cents.")
    ap.add_argument("--rival-name", default="the competitor")
    ap.add_argument("--client-name", default="the site")
    args = ap.parse_args()

    me = dollars(args.today)
    print(f"{args.client_name}: traffic worth {rounded(me)} a month in Google Ads money")
    if args.rival is not None:
        them = dollars(args.rival)
        print(f"{args.rival_name}: {rounded(them)} a month")
        print()
        print("The sentence:")
        print()
        print(f"  The visits {args.client_name} gets from Google today would cost about")
        print(f"  {rounded(me)} a month to buy through Google Ads. {args.rival_name}'s")
        print(f"  would cost about {rounded(them)}. That gap is what this plan goes after.")
    else:
        print()
        print("The sentence:")
        print()
        print(f"  The visits {args.client_name} gets from Google today would cost about")
        print(f"  {rounded(me)} a month to buy through Google Ads.")
    print()
    print("Rules, from document-assembly.md:")
    print("  * Ahrefs' own figure, rounded, and said to be an estimate.")
    print("  * A COST to buy. Never worth, earns, returns, or a lead count.")
    print("  * Once, in the objectives. Not in the summary as well.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
