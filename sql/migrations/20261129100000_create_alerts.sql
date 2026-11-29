-- Migration: 20261129100000_create_alerts
-- Database: ubixkelpie
-- Description: ubixkelpie.alerts, one row per problem a person must fix (the model provider refusing for credits,
--              rejecting the key, or failing on consecutive calls). A row exists while the problem lasts: it counts
--              the failures, keeps when the first one happened, and marks when the alert was posted, so one problem
--              gives one post however many jobs hit it. The first call that works deletes the row (and, if an alert
--              was posted, posts that it recovered). posted_by and resolved_by hold the claim of the one process that
--              posts the alert or the recovery, so two processes never post the same one; a claim older than two
--              minutes that never finished (the process died) may be taken again. posted_at is set only once the
--              channel took the post. The table is created empty.
-- Author: Christopher W. Olsen

CREATE TABLE ubixkelpie.alerts (
    cause             VARCHAR(64)   NOT NULL,
    failures          INT UNSIGNED  NOT NULL DEFAULT 0,
    first_failure_at  DATETIME      NOT NULL,
    last_failure_at   DATETIME      NOT NULL,
    detail            VARCHAR(500)  NULL,
    posted_at         DATETIME      NULL,
    posted_by          VARCHAR(32)   NULL,
    post_claimed_at    DATETIME      NULL,
    resolved_by        VARCHAR(32)   NULL,
    resolve_claimed_at DATETIME      NULL,
    date_created      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_last_updated DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (cause)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
