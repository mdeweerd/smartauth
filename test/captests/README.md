# Reporting a run to capTests

The recette cases of this module live on the capTests platform, project `smartauth`
(case references `SMA-001` and up). This directory holds the reporter that turns a real
run of the PHPUnit suites into coverage on that platform. SmartAuth has no Playwright
suite, so PHPUnit is the only source.

## How a test is bound to a case

A test declares the case it exercises with a tag on the method. That tag is the only
binding; the reporter reads it from the sources, so adding a tag is enough for the case to
be reported from then on. There is no mapping file to keep in step.

```php
    /**
     * @group SMA-003
     */
    public function testExportExtrafieldDataWithSellist(): void
```

A test may carry several tags when it contributes to more than one case.

## Full or partial coverage

A passing test counts its case as verified only through a full link, and every link is full
unless the test says otherwise. When the tests of a case check just part of what the case
expects, mark each of them partial next to its tag:

```php
    /**
     * @group SMA-003
     * @captests-partial SMA-003
     */
    public function testExportExtrafieldDataWithSellist(): void
```

A partial case waits for a manual verdict on the platform instead of passing on the strength
of tests that do not check all of it. A partial mark without the matching tag stops the
reporter. `report.sh` passes `--sync-links`, so the platform follows the sources at each run.

## Running it

Everything at once, for the version of the module descriptor:

```bash
make captests-report
```

or for a given version:

```bash
export CAPTESTS_TOKEN=...          # Sanctum token with the mcp ability
test/captests/report.sh 2.0.70
```

`report.sh` runs the three suites with the `phpunit*.xml.ci` configurations, which do not
stop at the first failure, then reports them in a single call. It exits non-zero when a
suite was red, but reports either way: that is what turns a failing test into a regression
badge.

Checking the payload without sending anything:

```bash
vendor/bin/phpunit -c phpunit.xml.ci --no-coverage --log-junit test/captests/junit-unit.xml
vendor/bin/phpunit -c phpunit-integration-dolibarr.xml.ci --no-coverage --log-junit test/captests/junit-integration.xml
vendor/bin/phpunit -c phpunit-http.xml.ci --no-coverage --log-junit test/captests/junit-http.xml
php test/captests/report-to-captests.php --version 2.0.70 --dry-run
```

Options:

- `--version <x>` : the capTests version the results belong to, required
- `--ci-ref <x>` : run identifier; replaying a run with the same identifier replaces its
  results instead of adding to them
- `--dry-run` : print the payload and send nothing
- `--sync-links` : declare every tag as a test link, full or partial, before reporting;
  `report.sh` always passes it
- `--junit <path>` : JUnit report to read, repeatable; defaults to the three files
  `report.sh` produces

Environment:

- `CAPTESTS_TOKEN` : token, never commit it
- `CAPTESTS_TOKEN_FILE` : file to read the token from, when it is not in the environment
- `CAPTESTS_URL` : endpoint, defaults to `https://tests.cap-rel.fr/api/v1/mcp`
- `CAPTESTS_PROJECT` : project reference, defaults to `smartauth`

## Sharing the token across a team

`report.sh` looks for the token in this order: `CAPTESTS_TOKEN`, then
`CAPTESTS_TOKEN_FILE`, then `~/.config/captests/token`, then the first
`.captests-token` found walking up from the repository. The last one is how a team
shares a single token through its common development directory:

```bash
# Once, by whoever holds the token. Above the repositories, never inside one.
umask 027
printf '%s\n' '<token>' > /home/groups/devs/.captests-token
chgrp devs /home/groups/devs/.captests-token
chmod 640  /home/groups/devs/.captests-token
```

Every member of the `devs` group then runs `make captests-report` with nothing to set
up, and nobody outside the group can read the file. In CI, define `CAPTESTS_TOKEN` as a
protected variable of the project and the environment wins over every file.

## What is reported, and what is not

Only tests the reports actually contain are sent. A tagged test that did not run is listed
on the console as absent and stays out of the payload: a case is never reported as passing
on the strength of a test nobody executed. An executed test carrying no tag is counted and
ignored.

A call capTests refuses answers HTTP 200 with the error in its body (unknown project,
missing right): the reporter reads it, prints the reason and exits 1, so `report.sh` never
claims a report that was not recorded. Reports left by an earlier run are deleted before
the suites start, so a suite that crashed cannot resend old results.

Every result is sent per test, with its own outcome, so a case is marked as a regression
only when a test that covers it failed, not when some unrelated test of the same class did.
