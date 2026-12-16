# Working in this repository

A WordPress child theme (`6ixClaude`) holding 6ix Developers' client portal, plus
the `.claude/skills/` set that does the actual SEO work for clients.

Layout and file inventory are in `PROJECT_CONTEXT.md` and `README.md` — read
those for *where things are*. This file is for *what goes wrong*.

---

## Before you say it works

```bash
bash tools/tests/run_all.sh
```

Runs everything: the SEO skills' usability and drift checkers, the audit
renderer suites, and the GA4/Search Console path. It must pass before any claim
that something is fixed, and it runs from any working directory.

PHP changes also need `php -l` on each touched file — CI lints every `.php` in
the repo and a parse error takes the whole deploy down.

| Command | What it protects |
|---|---|
| `bash tools/tests/run_all.sh` | everything below, in one go |
| `python3 tools/check_seo_skills.py` | the skills still work read cold: frontmatter, every path reference, every bundled script |
| `php tools/check_skill_drift.php` | metric keys and profile stages the skills quote vs. the code that emits them |
| `python3 tools/tests/test_keyword_set.py` | the keyword/topic/GMB set shape: named clusters, target pages, controlled vocabularies |
| `python3 tools/tests/test_strategy_language.py` | the readability gate — the client-letter benchmark passes, a document of fragments and bare imperatives fails |
| `python3 tools/tests/test_client_figures.py` | the document's progress bars and rings — above all that a downward metric is drawn shrinking toward its goal |
| `python3 tools/tests/test_section_budget.py` | each page template's section minimums actually fit inside its word limit |
| `php tools/tests/test_tracking.php` | the visitors graph's trend fit, and that no write reports success without a table |
| `php tools/tests/test_metric_math.php` | progress bars and trend arrows point the way the metric actually improves |
| `php tools/tests/test_css_reach.php` | every `six-*` class is styled on the tab that uses it — a rule inside one tab's `<style>` block renders the next tab unstyled, with nothing logged |
| `php tools/tests/test_proposal_accept.php` | accepting a figure writes to both tables, and a failed write leaves it pending |
| `php tools/tests/test_questionnaire_scope.php` | the form and the submit button agree on which questions exist — they diverged once and the questionnaire became unsubmittable with no visible blank question |
| `php tools/generate-questionnaire-reference.php` | regenerates the questionnaire docs from the schema — run after any question change, and commit the result |

Pushing to `main` deploys to the live site over SFTP. There is no staging.

---

## The mistake this codebase keeps making

**Writes that fail while reporting success.** It has happened with the
questionnaire (a column too narrow), the KPI table (never created), and the
wizard metrics (written to the wrong table). In every case the UI said "saved".

So:

- `dbDelta` **does not ALTER an existing table** when the statement says
  `CREATE TABLE IF NOT EXISTS` — its table-name regex captures `IF`. A column
  added to an existing CREATE statement is never applied to a live database.
  Add columns explicitly, gated on a schema signature, the way
  `six_seo_questionnaire_ensure_columns()` does.
- MySQL runs in **strict mode**. An `UPDATE` naming a column that does not
  exist, or a value longer than its column, fails the *entire statement* — not
  just that field. Batch writes need a per-column retry or they lose everything
  on one bad field.
- Wrap AJAX writes in `$wpdb->suppress_errors()`. An unsuppressed `print_error`
  writes HTML into the response body and corrupts the JSON.
- When a write fails, **say so in the response**. Silently skipping it is how
  all of the above survived as long as they did.

There is a sibling fault with the same signature: **CSS that never reaches
the page that needs it.** A `<style>` block written inside
`if($active_tab==='overview')` loads on exactly one tab, so a class the next
tab shares arrives with no rules — the layout collapses, nothing errors, and
there is no string to search for. It has happened twice: the target graphs
and the service-page switch, then the greeting row on the questionnaire.
`test_css_reach.php` matches the branches and checks every class. Anything a
second tab needs belongs in the always-emitted block at the bottom of
`customer-dashboard.php`, which says so.

---

## What we are not allowed to tell a client

These are commitments to clients, not style preferences. They outrank
convenience, and a plausible-looking number is worse than an absent one because
nobody can tell it apart from a real one.

- **No ROI, revenue or lead projections.** 6ix Developers does not promise
  returns. `seo_lifetime_value` and `seo_repeat_business` rank which keywords
  are worth competing for; they are never multiplied out into a figure.
- **Never state a client's own traffic as fact from Ahrefs.** Ahrefs estimates
  visits from the keywords it tracks. That is a different claim from "visits",
  and the client can check it against their analytics.
- **No invented measurements.** No bounce rate without GA4 connected, no page
  speed without a real PageSpeed run. An absent section is honest; a filled-in
  one is not. Mark gaps `[NEEDS DATA: …]`.
- **Canadian English in client-facing reports** — `-ize` and `-our` together,
  "inquiry" never "enquiry". `check_audit_report.py` enforces it.

---

## The SEO skills

`.claude/skills/seo-{audit-report,strategy-builder,content-production,client-pipeline}/`
are used in client sessions, not only here, so they must read correctly with no
knowledge of this repository. Qualify cross-skill references by full path
(`seo-strategy-builder/references/local-and-gmb.md`, not the bare filename), and
re-run `tools/check_seo_skills.py` after editing one.

Two data traps are documented at length and worth knowing before touching
anything local:

- A BrightLocal rank grid's `rank: 0` means **did not appear**, not rank zero.
  Averaging raw values scores the invisible points as the best ones.
- `summary.avg_rank` already accounts for that. Quote it; never recompute it.

### The deliverable can be accurate and still be worthless

Two failures here are not about facts, and both have shipped.

- **A keyword list with no clusters and no target pages.** Every number right,
  a hundred rows sorted by score, and the client cannot see their own site in
  it or tell what gets built first. The format is the deliverable:
  `seo-strategy-builder/references/keyword-strategy.md` is the contract, and
  `check_keyword_set.py` enforces the mechanical half of it.
- **Prose nobody can follow.** No typos, every sentence defensible, and the
  client reads it three times without learning what we are going to do —
  because it is built out of hedges ("consider improving where possible"),
  actions buried in nouns ("implementation of"), and terms used before they are
  explained. `seo-strategy-builder/references/plain-language.md` is the house
  style; `check_strategy_doc.py` counts the patterns and fails a document made
  of them.

Both checkers were widened after they rejected sets and documents that were
actually fine — a gate that fails good work gets switched off. Keep that
direction: when one fires on something correct, fix the checker and add the
case to its suite.

### The gate was pointed the wrong way for a year

Worth its own heading, because the failure was invisible from inside and cost
four rejected drafts.

`check_strategy_doc.py` was calibrated against a competitor's **audit** — a
dense, heavily labelled, imperative reference document written for an agency
audience, which is correct for an audit. A strategy document is a **letter**,
read front to back by a non-specialist and forwarded to a partner. Four
thresholds were therefore the wrong sign, and the model dutifully hit every
one of them:

| Check | Demanded | The benchmark actually runs |
|---|---|---|
| Paragraphs opening with a label | 25% floor | 3% |
| Bare imperatives | 3+ per 1,000 words | 0.0 |
| Sentences over 25 words | under 10% | 24% |
| Reading grade | 9–10 | 14.5 |

The document the client calls readable is **harder** by every standard
readability metric than the one he gave up on. Grade level, word length and
sentence length cannot see what makes writing readable.

Two things follow, and both are now enforced:

- **Every check runs against three documents before it ships:** the rejected
  strategy (must fail), the rewrite (must pass), and
  `seo-strategy-builder/assets/client-letter-benchmark.md` (must pass). A
  check that fails the benchmark is wrong, whatever it is measuring.
- **The example outranks the rule.** The model copies the worked example far
  more faithfully than it follows a prose instruction. When the voice is
  wrong, fix `client-letter-benchmark.md` first and the checker second.

One detection bug is worth knowing about because it hid the whole problem:
the label check only matched `Label:` with a colon or a bold run, while this
repo's actual habit is a bare fragment and a full stop — `The year's totals.
The plan delivers …`. It scored a 44%-labelled document at **0%** and kept
telling the model to add more labels.

### A limit that cannot be satisfied

`content-templates.md` shipped with service-page section minimums summing to
2,470 against a 2,500 ceiling, while `check_draft.py` also counted the SEO meta
block and the schema notes — about 250 words of instructions to the developer —
toward the same limit. Every individual range looked generous. Nobody added
them up, and the first writer to follow the contract had to leave four sections
short to stay inside the limit.

Two rules now, both enforced by `tools/tests/test_section_budget.py`:

- **A word count counts page copy.** From the H1 down to and including Key
  Takeaways. The meta block and `Schema Recommendations` are production notes,
  excluded from the count and reported separately.
- **Every template states its budget — the sum of its section minimums — and
  that sum must sit below the page type's floor in the profile's Content
  Standards table.** The test re-adds the table on every run, so the stated
  figure cannot drift from the ranges above it.

If a page genuinely needs more than its ceiling it is the wrong page type: a
blog post wanting 2,500 words is a resource guide, and a service page wanting
3,000 is two service pages.

---

## Conventions

- Work on the branch you were given; never push to `main` directly.
- Don't open a pull request unless asked.
- Match the surrounding style — this codebase is WordPress-flavoured PHP with
  tabs in `portal/`, and inline `<style>`/`<script>` in templates.
- Comments explain *why*, especially where the obvious approach is wrong. The
  `dbDelta` note above exists because someone will otherwise try it again.
