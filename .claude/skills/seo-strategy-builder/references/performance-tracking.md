# Performance tracking: snapshots and projections

The engagement doesn't end when the strategy is delivered. Step 5 is a
recurring check — bi-weekly monitoring, a monthly report — and step 6 is
another round of changes based on what it found. That check is only worth
anything if there's something to compare against, which is what this part of
the portal stores.

Two kinds of record, and the distinction matters:

- A **snapshot** is what the client's numbers actually were at a point in time.
  One per client per week, captured automatically.
- A **projection** is what a strategy said those numbers would be by a given
  date. Written when a strategy is approved.

Without projections, a check can only say the number moved. With them, it can
say whether we're where we told the client we'd be — which is the question they
actually have.

---

## The tools

Look for these in the session's tool list alongside the rest of the portal
connector (search for them if they're deferred). All three take a `client_id`
from `list_clients`.

### `check_performance` — the read for any review

Returns the whole comparison in one call: current value, baseline, previous
check, the projection that was due, percentage changes, and a per-metric
status. This is the first call for "check current performance for [client]",
"how are they doing", a bi-weekly review, or a monthly report.

It takes an optional `as_of` (`YYYY-MM-DD`) to judge projections against an
earlier date — useful for writing a report covering last month rather than
today.

### `capture_performance_snapshot` — take one on demand

Snapshots happen on their own each period, so most of the time you don't need
this. Call it in one specific situation that matters: **at the moment a
strategy is approved**, so the baseline is genuinely "where they were when we
started" rather than wherever they happened to be the first time a scheduled
capture ran.

Calling it twice in the same week refreshes that week instead of adding a
duplicate, so there's no harm in an extra call. Needs a write-scoped token.

If it returns `nothing_to_capture`, the client has no active services — normal
for a prospect who hasn't signed yet. There's nothing to measure, so don't
treat it as an error to work around.

### `save_strategy_projections` — record what the strategy commits to

Call this when a strategy is approved, with the targets the strategy actually
argues for. Each row is a `metric_key`, a `target_date` (`YYYY-MM-DD`) and a
`projected_value`, plus an optional one-line `note` on what drives it. Pass
`artifact_id` if the strategy was saved with `save_client_artifact`, so a later
check can point at the document the target came from.

Re-running the strategy supersedes an earlier target for the same metric and
date rather than stacking a second one, so a revised strategy can be saved
without cleaning up after the old one.

Malformed rows come back in `rejected` with a reason instead of being guessed
at. If something is rejected, fix it or drop it — don't substitute a round
number to make the call succeed.

---

## Metric keys

Only these keys are tracked, and only for services the client actually has. A
projection against any other key will store but never be compared, because
nothing captures it.

| Key | What it is | Better when |
|---|---|---|
| `organic_visitors` | Organic visitors per month | higher |
| `keywords_page1` | Keywords ranking on page 1 | higher |
| `keywords_tracked` | Keywords under tracking | higher |
| `seo_avg_position` | Average ranking position | **lower** |
| `onpage_issues` | On-page issues outstanding | **lower** |
| `page_load_ms` | Milliseconds to first render | **lower** |

## Sending figures back: they go to the advisor, not the customer

`propose_metrics` is how a figure you have read reaches the portal. It does
**not** put a number on the customer's dashboard. It puts it in front of the
advisor who answers for that client, beside whatever the integrations say, and
they accept it and set the target. Accepting is what moves it onto the stat
cards.

That is the design rather than a formality, and it has a practical
consequence: **propose freely.** You do not need to decide whether a figure is
dashboard-ready — the review step is where that is decided, and a figure you
withheld because you were unsure is a figure nobody saw.

Three fields are not optional:

- **`period_start` and `period_end`.** A figure with no period is not
  checkable, and the advisor is the person who has to understand it before
  they stand behind it. The advisor panel prints the period under the number.
- **`source`**, naming what actually produced it — "Search Console, 15 Oct –
  12 Nov" or "Ahrefs estimate, checked 16 Nov". The measured/estimated
  distinction has to survive the hand-off; once two figures sit in the same
  column nothing else distinguishes them.
- **`metric_key`** where one of the keys above fits, because that is what
  reaches the customer's four stat cards. A figure with only a label still
  saves, but only to the service page's detail rows.

`suggested_target` is a suggestion and is labelled as one in the panel. Suggest
one only where the strategy argues for it; the advisor can always set their own.

| `paid_clicks` | Ad clicks per month | higher |
| `ads_leads` | Leads from ads per month | higher |
| `ads_impressions` | Ad impressions per month | higher |
| `ads_cpc` | Average cost per click | **lower** |
| `gmb_views` | Map views per month | higher |
| `gmb_calls` | Calls from maps per month | higher |
| `gmb_directions` | Direction requests per month | higher |
| `gmb_posts` | Posts this month | higher |
| `gmb_avg_rank` | Average map rank across the local grid | **lower** |
| `gmb_grid_coverage` | Share of grid points they appear on | higher |
| `gmb_top3_points` | Grid points where the profile is in the top three | higher |
| `gmb_top3_pct` | The same as a share of the points tracked | higher |
| `gmb_new_reviews` | Reviews collected since monitoring began, per month | higher |
| `gmb_new_review_rating` | Average rating across those reviews | higher |
| `gmb_review_reply_rate` | Share of reviews with a reply | higher |
| `gmb_photos` | Photos added to the profile this month | higher |

**`gmb_top3_points` is the local metric worth leading on.** It is the count
of grid points where the profile sits in the top three — the local pack — out
of the points the grid tracks, usually 49. It moves before the average does,
it is the one figure a client can check from their own phone, and "we took
you from 5 of 49 to 18 of 49" is a sentence a business owner understands
without being taught what a rank grid is.

**`gmb_new_reviews` is NOT the profile's lifetime review count.** It is what
BrightLocal has collected since its report was created. A firm with about
300 reviews on Google read 15 here, and the number was right while the label
was wrong — which is worse, because nobody can tell it apart from a real
one. Say the window every time it is quoted. The lifetime count lives on the
Business Profile itself and is entered by hand.

`gmb_avg_rank` is BrightLocal's `summary.avg_rank` from the rank grid. Quote
it; never recompute it from the point values, because a point with `rank: 0`
means *did not appear*, and averaging raw values scores the invisible points as
the best ones. `gmb_grid_coverage` is the share of grid points where they
appear at all — the two together say "where they show up, and how high".

Neither covers map views, calls from Maps or direction requests: those come
from the Google Business Profile itself, which BrightLocal does not report.

Each metric in the result carries `better_when` so you never have to remember
which way round it goes, and each change carries a `trend` of `better`,
`worse` or `flat` alongside the raw percentage. Use the trend. An average
position moving from 3 to 8 is `change_since_baseline: +166.7` with
`trend_since_baseline: worse` — writing "up 167%" in a client report because
the number has a plus sign in front of it is the exact mistake those fields
exist to prevent.

---

## Reading the result

Per metric: `current`, `baseline`, `previous`, `projected`, `target_date`,
`change_since_baseline`, `change_since_previous`, `vs_plan`, the two `trend_*`
fields, `better_when`, `source`, and `status`.

**`status` is one of four**, and the fourth is not a failure:

- `ahead` — at or past the target.
- `on_track` — short of it but within 15%.
- `behind` — more than 15% short. Worth explaining in the report.
- `no_projection` — **nobody ever set a target for this metric.** `projected`
  is `null`. This is not a miss and must never be reported as one. It means
  either the strategy didn't commit to this metric, or the projections were
  never saved. Say which, and if targets ought to exist, that's the thing to
  fix — not the client's performance.

**`source` says where the number came from**, and it governs what you're
allowed to claim:

- `live` — pulled from a connected data provider. Report it as measured.
- `advisor` — a figure an advisor entered by hand. Report it, and attribute it.
- `estimate` — a modelled placeholder the portal generates so a new dashboard
  isn't blank. **It is not a measurement.** Never present an estimate to a
  client as their actual traffic, and never build a report's headline on one.
  If the metrics driving a report are estimates, say so plainly and get the
  provider credentials connected — that's the real finding.

**`has: false` with `reason: no_snapshots`** means nothing has ever been
captured for this client. Capture one, note that this first check establishes
the baseline and has nothing to compare against yet, and move on. Don't
present a first snapshot as though it showed a trend.

A client with exactly one snapshot has `baseline: null` for every metric — the
only snapshot *is* the current one. That's correct, not missing data.

---

## The shape of a complete target set

A Phase 5 commitment is not one number. The table below is the shape to fill
in — a baseline, then four horizons — and it is what `save_strategy_projections`
should be fed once the strategy is approved.

| Metric | Key | Baseline | 30-day | 90-day | 6-month | 12-month |
|---|---|---|---|---|---|---|
| Organic visitors / mo | `organic_visitors` | measured | | | | |
| Keywords ranking | `keywords_tracked` | measured | | | | |
| Keywords in the top 3 | `keywords_page1` | measured | | | | |
| Average position | `seo_avg_position` | measured | | | | |
| Map views / mo | `gmb_views` | measured | | | | |
| Calls from maps / mo | `gmb_calls` | measured | | | | |
| Posts published | *off-portal* | 0 | | | | |
| Location pages live | *off-portal* | count | | | | |
| Citation accuracy % | *off-portal* | audit | | | | |
| Reviews gained | *off-portal* | 0 | | | | |
| AI platforms citing them | *off-portal* | count | | | | |
| Organic phone calls | *off-portal* | **set a baseline** | | | | |
| Organic form submissions | *off-portal* | **set a baseline** | | | | |

### Three rules this table exists to enforce

**Half the rows are work, not weather.** Posts published, location pages live,
citation accuracy, reviews gained — these are things we control and can be
counted. Rankings are weather: real, but not ours to command. A target set made
only of rankings leaves a client with nothing to look at in month three, which
is the month engagements get cancelled in. A target set that includes output
says "here is what we said we would do, and here it is done" even when the
rankings have not moved yet.

**Conversions are a percentage off a measured baseline, never an absolute.**
"Organic phone calls +20% by day 90" is a commitment we can be held to.
"47 calls a month" is a number nobody can produce on demand, and
`performance-tracking.md`'s own rule against invented targets applies hardest
here. If no baseline exists yet, the 30-day target is *set the baseline* —
that is a legitimate first milestone, and GTM conversion tracking on `tel:`
clicks and form submits is usually how it gets set.

**No row is money.** Not revenue, not ROI, not a traffic-value dollar figure
presented as earnings. Tools report a "traffic value" and it is a modelled
advertising-equivalent, not income; quoting it as a target turns a measurable
plan into a promise we cannot keep. 6ix does not forecast returns.

### Filling it in

Only rows the strategy actually argues for get a number. A row the strategy
has no basis for is left blank rather than interpolated — a blank reads as
"not committed", an invented figure reads exactly like a real one and quietly
poisons every later comparison. Metrics marked *off-portal* are tracked in the
implementation log and the monthly report rather than through
`save_strategy_projections`, which only accepts the keys above.

## Setting projections honestly

This is the part that can quietly damage the engagement, so it's worth being
deliberate about.

Phase 5's rule — don't publish a traffic projection you can't support — applies
with more force here, because a saved projection outlives the conversation that
produced it. It becomes the thing every future check measures against and the
thing a client quotes back in month six. A target invented to look confident
doesn't just overpromise once; it makes every subsequent comparison
meaningless, in both directions. A client genuinely ahead of a realistic plan
reads as "behind" against a fantasy one.

So:

- **Only save what the strategy argues for in writing.** If the document says
  "we expect to reach page 1 for the eight priority local terms within six
  months", that's a projection: `keywords_page1`, a date six months out, value
  8. If the document says "organic traffic should grow meaningfully", that is
  not a projection. Leave it out. A metric with no target reports as
  `no_projection`, which is an honest state.
- **Prefer fewer, defensible targets** over covering every metric. Three
  projections the strategy can stand behind beat twelve that were
  back-filled.
- **Date them to what the strategy actually says.** The 90-day / 6-month /
  12-month horizons from Phase 5 are the natural target dates.
- **Never derive a projection from `seo_lifetime_value` or
  `seo_repeat_business`.** Those answers rank which keywords are worth
  competing for. 6ix Developers does not promise returns, and multiplying a
  lifetime value by a projected visitor count to produce a revenue figure is
  exactly the promise we don't make.
- **Say what each target assumes.** The `note` field is one line; use it for the
  condition the target depends on ("assumes the 14 planned location pages
  publish on schedule"). Six months later, that line is what explains a miss.
- **One exception, for the gap before a strategy exists.** A client's chart has
  no target line until something saves one, and that can be weeks. An audit may
  save a *provisional* figure — grounded in the competitor benchmark it
  measured, never a percentage uplift chosen for effect — so the dashboard has
  something real to plot. It must say "provisional, from the audit" in the
  note, and the strategy supersedes it on approval. The reason for the strict
  framing is that a check reading "behind" against a number nobody committed to
  is worse than showing no line at all.

---

## Attributing a change

Every check invites a "why did this move" explanation, and that's where a
report goes wrong fastest. The same discipline as Phase 19 applies: a date
window overlapping a Google update does not prove the update caused the move,
especially when the client's own redesign, content push or technical fix
happened in the same window and is at least as plausible. Check dated,
confirmed update records rather than assuming, and state an overlap as a
hypothesis. `references/fact-check-registry.md`'s "Google Update Correlation"
section covers this.

Two portal-specific traps on top of that:

- A metric whose `source` changed between snapshots — `estimate` one period,
  `live` the next — can jump sharply for no real-world reason at all. Check
  `source` before explaining a step change as performance.
- A missing metric isn't a zero. If a metric appears in the current snapshot
  but not the baseline, its `baseline` is `null` and the change is `null`.
  Don't treat the absence as "it was nothing before".

---

## When there's no portal

The same loop still runs, it just has a weaker memory. Compare against the
figures in the last report or strategy document you've been given, say in the
deliverable that the comparison came from that document rather than from stored
snapshots, and name what a stored history would add. If the client is in the
portal, offer to start capturing — one call to
`capture_performance_snapshot` means the next check has a real baseline.

What doesn't happen is reconstructing a baseline from memory or inference. An
invented "where they started" figure makes every improvement claim built on it
unverifiable, and it is very hard to catch later.
