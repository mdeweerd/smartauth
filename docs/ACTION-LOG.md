# Action log

Append-only history of the work sessions. One entry per session:
date, actor, goal, actions, decisions, next step. Never rewrite or
delete a past entry. The log lives in this repository because the
GitHub wiki is not reachable through the available tooling (user
decision, see PLAN.md).

## 2026-11-28 - Project initialization for GitHub (phase 0)

Actor: Vibe agent (Mario's environment), GitHub connector.

Goal: initialize mdeweerd/smartauth for GitHub per the
setup-new-project skill: specification, plan, TODO, project skill,
CI, action log.

Actions:

- Inspected the repository: branches master and mdeweerd, the upstream
  GitLab pipeline, the composer and phpunit setup, the sql/ layout,
  and the test suites.
- Pushed to branch mdeweerd, commit "project setup: specification,
  plan, TODO, action log, project skill, gitignore re-inclusions":
  docs/SPECIFICATION.md, PLAN.md, TODO.md, docs/ACTION-LOG.md,
  .agents/skill/smartauth/SKILL.md, .gitignore (re-inclusions).
- Pushed to branch mdeweerd, commit "GitHub CI: port the upstream
  pipeline (lint, pre-commit, phpstan, unit, integration, http)":
  .github/workflows/lint.yml, .github/workflows/analyse.yml,
  .github/workflows/test.yml, .github/scripts/run-suite.sh,
  .pre-commit-config.yaml, .phpstan.github.neon,
  .phpstan/github-baseline.neon (placeholder), build.sh.
- Byte-verified every pushed file against the authored copy after the
  push.

Decisions:

- The setup lands on branch mdeweerd (current, receives the upstream
  syncs). master stays as is.
- Full CI port: lint, pre-commit, phpstan, unit, integration, http.
  Single leg: PHP 8.2 plus the Dolibarr 18 SQLite harness. The version
  matrix is deferred (PLAN.md, Later).
- The specification and TODO are committed with .gitignore
  re-inclusions. This overrides the upstream SPEC*/TODO* team rule on
  this mirror only.
- The action log lives in the repository (docs/ACTION-LOG.md). The
  GitHub wiki is not reachable through the available tooling. User
  decision.
- phpstan scans the real Dolibarr 18 sources that the SQLite harness
  installs in vendor/, instead of the unreachable private caprel-stubs.
  A self-committing baseline (bankimport pattern) absorbs the legacy
  findings on the first run.

Pinned versions: PHP 8.2 runner (module floor 7.4, phpstan analysed
at phpVersion 70400). Dolibarr 18 through
cap-rel/dolibarr-integration-sqlite 18.0.x-dev. PHPUnit ^9.6.
PHPStan ^1.10, level 6. Actions: checkout v5, setup-php v2, cache v6,
upload-artifact v4.

Job names: lint/syntax, lint/pre-commit, analyse/phpstan, test/unit,
test/integration, test/http.

Security pass of the session: the setup adds no secret (the workflows
use the default token only), silences no analyser rule, and touches
no module code.

Next step: verify the pipeline that the push starts (TODO.md).
