-- Migration: 20261128100000_projects_triage_branches
-- Database: ubixkelpie
-- Description: ubixkelpie.projects gains triage_branches, the MR target branches Kelpie triages in that project
--             : a JSON list of branch names. NULL means dev and staging, so every project enrolled
--              before this migration behaves exactly as before. A trunk repo (one that releases from main) lists
--              ["main"]. Kelpie still pushes only to the MR's own source branch, never to a target branch.
-- Author: Christopher W. Olsen
-- AlterAck: the column is nullable with no default, so the ALTER is instant on any table size.

ALTER TABLE ubixkelpie.projects
    ADD COLUMN triage_branches TEXT NULL AFTER protected_paths;
