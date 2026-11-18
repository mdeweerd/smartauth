#!/usr/bin/env php
<?php
/* Copyright (C) 2026 CAP-REL <contact@cap-rel.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 *      \file       test/captests/report-to-captests.php
 *      \ingroup    test
 *      \brief      Report a PHPUnit run of this module to the capTests recette platform.
 *
 *                  A recette case is bound to the tests that exercise it by a "@group SMA-nnn"
 *                  annotation on the test method. This script reads those annotations straight
 *                  from the test sources, so adding a tag is all it takes for a case to be
 *                  reported: there is no mapping file that could fall out of step with the tests.
 *
 *                  A test that only covers part of a case also carries
 *                  "@captests-partial SMA-nnn": its link to that case is declared partial, so the
 *                  case still waits for a manual verdict. Every other link is declared full.
 *
 *                  Only what the JUnit reports actually contain is sent. A test that did not run
 *                  is absent from the payload rather than reported as anything, and a case whose
 *                  test failed comes out as a regression on the platform.
 *
 *      \remarks    Usage:
 *                    vendor/bin/phpunit -c phpunit.xml --log-junit test/captests/junit-unit.xml
 *                    php test/captests/report-to-captests.php --version 1.2.6 \
 *                        --junit test/captests/junit-unit.xml [--junit ...] [--dry-run]
 */

if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "This script must be run from the command line.\n");
	exit(1);
}

define('CAPTESTS_PROJECT', getenv('CAPTESTS_PROJECT') ? getenv('CAPTESTS_PROJECT') : 'smartauth');
define('CAPTESTS_SOURCE', 'phpunit');
define('CAPTESTS_DEFAULT_URL', 'https://tests.cap-rel.fr/api/v1/mcp');
define('CAPTESTS_TAG_PREFIX', 'SMA-');

/**
 * Read the command line.
 *
 * @param	string[]	$argv	Raw arguments, script name included
 * @return	array{junit:string[],version:string,ciref:string,dryrun:bool,synclinks:bool}
 */
function captests_parse_args($argv)
{
	$args = array(
		'junit' => array(),
		'version' => '',
		'ciref' => '',
		'dryrun' => false,
		'synclinks' => false,
	);

	$count = count($argv);
	for ($i = 1; $i < $count; $i++) {
		$arg = $argv[$i];
		if ($arg === '--junit' && isset($argv[$i + 1])) {
			$args['junit'][] = $argv[++$i];
		} elseif ($arg === '--version' && isset($argv[$i + 1])) {
			$args['version'] = $argv[++$i];
		} elseif ($arg === '--ci-ref' && isset($argv[$i + 1])) {
			$args['ciref'] = $argv[++$i];
		} elseif ($arg === '--dry-run') {
			$args['dryrun'] = true;
		} elseif ($arg === '--sync-links') {
			$args['synclinks'] = true;
		} else {
			fwrite(STDERR, "Unknown or incomplete argument: " . $arg . "\n");
			exit(2);
		}
	}

	if ($args['version'] === '') {
		fwrite(STDERR, "--version is required (example: --version 1.2.6)\n");
		exit(2);
	}
	if (empty($args['junit'])) {
		// The three suites of this module, each with its own report. They are read
		// separately rather than concatenated: a JUnit file is a whole XML document,
		// and gluing several of them together yields something no parser accepts.
		$args['junit'] = array(
			__DIR__ . '/junit-unit.xml',
			__DIR__ . '/junit-integration.xml',
			__DIR__ . '/junit-http.xml',
		);
	}

	return $args;
}

/**
 * Build the "Class::method" to case references table from the test sources.
 *
 * The same pass collects the "@captests-partial" annotations into $partial, keyed the same
 * way: the cases a test only covers in part.
 *
 * The enclosing class is tracked as the file is read, because a test file may declare helper
 * classes of its own before the test class: keying on the first class of the file would report
 * the tests under a name no JUnit report ever carries.
 *
 * @param	string						$dir		Directory holding the PHPUnit test files, searched recursively
 * @param	array<string,string[]>		$partial	Filled with test identifier => partially covered case references
 * @return	array<string,string[]>					Test identifier => case references
 */
function captests_collect_tags($dir, &$partial)
{
	if (!is_dir($dir)) {
		fwrite(STDERR, "Cannot read the test directory: " . $dir . "\n");
		exit(1);
	}

	$table = array();
	$partial = array();
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	$files = array();
	foreach ($iterator as $entry) {
		if ($entry->isFile() && substr($entry->getFilename(), -8) === 'Test.php') {
			$files[] = $entry->getPathname();
		}
	}
	sort($files);

	foreach ($files as $file) {
		$lines = file($file, FILE_IGNORE_NEW_LINES);
		if ($lines === false) {
			fwrite(STDERR, "Cannot read " . $file . ", skipped\n");
			continue;
		}

		$class = '';
		$pending = array();
		$pendingPartial = array();
		foreach ($lines as $line) {
			if (preg_match('/^(?:(?:abstract|final)\s+)?class\s+(\w+)/', $line, $m)) {
				$class = $m[1];
				continue;
			}
			if (preg_match('/^\s*\*\s@group\s(' . preg_quote(CAPTESTS_TAG_PREFIX, '/') . '\d+)\s*$/', $line, $m)) {
				$pending[] = $m[1];
				continue;
			}
			if (preg_match('/^\s*\*\s@captests-partial\s(' . preg_quote(CAPTESTS_TAG_PREFIX, '/') . '\d+)\s*$/', $line, $m)) {
				$pendingPartial[] = $m[1];
				continue;
			}
			if (preg_match('/^\s*public function (test\w+)\s*\(/', $line, $m)) {
				if (!empty($pending) && $class !== '') {
					$table[$class . '::' . $m[1]] = $pending;
					$unknown = array_diff($pendingPartial, $pending);
					if (!empty($unknown)) {
						fwrite(STDERR, $class . '::' . $m[1] . ": @captests-partial without the matching @group: " . implode(', ', $unknown) . "\n");
						exit(1);
					}
					if (!empty($pendingPartial)) {
						$partial[$class . '::' . $m[1]] = $pendingPartial;
					}
				}
				$pending = array();
				$pendingPartial = array();
			}
		}
	}

	return $table;
}

/**
 * Read the outcome of every test case of a JUnit report.
 *
 * @param	string	$path	Path to the JUnit XML file
 * @return	array<int,array{test:string,status:string,message:string,duration:int}>
 */
function captests_read_junit($path)
{
	if (!is_readable($path)) {
		fwrite(STDERR, "JUnit report not found or unreadable: " . $path . "\n");
		fwrite(STDERR, "Run phpunit with --log-junit first.\n");
		exit(1);
	}

	$previous = libxml_use_internal_errors(true);
	$xml = simplexml_load_file($path);
	libxml_use_internal_errors($previous);
	if ($xml === false) {
		fwrite(STDERR, "JUnit report is not valid XML: " . $path . "\n");
		exit(1);
	}

	$outcomes = array();
	foreach ($xml->xpath('//testcase') as $case) {
		$attributes = $case->attributes();
		$class = isset($attributes['class']) ? (string) $attributes['class'] : '';
		if ($class === '' && isset($attributes['classname'])) {
			$class = (string) $attributes['classname'];
		}
		$name = isset($attributes['name']) ? (string) $attributes['name'] : '';
		if ($class === '' || $name === '') {
			continue;
		}

		// The namespace is part of the class attribute but never of the sources: the tag
		// table is keyed on the short name, so both sides must agree.
		$position = strrpos($class, '\\');
		if ($position !== false) {
			$class = substr($class, $position + 1);
		}

		// A data provider appends its data set to the name; the tags live on the method.
		$position = strpos($name, ' with data set');
		if ($position !== false) {
			$name = substr($name, 0, $position);
		}

		$status = 'passed';
		$message = '';
		if (isset($case->failure) || isset($case->error)) {
			$status = 'failed';
			$node = isset($case->failure) ? $case->failure : $case->error;
			$message = trim((string) $node);
		} elseif (isset($case->skipped)) {
			$status = 'skipped';
		}

		$duration = 0;
		if (isset($attributes['time'])) {
			$duration = (int) round(((float) $attributes['time']) * 1000);
		}

		$outcomes[] = array(
			'test' => $class . '::' . $name,
			'status' => $status,
			'message' => $message,
			'duration' => $duration,
		);
	}

	return $outcomes;
}

/**
 * Stop on a refused call. The MCP endpoint answers HTTP 200 even when the tool fails
 * (unknown project, missing right, invalid payload): the failure is only in the body.
 *
 * @param	string	$name		Tool name, for the message
 * @param	string	$response	Raw response body
 * @return	void
 */
function captests_check_tool_response($name, $response)
{
	$decoded = json_decode($response, true);
	if (!is_array($decoded)) {
		fwrite(STDERR, $name . ": the answer is not JSON: " . substr($response, 0, 500) . "\n");
		exit(1);
	}
	if (isset($decoded['error'])) {
		fwrite(STDERR, $name . ": " . json_encode($decoded['error']) . "\n");
		exit(1);
	}
	if (!empty($decoded['result']['isError'])) {
		$text = isset($decoded['result']['content'][0]['text']) ? (string) $decoded['result']['content'][0]['text'] : '';
		fwrite(STDERR, $name . ": refused by capTests: " . substr($text, 0, 500) . "\n");
		exit(1);
	}
}

/**
 * Call a capTests tool over the MCP endpoint.
 *
 * @param	string					$url		Endpoint
 * @param	string					$token		Bearer token
 * @param	string					$name		Tool name
 * @param	array<string,mixed>		$arguments	Tool arguments
 * @return	string								Raw response body
 */
function captests_call_tool($url, $token, $name, $arguments)
{
	$body = json_encode(array(
		'jsonrpc' => '2.0',
		'id' => 1,
		'method' => 'tools/call',
		'params' => array('name' => $name, 'arguments' => $arguments),
	));
	$headers = array(
		'Content-Type: application/json',
		'Accept: application/json, text/event-stream',
		'Authorization: Bearer ' . $token,
	);

	if (function_exists('curl_init')) {
		$handle = curl_init($url);
		curl_setopt($handle, CURLOPT_POST, true);
		curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
		curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($handle, CURLOPT_TIMEOUT, 60);
		$response = curl_exec($handle);
		$code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
		$error = curl_error($handle);
		curl_close($handle);
		if ($response === false) {
			fwrite(STDERR, $name . ": request failed (" . $error . ")\n");
			exit(1);
		}
		if ($code < 200 || $code >= 300) {
			fwrite(STDERR, $name . ": HTTP " . $code . " " . substr($response, 0, 500) . "\n");
			exit(1);
		}
		captests_check_tool_response($name, $response);
		return $response;
	}

	$context = stream_context_create(array('http' => array(
		'method' => 'POST',
		'header' => implode("\r\n", $headers),
		'content' => $body,
		'timeout' => 60,
		'ignore_errors' => true,
	)));
	$response = file_get_contents($url, false, $context);
	if ($response === false) {
		fwrite(STDERR, $name . ": request failed\n");
		exit(1);
	}
	captests_check_tool_response($name, $response);
	return $response;
}

$args = captests_parse_args($argv);
$partial = array();
$tags = captests_collect_tags(dirname(__DIR__) . '/phpunit', $partial);
if (empty($tags)) {
	fwrite(STDERR, "No @group " . CAPTESTS_TAG_PREFIX . "nnn annotation found in the test sources, nothing to report.\n");
	exit(1);
}

$outcomes = array();
foreach ($args['junit'] as $report) {
	$outcomes = array_merge($outcomes, captests_read_junit($report));
}

$results = array();
$untagged = 0;
$seen = array();
$regressions = array();

foreach ($outcomes as $outcome) {
	if (!isset($tags[$outcome['test']])) {
		$untagged++;
		continue;
	}
	$refs = $tags[$outcome['test']];
	$result = array(
		'refs' => $refs,
		'status' => $outcome['status'],
		'test_name' => $outcome['test'],
	);
	if ($outcome['message'] !== '') {
		$result['message'] = substr($outcome['message'], 0, 1000);
	}
	if ($outcome['duration'] > 0) {
		$result['duration_ms'] = $outcome['duration'];
	}
	$results[] = $result;

	foreach ($refs as $ref) {
		$seen[$ref] = true;
		if ($outcome['status'] === 'failed') {
			$regressions[$ref] = true;
		}
	}
}

$executed = array();
foreach ($outcomes as $outcome) {
	$executed[$outcome['test']] = true;
}
$notrun = array();
foreach ($tags as $test => $refs) {
	if (!isset($executed[$test])) {
		$notrun[] = $test;
	}
}

// The summary goes to stderr so that stdout stays a clean payload under --dry-run.
fprintf(
	STDERR,
	"Tagged tests: %d | executed: %d | cases covered: %d | results: %d\n",
	count($tags),
	count($results),
	count($seen),
	count($results)
);
if ($untagged > 0) {
	fprintf(STDERR, "Executed tests without a case tag (not reported): %d\n", $untagged);
}
if (!empty($notrun)) {
	// The full list is worth having when a handful of tests were left out, and unreadable
	// when a partial run leaves out a hundred of them. The count is always stated.
	$sample = array_slice($notrun, 0, 10);
	$suffix = count($notrun) > count($sample) ? sprintf(' and %d more', count($notrun) - count($sample)) : '';
	fprintf(
		STDERR,
		"Tagged tests absent from the reports (not reported): %d [%s%s]\n",
		count($notrun),
		implode(', ', $sample),
		$suffix
	);
}
if (!empty($regressions)) {
	fprintf(STDERR, "Cases with a failing test: %s\n", implode(', ', array_keys($regressions)));
}

if (empty($results)) {
	fwrite(STDERR, "No tagged test was executed, nothing sent.\n");
	exit(1);
}

$payload = array(
	'project' => CAPTESTS_PROJECT,
	'source' => CAPTESTS_SOURCE,
	'version' => $args['version'],
	'results' => $results,
);
if ($args['ciref'] !== '') {
	$payload['ci_ref'] = $args['ciref'];
}

if ($args['dryrun']) {
	print json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
	exit(0);
}

$url = getenv('CAPTESTS_URL') ? getenv('CAPTESTS_URL') : CAPTESTS_DEFAULT_URL;
$token = getenv('CAPTESTS_TOKEN');
if (!$token) {
	fwrite(STDERR, "CAPTESTS_TOKEN is not set, nothing sent. Use --dry-run to inspect the payload.\n");
	exit(1);
}

if ($args['synclinks']) {
	$count = 0;
	foreach ($tags as $test => $refs) {
		foreach ($refs as $ref) {
			$level = (isset($partial[$test]) && in_array($ref, $partial[$test], true)) ? 'partial' : 'full';
			captests_call_tool($url, $token, 'link_automated_test', array(
				'project' => CAPTESTS_PROJECT,
				'ref' => $ref,
				'source' => CAPTESTS_SOURCE,
				'test_ref' => $test,
				'coverage_level' => $level,
			));
			$count++;
		}
	}
	printf("Declared links: %d\n", $count);
}

$response = captests_call_tool($url, $token, 'report_run', $payload);
print substr($response, 0, 2000) . "\n";
