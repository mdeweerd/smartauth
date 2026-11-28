# TODO

Steps in progress only. Completed work lives in the git history and in
docs/ACTION-LOG.md. Anything not yet actionable goes to the issue
tracker, not here.

- [ ] Verify the GitHub Actions pipeline that the phase 0 push
  started (lint, analyse, test). Let the analyse job commit the
  phpstan baseline on its first run. Fix every red job. Then purge
  this file and close phase 1 in PLAN.md.

- [ ] Regenerate composer.lock with a real composer: the phpstan
  2.3.7 entry and content-hash were hand-patched (no composer in
  the agent sandbox). Run composer update phpstan/phpstan -W on a
  machine with composer 2.x and confirm the lock diff shows only
  the phpstan entry.

- [ ] Verify the first phan run of the analyse workflow (job phan):
  it generates and commits .phan/baseline.txt on its first push run,
  then only findings new after that fail the job.

- [ ] Verify the regenerated 18-leg phpstan baseline of the
  DOL_VERSION fallback push: the workflow re-commits
  .phpstan/github-baseline.neon and the new baseline must hold no
  "Constant DOL_VERSION not found" entry. The DOL_DOCUMENT_ROOT push
  was verified path-free on both legs (7ba36f60, 8a59bdc8); the
  24.0.4 leg is untouched by this push.
