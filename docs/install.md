# Add Kelpie to a repository

What a GitLab repository needs for Kelpie's review and, optionally, for the rest of Kelpie
(triage, replies, fixes and the merge sign-off). Set the variables once on the **group**, so
every repository in it gets them; a repository then needs only the include and, for the
service features, a webhook.

## 1. Group variables (once per group)

Masked, **not** protected: merge request branches are unprotected, and a protected variable
never reaches their jobs.

| Variable | What it is |
| --- | --- |
| `OPENROUTER_API_KEY` | The OpenRouter key the review's model calls run on |
| `KELPIE_GITLAB_TOKEN` | A group access token named **Kelpie Review**, role Reporter, scope `api`. The review posts its threads with it. GitLab shows the token's name as the author of every review comment, so name it after Kelpie, not after the variable |

Optional, also on the group:

| Variable | Default | What it is |
| --- | --- | --- |
| `AI_REVIEW_MODEL` | `openrouter/anthropic/claude-haiku-5.5` | The review model |
| `AI_REVIEW_MODEL_PUBLIC` | unset | The model for repositories with an open-source license |
| `MERGE_APPROVAL_OWNERS` | unset | Users who may sign off their own merge requests |

Everything else (`AI_REVIEW_MODE`, the size and round limits) has a default; see
[ai-review.md](ai-review.md).

## 2. The include (once per repository)

```yaml
include:
  - project: ubixsys/ubixkelpie
    ref: dev
    file: ci/kelpie.yml
```

The job runs Kelpie's image on a runner tagged `shell` with Docker. Until the image is
published where any job can pull it, a repository outside `ubixsys/ubixkelpie` also needs
`KELPIE_REGISTRY_USER` and `KELPIE_REGISTRY_TOKEN` (a `read_registry` token) on the group.

## 3. The service features (optional)

Triage, replies, fixes and the 👍 sign-off run on the Kelpie service, which GitLab calls with a
webhook. Per repository, **Settings → Webhooks**: the Kelpie URL, the environment's
`GITLAB_WEBHOOK_SECRET`, **Merge request events** and **Emoji events**, SSL verification on.
The service writes as its own bot account (**Kelpie Bot**), which must be a member of the group
with the Developer role. See [merge-signoff.md](merge-signoff.md) for the sign-off job.

## Names that still work

Earlier setups used other names. Kelpie reads them when the new name is unset, so nothing
breaks on upgrade; set the new name, then delete the old one.

| Older name | Read by | Use instead |
| --- | --- | --- |
| `AI_REVIEW_GITLAB_TOKEN` | `kelpie-review` | `KELPIE_GITLAB_TOKEN` |
