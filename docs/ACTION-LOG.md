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

## 2026-11-28 - CI currency pass (phpstan 2.3, action versions)

Actor: Vibe agent (Mario's environment), GitHub connector.

Goal: upgrade phpstan, exclude .gitlab-ci.yml from check-yaml, and
move the workflow action versions to the current majors.

Actions:

- composer.json: phpstan/phpstan ^1.10 -> ^2.3.
- composer.lock: phpstan entry 1.12.34 -> 2.3.7, content-hash
  recomputed. The lock was patched by script because no composer
  binary exists in the agent sandbox. The patch reproduces
  Composer's Locker::getContentHash (validated by reproducing the
  previous hash from the previous composer.json) and leaves every
  other package byte-identical.
- .pre-commit-config.yaml: pre-commit-hooks rev v5.0.0 -> v6.0.0
  (all used hook ids still exist in v6), and the check-yaml hook
  now excludes .gitlab-ci.yml because GitLab !reference tags are
  not plain YAML.
- Workflows: actions/checkout v5 -> v7, actions/setup-python
  v5 -> v7, actions/upload-artifact v4 -> v7. actions/cache stays
  v6 and shivammathur/setup-php stays v2 (both still the latest
  major).
- Byte-verified every pushed file against the authored copy.

Decisions:

- .phpstan.dist.neon stays untouched: of its parameters only
  cache.nodesByFileCountMax was removed in phpstan 2.0 (unused,
  silently ignored); analyseAndScan and customRulesetUsed remain
  valid. The first analyse run regenerates the baseline under
  phpstan 2 and absorbs the level-6 differences.
- The lock is hand-patched: regenerate it with a real composer
  (composer update phpstan/phpstan -W) when one is available.
  Recorded in TODO.md.

Pinned versions after this session: PHPStan ^2.3 (lock 2.3.7).
Actions: checkout v7, setup-php v2, setup-python v7, cache v6,
upload-artifact v7. pre-commit-hooks v6.0.0.

Security pass of the session: no secret added, no analyser rule
silenced (the check-yaml exclusion targets an upstream GitLab file
that is not valid plain YAML), no module code touched.

Next step: verify the pipeline run started by this push under
phpstan 2 (TODO.md), then regenerate composer.lock with a real
composer.

## 2026-11-28 - Analyse matrix: Dolibarr 24.0.4 leg; phpstan 2 config fixes

Actor: Vibe agent (Mario's environment), GitHub connector.

Goal: add Dolibarr 24.0.4 to the CI matrix (PLAN.md, Later) and make
the analyse workflow run under phpstan 2 at all.

Diagnosis (the analyse job was red on both pushes so far; the run
annotations name the causes):

- phpstan 2 rejects parameters.cache.nodesByFileCountMax, removed
  in 2.0: the parameter sits in the upstream .phpstan.dist.neon.
- phpstan 2 rejects parameters.baseline: the baseline placeholder
  was written with the 1.x "baseline:" key instead of the 2.x
  "ignoreErrors:".
- phpstan 2 source read (FileExcluderFactory): the analyseAndScan
  exclusions apply to scanDirectories entries too. The default leg
  scanned vendor/cap-rel/dolibarr-integration-sqlite/htdocs while
  .phpstan.dist.neon excludes vendor/* from analyseAndScan, so the
  scan would have silently covered nothing. Caught before a first
  successful run baselined a flood of unknown-class findings.

Actions:

- .phpstan.dist.neon: removed the single line
  "cache.nodesByFileCountMax: 512". The only edit of an upstream
  file so far; it will surface on the next upstream sync.
- .phpstan/github-baseline.neon: the placeholder now writes
  "ignoreErrors: []"; new .phpstan/github-baseline-24.neon with the
  same shape.
- analyse.yml, job phpstan: new step copies the harness htdocs to
  dolibarr-18/htdocs (hardlinks, vendor/ exclusion no longer
  applies) and .phpstan.github.neon scans that path instead of the
  vendor one.
- analyse.yml, new job phpstan-24 (needs: phpstan, so the two
  baseline commits of a first run land in order instead of racing
  on the branch): downloads the official Dolibarr 24.0.4 sources
  (actions/cache, key analyse-dolibarr-24.0.4-v1), analyses
  through the new .phpstan.github-24.neon, regenerates and commits
  its own baseline on the first run. Same idiom as the analyse
  workflows of dolibarr-extraitcompte and dolibarr-shippingtracker,
  at the exact tag 24.0.4.
- run-suite.sh: new phpstan-24 target; the usage line follows.
- Byte-verified every pushed file.

Decisions:

- The PHPUnit suites stay on the harness Dolibarr 18 alone:
  cap-rel/dolibarr-integration-sqlite publishes exactly one version
  (18.0.x-dev) on Packagist, checked on the p2 dev endpoint, and
  the upstream GitLab matrix drives phpstan per Dolibarr version
  (phpstan-php-82-doli-24), not the suites. The matrix today is the
  analysis matrix: 18 (harness sources) and 24.0.4 (official tag).
- Two jobs, not a strategy.matrix: each leg needs its own baseline
  file, so its own config include, and serialized baseline commits
  beat a per-job push race.
- Job names: analyse/phpstan, analyse/phpstan-24.

Security pass of the session: no secret added (the leg downloads
the public codeload tarball of the Dolibarr 24.0.4 tag), no
analyser rule silenced, no module code touched.

Next step: watch the run this push starts; each analyse leg
generates its baseline on its first run and only findings new
after that fail the job.

## 2026-11-28 - Phan static analysis job

Actor: Vibe agent (Mario's environment), GitHub connector.

Goal: add Phan next to phpstan in the analyse workflow (user
request).

State observed before this session: both phpstan legs are green
and their baselines are committed (0f321dfa for the Dolibarr 18
leg, c175e4ea for the Dolibarr 24.0.4 leg, both by
github-actions[bot]).

Actions:

- New .phan/config.php: module directories (admin, api, build,
  class, core, dolMapping, lib, public) and the ten root entry
  pages analysed, the official Dolibarr 24.0.4 sources parsed for
  context (dolibarr-24/htdocs/core, user/class, societe/class,
  projet/class, comm/action/class, fichinter/class, ecm/class,
  supplier_proposal/class, each verified to exist at the 24.0.4
  tag and to hold a class the module references), plus
  vendor/firebase/php-jwt for the JWT context. Legacy findings
  live in .phan/baseline.txt, generated and committed by the
  workflow on its first run; only findings new after that fail
  the job.
- New .ci/dolibarr-runtime.php: constants and page functions the
  entry scripts define at runtime (DOL_DOCUMENT_ROOT, DOL_DATA_ROOT,
  DOL_URL_ROOT, DOL_MAIN_URL_ROOT, MAIN_DB_PREFIX, NOLOGIN,
  llxHeader, llxFooter, newToken). Signatures copied from the
  actual 24.0.4 tag: htdocs/main.inc.php (llxHeader 13 params,
  llxFooter 3 params) and htdocs/core/lib/functions.lib.php
  (newToken). Same model as dolibarr-extraitcompte; the guards keep
  the file harmless against the real definitions.
- analyse.yml, new job phan (needs: phpstan-24, so the three
  baseline commits of a first run land in order instead of racing
  on the branch): phan.phar from the latest Phan release (6.0.11
  today), php-ast extension, composer install --no-dev for the
  runtime dependency context, the same Dolibarr 24.0.4 cache key
  as the phpstan-24 leg (analyse-dolibarr-24.0.4-v1), baseline
  bootstrap then load, failure annotations, raw log artifact
  (phan-log), baseline commit gated on push events.
- PLAN.md: Phan recorded in Later with a Started note. TODO.md:
  verify-first-phan-run item added.
- Byte-verified every pushed file against the authored copy.

Decisions:

- target_php_version 7.4: the module floor (composer.json php
  >=7.4, platform 7.4.33), consistent with the phpstan phpVersion
  70400 of .phpstan.dist.neon. The runner stays PHP 8.2 like the
  other jobs.
- Context directories chosen from the symbols the module actually
  references (grep over the analysed tree): Form, FormAdmin,
  FormFile, ExtraFields, CommonObject, Conf, HookManager,
  Translate, DoliDB, User, Societe, Project, Task, ActionComm,
  Fichinter, EcmFiles, SupplierProposal. MenuManager checked and
  NOT referenced: the menumanager entry of the extraitcompte
  globals map is dropped here.
- composer install --no-dev in the phan job: firebase/php-jwt is
  the runtime dependency the module calls (JWT), phpstan sees it
  through the composer autoloader, Phan needs the sources parsed
  for the same context quality.
- Phan is inline in the workflow, not in run-suite.sh: same as
  dolibarr-extraitcompte, phan.phar carries its own version.
- Job name: analyse/phan.

Security pass of the session: no secret added (the job downloads
the public phan.phar release and reuses the public codeload
tarball), no analyser rule silenced (the baseline is the snapshot
of the legacy findings, new findings still fail), no module code
touched.

Next step: watch the first phan run (TODO.md); it generates and
commits .phan/baseline.txt, then only findings new after that
fail the job.
