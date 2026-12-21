# Push mode: the automatic round

Push mode lets Kelpie fix review threads on an MR without a person pressing a button. It is
off unless the project's row says `push`; enrolling a project and switching it to push are the
maintainer's decisions, made per project.

| Mode | A proposal is pushed |
|---|---|
| `off` | Never |
| `propose` | When the MR's author or a maintainer gives that proposal a 👍: one proposal, gated, then pushed |
| `push` | By a 👍, as in propose mode, and also in an automatic round (below) without asking |

Kelpie puts 👀 on a proposal as soon as a 👍 or 👎 on it is queued; the result follows as a reply.

A proposal says which of these will happen to it. In `push` mode, a fix the automatic round will take (its edits are
stored and it fits the round's line cap on its own) says Kelpie will push it in the next automatic round, once the gate
passes, and that a 👎 before then drops it; the round can start within seconds. A fix the round will not take, and
every proposal in `propose` mode, says nothing has been pushed and waits for a 👍. Other fixes in the same round can
still put it over the cap; the round then says so in the thread and the proposal waits for a 👍.

## What starts a round

1. The webhook writes a job for a thread; the worker runs it and, as in propose mode, stores a
   proposal (exact-text edits) and posts it on the thread.
2. If the project is in `push` mode and the thread ended with a stored fix, the worker queues
   one `round` job for that MR and head. An MR has at most one open round job; later threads
   join it.
3. The round job waits while the MR still has open thread jobs, rechecking every minute, and
   stops waiting 15 minutes after it was created.
4. It then reads the MR's unresolved threads and takes those whose proposal is still `proposed`,
   a `fix`, made at the MR's current head, with edits stored. Declined, failed and
   other-head proposals are left out.

## What a round does

All the fixes go to the push round service: edits only in files the MR already changes, test
files, and files the thread's finding names by path (see below); one checkout, the project's gate
on the whole result, one `fix(review)` commit with a `Thread:` line per thread, one plain push
(never forced). A moved head or a rejected push changes nothing.
Each pushed thread gets `Fixed:` with the commit and is resolved only if Kelpie opened it. The
MR label becomes `triage: pushed`.

## Who wrote it: commit trailers and note footers

Every autofix commit and reply says it is Kelpie's, and which agent and model made it. The commit author
and committer stay the bot account. Example commit message of a push round:

```
fix(review): rename the helper

Applies the changes Kelpie proposed in these review threads.

Thread: 4f1c9a
Kelpie-Autofix: propose
Assisted-by: Kelpie autofix (openai/gpt-5.5)
```

`Kelpie-Autofix` is the marker the loop guard reads. `Assisted-by: Kelpie <agent> (<model id>)` is the
attribution: one line per distinct model in the round. The model is the one the run used, read from the proposal's
stored row; a row stored before that was kept has none, and its trailer is `Assisted-by: Kelpie autofix` alone
(no configured default is guessed). A push round names the agent `autofix` because the stored row keeps the model,
not whether the propose model or the fixing agent made the edits. An issue fix commit names `propose-model`.

The usage footer of every reply Kelpie writes from a model call opens with the same attribution, in the one footer
(there is no second one):

```
_Kelpie 1a2b3c4 · agent `fixer-agent` · model `openai/gpt-5.5`, effort default, 12.3k in / 1.0k out, $0.0105 (OpenRouter)._
```

The agent is `triage-model` (a triage reply), `propose-model` (a proposal from the one-shot model) or
`fixer-agent` (a proposal the fixing agent made). The model is the later call's when two calls sit behind one reply.

## Where a fix comes from: the propose model, then the agent

The propose model is one call that sees only the file the thread is on. When it finds no edit,
or its edits do not apply, Kelpie runs the fixing agent in the same scratch checkout: the
`claude` CLI, headless, with Read, Grep, Glob, Edit and Write only (no shell, no git, no
network beyond the model), on the same model as the propose step and under the same family
guard. It can read the whole repository, so it can add the missing test or change the file
the finding is really about. What it changed is measured from git, checked by the safety
policy (size, file count, protected paths, no deletes), posted as the proposal's diff and
stored as exact-text edits (one whole-file edit per file, or a new file), so a round replays it
like any other proposal. Its cost counts toward the project's spend cap. The CLI prices runs
from its own table, which may not know the model: a missing or zero cost is estimated from the
token counts at a deliberately high rate ($10 in / $40 out per million tokens). A run that
fails (an error, the 30-turn limit, a timeout) is still charged: its reported cost, the
estimate, or a flat $1.00 when nothing says what it spent. It is never counted as free.

The checkout keeps its git repository outside the work tree, and every git call names it and
turns fsmonitor and hooks off. While the agent runs, the work tree has no `.git` at all; after
it, a clean pointer is put back (replacing anything the agent left there), so a project gate
that calls git still works and a `.git/config` the agent might be talked into writing is never
read.

`KELPIE_FIXER_AGENT=off` on the worker switches the agent off; the propose model alone then
proposes, as before.

## Which files a fix may touch

- a file the MR already changes;
- a test file (`tests/` or `test/` folders, `_test.go`, `Test.php`, `.test.`/`.spec.` JS and TS
  files, pytest files), new or existing;
- a file the thread's opening note names by its path, such as `internal/dispatch/adapters.go`.

Anything else is left out of the round and the thread says why. The safety policy's protected
paths (CI, migrations, secrets, lock files, tool configuration, manifests) are refused whatever
the list says.

## Formatting

Before the gate, the round's changed files go through their language's formatter in the checkout, and what it writes
is what is measured, gated and committed. By default that is `gofmt -w` for `.go` files (the image carries `gofmt`);
`KELPIE_FORMATTERS` on the worker sets the list: `ext[,ext]=program args;...`, for example
`go=gofmt -w;py,pyi=black -q`, or `off` for none. The files are appended to the command as `./path`.

The unattended action guard allows a formatter (`format_files`, docs/security/context-scan.md) only as exactly one of
these commands, and only when `KELPIE_AUTOFIX_ENABLED` is `true`, followed by checkout paths of an extension that
command formats. A file whose real path is outside the checkout (through a linked directory) is not passed.

A formatter that fails (a file it cannot parse) or cannot be started refuses the round: nothing is pushed and each
thread says which program and files, so Kelpie never pushes code it could not format. An issue fix does the same
before its gate. The proposal's diff is the model's edit, so the pushed commit can differ from it by formatting.

The formatter runs in the worker, not the gate pod, because it writes the checkout. List only formatters that run no
code from the repository they format: `gofmt` only parses; a formatter that loads a JavaScript or PHP configuration
file would run the repository's code next to the worker's secrets.

## The gate

The round runs the project's gate: its `gate_command` (from the `projects` row), else
`make check` when the Makefile has a `check` target, else Kelpie's PHP gate. The value `ci`
runs nothing here: it is for a project whose toolchain Kelpie's image does not have (Go, for
ubixshepherd). Its merge request pipeline then gates the pushed commit, and every `Fixed:`
reply says the gate was not run here. A merge still needs a person's approval.

## After the push: the pipeline

A push starts the merge request's pipeline, and the pipeline can fail where the gate passed: a `ci` gate ran nothing
here, and a project's CI configuration can include files from other projects that the pushing account may not be
able to read. So before it replies, a round watches the pushed commit's newest pipeline (any ref, so a merge request
pipeline counts), reading it every 10 seconds for up to `KELPIE_PUSH_PIPELINE_WAIT` seconds (300 by default; `0`
replies at once, without watching). The worker does nothing else while it waits.

| The pipeline | The reply |
|---|---|
| passed | `Fixed:`, naming the pipeline |
| failed or was canceled | `Pushed <commit>, but its pipeline failed ...`, not `Fixed:`; the thread stays open |
| failed with no job and never started, or with CI configuration errors | `Pushed <commit>, but GitLab could not build its pipeline from the CI configuration ...`, not `Fixed:`; the thread stays open |
| still running when the wait ran out, skipped, or waiting on a manual job | `Fixed:`, saying what the pipeline was doing |

The commit stays on the branch either way, and the outcome is still `pushed` or `applied`: the reply says what is
known about it, and a person decides.

### When the pipeline cannot be built: the push account

GitLab builds a pipeline with the permissions of the account that pushed. A project whose `.gitlab-ci.yml` includes
a file from another private project (`include: project: ...`) gets a failed pipeline with no jobs ("error on the
CI/CD configuration file") when that account cannot read the other project. Kelpie clones and pushes fixes with
`KELPIE_BOT_GITLAB_TOKEN`; a project access token's bot is a member of its own project only, so it is often the
account that cannot read the include. The operator has two ways out:

1. Give the pushing account read access (Reporter or more) to the project the include comes from. This works when
   the bot token is a group access token, or a user's token, that can be added to that project.
2. Set `KELPIE_PUSH_GITLAB_TOKEN` (from uBixVault, like the other tokens) to a token whose account can push to the
   enrolled projects (Developer, `write_repository`) and read the included project. Kelpie then clones and pushes
   fixes with it, and its account starts the pipelines; everything else (notes, labels, reads) stays on the bot
   token. Unset, the bot token is used, as before.

## Outcomes

| Outcome | Meaning |
|---|---|
| `pushed` | Pushed by an automatic round |
| `applied` | Pushed after a person's thumbs-up |
| `failed` | Left out or refused; the thread says why |
| `proposed` | Still open, including a round that was over the cap |

## The round cap

A round is refused, with nothing pushed, when it has more than **5 threads** or changes more
than **80 lines** (the safety policy's figures, held in `PushRoundCapService`). Each thread gets
one "over the round cap" notice, not repeated by later rounds, and its proposal stays open: a
thumbs-up pushes it alone. The thumbs-up path is not capped, because a person asked for it.

## Settings

The cap figures are constants, and the mode is the project's row. On the worker, `KELPIE_PUSH_PIPELINE_WAIT` is how
long a round waits for the pushed commit's pipeline (seconds, default 300, `0` for no wait) and
`KELPIE_PUSH_GITLAB_TOKEN` the token fixes are pushed with (default: the bot token). A
per-project cap would need a column on the projects table.
