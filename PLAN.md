# Plan

The phases group the work by value and by dependency. When an item is
delivered, a short "Done" paragraph is appended under it. The plan
stays the map, the git history the road.

## Phase 0 - Environment and scaffolding (this setup)

- Write docs/SPECIFICATION.md, PLAN.md, TODO.md, and the project skill
  .agents/skill/smartauth/SKILL.md. Open the .gitignore re-inclusions
  for the specification and TODO (the upstream team rules ignore
  SPEC*/TODO*).
- Port the upstream GitLab pipeline to GitHub Actions: lint (php -l
  plus pre-commit), analyse (phpstan), test (unit, integration on real
  Dolibarr 18 SQLite, http). One canonical suite script
  .github/scripts/run-suite.sh, and the local mirror build.sh.
- Start the action log (docs/ACTION-LOG.md) with the pinned versions,
  the job names, and the decisions.

Acceptance: the files land on branch mdeweerd, byte-verified after
the push (NFR-8). The setup adds no secret anywhere (NFR-9) and
touches no module code.

Done: pushed as two commits on 2026-11-28, "project setup:
specification, plan, TODO, action log, project skill, gitignore
re-inclusions" and "GitHub CI: port the upstream pipeline (lint,
pre-commit, phpstan, unit, integration, http)". Deliberately left
open: the pipeline runs are not verified yet (phase 1).

## Phase 1 - CI green end to end on GitHub

- The push of phase 0 starts the workflows. On its first run, the
  analyse job regenerates the committed phpstan baseline
  (.phpstan/github-baseline.neon) and commits it back itself.
- Make each job green: lint/syntax, lint/pre-commit, analyse/phpstan,
  test/unit, test/integration, test/http. Fix a red job in the
  workflow or in the baseline, never by silencing rules for new code
  (NFR-8). Every finding becomes an issue.

Acceptance: one pipeline fully green on branch mdeweerd, the baseline
committed, TODO.md purged, and the action log records the result.
Security pass of the phase: the workflows hold no secret, the
analyser rules stay active, and the artifacts carry no credential
(NFR-8, NFR-9).

## Phase 2 - Security audit pass over the exposed surface

- Walk NFR-1 to NFR-9 against the as-built module surface (the public
  front controller, the REST routes, the OAuth2 endpoints, the QR
  pairing, the registration). Verify each forbidden case as failing
  through the mirrored suites, never as assumed.
- Record every finding as a GitHub issue with the security label. A
  finding becomes a fix or a tracked issue, never a code comment.

Acceptance: the audit entry in the action log names what was checked,
what failed, and the issue numbers of the findings.

## Later / on demand

- A PHP and Dolibarr version matrix on GitHub Actions, mirroring the
  upstream GitLab matrix.

  Started: the analyse matrix now covers Dolibarr 18 (the harness
  sources of the single leg, copied out of vendor/) and the official
  Dolibarr 24.0.4 sources, job phpstan-24 (2026-11-28). The PHPUnit
  suites stay on the harness Dolibarr 18, the only harness version
  published on Packagist, and the PHP matrix remains open.
- A Phan static analysis pass next to phpstan.

  Started: job phan of the analyse workflow runs Phan (phan.phar
  latest, php-ast) over the module code with the official Dolibarr
  24.0.4 sources and the runtime composer dependencies as context,
  and commits its own baseline on the first run (2026-11-28).
- A coverage job (pcov) on the default branch.
- A port of the GitLab-only jobs (DoliNews announcement, zip build),
  if the GitHub side ever releases.
- A contribution of the GitHub CI back upstream, if upstream wants it.
