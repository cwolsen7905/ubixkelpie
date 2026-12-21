# AI review for merge requests

There are two engines with the same behaviour and the same thread markers:

- **`kelpie:review`** (this is the one that stays): a command in Kelpie's image, in
  `php/Kelpie/Service/Review`. A repo includes `ci/kelpie.yml`, which runs the job `kelpie-review`.
  See "The kelpie:review command" below.
- **`ai-review-mr`** (`ci/ai-review/`): the original shell job, which runs OpenCode in a Node
  container. It stays until repos have moved to `kelpie:review`, then it is removed. Everything in
  the rest of this page that is not marked otherwise describes both.

## How it relates to `code:review`

| | uBixCore `code:review` | Kelpie AI review |
|---|---|---|
| Checks | lint, static types, tests, naming, layering, conventions | logic bugs, security, edge cases, design smells, missing tests for changed behaviour |
| Nature | deterministic, the gate | judgement, advisory first |
| Fails when | any tool is red | `blocking` mode and a high-confidence blocker/major finding stands |

They do not overlap. The review is told not to report what a linter, type checker or
`code:review` would catch, and to treat a repository's standards documents as context:
`CLAUDE.md`, `AGENTS.md`, `CONTRIBUTING.md`, `docs/standards/**/*.md` and an optional
`.ai-review.md` (repo-specific review notes: what to look hard at, what to ignore). They
are read from the **target branch**, so an MR cannot rewrite the rules it is judged by.

## The kelpie:review command

```bash
php bin/ubix kelpie:review                      # in an MR pipeline: reads the CI_* variables
php bin/ubix kelpie:review --dry-run --diff my.diff --canned reply.json --repo .
```

`--dry-run` never calls GitLab and prints the validated review and every comment it would post.
`--diff FILE` reviews a diff file, `--canned FILE` uses a file as the model's reply, `--existing FILE`
dedupes against a JSON file of discussions. Exit codes are those of the shell job: `0`, `1` blocking
findings in `blocking` mode, `75` could not run, plus `2` for an unknown `AI_REVIEW_MODE`.

### Include it

```yaml
include:
  - project: ubixsys/ubixkelpie
    ref: dev                       # a release tag, once there is one
    file: ci/kelpie.yml
```

The job pulls `KELPIE_REVIEW_IMAGE` (default `$CI_REGISTRY/ubixsys/ubixkelpie:dev`) and runs the
command in it. It needs the same two group variables as the shell job (`OPENROUTER_API_KEY`,
`AI_REVIEW_GITLAB_TOKEN`) and **no Kelpie server or database**. A repo that is not Kelpie logs in to
the registry with `KELPIE_REGISTRY_USER` / `KELPIE_REGISTRY_TOKEN` (a read-registry deploy token) or has
its project on Kelpie's job-token allowlist; the default login is the job's own token.

The `AI_REVIEW_*` variables, defaults, skips, caps, dismissal and dedupe below apply unchanged. What
differs from the shell job:

| | Shell job | `kelpie:review` |
|---|---|---|
| Model engine | OpenCode (Node) in a tools container | A bounded loop in PHP over OpenRouter tool calling |
| Tools | `read`, `grep`, `glob`, repo mounted read-only | the same three, run by `RepoToolsService`: paths stay inside the checkout (no `..`, no symlink out, never `.git`), results capped; `vendor/` and `node_modules/` are skipped by `grep` and `glob` |
| Secrets in the model's reach | the GitLab token is not in OpenCode's environment | the model only ever sees tool output; the token is used by the GitLab client alone |
| Model turns | OpenCode's own limit | `AI_REVIEW_MAX_TURNS` (default 12); the last turn has no tools, so the model must answer |
| `AI_REVIEW_MODEL` | `openrouter/<id>` | the same; the prefix is dropped for the API |
| `AI_REVIEW_EFFORT` | `opencode --variant` | OpenRouter's `reasoning.effort` |
| Usage stamp | OpenCode's estimate | OpenRouter's reported tokens and cost, summed over the run's calls |
| Attribution | none | the stamp opens `Kelpie <build> · agent `review-agent` · model ...` (the build is the image's short commit, or `(unknown build)`), so the note says who wrote it and which build; the model named is the one the review asked for (`AI_REVIEW_MODEL`), as the run reports no other |
| Class placement | not reported (the prompt calls layering machine-checked) | reported: see below |

### Class placement

Until a machine check exists, the prompt asks the model to report a **new** class that sits outside
the uBixCore family layout: a directory that is not a family (a `Foo/` holding a `BarService`), a name
whose suffix belongs to another family, business logic in a controller or command, or a layer reached
around. Existing misplaced classes are not this change's fault and are not reported. A repository's
own standards documents can name a directory as a family.

### Shadow

`AI_REVIEW_SHADOW: "true"` makes a run post **one** summary note and no threads, mark it as a shadow
run, use its own marker (`<!-- kelpie-review:shadow ... -->`, so it never replaces the other engine's
note), list what it would have opened, and never exit `1`. Kelpie's own pipeline runs it this way
beside the template's `ai-review-mr` until it is judged good enough to drop that job and turn the
shadow off. Both have happened: `kelpie-review` is live, and the template's `ai-review-mr` is switched off in
`.gitlab-ci.yml`.

## Include the shell job

```yaml
include:
  - project: ubixsys/ubixkelpie
    ref: dev                       # or a tag, to pin
    file: ci/ai-review/ai-review.yml

variables:
  AI_REVIEW_REF: dev               # the same ref: the scripts are fetched at it
  AI_REVIEW_MODE: advisory
```

If the repo's pipeline has its own `stages:` without `test`, put the job on one of them:

```yaml
ai-review-mr:
  stage: lint-and-test
```

Needs a runner tagged `shell` with docker (override `tags` the same way).

## Secrets

Two **masked, unprotected** group variables on `ubixsys` (MR branches are unprotected, so a
protected variable would never reach the job). The canonical copies live in uBixVault.

| Variable | What |
|---|---|
| `OPENROUTER_API_KEY` | OpenRouter key the review runs on |
| `KELPIE_GITLAB_TOKEN` | group access token, Reporter role, `api` scope: posts the threads and fetches the scripts. `kelpie-review` also reads the older name `AI_REVIEW_GITLAB_TOKEN` when this one is unset |

With either missing the job exits **75**, posts an UNREVIEWED note when it can, and is
allowed to fail. It never turns a pipeline red for being unconfigured.

## Variables

| Variable | Default | |
|---|---|---|
| `AI_REVIEW_MODE` | `advisory` | `advisory`: threads are posted, the job never fails. `blocking`: exit 1 on a standing blocker/major finding with high confidence |
| `AI_REVIEW_MODEL` | `openrouter/anthropic/claude-haiku-5.5` | any OpenRouter model as `openrouter/<id>` |
| `AI_REVIEW_MODEL_PUBLIC` | unset | `kelpie-review` only: the model for a repo GitLab detects an open-source license in (BSD, MIT, Apache, GPL, ...). It may be a `-contributor` tier that trains on the code. Unset, or a license that cannot be read, keeps `AI_REVIEW_MODEL`. If it gives no valid review (a training tier the account's data policy excludes answers 404), the review runs again on `AI_REVIEW_MODEL`. Set the same value in the worker's Vault: triage then refuses both review families on open-source projects, and on projects whose license it cannot read |
| `AI_REVIEW_BASE_BRANCH` | `dev` | only MRs targeting this branch are reviewed |
| `AI_REVIEW_REF` | `dev` | ref of `ubixsys/ubixkelpie` the scripts are fetched at; keep equal to the include `ref` |
| `AI_REVIEW_IMAGE` | `node:24-alpine` | container the review runs in; pin by digest for reproducibility |
| `AI_REVIEW_OPENCODE_VERSION` | `1.19.0` | pinned `opencode-ai` npm version |
| `AI_REVIEW_MAX_LINES` / `AI_REVIEW_MAX_BYTES` | `3000` / `153600` | above either: "too large, human review required" |
| `AI_REVIEW_MAX_ROUNDS` | `3` | rounds per MR; one round is one new head commit (a rerun of the same commit is the same round; a skipped or unreviewed push still uses one) |
| `AI_REVIEW_EXTRA_LABEL` | `review:extra` | the MR label that allows more rounds |

## What a run does

1. Skips drafts (`Draft:`/`WIP:`), docs-only changes (every changed file is `*.md`, `*.rst`, `*.txt`, `*.adoc`,
   `LICENSE*` or `CHANGELOG*`), and an empty diff.
2. Builds the diff without lockfiles, `vendor/`, `node_modules/`, `dist/`, minified,
   source-map, snapshot and generated files.
3. Over the size cap, or past the round cap without the label: posts a note and stops. Past the round cap no
   model runs and no thread is opened: the summary says the review is done, names the commit that was not
   reviewed, and keeps the list of rounds that ran.
4. Runs OpenCode (`opencode run`) in a container with the repo mounted **read-only** and
   only `read`, `grep` and `glob` allowed (no shell, edit or web). The GitLab token is not
   in OpenCode's environment. The container runs as the runner's own uid/gid on a cached
   tools image (`ai-review-tools:<hash>`, built once per image + opencode version), so
   nothing it writes is root-owned and the job's workdir is removed by plain `rm`.
5. Validates the reply with `jq` (one retry on bad JSON). Two failures: UNREVIEWED, exit 75.
   Each failed attempt (no JSON, invalid JSON, or the model run failing) logs a diagnostics
   block to the job log with **metadata only**: why it failed, the model, `finish_reason`, prompt
   and completion token counts, any error event or OpenRouter error field (masked), and the
   reply's size in bytes. The reply's text is never written to the job log, because a model can
   echo a credential it saw in the diff or the repo and job logs are widely readable.
   The first 4 KB of the reply is kept as `ai-review-diagnostics/attempt-N.txt`, a job artifact
   for one week, after masking. Masking covers AWS access keys (`AKIA…`, `ASIA…` and the
   other IAM id prefixes), PEM private key blocks (`-----BEGIN … PRIVATE KEY-----`, including a
   block cut off before its END line), GitHub tokens (`ghp_…`, `github_pat_…`), `glpat-…`, `sk-…`,
   Slack `xox…` tokens, Stripe `sk_live_`/`rk_live_` keys, Google `AIza…` keys, other GitLab tokens (`glrt-`, `gldt-`, `glptt-`, `glcbt-`), bare JWTs, bearer and `Authorization` headers, `key=value` pairs named like
   a token or password, and the two configured secrets. Masking is pattern-based, so treat the
   artifact as sensitive anyway.
   The artifact can exist for a run that **succeeded on retry**: if attempt 1 failed and attempt 2
   produced a valid review, the job is green but still carries `attempt-1.txt`. Start there
   when a job says "no JSON object I could parse": `finish_reason: length` means the reply was
   cut off, an error field means the provider failed, an empty reply with no error may be a refusal.
6. Posts one inline thread per new finding (a plain thread if GitLab refuses the position;
   the reason is in the job log) and one summary note, replaced on every push. A finding
   already open or dismissed is matched by its id or by file + title, so a reworded slug does
   not duplicate it. A finding on a line an open thread already covers is listed in the
   summary instead of becoming a second thread (a blocker is still posted). Just before
   posting, the discussions are read again, so a thread another job posted while the model
   ran is not posted twice.
   A finding with `line: 0` is about a file or package, not a line: it is listed in the
   summary under "Not tied to one line" and opens no thread (it still counts toward
   `blocking`).
   An open thread is listed as "no longer reported" only when the lines it points at changed
   since it was posted (its marker carries the commit sha; an older thread uses its diff
   position's). Otherwise it is still open, and "Already open" counts it. A thread whose
   commit is not in the checkout, or that has no known commit, is treated as still open.
   Listed threads are never resolved automatically.

A review that finds nothing is not silent: the summary becomes a plain note (no thread to
resolve) saying the review ran with no findings, the model, the full commit sha and the files
covered. A skipped review (docs only, nothing reviewable) says so in the same note. Later
runs replace that note.

The summary note is posted once and edited in place on every later push, so the time GitLab shows on it is
when round 1 posted it, not when its text was written. Each version ends with the rounds so far and the commit
of each (`Rounds so far: 1 on 53ad148a, 2 on f785ad5d, 3 on 086792ee`), kept in the note's marker
(`rounds=...`), so a "round 3 of 3" body is not read as older than the threads round 3 opened.

Output schema: `{verdict, summary, findings:[{severity, confidence, file, line, title,
why, fingerprint}]}`; see `ci/ai-review/prompt.md`.

## Labels

`kelpie:review` keeps two labels on the merge request, so the MR list shows where the review is without
opening the MR. Each is a set of which the MR carries one at a time: setting one takes the rest of its set
off, and the MR's other labels are left alone. (This GitLab's free plan does not enforce scoped labels, so the
review keeps each set exclusive itself.) The labels are created in the project the first time a run needs
them, with a colour and a description. The shell job does not set them.

| `kelpie-review::` | When |
|---|---|
| `reviewing` | the model is running on the latest commit |
| `reviewed` | the review ran and threads are open |
| `clean` | the review ran and no review thread is open |
| `last-round` | this was round `AI_REVIEW_MAX_ROUNDS` and threads are open: the next push is not reviewed without `review:extra` |
| `hard-cap` | a push past the round limit: no review ran, a person must review |
| `skipped` | docs only or nothing reviewable |
| `unreviewed` | the review could not run, or the diff is over the size cap |

| `kelpie-findings::` | The worst finding still open |
|---|---|
| `blocker` / `major` | an open thread of that severity |
| `minor-only` | only minor or nit threads (an open thread whose severity cannot be read counts as minor) |
| `none` | no review thread is open |

The worst finding counts the threads already open and this run's findings a person has not dismissed.
`reviewing` and an unreviewed run leave the findings label as it was. The last round also says so in the
summary note. A shadow run sets no label; a dry run prints the labels it would set. A label GitLab refuses is
logged and never fails the job.

## Overrides

- **Dismiss a finding:** resolve its thread with a reply starting `Dismissed: <reason>`.
  That finding is skipped from then on (its identity is the file plus the issue slug, not
  the line, so it survives edits). Resolving without that word means "fixed": if the same
  finding comes back it opens a new thread.
- **More rounds:** add the `review:extra` label.
- Agents never resolve these threads.

Exit codes: `0` reviewed or skipped, `1` blocking findings in `blocking` mode, `75` could
not run (configured as `allow_failure: {exit_codes: [75]}`).

## Models and cost

| Model | Price (in/out per 1M tokens) | |
|---|---|---|
| `openrouter/anthropic/claude-haiku-5.5` | $0.10 / $0.50 | default |
| `openrouter/meta/muse-spark-1.3-contributor` | $0.10 / $0.20 | cheap fallback |

The `-contributor` tier **trains on the prompts it receives**, including the code under
review. That is acceptable for the BSD open-source repos this is built for; do not point it
at private code. Ids and prices were checked against OpenRouter on 2026-10-14. A review of
a typical 500-line diff is on the order of 20-40k input tokens, i.e. cents or less. The cost
guards (skips, size cap, 3 rounds) bound the worst case.

## Try it locally

```bash
ci/ai-review/test/run-tests.sh                 # dry-run tests, no network or model

ci/ai-review/review.sh --dry-run --repo . --diff my.diff                       # real model
ci/ai-review/review.sh --dry-run --repo . --diff my.diff --canned reply.json   # canned reply
```

`--dry-run` prints the validated JSON and every comment it would post, and never calls
GitLab. Needs `bash`, `jq`, `curl`, `git` and, for a real model, `opencode` and
`OPENROUTER_API_KEY`.

## Notes

- **A job retry reuses the pipeline's old CI config.** After changing `ai-review.yml` or `kelpie.yml` (or
  the include ref), verify with a new push, not a retry; `review.sh` itself is fetched fresh
  at `AI_REVIEW_REF` on every run.

- Findings are only as good as the model. Advisory mode exists so a pilot can measure noise
  before anything can block a merge.
- The diff, MR title and standards are untrusted data to the model, and the prompt says so;
  the read-only, no-shell tool set is what actually bounds a prompt injection.
