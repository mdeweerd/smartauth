---
name: smartauth
description: Working conventions for smartauth (Dolibarr module mirrored from cap-rel/plugin-smartauth, the JWT/OAuth2/QR authentication point of the ERP). Load before any work on this repository: specification location, action log, TODO.md and PLAN.md discipline, git through the GitHub connector, issues, CI, and sub-agent usage.
---

# Working conventions for smartauth

Load and follow this file before touching anything in this repository.

## Locations

- Specification (single source of truth): docs/SPECIFICATION.md. Never
  build a feature that is not in it. When the scope changes, update it
  in the same commit as the code, with the FR number in the commit
  message.
- Plan and phasing: PLAN.md, with a short "Done" paragraph appended
  under each item as it is delivered.
- Steps in progress only: TODO.md. Update it after each completed
  step, not at the end of the session. Purge it once done. Anything
  not yet actionable goes to the issue tracker, not TODO.
- Action log: docs/ACTION-LOG.md, append-only, one entry per session.
- CI: .github/workflows/lint.yml (php -l, pre-commit),
  .github/workflows/analyse.yml (phpstan with the self-committing
  baseline .phpstan/github-baseline.neon), .github/workflows/test.yml
  (unit, integration on real Dolibarr 18 SQLite, http). One canonical
  suite script: .github/scripts/run-suite.sh. Local mirror of the CI
  run: bash build.sh.

## Pinned references

- Upstream: cap-rel/plugin-smartauth on inligit.fr, mirrored to the
  branch mdeweerd. The mirror carries no code divergence from
  upstream.
- Module floor: PHP 7.4, Dolibarr 18.0 to 24.x. CI leg: PHP 8.2 with
  the Dolibarr 18 SQLite harness (Composer packages
  cap-rel/dolibarr-integration-sqlite and
  cap-rel/dolibarr-module-tests, committed composer.lock).
- phpstan level 6, analysed at phpVersion 70400, scanning the real
  Dolibarr 18 sources in
  vendor/cap-rel/dolibarr-integration-sqlite/htdocs. PHPUnit ^9.6,
  one config per suite (phpunit.xml,
  phpunit-integration-dolibarr.xml, phpunit-http.xml).

## Commit discipline

- Work recorded outside a developer clone (agent environment) lands
  through the GitHub API/connector (push_files). Verify every push
  byte for byte afterwards: fetch the file, compare the reported blob
  SHA with the locally computed git blob hash of the authored copy. A
  mismatch means: redo the push, never "fix" the local copy.
- Factual commit messages. The FR number goes in the message when a
  commit changes the scope.
- Never leave completed work uncommitted "because it is only
  documentation".
- The .gitignore re-inclusion block at the end of .gitignore keeps
  docs/SPECIFICATION.md and TODO.md versioned on this mirror. Do not
  remove it. Do not extend it to generated files.

## Repo hygiene (.gitignore)

- vendor/, .phpunit.cache/, *.log, and the analysis temp dir
  (.phpstan-tmp/) are ignored. `git status` stays clean after a full
  local test run (`bash build.sh`). An untracked residue means a
  .gitignore entry is missing.

## Action log

- One entry per session (date, actor, goal, actions, decisions, next
  step), appended to docs/ACTION-LOG.md at the end of the session.

## Issues / work items

- Any problem or task not tracked in TODO.md or PLAN.md becomes a
  GitHub issue with a short factual title and labels (bug, feature,
  spec, infra, security, question). A security finding is an issue
  with the security label, never a code comment that silently
  documents a weakness.

## Sub-agents

- Bounded written objectives (files, sections, checks). Each
  sub-agent follows these same conventions. The main agent
  consolidates, commits, and writes the action log entry. The entry
  states which sub-agent produced what.

## Development constraints (quick reference)

- No Dolibarr core file modification. Hooks, triggers, and tabs only.
- Every UI string in the langs/ files, fr_FR first.
- The sql/ statements are idempotent. They replay on every
  activation.
- A CSRF token guards every state-changing request.
- Record-level isolation is the module's responsibility (device
  families, cross-tenant guards).
- No secret or token value in a log line.
- The mirror carries no module-code divergence from upstream. A code
  fix goes upstream first, then the mirror syncs it.

## Definition of done

- The specification, plan, and TODO exist and are committed. The
  pipeline is green end to end (lint, pre-commit, analysis, tests) on
  every run. The work is committed and pushed, TODO is purged, and
  the action log entry is appended. Follow-up work lives in TODO.md,
  in PLAN.md, or in an issue.
- The security audit of the delivered surface ran with the task: what
  it exposes, who may reach it, who must not (verified as a failing
  forbidden case), inputs validated, outputs escaped, data isolated.
  Its findings are a fix or a tracked issue. "It works" is not "it is
  safe".
