# Report Template and the "Name It, Don't Fix It" Pattern

## How the report is produced

The audit is written as a **JSON file of findings**, and `scripts/render_report.py`
turns it into one self-contained `.html` file:

```bash
python scripts/render_report.py audit.json -o northside-audit.html
```

That file opens in any browser, survives being emailed, and prints to PDF with
Ctrl+P. There is nothing to install and no images to lose.

**Write the JSON, not the HTML.** The numbers are the product, and hand-written
SVG drifts: an arc 3% short, a y-axis that starts somewhere other than zero, a
bar encoding the wrong field. Each of those misstates a measurement to a client
who can check it. In the JSON the facts are stated once and the geometry is
computed from them.

`assets/example-audit.json` is a complete worked example — read it alongside
this file.

## The JSON contract

Only `client` is required. **Every other key is optional, and an absent key
means an absent section.** That is the point: an audit that could not measure
page speed omits `speed`, and no speed section appears. Never fill a key with a
plausible figure to make the report look complete.

| Key | What it renders | Notes |
|---|---|---|
| `client` | Cover: name, domain, market, date, prepared_by | Required |
| `about` | The opener: what this report is | `heading`, `body[]`, `covers[]`. See below — not optional in practice |
| `recommendations` | The flat list of everything we would do | `lede`, `rows[]` of `action`/`area`/`priority` |
| `checks` | The body: every individual thing checked, grouped | `group`, `score`, `lede`, `items[]`, `verdict`. **The most important block in the file** |
| `health` | The arc gauge and the lead score | `score` 0-100, `note` for which categories fed it |
| `summary` | Executive summary prose | A list of paragraphs |
| `headlines` | The stat tiles under the summary | `value`, `label`, `note`, `direction` (`up`/`down`), `good` (bool) |
| `scorecard` | One meter row per category | `category`, `score` (or `null` if not checked), `weight`, `status`, `verdict` |
| `serp` | The Google result preview | `site`, `url`, `title`, `description`, `note` |
| `positions` | Where their rankings sit, as bands | `source`, `bands[]` of `band`/`count`/`note`, `verdict` |
| `anchors` | The anchor-text table | A list of `anchor`/`links`/`kind`; plus `anchors_lede`, `anchors_verdict` |
| `competitors` | The client-vs-competitors line chart | See below |
| `local` | The Google Business Profile section — the rank grid | Local/GMB clients only. See below. Give it a `map_image` |
| `speed` | The website speed section | See below |
| `sections` | One section per weakness finding | **Normally absent.** Only for a finding with no check and no scorecard row behind it — see "What each block has to earn" |
| `closing` | The closing block | `heading`, `body`, `service`, `next_step` |

### `competitors`

```json
{ "metric": "Estimated monthly organic visits",
  "source": "Ahrefs, Canada — estimated visits from the keywords Ahrefs tracks, not analytics",
  "lede": "The same twelve months, the same market, the same searches.",
  "labels": ["Nov","Dec","…"],
  "series": [ {"name":"theirsite.ca","you":true,"values":[…]},
              {"name":"competitor.ca","values":[…]} ],
  "verdict": "One sentence on what the shape of it means." }
```

- **The client's series carries `"you": true`.** It is drawn heavier and labelled
  as theirs.
- **At most four series are plotted** — the client plus the three largest
  competitors. A fifth cannot be told from a fourth by colour; the renderer drops
  the tail and says so under the chart. Pick the three that make the point.
- `values` may contain `null` for a month with no data. A gap stays a gap; it is
  never interpolated.
- **The client's own series must be there**, marked `"you": true`. Without it
  the renderer refuses to draw the chart and says why, rather than shipping a
  comparison the reader cannot find themselves on.
- **`source` is not optional in practice.** The chart's whole value is that the
  client can check it, and "estimated visits from the keywords Ahrefs tracks" is
  not the same claim as "visits", which is the distinction the report lives or
  dies on.
- **Every series comes from the same source, the client's included.** When GA4
  is connected it is tempting to plot their measured sessions against
  competitors' Ahrefs estimates. Don't: the client's line would be everyone who
  arrived and each rival's line a model of visits from tracked keywords, so the
  chart's shape would be an artifact of the sources rather than the market, and
  the most accurate series would be the one that looks least like the rest.
  Use Ahrefs for all of them, labelled as estimates — like for like still makes
  the point. The measured figures belong in a `headlines` tile or the executive
  summary, where they stand alone and say where they came from.
  `references/measured-vs-estimated.md` covers this.

### `local`

Only for a prospect whose visibility is local — a business with a Google
Business Profile and a service area. Omit it entirely for a national or
e-commerce client; a rank grid for a business with no catchment says nothing.

Feed it straight from BrightLocal's Local Search Grid.
`get_lsg_latest_run(report_id, keyword_id)` returns everything this needs,
and `seo-strategy-builder/references/local-and-gmb.md` covers getting there
(including the credit discipline — a grid run spends real money).

```json
{ "business": "Acme Plumbing",
  "area": "Toronto, 6 km grid",
  "fetched": "10 November 2026",
  "keywords": [
    { "keyword": "emergency plumber toronto",
      "grid_points": [ {"latitude":43.70,"longitude":-79.50,"rank":2}, … ],
      "summary": {"avg_rank":15.4,"num_points":49,
                  "num_high_ranking_points":7,"num_med_ranking_points":22,
                  "num_low_ranking_points":20},
      "shape": "Strong at the shop, gone past Victoria Park.",
      "grid_url": "https://www.local-marketing-reports.com/…/map-points" }
  ],
  "verdict": "The pattern is distance decay, not weak ranking." }
```

Paste `grid_points` and `summary` across unchanged — both come from the run.
The renderer:

- **Lays the points out as a map**, north at the top and west on the left,
  derived from the coordinates rather than the order they arrive in. If they do
  not form a clean lattice it chunks them in order and the caption says the
  layout is not a map, so no compass direction is implied that isn't there.
- **Quotes `summary.avg_rank` and never recomputes it.** This is the trap in
  `seo-strategy-builder/references/local-and-gmb.md`: `rank: 0` means *did not appear*, and averaging the raw
  values counts the invisible points as the best ones. On the grid in
  `assets/example-audit.json` that produces **5.8 against a true 26.2** — ten
  invisible points scored as if they were the ten best, in a document whose only
  value is being checkable. Omit `summary`
  and no average is printed at all; none is invented.
- **Counts the buckets BrightLocal's way**, with `11+` including every unranked
  point, and labels that row "Position 11+ or not showing" so the client can see
  why 17 salmon squares and 3 pale ones add up to 20. Omit the counts and the
  renderer computes them by the same rule.
- Shows unranked points as a pale square with a dash, so the *shape* stays
  readable even though the count merges them with 11+.

`shape` is the finding and the reason this section earns its place — name the
direction the visibility falls off in. `grid_url` is BrightLocal's white-label
map and is safe to put in a client-facing document; the renderer links it only
if it is an `http(s)` URL. At most six keywords are drawn; the rest are named in
a line underneath.

#### `rivals` — the same map, twice

A keyword may carry up to two `rivals`, each the same shape as the keyword
itself. `get_lsg_competitors(report_id, run_id, keyword_id)` names who else
appears on the grid; `get_lsg_latest_competitor_rankings(report_id, keyword_id,
cid)` returns one of them across the same points. **Pass `cid` as a string** —
Google CIDs are unsigned 64-bit and lose precision as a number.

```json
"rivals": [
  { "name": "First Rank Plumbing",
    "grid_points": [ … ],
    "summary": {"avg_rank": 4.6, "num_points": 49} }
]
```

The keyword then renders full width: your map, their map, same cell size, same
scale, under one heading. Beneath it the renderer prints a count, and only a
count:

> First Rank Plumbing is in the top three at **23** of the 49 points, against
> your **12**. At 8 of those points you do not come up at all.

- **The two grids are matched by coordinate, not by list order.** A rival
  measured on a different set of points is still drawn beside yours, but no
  comparison sentence is printed and the report says the points were not the
  same — a sentence claiming "they beat you at 23 places" is only true if those
  are the same places.
- **Nothing is modelled from the comparison.** Who is in the pack where is a
  fact the prospect can check; what that is worth to them is not, and a figure
  for it is the kind of thing that loses the account. No lead counts, no
  revenue, no "you are missing N calls a month".
- Two rivals is the cap. A third column shrinks every cell below readable, and
  the point of this section is that the shape is legible at a glance.

Pick the rival the prospect would name themselves. The persuasive case is a
mirror image — strongest exactly where they are weakest — not simply a
competitor who is bigger everywhere.

### `speed`

Produced by `scripts/fetch_speed.py`, which measures the page with Google
PageSpeed Insights and emits this object ready to paste in:

```bash
python scripts/fetch_speed.py https://theirsite.ca --key $PAGESPEED_API_KEY -o speed.json
```

PageSpeed on purpose, rather than timing the page ourselves: pagespeed.web.dev
is where a client will go to check, and a number of ours that disagrees with
the number they get there is worse than no number, however defensible our own
measurement was.

An **API key is required in practice** — the anonymous quota is shared across
the internet and is normally exhausted, so a keyless run returns HTTP 429. Keys
are free (Google Cloud Console → APIs & Services → Credentials → API key, then
enable the PageSpeed Insights API). The portal keeps one under
**6ix Portal → Integrations → Google PageSpeed Insights**.

**Bounce rate is only ever shown when we actually have it.** It lives in the
client's own Google Analytics, so for a prospect we have no access to it. The
fetcher fills `bounce_rate_unavailable` with a line saying so and naming it as
one of the answers that would sharpen the audit — which is a stronger close
than a fabricated percentage. Where GA4 *is* connected (an existing client), set
`bounce_rate` to `{"value": "62%", "source": "Google Analytics, last 28 days"}`
and the tile appears.

### `onpage`

Produced by `scripts/crawl_onpage.py`, which reads the live site and returns
the findings per URL:

```bash
python scripts/crawl_onpage.py https://theirsite.ca --markdown onpage.md --into audit.json
```

It writes the whole block straight into the audit file. The renderer draws two
tables from it: a count per issue group with one line on why each matters, and
`examples` — the worked rows.

```json
"onpage": {
  "pages_read": 184,
  "links_checked": 412,
  "crawled_on": "9 November 2026",
  "crawl_limit_hit": false,
  "findings": { "title_too_long": [ … ], "meta_missing": [ … ] },
  "examples": [
    {"url": "https://theirsite.ca/bail/", "existing": "Bail | Firm", "length": 11,
     "suggestion": "Bail Hearing Lawyer in Toronto | Firm Name"}
  ],
  "verdict": "Most of the site has no meta description at all."
}
```

Three things the block is shaped to prevent.

**A count that is not a count.** `crawl_limit_hit` is rendered as a sentence
saying the figures cover the pages read rather than the whole site. "47 pages
have no meta description" and "47 of the first 300 we read" are different
claims, and only one of them is true of a truncated crawl.

**A section that appears with nothing in it.** No findings and no examples
renders nothing, the same rule every other block follows. An empty section
reads as "we checked and it is fine", which is a claim the crawl did not make.

**The whole fix list, handed over free.** `examples` is three to five rows,
written out in full, with the title or description we would actually use. That
is proof the work can be done. The complete sheet is the work itself, and it
is the first implementation deliverable after signature — see
`seo-content-production/references/producing-a-page-set.md`. Keep `examples`
short and let the counts carry the weight.

`alt=""` on a decorative image is correct markup and is not reported as a
fault. Anybody technical on the client's side will check that, and a report
that calls correct markup a mistake loses the room.

## Structure

1. **Cover** — client name, domain, market, audit date, prepared-by line. This is
   a sales document representing the agency; it should look like one.
2. **`about` — what this report is.** Three or four plain sentences before
   anything is scored. See "The two blocks before any evidence" below. This is
   not optional and it is not a preamble to skip.
3. **Executive summary** — the arc gauge carries "SEO Health Score: XX/100" (see
   `audit-methodology.md`'s scoring section) beside 3-5 sentences. Lead with the
   single biggest finding, not a generic opener. State plainly, in business
   terms, what it is costing them; save the detailed numbers for the sections.
4. **Headline stat tiles** — two to four numbers a skimming reader takes away.
   One of them should be something they can be pleased about if the data
   supports it; a wall of red reads as a sales trick.
5. **`recommendations` — what we would do.** Every recommendation in the report
   as one flat table: what, which area, how urgent. Also below.
6. **Scorecard** — one row per category from `audit-methodology.md`, each with
   its 0-100 sub-score, its letter grade and a one-line verdict that stands on
   its own. A category that was not run has `"score": null` and says so, rather
   than scoring zero.
7. **The competitor chart** — usually the most persuasive thing in the report.
   Do not bury it.
8. **The rank grid**, for a local client — the one finding a prospect can check
   against their own phone in ten seconds, which is exactly what makes it
   persuasive. Omit it for anyone whose customers do not come from a catchment.
9. **Website speed** — what the site does when somebody opens it.
10. **`checks` — the body of the report.** Every individual thing we looked at,
    grouped by area, each one the same shape. See "The check" below.
11. **`sections` — all but gone.** A weakness section is only for a finding
    with no check and no scorecard row behind it, which in practice is almost
    never. See "What each block has to earn" below before adding one.
12. **The two plans** — what a twelve-month engagement covers and what a
    six-month one covers, side by side. Second-to-last, immediately before the
    closing: they are what the reader chooses between once they have read the
    findings, and placed earlier they interrupt the evidence.
13. **Closing** — names the service that addresses the findings (not a generic
    "contact us for SEO help") and a clear, specific next step. The only place
    the report explicitly pitches.

---

## What each block has to earn

A client read a finished audit and said there was *"a lot of repetitive
information and information that the client doesn't need."* He was right, and
it was not a wording problem — every sentence in it was fine. The report had
grown a block per idea and never lost one, so the same finding arrived three
times.

Take "Technical and on-page" in the audit this rule came out of. It was:

- a **scorecard** row — graded 35/100, verdict *"Page speed and missing meta
  descriptions on 23 of 41 pages"*;
- a **`sections`** entry — heading, severity, finding *"23 of 41 indexed pages
  have no meta description"*, why it matters, and a recommendation;
- an **`On-page` check group** — a lede, a verdict, and five checks, one of
  them Meta Description.

Three accurate accounts of one problem. A reader who meets it three times
does not conclude the problem is serious; they conclude the document is
padded, and padding is the one thing a $5,000 document cannot look like.

**So each fact has one home, and the home is decided by what the reader does
with it:**

| The fact | Lives in | Never also in |
|---|---|---|
| A score for a category | the **scorecard**, once | a check group's verdict, a weakness section |
| A finding | its **check**, beside the evidence for it | a `sections` entry restating it |
| An action | the **recommendations** table, once | a teaser beside every finding |
| A figure | wherever it is first stated | anywhere after |

The health gauge is the scorecard's total, which is a sum and not a repeat.
Everything else on that right-hand column is `check_audit_report.py`'s
`find_restated_findings`, which reads the JSON and names the pair.

### `sections` is the block that duplicates

It is what is left of the structure the report had before the check block,
and almost every entry in it is a scorecard row told again at length. **The
default is that there are none.** One is justified only when the finding has
no check behind it and no category to grade — a market-level observation, the
kind of thing that belongs in the executive summary anyway.

When you find yourself writing one, the question to ask is: *what would the
check for this look like?* Usually the answer arrives immediately, and the
answer is better than the section was — the keyword finding in
`assets/example-audit.json` became two checks, one per keyword, each carrying
the search volume, the position and the rival's position in a three-column
table the prospect can verify by typing the search into Google. That is
stronger than the paragraph it replaced, and it is shorter.

### A tile and the prose do not share a number

The stat tiles and the executive summary sit on the same page. A tile that
says `4 — Keywords in the top three` beside prose that says *"Four of those
sit in the top three results"* has spent two blocks on one reading.

Pick one. The tile keeps the number, because that is all a tile is; the prose
says what it **means**:

> **Bad.** Four of those sit in the top three results. None of the four is an
> emergency-callout keyword.
>
> **Good.** None of the ones you rank best for is an emergency-callout
> keyword, and emergency callouts are the work you told us is the most
> profitable. *(the 4 is in the tile above it)*

### A display section earns its place by showing a shape

`serp`, `positions`, `competitors`, `local`, `speed`, `onpage` and `anchors`
are not findings — they are pictures. Each one is justified by showing
something a table row cannot: a trend over twelve months, a map, a
distribution across position bands, a real search result as the searcher sees
it.

A "section" that turns out to be three numbers and a sentence is a check.
Move it and delete the heading.

---

## The two blocks before any evidence

A client read a finished audit and said the whole introduction had failed —
that the problem was **the reader does not know what they are reading**. That
is a structural fault, not a wording one, and two blocks fix it.

### `about` — what this report is

Three or four sentences, before the score. What we looked at, how we looked at
it, and what the rest of the pages contain.

```json
"about": {
  "heading": "What this report is",
  "body": [
    "We looked at northsideplumbing.ca the way Google looks at it, and then the way somebody searching for a plumber in Toronto looks at it. Everything in here was read off the live site, off Google's own measurement tools, or off third-party data we've named where we've used it.",
    "Nothing in this report is a projection. Where we couldn't measure something, we've said so instead of estimating it.",
    "It's about forty minutes to read in full. If you only read one page, read the next one."
  ],
  "covers": [
    {"section": "Executive summary", "says": "the one score, and the three things behind it"},
    {"section": "Scorecard",         "says": "each area we checked, scored out of 100"}
  ]
}
```

The reader has probably never commissioned an SEO audit. They do not know
whether this is a sales document, a technical report or a bill, and until they
do, every section is read twice. A third of a page removes the question.

`covers` is the contents list, and it earns its place for the same reason: a
reader who can see that page nine is about their Google Business Profile reads
pages one to eight differently.

### `recommendations` — what we would do

Everything the report recommends, in one flat table, before any of the
evidence. Three columns and nothing else.

```json
"recommendations": {
  "lede": "Everything we'd do, in one list. The pages after it are the evidence behind each line.",
  "rows": [
    {"action": "Build service pages for the emergency callout searches",
     "area": "Organic keyword visibility", "priority": "Critical"},
    {"action": "Cut the page weight so the site loads on a phone",
     "area": "Website speed", "priority": "Critical"}
  ]
}
```

- **An action, not a method.** "Rewrite the page titles and meta descriptions"
  is a row. "Export the current titles, map them against the target keywords,
  rewrite each to 55 characters and resubmit the sitemap" is the engagement,
  handed over free — the same line as "name it, don't fix it", in the place it
  is easiest to cross. The checker flags a row over fourteen words for exactly
  this.
- **Every row has an area**, and the area is the section of the report the
  evidence sits in. That is what makes the list navigable rather than a wish
  list.
- **Priority is the severity rubric** — Critical / High / Medium / Low, from
  `audit-methodology.md`, not a fresh judgment.

A reader who stops after this page still knows what they would be buying. A
reader who carries on now knows what every later section is building towards.

---

## The check

**The body of the report is one shape, repeated.** It is the single most
important thing in this file, because it is what the client pointed at and
said "this is the language I'm seeking".

```json
"checks": [
  { "group": "On-page",
    "score": 58,
    "lede": "These are the parts of your homepage Google reads before it reads anything else. We've shown you what's on the page now, so you can check each one against your own page source.",
    "items": [
      { "name": "Meta Description",
        "state": "fail",
        "says": "Your homepage has no meta description, so Google writes its own from whatever text it finds first.",
        "evidence": "No meta description tag found on the page.",
        "why": "The meta description is the grey text under the title in a search result. It doesn't affect ranking, but it's most of what decides whether somebody clicks." }
    ],
    "verdict": "The titles and descriptions are the quickest of these to put right." }
]
```

Five parts, every time, in this order:

| Part | What it is | The rule |
|---|---|---|
| `name` | The **thing** checked | A noun phrase. Never a finding. |
| `state` | `pass` / `fail` / `warn` / `info` | Renders as the mark on the right. |
| `says` | What we found, one sentence | Second person, plain, no jargon unexplained. |
| `evidence` | What is actually on their page | Verbatim. This is what makes it checkable. |
| `why` | Why the *thing* matters at all | Generic, not about them. One sentence. |

### `name` is the thing, not the finding

> ✅ `Title Tag` · `Local Business Schema` · `Website Load Speed` · `H1 Heading`
>
> ❌ `Your title tags are 12 characters too long` · `Twelve pages have no
> description` · `Load speed is hurting conversions`

A heading that is a finding has to be **read** before it can be skipped, which
is the opposite of what a heading is for. The reader scans the left edge for
the subject and the right edge for the mark, and stops at the ones that matter
to them. That is the entire reading mechanic of the reference document, and a
finding in the heading breaks it.

The checker flags a name that runs over eight words, carries a standalone
number, or contains a finite verb.

### `why` is about the thing, not about them

> "Title tags are how a search engine works out what a page is about, and they
> are the blue line somebody clicks in a result."

Not "your title tags are letting you down". The same sentence appears in every
report we ever write about a title tag, and that is correct — the reader does
not already know what a canonical is, and the check costs one sentence to make
self-contained. The finding is in `says`; `why` is the education.

### `evidence` is verbatim, and in three shapes

A string, a label/value list, or a table.

```json
"evidence": "https://northsideplumbing.ca/"

"evidence": [ {"label": "Title", "value": "Northside Plumbing | Toronto"},
              {"label": "Length", "value": "28"} ]

"evidence": { "columns": ["Image", "Where it sits", "Alt text"],
              "rows": [ ["hero-van.jpg", "Top of the page", "— none —"] ] }
```

**A table always names its columns.** The client's complaint, across the whole
report, was that "the columns are not clear titles about the section". An
unlabelled column is a number the reader has to reverse-engineer, and the
checker refuses a `rows` with no `columns`.

The evidence is the point of the check. "Your title is too short" is an
assertion; the title itself with its character count beside it is something the
reader can confirm in their own page source in ten seconds — and a reader who
confirms one finding believes the next forty. **It must agree with `says`.**
A `says` reading "at 31 characters" over an evidence box reading `28` is the
one mistake in this block that costs the account.

### Every group has a `lede`

One sentence before the first check, saying what the reader is looking at.
"This shows the top ten searches bringing people to your site, ordered by how
many." Not optional — this is the other half of the same complaint.

### The argument goes in the group, not in a section beside it

This used to read: a check is small and mechanical, a `section` is a finding
big enough to argue, and there are five or six of those. That is how the
report ended up saying everything three times.

A check group already has the two fields the argument needs. Its `lede` says
what the reader is looking at before the first row; its `verdict` says what
the rows add up to and why it matters to *this business*. The
`Search visibility` group in `assets/example-audit.json` is the pattern:

> **Where you come up for the searches that bring emergency work.** You can
> check any of these by typing the search into Google yourself.
>
> *(two checks, each with search volume, your position and the rival's)*
>
> You told us emergency callouts are the most profitable work you do. These
> are the two searches that bring it, and both of them go to a competitor.

That is the whole argument, attached to the evidence for it, in one block. A
separate weakness section saying the same thing in a paragraph adds a heading
and a severity badge and nothing a reader did not have.

Severity still gets stated — the group carries a `score`, and the scorecard
row for that category carries its grade and status. Both are read at a glance,
which a paragraph is not.

### `plans` — the same two options in every audit

The audit is identical for every prospect, and it ends with both plans so
they can see what they are choosing between before anybody quotes them. The
strategy document is the one that is built for whichever they bought —
`seo-strategy-builder/references/engagement-plans.md` has both in full, and
the advisor records the choice when they set the service up, which is what a
later session reads out of `commercial.plan_terms`.

```json
"plans": {
  "lede": "Two ways to do this work. Both start with the same foundation.",
  "rows": [
    {"item": "Length", "twelve": "12 months", "six": "6 months"},
    {"item": "Blog topics planned", "twelve": "100", "six": "50"},
    {"item": "Blog posts written", "twelve": "~40", "six": "~15"},
    {"item": "Google Business Profile posts", "twelve": "Weekly", "six": "Fortnightly"},
    {"item": "Service pages", "twelve": "Full set", "six": "The highest-priority half"},
    {"item": "Neighbourhood pages", "twelve": "12–16", "six": "—"},
    {"item": "Backlinks", "twelve": "Tiers 1–3, then ongoing digital PR", "six": "Tiers 1–3"},
    {"item": "Quarterly content refresh", "twelve": "Included", "six": "—"},
    {"item": "Competitor watch", "twelve": "Included", "six": "—"}
  ],
  "note": "The technical fixes, the titles and meta on existing pages, the URL
           changes and the Google Business Profile work are the same on both.
           They are finite, and everything else is built on them."
}
```

**No price in this block, ever.** Plans and their contents live in the
document; what they cost is a conversation, and a figure written into an
audit is a figure somebody has to honour a year later. The same rule applies
to the strategy document.

**The six-month column is not a worse version of the same thing.** Both plans
get the whole foundation; what the year adds is the compounding half — the
long tail of content, the digital PR that takes months to land, and the two
extras. Writing it any other way makes the six-month plan look like a
penalty, which is not what it is.

## Which visual, and when

The forms below are chosen, not decorative. Swapping one for another usually
makes the report worse in a specific way.

| The data is | Use | Not |
|---|---|---|
| The one score the report leads with | the `health` arc gauge | a bar |
| A headline number ("down 68%", "4 of 87") | a `headlines` stat tile | a one-bar chart |
| Several categories, each scored out of 100 | the `scorecard` meter rows | a gauge per category — four dials take four readings where one aligned column takes one |
| The client against named competitors over time | the `competitors` line chart | a bar chart per month, or a dual axis |
| Page-speed metrics, each against its own threshold | `speed.metrics` meter rows | a pie, or a dial per metric |
| Rank at each point of a local search grid | the `local` grid of cells, laid out as a map | a single average, which is the least interesting number on a rank grid |

Two rules the renderer enforces and the audit must not fight:

- **The y-axis starts at zero.** The gap between the client and a competitor is
  the real gap, not a cropped one. A chart that starts at 4,000 to make a
  difference look bigger is the kind of thing that loses the account when
  somebody notices.
- **Every series is direct-labelled and the figures ship as a table under the
  chart.** Two of the four series colours sit below 3:1 contrast on white; that
  is permitted only because nothing in the chart is readable by colour alone.

## The pattern: name it, don't fix it

Every weakness section follows the same shape. `finding` and `why` are written
with full rigour and specificity — that is what makes the report credible.
`teaser` is one sentence, names the category of fix, and stops. It never becomes
a how-to.

**Good — specific finding, one-line teaser:**

> **Broken backlinks (High)**
> 47 referring domains — 12 of them DR 40+ — currently link to pages on this
> domain that return a 404. That is authority the site has already earned and is
> actively losing because nothing is catching it. A targeted redirect-mapping
> pass (part of the technical SEO engagement) recovers this without waiting for
> new links to replace it.

**Bad — same finding, written as a free how-to (never do this):**

> **Broken backlinks (High)**
> 47 referring domains link to 404 pages. To fix this: export the full backlink
> list from Site Explorer, cross-reference each target URL against current site
> structure, build a 301 redirect map prioritizing the highest-DR referring
> domains first, implement via .htaccess or the CMS's redirect manager, then
> re-crawl in Site Audit to confirm the chain is resolved and monitor Search
> Console for a pickup in referring-domain-attributed impressions over the
> following 4-6 weeks.

The bad version is not wrong — it is a free deliverable instead of a reason to
hire someone. The line to watch while writing: if a section is explaining *how*
to do something rather than *what is wrong and that it is fixable*, it crossed
from the pitch into the service.

## How the sentences are built

`seo-strategy-builder/references/plain-language.md` **Rule 0** governs this
document as much as the strategy, and the audit is where it was broken. The
short version, because it is the thing the client reads first:

**One sentence, one fact. Then a sentence saying what they mean.**

This shipped, and the client's reply was *"you can't even understand this
line"*:

> ❌ Google search sent donkeytees.ca 201 visits in the last 30 days, and
> those visits produced 31 of the 71 conversions Donkey Tees' analytics
> recorded over the same period.

> ✅ About 200 people a month come to donkeytees.ca from Google search.
> Those visits led to 31 of the 71 conversions the website recorded last
> month. In other words, search brings a small share of the visitors and
> close to half of the orders.

Four rules come out of that pair, and `check_audit_report.py` flags each:

1. **One fact a sentence.** Two figures with a joining clause between them
   is two sentences wearing a comma.
2. **People are the subject.** *200 people came to the site from Google*,
   never *Google sent the site 200 visits*. A machine is not the actor.
3. **No possessive chains.** *the website recorded 71*, not *the 71
   conversions Donkey Tees' analytics recorded over the same period*.
4. **Finish with what it means, in words.** Open with *In other words* or
   just say it, and put **no numbers in that sentence**. If the restatement
   needs a figure, the figures above it are not clear yet.

And the one that is not about sentences:

5. **Each figure appears once in the whole report.** 201 visits was in the
   summary prose, in a stat tile and in a scorecard verdict — three times on
   two pages, which is most of what *"a lot of repetitive information"*
   meant. Beside a tile, the prose says what the number **means**; it does
   not repeat it.

### Numbered sections

The approved document numbers its sections — *1. Introduction*, *2. The
12-month plan at a glance*, *3. Website improvements*. Do the same here.

It costs nothing and it does two things: a reader who stops halfway knows
how much is left, and a client ringing about something has a number to say
instead of describing the heading.

## Canadian English

The report is written in Canadian English, which is its own thing rather than a
halfway house between the other two:

- **-ize and -ization**, like the US: optimize, specialize, prioritize,
  organization. Not optimise.
- **-our and -re**, like the UK: colour, behaviour, favour, centre, theatre.
- **"inquiry", never "enquiry."**
- **licence** (the noun), **defence**, **catalogue**, **travelled**, **cancelled**.

`scripts/check_audit_report.py` flags anything that slips. Run it on the audit
JSON before rendering — that is where the prose actually lives.

## How we talk to a client

Specific and evidence-backed does not mean alarmist. A report that oversells
every finding as catastrophic reads as a sales trick, not an audit, and
undermines the credible findings along with the weak ones. Calibrate severity
honestly using the rubric in `audit-methodology.md` — a Medium finding stated
plainly is more persuasive than a Medium finding inflated to sound Critical.

There is a second half to this, and it is the one that keeps going wrong.

**Write as the expert about to take the work on, not as an auditor marking
somebody's homework.** Every finding in this report can be written two ways
without changing a single number. One of them opens by telling a business
owner they are losing; the other says where the demand is and what we would do
about it. The second is not softer — it is the one that sounds like it comes
from somebody who has done this before.

| Don't | Do |
|---|---|
| Three named competitors already outrank you for the criminal defence searches Toronto is typing today. | Your three named competitors rank above you today for "criminal defence" searches in Toronto — those positions are the target. |
| On the searches we can track, tps.ca pulls 67,181 visits a month, and almost none of it is reaching you. | Toronto Police Service draws about 67,181 visits a month from these searches. That is live demand in your market, and it is what this plan goes after. |
| Your site is invisible for the terms that matter. | 3 of your priority searches are on page two — the shortest route to page one we have. |
| This is costing you roughly 65,000 visits a month. | About 65,000 visits a month are on the table in your market. |

Concretely:

- **State the opportunity, not the shortfall.** Never "losing", "missing out",
  "falling behind", "invisible", "bleeding", or "costing you" a figure.
- **Never "problem", "weakness", "failure" or "wrong" about their business or
  their site.** Severity ratings carry that weight already, in a place the
  reader expects it.
- **Name organizations, never domains.** "Toronto Police Service", not
  "tps.ca". A client who cannot identify a rival cannot judge the figure
  printed beside it. Where only the domain is known and the organization
  cannot be named with confidence, write "a competing site" — the checker
  flags acronym domains for exactly this reason.
- **Quote their keywords.** `ranking higher for "criminal defence"
  searches` — otherwise the reader has to work out where the term ends and the
  sentence resumes.
- **Say "you" and "your", constantly.** This is the one tone rule the audit
  does *not* share with the strategy document. A strategy is a letter about
  what we will do, and "you" belongs in its warm sentences and nowhere else —
  the benchmark runs 3 uses per 1,000 words. An audit is about the reader's own
  website, sentence by sentence, and the subject of nearly every sentence in it
  is theirs. The reference report the client approved runs about **80 per
  1,000**: "your page loads slowly", "your website is using the recommended
  protocol", "we found your phone number but not your address". The passive
  alternative — "page load speed is slow" — is exactly the ownerless prose the
  client has rejected twice. `check_audit_report.py` allows 70 per 1,000 and is
  only there to catch a report that is all address and no evidence.
- **Read every stat line left to right, once.** Figure first, then the words
  that finish the sentence: "**111** keywords where you are already in the
  top three", not "Terms you reach the top three for … 111 of the 498 we can
  see you ranking for". A line that has to be read twice was written for the
  person who already knows the answer.

`scripts/check_audit_report.py` flags the first three as REVIEW items. They
are review rather than failure because each has a legitimate use — a quoted
client complaint, a finding about a competitor — and a gate that fails good
work gets switched off.

**The same tone applies everywhere a client reads us**: the onboarding growth
plan, the monthly report, the portal, the site. It is one voice, and the
onboarding plan is where a prospect meets it first.


---

## Headings name the area, not the finding

A section's heading is the category audited — "Organic keyword visibility",
"Backlink profile", "Technical and on-page" — set in `category`. The finding
goes in `finding`, where there is room to state it properly.

A heading that is itself a finding has to be decoded before it can be read:

> ### Only one of your five priority searches makes your top 15, on page two

That is three facts folded into a line that fits none of them, and a report
whose headings need decoding does not read like one that knows its subject.
The same material, said in the right places:

> ### Organic keyword visibility
>
> One of your five priority searches appears in your top 15 results, at
> position 12 — the second page.

`teaser` is rendered under **Our recommendation**: a statement in its own
right, not a quotation hanging off a coloured rule. One sentence, names the
category of fix, stops.

## The map behind the grid

`local.map_image` is a data URI or URL of the ground the grid covers, drawn
behind the squares with the grid inset so the surrounding streets show around
it. Without it the grid is coloured abstraction — nobody can tell whether
"strong in the north, gone in the south" means three blocks or thirty
kilometres, which is the whole finding.

`scripts/fetch_map.py` builds one from the grid's own bounding box:

```bash
python scripts/fetch_map.py run.json --into audit.json
```

It needs Pillow, uses OpenStreetMap tiles, and writes straight into the audit
file's `local.map_image`. Credit OpenStreetMap wherever the map appears.

A rival's grid gets no map: the same ground twice is the same picture twice,
and the comparison is between the squares.

## Getting a PDF

`scripts/make_pdf.py` prints the rendered HTML and wraps it in 6ix's cover and
back pages:

```bash
python scripts/make_pdf.py report.html -o acme-audit.pdf \
    --client "Acme Plumbing" --date "10 November 2026"
```

That is the whole command — the covers are drawn from the artwork in
`assets/brand` (the polygon background, the logo, League Gothic), so any
client's name is set in the right typeface in the right place, and the title
shrinks to fit a long one.

**Why they are drawn rather than taken from the Canva export.** That export
carries `[CLIENT COMPANY NAME]` and `[DATE]` as real text in *subset* fonts —
the embedded League Gothic holds only the letters already on the page, so
editing the placeholder to another name would ask for glyphs that are not
there. The background and logo were lifted from the same file, so the result
is the same design with text that works for everybody.

If the design changes, replace `assets/brand/cover-background.png` and
`logo.png`, or pass finished pages with `--cover` and `--back` to use them as
they are. `--no-covers` gives the body alone. The measurements in `LAYOUT`
were matched to the supplied cover and verified against it.

League Gothic is bundled under the SIL Open Font License; the licence travels
with it in `assets/brand/LeagueGothic-OFL.txt`.


---

## `serp`, `positions`, `anchors`

Three small sections that cost nothing to produce and land hard, because each
one shows the client something they can go and verify in a browser.

### `serp` — their actual Google result

```json
"serp": { "site": "Northside Plumbing", "url": "https://northsideplumbing.ca",
          "title": "Northside Plumbing | Plumber in Toronto",
          "description": "Northside Plumbing provides plumbing services in Toronto…",
          "note": "Nothing in that snippet says emergency or 24-hour." }
```

Built from the page's own title and meta description — not invented, and not a
screenshot. The `note` is where the finding goes, and the finding is almost
always the same shape: the words that win the click are missing. Say that
Google rewrites snippets sometimes; the renderer's default caption does.

### `positions` — where the rankings sit

```json
"positions": { "source": "Ahrefs, Canada",
  "bands": [ {"band": "Position 1", "count": 1},
             {"band": "Positions 11–20", "count": 12,
              "note": "page two — the nearest real gains"} ],
  "verdict": "…" }
```

Bars are scaled against the **largest band**, not the total, so the shape of
the distribution is readable when one band dwarfs the rest; the caption says
so. Colour follows the first number in the band label — 1–3 good, 4–10 warning,
11–20 serious, beyond that critical — so the bands do not need explaining.

The 11–20 band is usually the sellable one: already ranking, one page from
traffic. Put the verdict there.

### `anchors` — what other sites call them

```json
"anchors": [ {"anchor": "northsideplumbing.ca", "links": 52, "kind": "url"},
             {"anchor": "Toronto plumber", "links": 2, "kind": "keyword"} ]
```

`kind` is one of `url`, `branded`, `keyword` or `generic`, and only colours the
bar. Ten rows maximum. The finding writes itself on most sites: a handful of
links describe the service and the rest say the domain name.

**This section is not a backlink list.** Do not put raw referring domains in a
client document without reading them first —
`seo-strategy-builder/references/off-page.md` explains why, and it is the
mistake that is easiest to make and most embarrassing to be caught in.
