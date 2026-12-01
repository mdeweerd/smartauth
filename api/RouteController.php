<?php

/**
 * RouteController.php
 *
 * Copyright (c) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace SmartAuth\Api;

use User;
use Exception;
use SmartAuth\Api\AuthController;
use SmartAuth\Api\InputSanitizer;
use SmartAuth\Api\ValidationSchemas;
use SmartAuth\Api\LogSanitizer;
use SmartAuth\Api\RouteCache;

// json_reply(), used on every reply of the router
dol_include_once('/smartauth/api/tools.php');

class RouteController
{
	/**
	 * Request headers a PWA may send cross-origin when SMARTAUTH_CORS_HEADERS
	 * is not set: the JSON body, the bearer token, the device of the user, and
	 * the Idempotency-Key of the retried uploads and reports.
	 */
	public const DEFAULT_CORS_HEADERS = 'Content-Type, Authorization, X-DeviceId, Idempotency-Key';

	/**
	 * Dispatch request using cached routes (optimized)
	 *
	 * This is the main entry point when using route caching.
	 * It finds the matching route from cache and executes it.
	 *
	 * @return bool True if a route was matched and executed
	 */
	public static function dispatch(): bool
	{
		try {
			return self::dispatchInternal();
		} catch (\JsonReplyEmittedError $e) {
			// In PHPUNIT_RUNNING mode, json_reply() throws this Error instead
			// of exit()ing, so the caller knows the response has already been
			// emitted. Return true to signal the route was handled.
			return true;
		}
	}

	private static function dispatchInternal(): bool
	{
		global $conf, $db, $user, $buyer, $mysoc;
		$user = $entity = $auth_socid = null;
		$buyer = new \Societe($db);

		// Handle CORS headers and preflight requests
		self::handleCORS();

		// Emit baseline security headers on every response
		self::emitSecurityHeaders();

		if (!self::moduleEnabledOrReply()) {
			return true;
		}

		$method = $_SERVER['REQUEST_METHOD'];

		// Health probe of the PWAs, called every minute: answered here, before
		// anything that may reach the database (CORS warning, authentication,
		// request log in llx_smartauth_logs)
		if (self::parseAction() === 'health') {
			self::replyHealth($method);
			return true;
		}

		// Parse action from URI
		self::checkCORSConfiguration();

		$action = self::parseAction();
		if ($action === false) {
			self::insertLogs(null, 400, 'Bad request URI', null);
			\json_reply('Bad request', 400);
			return true;
		}

		// Find route in cache. HEAD is served by the GET route of the path, with
		// the same access control; json_reply() leaves the body out (RFC 9110
		// 9.3.2).
		$routeMethod = ($method === 'HEAD') ? 'GET' : $method;
		$route = RouteCache::findRoute($routeMethod, $action);
		if ($route === null) {
			// A HEAD on a path declared for other methods only: 405 with the
			// methods it accepts, rather than the 403 of the caller's fallback
			if ($method === 'HEAD') {
				$allowed = RouteCache::allowedMethods($action);
				if (!empty($allowed)) {
					self::replyMethodNotAllowed($action, $allowed);
					return true;
				}
			}
			return false;
		}

		dol_syslog("[SmartAuth] Route matched (cached): method=$method, action=$action, target=" . $route['action']
			. ", protected=" . var_export($route['protected'], true) . ", class=" . $route['class'] . "::" . $route['function']);

		// Parse request data
		$data = self::parseRequestData($routeMethod, $route['action']);

		// Merge URL parameters from cache
		if (!empty($route['params'])) {
			$data = array_merge($data, $route['params']);
		}

		// Authentication and authorization
		$authContext = self::handleAuthentication($route['protected'], $db, $conf, $mysoc);
		if ($authContext === false) {
			return true;
		}

		list($user, $entity, $token_id, $buyer, $family_id, $device_id, $oauthContext) = $authContext;

		// Execute controller action. Route path params are passed separately so they
		// keep precedence over the auth-injected keys (e.g. a {user_id} segment).
		self::executeAction(
			$route['class'],
			$route['function'],
			$data,
			$user,
			$entity,
			$token_id,
			$buyer,
			$family_id,
			$device_id,
			$oauthContext,
			!empty($route['params']) ? $route['params'] : array()
		);

		return true;
	}

	/**
	 * Register a GET route in the routing table
	 *
	 * @param   string  $targetAction       URL pattern to match (e.g., '/users/{id}')
	 * @param   string  $targetClass        Controller class name to instantiate
	 * @param   string  $redirectFunction   Method name to call on the controller
	 * @param   bool|string $protected      false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 *
	 * @return  void
	 */
	public static function get($targetAction, $targetClass, $redirectFunction, $protected = false)
	{
		// Register in cache if in registration mode
		if (RouteCache::isRegistrationMode()) {
			RouteCache::register('GET', $targetAction, $targetClass, $redirectFunction, $protected);
			return;
		}
		self::route('GET', $targetAction, $targetClass, $redirectFunction, $protected);
	}

	/**
	 * Register a POST route in the routing table
	 *
	 * @param   string  $targetAction       URL pattern to match (e.g., '/users')
	 * @param   string  $targetClass        Controller class name to instantiate
	 * @param   string  $redirectFunction   Method name to call on the controller
	 * @param   bool|string $protected      false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 *
	 * @return  void
	 */
	public static function post($targetAction, $targetClass, $redirectFunction, $protected = false)
	{
		if (RouteCache::isRegistrationMode()) {
			RouteCache::register('POST', $targetAction, $targetClass, $redirectFunction, $protected);
			return;
		}
		self::route('POST', $targetAction, $targetClass, $redirectFunction, $protected);
	}

	/**
	 * Register a PUT route in the routing table
	 *
	 * @param   string  $targetAction       URL pattern to match (e.g., '/users/{id}')
	 * @param   string  $targetClass        Controller class name to instantiate
	 * @param   string  $redirectFunction   Method name to call on the controller
	 * @param   bool|string $protected      false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 *
	 * @return  void
	 */
	public static function put($targetAction, $targetClass, $redirectFunction, $protected = false)
	{
		if (RouteCache::isRegistrationMode()) {
			RouteCache::register('PUT', $targetAction, $targetClass, $redirectFunction, $protected);
			return;
		}
		self::route('PUT', $targetAction, $targetClass, $redirectFunction, $protected);
	}

	/**
	 * Register a DELETE route in the routing table
	 *
	 * @param   string  $targetAction       URL pattern to match (e.g., '/users/{id}')
	 * @param   string  $targetClass        Controller class name to instantiate
	 * @param   string  $redirectFunction   Method name to call on the controller
	 * @param   bool|string $protected      false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 *
	 * @return  void
	 */
	public static function delete($targetAction, $targetClass, $redirectFunction, $protected = false)
	{
		if (RouteCache::isRegistrationMode()) {
			RouteCache::register('DELETE', $targetAction, $targetClass, $redirectFunction, $protected);
			return;
		}
		self::route('DELETE', $targetAction, $targetClass, $redirectFunction, $protected);
	}

	/**
	 * Register a PATCH route in the routing table
	 *
	 * @param   string  $targetAction       URL pattern to match (e.g., '/users/{id}')
	 * @param   string  $targetClass        Controller class name to instantiate
	 * @param   string  $redirectFunction   Method name to call on the controller
	 * @param   bool|string $protected      false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 *
	 * @return  void
	 */
	public static function patch($targetAction, $targetClass, $redirectFunction, $protected = false)
	{
		if (RouteCache::isRegistrationMode()) {
			RouteCache::register('PATCH', $targetAction, $targetClass, $redirectFunction, $protected);
			return;
		}
		self::route('PATCH', $targetAction, $targetClass, $redirectFunction, $protected);
	}

	/**
	 * Main routing dispatcher that handles HTTP requests
	 *
	 * This method:
	 * - Validates HTTP method matches the target
	 * - Parses the request URI and extracts parameters
	 * - Handles authentication for protected routes
	 * - Loads user and entity context
	 * - Executes the target controller method
	 * - Logs all requests for audit purposes
	 *
	 * @param   string  $targetMethod       Expected HTTP method (GET, POST, PUT, DELETE)
	 * @param   string  $targetAction       URL pattern with optional placeholders like '/users/{id}'
	 * @param   string  $targetClass        Fully qualified controller class name
	 * @param   string  $redirectFunction   Method name to invoke on controller
	 * @param   bool|string $protected      false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 *
	 * @return  void                        Outputs JSON response and exits
	 */
	public static function route($targetMethod, $targetAction, $targetClass, $redirectFunction, $protected = false)
	{
		global $conf, $db, $user, $buyer, $mysoc; //global user super important pour propager les droits de l'utilisateur connecté
		$user = $entity = $auth_socid = null;
		$buyer = new \Societe($db);

		// note: uri is like /action/ but with rewrite rules it's /index.php/action
		self::handleCORS();

		// note: uri is like /action/ but with rewrite rules it's /index.php/action
		$action = "";
		$method = $_SERVER['REQUEST_METHOD'];
		// HEAD is served by the GET route, json_reply() leaving the body out
		if ($method !== $targetMethod && !($method === 'HEAD' && $targetMethod === 'GET')) {
			return;
		}

		// Parse action from URI
		self::checkCORSConfiguration();

		// Parse action from URI
		$action = self::parseAction();
		if ($action === false) {
			self::insertLogs(null, 400, 'Bad request URI', null);
			\json_reply('Bad request', 400);
			return;
		}

		// Match action against target pattern
		if (!self::matchAction($action, $targetAction)) {
			// dol_syslog("[SmartAuth] Route does not match: $action != $targetAction");
			return;
		}

		dol_syslog("[SmartAuth] Route matched: method=$method, action=$action, target=$targetAction");

		// Parse request data
		$data = self::parseRequestData($targetMethod, $targetAction);

		// Extract URL parameters (keep them separately too, so path params can keep
		// precedence over the auth-injected keys in executeAction).
		$urlParams = self::extractUrlParameters($targetAction, $action, array());
		$data = self::extractUrlParameters($targetAction, $action, $data);

		// Authentication and authorization
		$authContext = self::handleAuthentication($protected, $db, $conf, $mysoc);
		if ($authContext === false) {
			return; // Error already handled
		}

		list($user, $entity, $token_id, $buyer, $family_id, $device_id, $oauthContext) = $authContext;

		// Execute controller action
		self::executeAction(
			$targetClass,
			$redirectFunction,
			$data,
			$user,
			$entity,
			$token_id,
			$buyer,
			$family_id,
			$device_id,
			$oauthContext,
			$urlParams
		);
	}

	/**
	 * Public health probe: 204 without body for GET and HEAD, so a client
	 * learns the server answers, nothing more. No database access, no entry
	 * in llx_smartauth_logs, never cached. Any other method gets a 405.
	 *
	 * @param   string  $method     Request method
	 *
	 * @return  void
	 */
	private static function replyHealth($method)
	{
		if ($method !== 'GET' && $method !== 'HEAD') {
			self::replyMethodNotAllowed('health', array('GET'));
			return;
		}
		if (!headers_sent()) {
			http_response_code(204);
			header('Cache-Control: no-store');
		}
	}

	/**
	 * 405 for a method the path is not declared for, with the methods it
	 * accepts in Allow (RFC 9110 15.5.6). HEAD is listed with GET.
	 *
	 * @param   string      $action     Request path
	 * @param   string[]    $allowed    Methods declared for the path
	 *
	 * @return  void
	 */
	private static function replyMethodNotAllowed($action, array $allowed)
	{
		if (in_array('GET', $allowed, true)) {
			$allowed[] = 'HEAD';
		}
		dol_syslog("[SmartAuth] Method " . ($_SERVER['REQUEST_METHOD'] ?? '?') . " not allowed on $action, allowed: " . implode(', ', $allowed), LOG_WARNING);
		if (!headers_sent()) {
			header('Allow: ' . implode(', ', $allowed));
		}
		\json_reply('Method not allowed', 405);
	}

	/**
	 * The API of a consumer module loads SmartAuth whether the SmartAuth module
	 * is enabled or not. Dolibarr enables a module before its dependencies and
	 * leaves it enabled when one of them fails, so a SmartMaker module can run
	 * while SmartAuth was refused (a table it could not create) or never
	 * enabled: every request would then fail on a missing llx_smartauth_*
	 * table. Answer 503 with the cause instead, and log it.
	 *
	 * @return  bool    True when the module is enabled, false once replied
	 */
	private static function moduleEnabledOrReply()
	{
		if (isModEnabled('smartauth')) {
			return true;
		}
		dol_syslog("[SmartAuth] API request " . ($_SERVER['REQUEST_METHOD'] ?? '?') . " " . ($_SERVER['REQUEST_URI'] ?? '?')
			. " refused: the SmartAuth module is not enabled on this Dolibarr (activation refused or never done, see the setup of the modules)", LOG_ERR);
		\json_reply('Service unavailable: the SmartAuth module is not enabled on this Dolibarr', 503);
		return false;
	}

	/**
	 * Parse and extract the action path from REQUEST_URI
	 *
	 * Removes the 'api.php/' prefix to get the clean action path.
	 * Example: '/api.php/users/123' becomes 'users/123'
	 *
	 * @return  string|false    The action path or false on error
	 */
	private static function parseAction()
	{
		if (!isset($_SERVER['REQUEST_URI'])) {
			return false;
		}

		$uri = $_SERVER['REQUEST_URI'];
		$action = parse_url(preg_replace("/.*api.php\//", "", $uri), PHP_URL_PATH);

		return $action !== false ? $action : false;
	}

	/**
	 * Match request action against target pattern using regex
	 *
	 * Supports URL placeholders like {id}, {code}, etc.
	 * Example: pattern '/users/{id}' matches '/users/123'
	 *
	 * @param   string  $action         Actual request path from parseAction()
	 * @param   string  $targetAction   Pattern with optional {placeholder} syntax
	 *
	 * @return  bool                    True if action matches pattern
	 */
	private static function matchAction($action, $targetAction)
	{
		// Convert {param} to regex wildcards
		$pattern = str_replace('/', '\/', preg_replace("/{[^}]+}/", "[^/]+", $targetAction));

		return preg_match("/^" . $pattern . "$/", $action) === 1;
	}

	/**
	 * Parse and extract request data based on HTTP method
	 *
	 * - GET: extracts query string parameters from $_GET
	 * - POST/PUT/DELETE: parses JSON body from php://input
	 * - Validates JSON syntax and filters malicious input
	 * - Applies sanitization via InputSanitizer middleware
	 *
	 * @param   string  $method     HTTP method (GET, POST, PUT, DELETE)
	 * @param   string|null $targetAction   Route pattern for schema lookup
	 *
	 * @return  array                       Associative array of sanitized request parameters
	 */
	private static function parseRequestData($method, $targetAction = null)
	{
		$data = [];

		if ($method === 'POST' || $method === 'PUT' || $method === 'DELETE' || $method === 'PATCH') {
			$raw = file_get_contents('php://input');
			// Log only the body length and the action target. Logging the
			// raw body (even truncated to 500 chars) would persist passwords
			// and tokens to the syslog when SMARTAUTH_DEBUG is enabled
			//.
			dol_syslog("[SmartAuth] parseRequestData: method=$method, raw_length=" . strlen((string) $raw) . ", target=" . (string) $targetAction);
			if ($raw !== false && $raw !== '') {
				$decoded = json_decode($raw, true);
				if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
					$data = $decoded;
					dol_syslog("[SmartAuth] parseRequestData: decoded data keys=" . implode(',', array_keys($data)));
				} else {
					dol_syslog("[SmartAuth] JSON decode error: " . json_last_error_msg(), LOG_WARNING);
				}
			} else {
				dol_syslog("[SmartAuth] parseRequestData: raw is empty or false");
			}
		} elseif ($method === 'GET') {
			// Filter and sanitize GET parameters
			foreach ($_GET as $key => $value) {
				if (is_string($key) && strlen($key) < 100) { // Basic validation
					$data[$key] = $value;
				}
			}
		}

		// Apply sanitization middleware
		$data = self::sanitizeRequestData($data, $targetAction, $method);

		return $data;
	}

	/**
	 * Apply sanitization to request data
	 *
	 * Lookup order:
	 *  1. External schemas registered by smartmaker modules via the
	 *     `smartmaker_addValidationSchemas` hook, keyed `METHOD:targetAction`
	 *     (e.g. `PUT:intervention/{id}`) inside `$schemas[<module>][...]`.
	 *  2. Internal schemas mapped via ValidationSchemas::mapRouteToSchema().
	 *  3. Default sanitization (sanitizeAll) when no schema matches.
	 *
	 * @param   array       $data           Raw request data
	 * @param   string|null $targetAction   Route pattern for schema lookup
	 * @param   string|null $method         HTTP method (used to scope external schema lookup)
	 *
	 * @return  array                       Sanitized data
	 */
	private static function sanitizeRequestData(array $data, $targetAction = null, $method = null)
	{
		if (empty($data)) {
			return $data;
		}

		try {
			$schema = null;

			// 1. External schemas: modules may register a schema for any
			// route they own. Keyed by `METHOD:targetAction` (e.g.
			// `PUT:intervention/{id}`). Without this lookup the smartmaker
			// hook documented on ValidationSchemas::loadExternalSchemas()
			// would never fire on real requests.
			if ($targetAction !== null && $method !== null) {
				$lookupKey = strtoupper($method) . ':' . ltrim($targetAction, '/');
				$externalSchemas = ValidationSchemas::loadExternalSchemas();
				foreach ($externalSchemas as $moduleSchemas) {
					if (is_array($moduleSchemas) && isset($moduleSchemas[$lookupKey]) && is_array($moduleSchemas[$lookupKey])) {
						$schema = $moduleSchemas[$lookupKey];
						break;
					}
				}
			}

			// 2. Internal schema fallback (login, device, refresh, ...).
			if ($schema === null) {
				$schemaName = $targetAction ? ValidationSchemas::mapRouteToSchema($targetAction) : 'default';
				$schema = ValidationSchemas::getSchema($schemaName);
			}

			if ($schema !== null && !empty($schema)) {
				// Schema-based sanitization: validate known fields, sanitize unknown ones.
				$sanitized = [];

				// Split exact keys from wildcard prefix keys. A schema entry like
				// `'options_smartphoto_*'` declares rules for every input field
				// whose name starts with `options_smartphoto_`. This is required
				// for Dolibarr extrafield uploads where the field name is built
				// from the extrafield key at runtime.
				$exactRules = [];
				$wildcardRules = [];
				foreach ($schema as $field => $rules) {
					if (is_string($field) && substr($field, -1) === '*') {
						$wildcardRules[substr($field, 0, -1)] = $rules;
					} else {
						$exactRules[$field] = $rules;
					}
				}

				// First, apply schema to known exact fields.
				foreach ($exactRules as $field => $rules) {
					if (array_key_exists($field, $data)) {
						$sanitized[$field] = self::sanitizeField($data[$field], $rules, $field);
					} elseif (isset($rules['default'])) {
						$sanitized[$field] = $rules['default'];
					}
				}

				// Then, walk every other input field. Wildcard prefixes win over
				// the default sanitizer; unknown fields fall back to it.
				// NOTE: `isset()` is used here (not `array_key_exists`) on
				// purpose -- when a typed sanitizer returns null (e.g. EMAIL
				// rejecting a non-email like 'sidemo-jean'), the historical
				// behaviour is to fall back to the default sanitizer with the
				// raw value. Switching to `array_key_exists` would silently
				// break login payloads where `email` carries a username.
				foreach ($data as $key => $value) {
					if (isset($sanitized[$key])) {
						continue;
					}
					$matched = null;
					foreach ($wildcardRules as $prefix => $rules) {
						if (is_string($key) && strncmp($key, $prefix, strlen($prefix)) === 0) {
							$matched = $rules;
							break;
						}
					}
					if ($matched !== null) {
						$sanitized[$key] = self::sanitizeField($value, $matched, $key);
					} else {
						$sanitized[$key] = self::sanitizeUnknownField($key, $value);
					}
				}

				return $sanitized;
			}

			// No specific schema: apply default sanitization to all fields
			return InputSanitizer::sanitizeAll($data);
		} catch (\InvalidArgumentException $e) {
			dol_syslog("[SmartAuth] sanitizeRequestData validation error: " . $e->getMessage(), LOG_WARNING);
			// Return empty array on validation error - controller will handle missing required fields
			return [];
		} catch (Exception $e) {
			dol_syslog("[SmartAuth] sanitizeRequestData error: " . $e->getMessage(), LOG_ERR);
			// Fallback to default sanitization on unexpected errors
			return InputSanitizer::sanitizeAll($data);
		}
	}

	/**
	 * Sanitize a single field based on schema rules
	 *
	 * @param   mixed   $value  Raw value
	 * @param   array   $rules  Validation rules from schema
	 * @param   string  $field  Field name for error messages
	 *
	 * @return  mixed           Sanitized value
	 */
	private static function sanitizeField($value, array $rules, string $field)
	{
		// Single implementation: InputSanitizer also applies the sanitizers
		// that modules register through smartmaker_addSanitizers.
		return InputSanitizer::sanitizeByType($value, (string) ($rules['type'] ?? InputSanitizer::TYPE_STRING), $rules, $field);
	}

	/**
	 * Sanitize an unknown field (not in schema)
	 *
	 * @param   string  $key    Field name
	 * @param   mixed   $value  Raw value
	 *
	 * @return  mixed           Sanitized value
	 */
	private static function sanitizeUnknownField(string $key, $value)
	{
		// Sanitize key first
		$cleanKey = InputSanitizer::sanitizeAlphanumeric($key, InputSanitizer::MAX_SHORT_LENGTH);
		if (empty($cleanKey)) {
			return null;
		}

		// Apply type-appropriate sanitization
		if (is_array($value)) {
			return InputSanitizer::sanitizeAll($value);
		} elseif (is_int($value)) {
			return InputSanitizer::sanitizeInt($value);
		} elseif (is_float($value)) {
			return InputSanitizer::sanitizeFloat($value);
		} elseif (is_bool($value)) {
			return InputSanitizer::sanitizeBool($value);
		} elseif (is_string($value)) {
			return InputSanitizer::sanitizeString($value, InputSanitizer::MAX_STRING_LENGTH);
		}

		return null;
	}

	/**
	 * Extract URL parameters from placeholder syntax
	 *
	 * Converts URL placeholders into associative array entries.
	 * Example:
	 *   targetAction: '/users/{id}/posts/{postid}'
	 *   action: '/users/123/posts/456'
	 *   Returns: ['id' => '123', 'postid' => '456']
	 *
	 * @param   string  $targetAction   Pattern with {placeholder} syntax
	 * @param   string  $action         Actual request path
	 * @param   array   $data           Existing data array to merge into
	 *
	 * @return  array                   Data array with extracted parameters
	 */
	private static function extractUrlParameters($targetAction, $action, $data)
	{
		if (strpos($targetAction, '{') === false) {
			return $data;
		}

		// Split both target and action into segments
		$targetSegments = explode('/', $targetAction);
		$actionSegments = explode('/', $action);

		// Match segments and extract parameter values
		foreach ($targetSegments as $i => $segment) {
			if (preg_match('/^\{(\w+)\}$/', $segment, $match)) {
				// This is a placeholder - extract the value from the action
				$paramName = $match[1];
				$data[$paramName] = $actionSegments[$i] ?? '';
			}
		}

		return $data;
	}


	/**
	 * Handle authentication and load user context
	 *
	 * For protected routes ($protected === true):
	 * - Validates JWT token via AuthController::check()
	 * - Loads Dolibarr User object
	 * - Sets entity context and reloads configuration
	 * - Loads associated third-party (Societe) if exists
	 *
	 * For OAuth2 routes ($protected === 'oauth2'):
	 * - Validates OAuth2 Bearer token (JWT)
	 * - Loads service user context
	 * - Returns OAuth2-specific metadata (client_id, scopes, grant_type)
	 *
	 * For public routes ($protected === false):
	 * - Returns empty context (null user/entity)
	 *
	 * @param   bool|string $protected  false=public, true=JWT auth, 'oauth2'=OAuth2 Bearer token
	 * @param   \DoliDB     $db         Dolibarr database connection
	 * @param   \Conf       $conf       Dolibarr configuration object
	 * @param   \Societe    $mysoc      Dolibarr company object
	 *
	 * @return  array|false             [User, entity, token_id, Societe, family_id, device_id, oauthContext] or false on auth error
	 */
	private static function handleAuthentication($protected, $db, $conf, $mysoc)
	{
		$user = null;
		$entity = null;
		$token_id = null;
		$buyer = new \Societe($db);

		$hasAuthHeader = !empty($_SERVER['HTTP_AUTHORIZATION']);
		SmartAuthLogger::debug("SmartAuth handleAuthentication: protected=" . var_export($protected, true)
			. ", method=" . ($_SERVER['REQUEST_METHOD'] ?? '?')
			. ", uri=" . ($_SERVER['REQUEST_URI'] ?? '?')
			. ", hasAuthHeader=" . ($hasAuthHeader ? 'yes' : 'no'));

		if ($protected === false) {
			SmartAuthLogger::debug("SmartAuth handleAuthentication: public route, no auth required");
			return [$user, $entity, $token_id, $buyer, null, null, null];
		}

		// OAuth2 Bearer token authentication
		if ($protected === 'oauth2') {
			SmartAuthLogger::debug("SmartAuth handleAuthentication: OAuth2 Bearer path");
			return self::handleOAuth2Authentication($db, $conf, $mysoc);
		}

		SmartAuthLogger::debug("SmartAuth handleAuthentication: JWT (SmartAuth) path");

		// Check JWT token
		try {
			$decoded = AuthController::check();
		} catch (Exception $e) {
			dol_syslog("[SmartAuth] Auth check failed: " . $e->getMessage(), LOG_WARNING);
			self::insertLogs(null, 401, 'Authentication failed', null);
			\json_reply('Authentication required', 401);
			return false;
		}

		$entity = $decoded->entity ?? null;
		$login = $decoded->login ?? null;
		$token_id = $decoded->token_id ?? null;
		//TODO ? put into payload ? check for other data ?
		$family_id = $decoded->family_id ?? null;
		$device_id = $decoded->device_id ?? null;

		SmartAuthLogger::debug("SmartAuth handleAuthentication: token decoded -> login=" . var_export($login, true)
			. ", entity=" . var_export($entity, true)
			. ", token_id=" . var_export($token_id, true)
			. ", family_id=" . var_export($family_id, true)
			. ", device_id=" . var_export($device_id, true)
			. ", sub=" . var_export($decoded->sub ?? null, true));

		if (!$login) {
			dol_syslog("[SmartAuth] handleAuthentication: token rejected: decoded payload has no login (token_id=" . var_export($token_id, true) . ", entity=" . var_export($entity, true) . ")", LOG_WARNING);
			self::insertLogs($token_id, 401, 'Invalid token', $entity);
			\json_reply('Invalid token', 401);
			return false;
		}

		// Load user
		$user = new User($db);
		$res = $user->fetch(0, $login, 0, 0, $entity);
		if ($res <= 0) {
			dol_syslog("[SmartAuth] User not found: login=$login, entity=$entity");
			self::insertLogs($token_id, 401, 'User not found', $entity);
			\json_reply('Authentication failed', 401);
			return false;
		} else {
			SmartAuthLogger::debug("SmartAuth User found: login=$login, entity=$entity, id=" . $user->id);
		}

		// The signed user_id claim must match the user the login now resolves
		// to. A login is not immutable: rename a departed account and hand the
		// login to the replacement, and an access token minted for the old
		// owner would resolve to - and operate as - the new one. Enforced only
		// when the claim is present and positive: tokens minted before the
		// claim existed stay accepted until they rotate, and non-user-bound
		// tokens never reach this JWT path (OAuth2/M2M bearers are handled by
		// handleOAuth2Authentication()).
		$claimUserId = isset($decoded->user_id) ? (int) $decoded->user_id : 0;
		if ($claimUserId > 0 && $claimUserId !== (int) $user->id) {
			dol_syslog(
				"[SmartAuth] handleAuthentication: token subject mismatch -> 401."
				. " login=" . $login
				. ", claim user_id=" . $claimUserId
				. ", resolved user_id=" . (int) $user->id
				. " (login reassigned since issuance?)"
				. ", token_id=" . var_export($token_id, true)
				. ", family_id=" . var_export($family_id, true),
				LOG_WARNING
			);
			// Kill the family too: the refresh token would keep rotating pairs
			// that resolve to the wrong subject.
			if (!empty($family_id)) {
				self::revokeTokenFamily($db, $family_id, 'subject_mismatch');
			}
			self::insertLogs($token_id, 401, 'Subject mismatch', $entity);
			\json_reply('Authentication failed', 401);
			return false;
		}

		// RE-VALIDATE THE SUBJECT AT EVERY USE, not only at issuance.
		//
		// Disabling a user in Dolibarr did nothing to the tokens already out
		// there: the JWT still verified, this fetch still succeeded, and the
		// account kept the whole API. Worse, /refresh renewed the pair, so the
		// access survived 30 more days at each rotation, indefinitely. The
		// admin who disables an account has every reason to believe it is cut
		// off; it is the whole point of the action.
		//
		// Same check as Dolibarr's own login: statut plus the validity window.
		$subjectDisabled = ((int) ($user->statut ?? 0) !== 1);
		if (!$subjectDisabled && method_exists($user, 'isNotIntoValidityDateRange') && $user->isNotIntoValidityDateRange()) {
			$subjectDisabled = true;
		}
		if ($subjectDisabled) {
			dol_syslog(
				"[SmartAuth] handleAuthentication: subject no longer active -> 401."
				. " login=" . $login
				. ", user_id=" . $user->id
				. ", statut=" . var_export($user->statut ?? null, true)
				. ", entity=" . var_export($entity, true)
				. ", token_id=" . var_export($token_id, true)
				. ", family_id=" . var_export($family_id, true),
				LOG_WARNING
			);
			// Kill the family too: leaving the refresh token alive would let
			// the device mint a fresh access token and come straight back.
			if (!empty($family_id)) {
				self::revokeTokenFamily($db, $family_id, 'subject_disabled');
			}
			self::insertLogs($token_id, 401, 'Subject disabled', $entity);
			\json_reply('Authentication failed', 401);
			return false;
		}

		// Set user entity
		$user->entity = $entity;
		$_SESSION["dol_entity"] = $entity;
		$conf->entity = $entity;

		// Reload configuration for entity
		$conf->setValues($db);
		$mysoc->setMysoc($conf);

		// Load user permissions
		$user->getrights('',1);

		// Load buyer (third-party) if user is attached to one
		if (!empty($user->socid)) {
			$res = $buyer->fetch($user->socid);
			if (!$res) {
				// $res === 0 -> third-party not found (likely deleted or in another
				// entity); $res < 0 -> SQL/load error. Log enough to tell them apart.
				dol_syslog("[SmartAuth] handleAuthentication: buyer load FAILED -> 403."
					. " socid=" . $user->socid
					. ", fetch_res=" . var_export($res, true)
					. " (" . ($res === 0 ? 'not found / wrong entity' : 'load error') . ")"
					. ", user_id=" . $user->id
					. ", login=" . $login
					. ", entity=" . var_export($entity, true)
					. ", conf_entity=" . (isset($conf->entity) ? $conf->entity : '?')
					. ", buyer_error=" . ($buyer->error ?: 'none')
					. ", token_id=" . var_export($token_id, true), LOG_ERR);
				self::insertLogs($token_id, 403, 'Buyer load error (socid=' . $user->socid . ', res=' . $res . ')', $entity);
				\json_reply('Access denied', 403);
				return false;
			}
			SmartAuthLogger::debug("SmartAuth handleAuthentication: buyer loaded socid=" . $user->socid . " name=" . $buyer->name);
		}

		SmartAuthLogger::debug("SmartAuth handleAuthentication return entity=$entity, token_id=$token_id");
		return [$user, $entity, $token_id, $buyer, $family_id, $device_id, null];
	}
	/**
	 * Revoke the token family of a subject that turned out to be disabled at
	 * use time.
	 *
	 * Written here rather than reused from AuthController because the family
	 * revocation there is private to the auth flow; this is the same two flat
	 * UPDATEs (family flag + every token of the family). Failures are logged,
	 * never swallowed: a revocation that did not happen must be visible in the
	 * journal, since the caller answers 401 either way.
	 *
	 * @param  \DoliDB   $db
	 * @param  string|int $familyId
	 * @return bool
	 * @param string $saltMarker Marker written in place of the salt
	 */
	private static function revokeTokenFamily($db, $familyId, $saltMarker = 'subject_disabled')
	{
		$ok = true;

		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_token_family";
		$sql .= " SET revoked = 1";
		$sql .= " WHERE rowid = " . (int) $familyId;
		if (!$db->query($sql)) {
			dol_syslog("[SmartAuth] revokeTokenFamily: family flag update failed for family " . (int) $familyId . ": " . $db->lasterror(), LOG_ERR);
			$ok = false;
		}

		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " SET status = 9, salt = '" . $db->escape($saltMarker) . "'";
		$sql .= " WHERE family_id = " . (int) $familyId;
		if (!$db->query($sql)) {
			dol_syslog("[SmartAuth] revokeTokenFamily: token update failed for family " . (int) $familyId . ": " . $db->lasterror(), LOG_ERR);
			$ok = false;
		}

		if ($ok) {
			dol_syslog("[SmartAuth] Token family " . (int) $familyId . " revoked (" . $saltMarker . ")", LOG_INFO);
		}

		return $ok;
	}

	/**
	 * Handle OAuth2 Bearer token authentication
	 *
	 * Validates an OAuth2 access token (JWT) issued via any OAuth2 grant type.
	 * Loads the associated client and service user context.
	 *
	 * @param   \DoliDB     $db     Dolibarr database connection
	 * @param   \Conf       $conf   Dolibarr configuration object
	 * @param   \Societe    $mysoc  Dolibarr company object
	 *
	 * @return  array|false         [User, entity, token_id, Societe, family_id, device_id, oauthContext] or false
	 */
	private static function handleOAuth2Authentication($db, $conf, $mysoc)
	{
		$buyer = new \Societe($db);

		// Extract Bearer token from Authorization header
		$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
		if (empty($authHeader) && function_exists('apache_request_headers')) {
			$headers = apache_request_headers();
			$authHeader = $headers['Authorization'] ?? '';
		}

		if (empty($authHeader) || strpos($authHeader, 'Bearer ') !== 0) {
			self::insertLogs(null, 401, 'Missing OAuth2 Bearer token', null);
			\json_reply('Authentication required: Bearer token expected', 401);
			return false;
		}

		$jwt = substr($authHeader, 7);

		// Validate JWT via TokenService
		dol_include_once('/smartauth/api/OAuth2/TokenService.php');
		dol_include_once('/smartauth/class/smartauthoauthclient.class.php');

		$tokenService = new \SmartAuth\Api\OAuth2\TokenService($db);

		// Confused-deputy defence: a token minted for a third-party OAuth client
		// (aud = that client_id) must not be accepted on SmartAuth's own
		// privileged API. SMARTAUTH_API_AUDIENCE lists the client_id(s) allowed
		// to call these 'oauth2'-protected routes. When a single audience is
		// configured we hand it to the validator (RFC 8725 aud check); a
		// multi-client allow-list is enforced by membership just below.
		//
		// The constant is read through ApiAudience and nowhere else: the client
		// card writes it through the same class, and a second parsing here
		// would end up disagreeing with the screen that shows the state.
		dol_include_once('/smartauth/api/OAuth2/ApiAudience.php');
		$allowedAudiences = \SmartAuth\Api\OAuth2\ApiAudience::listed();
		$expectedAudience = \SmartAuth\Api\OAuth2\ApiAudience::expected();

		$payload = $tokenService->validateAccessToken($jwt, $expectedAudience);

		if ($payload === null) {
			self::insertLogs(null, 401, 'Invalid or expired OAuth2 token', null);
			\json_reply('Invalid or expired token', 401);
			return false;
		}

		// Extract OAuth2 metadata from JWT payload
		$clientId = $payload['client_id'] ?? '';
		$scopeString = $payload['scope'] ?? '';
		$scopes = !empty($scopeString) ? explode(' ', $scopeString) : [];
		$grantType = $payload['grant_type'] ?? 'authorization_code';

		// Enforce the first-party audience allow-list (see above). Closed by
		// default (audit S-4): with the constant unset, the gate used to be
		// open with only a log warning, so ANY OAuth2 client of the instance
		// (a third-party WordPress/M2M app) could call any 'oauth2'-protected
		// route of any consumer module with its service user's rights. An
		// operator exposing an 'oauth2' route now MUST name the allowed
		// client_id(s) in SMARTAUTH_API_AUDIENCE.
		if (empty($allowedAudiences)) {
			self::insertLogs(null, 401, 'OAuth2 routes locked: SMARTAUTH_API_AUDIENCE not configured', null);
			dol_syslog('[SmartAuth] handleOAuth2Authentication: SMARTAUTH_API_AUDIENCE not set - refusing ' . $clientId . ' (first-party API locked)', LOG_ERR);
			\json_reply('Invalid token: no API audience configured on this instance', 401);
			return false;
		}
		if (!in_array($clientId, $allowedAudiences, true)) {
			self::insertLogs(null, 401, 'OAuth2 token audience not allowed on first-party API', null);
			dol_syslog('[SmartAuth] handleOAuth2Authentication: client ' . $clientId . ' not in SMARTAUTH_API_AUDIENCE allow-list - confused-deputy rejection', LOG_WARNING);
			\json_reply('Invalid token: audience not allowed', 401);
			return false;
		}

		// Parse the prefixed subject (acc:/usr:). These protected API routes are
		// user-scoped (they load a Dolibarr \User), so only `user` subjects are
		// accepted here; an `account` (portal) subject is rejected.
		dol_include_once('/smartauth/api/OAuth2/TokenSubject.php');
		try {
			$subject = \SmartAuth\Api\OAuth2\TokenSubject::fromSub((string) ($payload['sub'] ?? ''));
		} catch (\InvalidArgumentException $e) {
			self::insertLogs(null, 401, 'Invalid subject in OAuth2 token', null);
			\json_reply('Invalid token: bad subject', 401);
			return false;
		}
		if (!$subject->isUser()) {
			self::insertLogs(null, 401, 'Account subject not allowed on user-scoped route', null);
			\json_reply('Invalid token: account subject not supported here', 401);
			return false;
		}
		$userId = $subject->getId();

		// Load OAuth client and verify it's still active
		$client = new \SmartAuthOAuthClient($db);
		$result = $client->fetch(0, null, $clientId);
		if ($result <= 0 || !$client->isEnabled()) {
			self::insertLogs(null, 401, 'OAuth2 client not found or disabled', null);
			\json_reply('Invalid client', 401);
			return false;
		}

		// Load user
		if ($userId <= 0) {
			self::insertLogs(null, 401, 'Invalid user in OAuth2 token', null);
			\json_reply('Invalid token: missing user', 401);
			return false;
		}

		$user = new User($db);
		$res = $user->fetch($userId);
		if ($res <= 0) {
			self::insertLogs(null, 401, 'OAuth2 user not found', null);
			\json_reply('Authentication failed', 401);
			return false;
		}

		// Same re-validation as the JWT path: a service user disabled or past
		// its validity window loses the API now, not when the token expires.
		$subjectDisabled = ((int) ($user->statut ?? 0) !== 1);
		if (!$subjectDisabled && method_exists($user, 'isNotIntoValidityDateRange') && $user->isNotIntoValidityDateRange()) {
			$subjectDisabled = true;
		}
		if ($subjectDisabled) {
			dol_syslog("[SmartAuth] handleOAuth2Authentication: subject no longer active -> 401. client=" . $clientId
				. ", user_id=" . $user->id . ", statut=" . var_export($user->statut ?? null, true), LOG_WARNING);
			self::insertLogs(null, 401, 'Subject disabled', null);
			\json_reply('Authentication failed', 401);
			return false;
		}

		// The token acts in the entity of its client: the user must belong to
		// it (or be a superadmin of entity 0).
		$entity = (int) $client->entity;
		if (!in_array((int) $user->entity, array(0, $entity), true)) {
			dol_syslog("[SmartAuth] handleOAuth2Authentication: user " . $user->id . " of entity " . ((int) $user->entity)
				. " refused for client " . $clientId . " of entity " . $entity, LOG_WARNING);
			self::insertLogs(null, 401, 'Subject outside the client entity', null);
			\json_reply('Authentication failed', 401);
			return false;
		}

		// Set entity context
		$user->entity = $entity;
		$_SESSION["dol_entity"] = $entity;
		$conf->entity = $entity;
		$conf->setValues($db);
		$mysoc->setMysoc($conf);

		// Load user permissions
		$user->getrights('', 1);

		// Load buyer if user is attached to a third-party
		// Same answer as the JWT path: an external user never runs without the
		// thirdparty that scopes its rights.
		if (!empty($user->socid)) {
			$res = $buyer->fetch($user->socid);
			if ($res <= 0) {
				dol_syslog("[SmartAuth] OAuth2: buyer load FAILED -> 403. socid=" . $user->socid . ", fetch_res=" . var_export($res, true)
					. ", user_id=" . $user->id . ", client=" . $clientId . ", buyer_error=" . ($buyer->error ?: 'none'), LOG_ERR);
				self::insertLogs(null, 403, 'Buyer load error (socid=' . $user->socid . ', res=' . $res . ')', $entity);
				\json_reply('Access denied', 403);
				return false;
			}
		}

		$oauthContext = [
			'client_id' => $clientId,
			'scopes' => $scopes,
			'grant_type' => $grantType,
		];

		$jti = $payload['jti'] ?? null;

		dol_syslog("[SmartAuth] handleOAuth2Authentication: client=$clientId, user=" . $user->id . ", grant=$grantType");

		return [$user, $entity, $jti, $buyer, null, null, $oauthContext];
	}

	/**
	 * Execute the target controller method with proper error handling
	 *
	 * Process:
	 * - Validates target class exists
	 * - Validates target method exists on class
	 * - Builds payload with request data and context
	 * - Invokes controller method
	 * - Validates response format [message, httpCode]
	 * - Logs execution and returns JSON response
	 *
	 * @param   string      $targetClass        Controller class name
	 * @param   string      $redirectFunction   Method name to call
	 * @param   array       $data               Request parameters
	 * @param   User|null   $user               Authenticated user or null
	 * @param   int|null    $entity             Dolibarr entity ID
	 * @param   int|null    $token_id           JWT token ID for logging
	 * @param   \Societe    $buyer              Third-party object
	 * @param   int|null    $family_id          Token family
	 * @param   int|null    $device_id          Device ID
	 * @param   array|null  $oauthContext       OAuth2 context (client_id, scopes, grant_type) or null
	 *
	 * @return  void                            Outputs JSON and exits
	 * @param array $routeParams Parameters captured from the route pattern
	 */
	private static function executeAction($targetClass, $redirectFunction, $data, $user, $entity, $token_id, $buyer, $family_id, $device_id, $oauthContext = null, $routeParams = array())
	{
		dol_syslog("[SmartAuth] executeAction: $targetClass, redirectFunction=$redirectFunction, token_id=$token_id, family_id=$family_id, device_id=$device_id");

		// Validate class exists
		if (!class_exists($targetClass)) {
			dol_syslog("[SmartAuth] Class ($targetClass) not found", LOG_ERR);
			self::insertLogs($token_id, 500, 'Internal error - Class not found', $entity, '', array('user_id' => ($user ? (int) $user->id : null)));
			\json_reply('Internal server error - Class not found', 500);
			return;
		}

		$class = new $targetClass();

		// Validate method exists
		if (!method_exists($class, $redirectFunction)) {
			dol_syslog("[SmartAuth] Method not found: $targetClass::$redirectFunction", LOG_ERR);
			self::insertLogs($token_id, 500, 'Internal error', $entity, '', array('user_id' => ($user ? (int) $user->id : null)));
			\json_reply('Internal server error - Method not found', 500);
			return;
		}

		// Build payload
		$payload = [
			'jwt_token_id' => $token_id,
			'jwt_family_id' => $family_id,
			'jwt_device_id' => $device_id,
			'user' => $user,
			'login' => $user ? $user->login : null,
			'user_id' => $user ? $user->id : null,
			'entity' => $entity,
			'buyer' => $buyer,
		];

		// OAuth2 context, always set (null/empty outside an 'oauth2' route) so the
		// body can never provide it.
		$payload['oauth_client_id'] = !empty($oauthContext) ? ($oauthContext['client_id'] ?? null) : null;
		$payload['oauth_scopes'] = !empty($oauthContext) ? ($oauthContext['scopes'] ?? []) : [];
		$payload['oauth_grant_type'] = !empty($oauthContext) ? ($oauthContext['grant_type'] ?? null) : null;

		// Flatten data into payload for easier access. Body/query values must NOT
		// override the auth-injected keys (user, user_id, entity, ...): that guard is a
		// security property (a request body cannot impersonate another user_id).
		// array_key_exists and not isset: an injected key worth null (public route)
		// is still reserved.
		foreach ($data as $key => $value) {
			if (!array_key_exists($key, $payload)) {
				$payload[$key] = $value;
			}
		}

		// URL PATH parameters are part of the route contract, not user-supplied body,
		// so they take precedence - including over the injected convenience keys. This
		// is what makes routes like /users/{user_id}/... or /profile/photo/{user_id}
		// receive the path value instead of being shadowed by the caller's own id.
		foreach ($routeParams as $key => $value) {
			$payload[$key] = $value;
		}

		// Execute action
		try {
			$result = $class->$redirectFunction($payload);

			// Validate response format
			if (!is_array($result) || count($result) !== 2) {
				dol_syslog("[SmartAuth] Invalid response format from $targetClass::$redirectFunction", LOG_ERR);
				self::insertLogs($token_id, 500, 'Internal error', $entity, '', array('user_id' => ($user ? (int) $user->id : null)));
				\json_reply('Internal server error - Invalid response format', 500);
				return;
			}

			list($message, $code) = $result;

			dol_syslog("[SmartAuth] executeAction: $targetClass::$redirectFunction returned HTTP " . $code
				. " (token_id=" . var_export($token_id, true) . ")");

			self::insertLogs($token_id, $code, $message, $entity, '', array('user_id' => ($user ? (int) $user->id : null)));
			\json_reply($message, $code);
		} catch (\Throwable $e) {
			// Let JsonReplyEmittedError (flow-control in PHPUNIT_RUNNING mode) bubble up
			if ($e instanceof \JsonReplyEmittedError) {
				throw $e;
			}
			// Capture full diagnostic for 500 troubleshooting (incl. \Error subclasses
			// like TypeError that catch(Exception) used to miss and turn into raw 500)
			$exClass = get_class($e);
			$exWhere = $e->getFile() . ':' . $e->getLine();
			$exMsg = $e->getMessage();
			$exTrace = substr($e->getTraceAsString(), 0, 1500);
			dol_syslog("[SmartAuth] Exception in $targetClass::$redirectFunction [$exClass @ $exWhere]: $exMsg | trace: $exTrace", LOG_ERR);
			self::insertLogs($token_id, 500, "Exception ($exClass @ $exWhere): $exMsg", $entity, '', array('user_id' => ($user ? (int) $user->id : null)));
			\json_reply('Internal server error - Exception', 500);
		}
	}

	/**
	 * @var bool Whether the response of the current request is already in llx_smartauth_logs
	 */
	private static $requestLogged = false;

	/**
	 * Whether insertLogs() already recorded the current request.
	 *
	 * @return bool
	 */
	public static function hasLoggedRequest()
	{
		return self::$requestLogged;
	}

	/**
	 * Forget that the current request was logged (long-running callers, tests).
	 *
	 * @return void
	 */
	public static function resetRequestLog()
	{
		self::$requestLogged = false;
		self::$issuedSession = null;
	}

	/**
	 * @var array{key: int, user: int}|null Access token and user issued by the current request
	 */
	private static $issuedSession = null;

	/**
	 * Remember the session a login or refresh request has just issued, so its
	 * log line carries the new access token and the user even though the
	 * request itself was not authenticated. A refresh also notes the refresh
	 * token it presented, once authenticated, so that a refusal is logged on it.
	 *
	 * @param int      $keyid  Row id of the access token issued, or of the refresh token presented
	 * @param int|null $userId Dolibarr user id, null for a non-user subject
	 *
	 * @return void
	 */
	public static function noteIssuedSession($keyid, $userId)
	{
		self::$issuedSession = array('key' => (int) $keyid, 'user' => (int) $userId);
	}

	/**
	 * Reason of a refused or failed response, as stored in the request log.
	 *
	 * Successful responses carry their payload, never stored: only a status of
	 * 400 and above has a reason.
	 *
	 * @param int   $status  HTTP status code
	 * @param mixed $message Message given to json_reply() or to insertLogs()
	 *
	 * @return string|null
	 */
	public static function logReason($status, $message)
	{
		if ((int) $status < 400) {
			return null;
		}
		if (is_array($message)) {
			if (isset($message['error']) && is_string($message['error'])) {
				$message = $message['error'];
			} elseif (isset($message['message']) && is_string($message['message'])) {
				$message = $message['message'];
			} else {
				$message = (string) json_encode($message);
			}
		} elseif (!is_string($message)) {
			$message = is_scalar($message) ? (string) $message : (string) json_encode($message);
		}
		$message = trim(preg_replace('/\s+/', ' ', $message));
		if ($message === '') {
			return null;
		}

		return mb_substr($message, 0, 255, 'UTF-8');
	}

	/**
	 * Insert API request log entry into database
	 *
	 * Logs include:
	 * - Token ID, app UID, entity
	 * - Client IP (with proxy support)
	 * - HTTP method and status code
	 * - Request URL and user agent
	 * - User of the request, when known
	 * - Reason of a refused or failed request
	 * - Type and size of the response actually sent
	 *
	 * Only logs when SMARTAUTH_COLLECT_LOGS configuration is enabled.
	 * SQL values are properly escaped to prevent injection.
	 *
	 * @param   int|null    $keyid      JWT token ID (null for unauthenticated requests)
	 * @param   int         $status     HTTP status code (200, 401, 404, etc.)
	 * @param   string      $message    Response message or error description
	 * @param   int|null    $entity     Dolibarr entity ID. Callers that log before
	 *                                  the entity is resolved pass null, which the
	 *                                  cast below records as 0 (all entities).
	 * @param   string      $element    Dolibarr element type (optional)
	 * @param   array{user_id?: int|null, content_type?: string, bytes?: int} $details
	 *                                  What the router cannot infer from $message:
	 *                                  the user, and for a file the MIME type and
	 *                                  size actually streamed. Without them the
	 *                                  response is the JSON json_reply() prints.
	 *
	 * @return  void
	 */
	public static function insertLogs($keyid, $status, $message = "", $entity = 0, $element = "", $details = array())
	{
		global $db, $smartAuthAppID;

		// One request answers once: json_reply() relies on this flag not to log
		// the same response a second time.
		self::$requestLogged = true;

		// Check if logging is enabled
		if (getDolGlobalString('SMARTAUTH_COLLECT_LOGS') == '') {
			dol_syslog("[SmartAuth] do not collect logs");
			return;
		}

		$device_uuid = InputSanitizer::sanitizeUUID($_SERVER['HTTP_X_DEVICEID'] ?? '');

		$ac = new AuthController();
		$deviceid = $ac->getDeviceIDFromUUID($device_uuid);
		if (empty($deviceid) || $deviceid <= 0) {
			$deviceid = -1;
		}

		// Validate HTTP method against whitelist
		$httpMethod = ValidationSchemas::validateEnum(
			'http_method',
			$_SERVER['REQUEST_METHOD'] ?? '',
			'GET'
		);

		// Sanitize element against whitelist (if provided)
		$safeElement = '';
		if (!empty($element)) {
			$safeElement = ValidationSchemas::validateEnum('auth_element', $element, '');
			if (empty($safeElement)) {
				// Not in whitelist, use alphanumeric sanitization
				$safeElement = InputSanitizer::sanitizeAlphanumeric($element, 32);
			}
		}


		// Always log, even without keyid (for failed auth attempts)
		// SECURITY: Sanitize sensitive data before logging to prevent PII exposure
		$rawUrl = preg_replace("/.*api.php/", "", $_SERVER['REQUEST_URI'] ?? '');
		$rawUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
		$rawReferer = $_SERVER['HTTP_REFERER'] ?? '';
		$rawIp = self::get_client_ip();

		// A login or a refresh is not authenticated, but it knows the session
		// it has just issued.
		$userId = $details['user_id'] ?? null;
		if (empty($keyid) && self::$issuedSession !== null) {
			$keyid = self::$issuedSession['key'];
			if ($userId === null && self::$issuedSession['user'] > 0) {
				$userId = self::$issuedSession['user'];
			}
		}

		if (isset($details['bytes'])) {
			$bytesSent = (int) $details['bytes'];
		} elseif ($httpMethod === 'HEAD') {
			$bytesSent = 0;
		} else {
			// Exactly what json_reply() prints.
			$bytesSent = strlen((string) json_encode($message, JSON_PRETTY_PRINT));
		}
		$contentType = substr((string) preg_replace('#[^A-Za-z0-9.+/-]#', '', (string) ($details['content_type'] ?? 'application/json')), 0, 128);

		$arr = [
			'fk_key' => (int) ($keyid ?? 0),
			'fk_user' => ((int) $userId > 0 ? (int) $userId : null),
			'appuid' => InputSanitizer::sanitizeAlphanumeric($smartAuthAppID ?? '', 64),
			'entity' => (int)$entity,
			'dol_element' => $safeElement,
			// Store masked IP for privacy (full IP in memory only)
			'ip' => LogSanitizer::maskIP($rawIp),
			'method' => $httpMethod,
			'http_status' => (int) $status,
			'message' => self::logReason($status, $message),
			'bytes_sent' => $bytesSent,
			'content_type' => $contentType,
			// Sanitize URL to remove sensitive query parameters
			'url_requested' => LogSanitizer::sanitizeURL($rawUrl, 255),
			// Truncate and sanitize User-Agent (remove version fingerprinting)
			'user_agent' => LogSanitizer::sanitizeUserAgent($rawUserAgent, 100),
			'fk_device_id' => (int) $deviceid,
			// Sanitize referer URL
			'referer' => LogSanitizer::sanitizeURL($rawReferer, 255),
		];

		try {
			$resql = $db->query(self::buildLogInsert($db, $arr));
			if (!$resql) {
				$error = $db->lasterror();
				dol_syslog("[SmartAuth] Failed to insert log: " . $error, LOG_WARNING);
				// Files updated, module not reactivated yet: the table still has
				// its former shape. Keep logging in that shape rather than
				// losing every line until an administrator reactivates SmartAuth.
				unset($arr['fk_user'], $arr['message']);
				$arr['content_type'] = substr($arr['content_type'], 0, 20);
				if (!$db->query(self::buildLogInsert($db, $arr))) {
					dol_syslog("[SmartAuth] Failed to insert log in the former table shape too (reactivate SmartAuth): " . $db->lasterror(), LOG_WARNING);
				} else {
					dol_syslog("[SmartAuth] Log inserted without user and reason: reactivate SmartAuth to migrate llx_smartauth_logs", LOG_WARNING);
				}
			}
		} catch (\Throwable $e) {
			// Widen to Throwable so a DB driver Error (e.g. SQLite locked) on the
			// log insert path never bubbles up and turns a normal 4xx into a 500.
			dol_syslog("[SmartAuth] Log insertion error (" . get_class($e) . "): " . $e->getMessage(), LOG_WARNING);
		}
	}

	/**
	 * INSERT statement of one request log line; NULL stays NULL.
	 *
	 * @param \DoliDB                          $db  Database handler
	 * @param array<string, int|string|null> $arr Column => value
	 *
	 * @return string
	 */
	private static function buildLogInsert($db, $arr)
	{
		$values = array();
		foreach ($arr as $val) {
			$values[] = ($val === null ? 'NULL' : "'" . $db->escape((string) $val) . "'");
		}

		return "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_logs (" . implode(',', array_keys($arr)) . ") VALUES (" . implode(',', $values) . ")";
	}

	/**
	 * Get real client IP address with secure proxy support
	 *
	 * SECURITY: Only trusts X-Forwarded-For/X-Real-IP headers when:
	 * - REMOTE_ADDR is a known trusted proxy (configured via SMARTAUTH_TRUSTED_PROXIES)
	 * - OR REMOTE_ADDR is a private/localhost IP (backward compatibility)
	 *
	 * Configuration:
	 * - SMARTAUTH_TRUSTED_PROXIES: Comma-separated list of trusted proxy IPs
	 *   Example: "10.0.0.1,10.0.0.2,192.168.1.100"
	 *
	 * Private IP ranges auto-trusted (for reverse proxy setups):
	 * - 127.x.x.x (localhost)
	 * - 10.x.x.x (Class A private)
	 * - 172.16-31.x.x (Class B private)
	 * - 192.168.x.x (Class C private)
	 *
	 * @return string Client IP address (validated format)
	 */
	public static function get_client_ip()
	{
		// Start with REMOTE_ADDR - only truly reliable source (TCP connection IP)
		$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';

		// Parse the explicit trusted-proxy allow-list.
		$trustedProxies = getDolGlobalString('SMARTAUTH_TRUSTED_PROXIES', '');
		$trustedList = array_filter(array_map('trim', explode(',', $trustedProxies)));
		$hasAllowList = !empty($trustedList);

		// Decide whether to trust forwarding headers from this peer.
		$trustForwardedHeaders = false;
		if ($hasAllowList) {
			// An explicit allow-list is authoritative: only listed peers are
			// trusted. Private/loopback ranges are NOT auto-trusted in this
			// mode, otherwise an attacker reaching us from a private network
			// (Docker, LAN) could forge the client IP.
			$trustForwardedHeaders = in_array($remoteAddr, $trustedList, true);
		} else {
			// Backward-compatible fallback (no allow-list configured): trust the
			// usual reverse-proxy ranges (loopback + RFC 1918).
			$trustForwardedHeaders = (
				empty($remoteAddr)
				|| preg_match('/^127\./i', $remoteAddr)
				|| preg_match('/^10\./i', $remoteAddr)
				|| preg_match('/^172\.(1[6-9]|2\d|3[01])\./i', $remoteAddr)
				|| preg_match('/^192\.168\./i', $remoteAddr)
			);
		}

		// Hard opt-out: SMARTAUTH_TRUST_PROXY_HEADERS=0 makes the TCP peer the
		// only source of truth, whatever the headers say. The right setting when
		// smartauth is exposed directly, or when the front proxy is not known to
		// overwrite X-Real-IP / X-Forwarded-For.
		if (getDolGlobalInt('SMARTAUTH_TRUST_PROXY_HEADERS', 1) !== 1) {
			$trustForwardedHeaders = false;
		}

		// Only use forwarded headers if we trust the source
		if ($trustForwardedHeaders) {
			$headers = function_exists('apache_request_headers')
				? apache_request_headers()
				: [];

			$xRealIp = $headers['X-Real-IP'] ?? ($_SERVER['HTTP_X_REAL_IP'] ?? '');
			$xff = $headers['X-Forwarded-For'] ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');

			if (!empty($xRealIp) && filter_var(trim($xRealIp), FILTER_VALIDATE_IP) !== false) {
				// Single value set by the trusted proxy. Only taken when it IS
				// an IP: a garbage value used to be carried all the way down,
				// fail the final format check and collapse to '0.0.0.0' -- which
				// put every caller in one shared bucket, so one malformed header
				// was enough to rate-limit the whole instance.
				$remoteAddr = trim($xRealIp);
			} elseif (!empty($xff)) {
				// The client controls the LEFT of the X-Forwarded-For chain (it
				// can pre-inject entries); each trusted hop appends the peer it
				// actually saw on the RIGHT. The real client is therefore the
				// rightmost entry that is not itself a trusted proxy - never
				// ips[0], which is attacker-controlled.
				$chain = array_filter(array_map('trim', explode(',', $xff)));
				for ($i = count($chain) - 1; $i >= 0; $i--) {
					$candidate = $chain[$i];
					if ($hasAllowList) {
						if (in_array($candidate, $trustedList, true)) {
							continue; // skip known proxies, keep peeling from the right
						}
					} elseif (self::_isPrivateOrLoopbackIp($candidate)) {
						// No allow-list: internal hops (loopback / RFC 1918) are
						// proxies, not the real client - keep peeling toward the
						// rightmost public IP (the peer the outermost internal hop
						// actually saw). Without this, the nearest proxy IP would
						// be returned and all clients behind it would collapse to
						// a single IP for rate limiting.
						continue;
					}
					$remoteAddr = $candidate;
					break;
				}
			}
		}

		// Validate IP format. Falling back to the TCP peer rather than to a
		// constant: '0.0.0.0' is a single shared bucket, so returning it for
		// every malformed input turns a bad header into an instance-wide rate
		// limit. The peer address is always attributable.
		if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
			$peer = $_SERVER['REMOTE_ADDR'] ?? '';
			if (filter_var($peer, FILTER_VALIDATE_IP) !== false) {
				dol_syslog("[SmartAuth] get_client_ip: unusable forwarded address, falling back to the peer", LOG_WARNING);
				return $peer;
			}
			return '0.0.0.0';
		}

		return $remoteAddr;
	}

	/**
	 * True if the IP is loopback or in an RFC 1918 private range.
	 *
	 * Used to peel internal proxy hops off the X-Forwarded-For chain when no
	 * explicit trusted-proxy allow-list (SMARTAUTH_TRUSTED_PROXIES) is set.
	 *
	 * @param string $ip IP address to test
	 * @return bool True for loopback / private ranges
	 */
	private static function _isPrivateOrLoopbackIp($ip)
	{
		return (bool) (
			preg_match('/^127\./', $ip)
			|| preg_match('/^10\./', $ip)
			|| preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip)
			|| preg_match('/^192\.168\./', $ip)
		);
	}

	/**
	 * Handle CORS headers and preflight requests
	 *
	 * Sets appropriate CORS headers for cross-origin requests and
	 * handles OPTIONS preflight requests automatically.
	 *
	 * Configuration via Dolibarr constants:
	 * - SMARTAUTH_CORS_ORIGIN: Allowed origin (default: '*')
	 * - SMARTAUTH_CORS_METHODS: Allowed methods (default: 'GET, POST, PUT, DELETE, PATCH, OPTIONS')
	 * - SMARTAUTH_CORS_HEADERS: Allowed headers (default: self::DEFAULT_CORS_HEADERS)
	 *
	 * @return void
	 */
	public static function handleCORS(): void
	{
		// Skip header sending in PHPUnit test environment
		if (defined('PHPUNIT_RUNNING') && PHPUNIT_RUNNING) {
			return;
		}

		// SMARTAUTH_CORS_ORIGIN now defaults to '' (no CORS) instead of '*'.
		// Setting it to '*' is still possible but explicit and logged as a
		// warning since allowing every origin to read /login responses is a
		// rate-limit / credential-leak risk.
		$configured = getDolGlobalString('SMARTAUTH_CORS_ORIGIN', '');
		$allowedMethods = getDolGlobalString('SMARTAUTH_CORS_METHODS', 'GET, POST, PUT, DELETE, PATCH, OPTIONS');
		$allowedHeaders = getDolGlobalString('SMARTAUTH_CORS_HEADERS', self::DEFAULT_CORS_HEADERS);

		$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
		$resolvedOrigin = self::resolveCorsOrigin($configured, $requestOrigin);

		// Only emit Access-Control-Allow-Origin when we have a concrete answer
		// (configured + matched, OR explicit wildcard).
		if ($resolvedOrigin !== '') {
			header('Access-Control-Allow-Origin: ' . $resolvedOrigin);
			if ($resolvedOrigin !== '*') {
				header('Vary: Origin');
				// Credentials are only meaningful with a specific origin
				header('Access-Control-Allow-Credentials: true');
			}
			header('Access-Control-Allow-Methods: ' . $allowedMethods);
			header('Access-Control-Allow-Headers: ' . $allowedHeaders);
		}

		// Handle preflight OPTIONS request
		if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
			http_response_code(204);
			exit;
		}
	}

	/**
	 * Emit baseline HTTP security headers on every API response.
	 *
	 * Addresses H-8 of TODO-SECURITY-01 (no CSP / HSTS / X-Content-Type-Options
	 * / X-Frame-Options / Referrer-Policy was sent). Each header can be
	 * overridden via a Dolibarr global constant, and HSTS is opt-in to avoid
	 * locking dev environments served over plain HTTP.
	 */
	public static function emitSecurityHeaders(string $cspOverride = ''): void
	{
		if (defined('PHPUNIT_RUNNING') && PHPUNIT_RUNNING) {
			return;
		}

		// X-Content-Type-Options: prevent MIME-sniffing of API responses.
		$xcto = getDolGlobalString('SMARTAUTH_HEADER_XCTO', 'nosniff');
		if ($xcto !== '') {
			header('X-Content-Type-Options: ' . $xcto);
		}

		// X-Frame-Options: API responses are JSON, never meant to be framed.
		$xfo = getDolGlobalString('SMARTAUTH_HEADER_XFO', 'DENY');
		if ($xfo !== '') {
			header('X-Frame-Options: ' . $xfo);
		}

		// Referrer-Policy: do not leak the URL (which may carry tokens) to
		// downstream resources.
		$refPolicy = getDolGlobalString('SMARTAUTH_HEADER_REFERRER_POLICY', 'no-referrer');
		if ($refPolicy !== '') {
			header('Referrer-Policy: ' . $refPolicy);
		}

		// Content-Security-Policy: tight default suitable for a JSON API.
		// HTML entry points (public/index.php for the OAuth2/SSO portal)
		// pass a relaxed override because the tight default ("default-src
		// 'none'") blocks even same-origin CSS and images. The admin can
		// still override globally via SMARTAUTH_HEADER_CSP, but the
		// call-site override wins when supplied.
		if ($cspOverride !== '') {
			$csp = $cspOverride;
		} else {
			$csp = getDolGlobalString('SMARTAUTH_HEADER_CSP', "default-src 'none'; frame-ancestors 'none'");
		}
		if ($csp !== '') {
			header('Content-Security-Policy: ' . $csp);
		}

		// HSTS: opt-in (only emit when explicitly configured, since locking
		// in HTTPS for a dev environment served over plain HTTP would brick
		// it). Recommended prod value: "max-age=31536000; includeSubDomains".
		$hsts = getDolGlobalString('SMARTAUTH_HEADER_HSTS', '');
		$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
		if ($hsts !== '' && $isHttps) {
			header('Strict-Transport-Security: ' . $hsts);
		}

		// Cross-Origin policies: tighten cross-origin reads on API responses.
		$coop = getDolGlobalString('SMARTAUTH_HEADER_COOP', 'same-origin');
		if ($coop !== '') {
			header('Cross-Origin-Opener-Policy: ' . $coop);
		}
		$corp = getDolGlobalString('SMARTAUTH_HEADER_CORP', 'same-origin');
		if ($corp !== '') {
			header('Cross-Origin-Resource-Policy: ' . $corp);
		}
	}

	/**
	 * Resolve the value to send in Access-Control-Allow-Origin.
	 *
	 * @param string $configured Comma-separated allow-list (or '*' for any).
	 *                            Empty string means "no CORS", we return ''.
	 * @param string $requestOrigin The Origin header from the request.
	 * @return string The origin to echo back, '*' for wildcard, or '' to skip.
	 */
	public static function resolveCorsOrigin(string $configured, string $requestOrigin): string
	{
		if ($configured === '') {
			return '';
		}
		if ($configured === '*') {
			dol_syslog('[SmartAuth] CORS: SMARTAUTH_CORS_ORIGIN=* allows any site to read API responses (H-6) - prefer an explicit allow-list', LOG_WARNING);
			return '*';
		}
		if ($requestOrigin === '') {
			return '';
		}
		$allowed = array_filter(array_map('trim', explode(',', $configured)));
		// Case-insensitive comparison on host part
		foreach ($allowed as $candidate) {
			if (strcasecmp($candidate, $requestOrigin) === 0) {
				return $requestOrigin;
			}
		}
		dol_syslog('[SmartAuth] CORS: rejected origin "' . substr($requestOrigin, 0, 200) . '"', LOG_WARNING);
		return '';
	}

	/**
	 * Check if CORS headers are properly configured
	 *
	 * This is a lightweight check that runs once per session.
	 * It logs a warning if CORS doesn't appear to be configured,
	 * which could indicate a security misconfiguration.
	 *
	 * The check is performed only when:
	 * - Origin header is present (cross-origin request)
	 * - Check hasn't been performed in this session
	 *
	 * @return void
	 */
	private static function checkCORSConfiguration()
	{
		global $conf;

		// Only check once per session (performance)
		$cacheKey = 'smartauth_cors_checked';
		if (isset($conf->cache['smartmakers'][$cacheKey])) {
			return;
		}
		$conf->cache['smartmakers'][$cacheKey] = true;

		// Only relevant for cross-origin requests
		$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
		if (empty($origin)) {
			return; // Same-origin request, no CORS needed
		}

		// Check if this is a preflight request
		$isPreflight = ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS';

		// Check for common CORS header indicators
		// These might be set by Apache/Nginx or by PHP
		$corsHeaders = [
			'Access-Control-Allow-Origin',
			'access-control-allow-origin',
		];

		$corsConfigured = false;

		// Check if headers are already sent (by server config)
		$sentHeaders = headers_list();
		foreach ($sentHeaders as $header) {
			$headerLower = strtolower($header);
			if (strpos($headerLower, 'access-control-allow-origin') !== false) {
				$corsConfigured = true;
				break;
			}
		}

		// If not configured and this is a cross-origin request, log warning
		if (!$corsConfigured && !$isPreflight) {
			// Only log once per day to avoid log spam
			$lastWarning = getDolGlobalInt('SMARTAUTH_CORS_WARNING_TIME', 0);
			if ((time() - $lastWarning) > 86400) {
				dol_syslog(
					"[SmartAuth] SECURITY WARNING: Cross-origin request detected from '$origin' but no CORS headers found. " .
					"Ensure CORS is configured at server level (Apache/Nginx) for security.",
					LOG_WARNING
				);

				// Update last warning time
				global $db;
				if ($db) {
					$sql = "UPDATE " . MAIN_DB_PREFIX . "const SET value = '" . time() . "' " .
						   "WHERE name = 'SMARTAUTH_CORS_WARNING_TIME' AND entity = 0";
					$resql = $db->query($sql);

					// The resultset, not the connection (see JwtKeyHelper).
					if ($db->affected_rows($resql) == 0) {
						$sql = "INSERT INTO " . MAIN_DB_PREFIX . "const (name, value, type, visible, entity) " .
							   "VALUES ('SMARTAUTH_CORS_WARNING_TIME', '" . time() . "', 'chaine', 0, 0)";
						$db->query($sql);
					}
				}
			}
		}
	}
}
