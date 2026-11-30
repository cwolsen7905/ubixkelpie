# Triage confidence, discussion and needs-context

How triage decides whether Kelpie may go on to a fix, and what it does when it cannot tell what a
thread or issue wants.

## Confidence

Both triage prompts (review threads, issues) ask the model for a `confidence`: `high`, `medium` or
`low`. A missing or unknown value is read as `low`.

`TriageConfidencePolicy` gates the `fix` class only. A fix below the threshold (default `medium`)
becomes `needs_human`; the model's reason is kept and the reply names the confidence. Nothing is
proposed or pushed on that thread or issue. Every other class passes through unchanged. The
threshold is a constructor default of the policy; it is not yet configurable per environment.

On a thread the gate runs before `SafetyPolicy`, which still checks the real diff afterwards.

## Discussion is needs-human

A thread or issue that is a discussion, a question or an opinion, not a defect, is `needs_human`
and never `fix`. Both prompts say so. There is no new class for it: `needs_human` already means no
fix and a person's attention.

## The code a review thread is judged against

Triage of a review thread is shown code from the repository at the merge request's head
(`CodeContextService`), not the finding's text alone:

1. **The file the thread is on**, numbered, about 40 lines each side of its line (or the first `path:line` a
   general note names).
2. **Other code the thread names**, from the finding and the replies: files named by path (`internal/daemon/auth.go`,
   with or without a line; up to 4), then where the functions and types it names in backticks or as `Name()` are
   defined (up to 4 names, found with GitLab's code search at the head; a definition only in a test file is passed
   over). Up to 6 excerpts and 24,000 characters in all. A finding about a request's path through middleware is then
   judged with the middleware in view, and the prompt says a finding about a code path is never dismissed from one
   part of it.
3. **What the model asks for.** When the code shown is not enough, the model may answer `needs_context` with
   `"need"`: up to 5 paths or names. Kelpie reads them the same way and asks the same model once more; only when that
   second look is still `needs_context` is a person asked. Both calls count toward the thread's cost.

GitLab rate-limits search per user; a refused search stops the searches of that run, and triage goes on with the
code it has. All of it is untrusted data in the prompt, scanned like the thread text.

## Needs-context

When the model cannot tell what the text asks for, or the repository cannot show what it needs, it answers
`needs_context` and says in its reason what is missing. For a review thread it first asks to read code, as above.

- **Issue:** one comment asking for it, and the label `kelpie::needs-context`.
- **Review thread:** a short reply (`ReplyService`); the MR is marked `kelpie::needs-you`.

## Triaging again after a reply

- **Review thread:** any new note from a person makes the thread unanswered again
  (`ReplyService::isAnswered`), so the next run triages it with the reply in the thread text.
- **Issue:** an issue whose newest triage comment is `needs_context` is triaged again when a triage
  run is queued for it with the person's reply (fenced as data like the
  issue), and the newest triage comment decides from then on. A run with no reply asks nothing new:
  it keeps `needs_context` and only repairs the label. A marker with an unknown class is skipped.
  Known gaps, both outside the triage code: nothing queues that run when someone comments on an issue
  yet, and the old `kelpie::needs-context` label is not removed when the second verdict is a different class.
