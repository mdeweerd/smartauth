<?php
/* Copyright (C) 2004-2018  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019  Nicolas ZABOURI         <info@inovea-conseil.com>
 * Copyright (C) 2019-2020  Frédéric France         <frederic.france@netlogic.fr>
 * Copyright (C) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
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
 * 	\defgroup   smartauth     Module Smartauth
 *  \brief      Smartauth module descriptor.
 *
 *  \file       htdocs/smartauth/core/modules/modSmartauth.class.php
 *  \ingroup    smartauth
 *  \brief      Description and activation file for module Smartauth
 */
include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

/**
 *  Description and activation class for module Smartauth
 */
class modSmartauth extends DolibarrModules
{
	/**
	 * @var string URL returning the last published version of the module
	 */
	public $url_last_version;

	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;
		$this->db = $db;

		// Id for module (must be unique).
		// Use here a free id (See in Home -> System information -> Dolibarr for list of used modules id).
		$this->numero = 471029; // TODO Go on page https://wiki.dolibarr.org/index.php/List_of_modules_id to reserve an id number for your module

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'smartauth';

		// Family can be 'base' (core modules),'crm','financial','hr','projects','products','ecm','technic' (transverse modules),'interface' (link with external tools),'other','...'
		// It is used to group modules by family in module setup page
		$this->family = "other";

		// Module position in the family on 2 digits ('01', '10', '20', ...)
		$this->module_position = '90';

		// Module label (no space allowed), used if translation string 'ModuleSmartauthName' not found (Smartauth is name of module).
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		// Module description, used if translation string 'ModuleSmartauthDesc' not found (Smartauth is name of module).
		$this->description = "SmartauthDescription";
		// Used only if file README.md and README-LL.md not found.
		$this->descriptionlong = "SmartauthDescriptionLong";

		// Author
		$this->editor_name = 'CAP-REL';
		$this->editor_url = 'https://cap-rel.fr/';

		// Possible values for version are: 'development', 'experimental', 'dolibarr', 'dolibarr_deprecated', 'experimental_deprecated' or a version string like 'x.y.z'
		$this->version = '2.0.72';
		// Url to the file with your last numberversion of this module
		$this->url_last_version = "https://cap-rel.fr/dolibarr/ver.php?m=" . $this->rights_class . "&v=" . $this->version . "&d=" . DOL_VERSION . "&h=" . md5(DOL_DATA_ROOT);

		// Key used in llx_const table to save module status enabled/disabled (where SMARTAUTH is value of property name of module in uppercase)
		$this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);

		// Name of image file used for this module.
		// If file is in theme/yourtheme/img directory under name object_pictovalue.png, use this->picto='pictovalue'
		// If file is in module/img directory under name object_pictovalue.png, use this->picto='pictovalue@module'
		// To use a supported fa-xxx css style of font awesome, use this->picto='xxx'
		$this->picto = 'fa-rocket';

		// Define some features supported by module (triggers, login, substitutions, menus, css, etc...)
		$this->module_parts = array(
			// Set this to 1 if module has its own trigger directory (core/triggers)
			'triggers' => 0,
			// Set this to 1 if module has its own login method file (core/login)
			'login' => 1,
			// Set this to 1 if module has its own substitution function file (core/substitutions)
			'substitutions' => 0,
			// Set this to 1 if module has its own menus handler directory (core/menus)
			'menus' => 0,
			// Set this to 1 if module overwrite template dir (core/tpl)
			'tpl' => 0,
			// Set this to 1 if module has its own barcode directory (core/modules/barcode)
			'barcode' => 0,
			// Set this to 1 if module has its own models directory (core/modules/xxx)
			'models' => 1,
			// Set this to 1 if module has its own printing directory (core/modules/printing)
			'printing' => 0,
			// Set this to 1 if module has its own theme directory (theme)
			'theme' => 0,
			// Set this to relative path of css file if module has its own css file
			'css' => array(
				//    '/smartauth/css/smartauth.css.php',
			),
			// Set this to relative path of js file if module must load a js on all pages
			'js' => array(
				//   '/smartauth/js/smartauth.js.php',
			),
			// Set here all hooks context managed by module. To find available hook context, make a "grep -r '>initHooks(' *" on source code. You can also set hook context to 'all'
			'hooks' => array(
				// 'smartauthauthlist'
				//   'data' => array(
				//       'hookcontext1',
				//       'hookcontext2',
				//   ),
				//   'entity' => '0',
			),
			// Set this to 1 if features of module are opened to external users
			'moduleforexternal' => 0,
		);

		// Data directories to create when module is enabled.
		// Example: this->dirs = array("/smartauth/temp","/smartauth/subdir");
		$this->dirs = array("/smartauth/temp");

		// Config pages. Put here list of php page, stored into smartauth/admin directory, to use to setup module.
		$this->config_page_url = array("setup.php@smartauth");

		// Dependencies
		// A condition to hide module
		$this->hidden = false;
		// List of module class names that must be enabled if this module is enabled. Example: array('always'=>array('modModuleToEnable1','modModuleToEnable2'), 'FR'=>array('modModuleToEnableFR')...)
		$this->depends = array();
		// List of module class names to disable if this one is disabled. Example: array('modModuleToDisable1', ...)
		$this->requiredby = array();
		// List of module class names this module is in conflict with. Example: array('modModuleToDisable1', ...)
		$this->conflictwith = array();

		// The language file dedicated to your module
		$this->langfiles = array("smartauth@smartauth");

		// Prerequisites
		$this->phpmin = array(7, 4); // Minimum version of PHP required by module (aligned with composer.json)
		$this->need_dolibarr_version = array(18, 0); // Minimum version of Dolibarr required by module
		$this->need_javascript_ajax = 0;

		// Messages at activation
		$this->warnings_activation = array(); // Warning to show when we activate module. array('always'='text') or array('FR'='textfr','MX'='textmx'...)
		$this->warnings_activation_ext = array(); // Warning to show when we activate an external module. array('always'='text') or array('FR'='textfr','MX'='textmx'...)
		//$this->automatic_activation = array('FR'=>'SmartauthWasAutomaticallyActivatedBecauseOfYourCountryChoice');
		//$this->always_enabled = true;								// If true, can't be disabled

		// Constants
		// List of particular constants to add when module is enabled (key, 'chaine', value, desc, visible, 'current' or 'allentities', deleteonunactive)
		// Example: $this->const=array(1 => array('SMARTAUTH_MYNEWCONST1', 'chaine', 'myvalue', 'This is a constant to add', 1),
		//                             2 => array('SMARTAUTH_MYNEWCONST2', 'chaine', 'myvalue', 'This is another constant to add', 0, 'current', 1)
		// );
		$this->const = array();

		// Some keys to add into the overwriting translation tables
		/*$this->overwrite_translation = array(
			'en_US:ParentCompany'=>'Parent company or reseller',
			'fr_FR:ParentCompany'=>'Maison mère ou revendeur'
		)*/

		if (!isset($conf->smartauth) || !isset($conf->smartauth->enabled)) {
			$conf->smartauth = new stdClass();
			$conf->smartauth->enabled = 0;
		}

		// Array to add new pages in new tabs
		$this->tabs = array();
		$this->tabs[] = array('data' => 'user:+tabSmartAuth:SmartAuth:smartauth@smartauth:1:/smartauth/user_tab.php?id=__ID__');
		// Example:
		// $this->tabs[] = array('data'=>'objecttype:+tabname1:Title1:mylangfile@smartauth:$user->rights->smartauth->read:/smartauth/mynewtab1.php?id=__ID__');  					// To add a new tab identified by code tabname1
		// $this->tabs[] = array('data'=>'objecttype:+tabname2:SUBSTITUTION_Title2:mylangfile@smartauth:$user->rights->othermodule->read:/smartauth/mynewtab2.php?id=__ID__',  	// To add another new tab identified by code tabname2. Label will be result of calling all substitution functions on 'Title2' key.
		// $this->tabs[] = array('data'=>'objecttype:-tabname:NU:conditiontoremove');                                                     										// To remove an existing tab identified by code tabname
		//
		// Where objecttype can be
		// 'categories_x'	  to add a tab in category view (replace 'x' by type of category (0=product, 1=supplier, 2=customer, 3=member)
		// 'contact'          to add a tab in contact view
		// 'contract'         to add a tab in contract view
		// 'group'            to add a tab in group view
		// 'intervention'     to add a tab in intervention view
		// 'invoice'          to add a tab in customer invoice view
		// 'invoice_supplier' to add a tab in supplier invoice view
		// 'member'           to add a tab in fundation member view
		// 'opensurveypoll'	  to add a tab in opensurvey poll view
		// 'order'            to add a tab in sale order view
		// 'order_supplier'   to add a tab in supplier order view
		// 'payment'		  to add a tab in payment view
		// 'payment_supplier' to add a tab in supplier payment view
		// 'product'          to add a tab in product view
		// 'propal'           to add a tab in propal view
		// 'project'          to add a tab in project view
		// 'stock'            to add a tab in stock view
		// 'thirdparty'       to add a tab in third party view
		// 'user'             to add a tab in user view

		// Dictionaries
		$this->dictionaries = array();

		// Boxes/Widgets
		// Add here list of php file(s) stored in smartauth/core/boxes that contains a class to show a widget.
		$this->boxes = array(
			//  0 => array(
			//      'file' => 'smartauthwidget1.php@smartauth',
			//      'note' => 'Widget provided by Smartauth',
			//      'enabledbydefaulton' => 'Home',
			//  ),
			//  ...
		);

		// Cronjobs (List of cron jobs entries to add when module is enabled)
		// unit_frequency must be 60 for minute, 3600 for hour, 86400 for day, 604800 for week
		$this->cronjobs = array(
			0 => array(
				'label' => 'SmartAuth',
				'jobtype' => 'method',
				'class' => '/smartauth/class/smartauth.class.php',
				'objectname' => 'SmartAuth',
				'method' => 'doScheduledJob',
				'parameters' => '',
				'comment' => 'Do SmartAuth clean tasks',
				'frequency' => 1,
				'unitfrequency' => 3600 * 24,
				// Enabled on activation: the purge of expired codes, tokens,
				// pairings and tombstones is documented as automatic.
				'status' => 1,
				'test' => 'isModEnabled("smartauth")',
				'priority' => 50,
			),
		);
		// Example: $this->cronjobs=array(
		//    0=>array('label'=>'My label', 'jobtype'=>'method', 'class'=>'/dir/class/file.class.php', 'objectname'=>'MyClass', 'method'=>'myMethod', 'parameters'=>'param1, param2', 'comment'=>'Comment', 'frequency'=>2, 'unitfrequency'=>3600, 'status'=>0, 'test'=>'isModEnabled("smartauth")', 'priority'=>50),
		//    1=>array('label'=>'My label', 'jobtype'=>'command', 'command'=>'', 'parameters'=>'param1, param2', 'comment'=>'Comment', 'frequency'=>1, 'unitfrequency'=>3600*24, 'status'=>0, 'test'=>'isModEnabled("smartauth")', 'priority'=>50)
		// );

		// Permissions provided by this module
		$this->rights = array();
		$r = 0;
		// Add here entries to declare new permissions
		/* BEGIN MODULEBUILDER PERMISSIONS */
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Read objects of SmartAuth'; // Permission label
		$this->rights[$r][4] = 'read';
		$r++;
		// Pair a device for another user with the QR code of his user card
		// (user_tab.php), e.g. an admin equipping technicians without password
		// nor e-mail. Only while SMARTAUTH_QRPAIR_FOR_OTHERS is on, since the
		// activation gives every admin this permission: see
		// SmartAuthQrPairing::canPairForOtherUser().
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Pair a device for another user (QR code of the user card)';
		$this->rights[$r][4] = 'pairforothers';
		/*$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Read objects of Smartauth'; // Permission label
		$this->rights[$r][4] = 'auth';
		$this->rights[$r][5] = 'read'; // In php code, permission will be checked by test if ($user->hasRight('smartauth', 'auth', 'read'))
		$r++;
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Create/Update objects of Smartauth'; // Permission label
		$this->rights[$r][4] = 'auth';
		$this->rights[$r][5] = 'write'; // In php code, permission will be checked by test if ($user->hasRight('smartauth', 'auth', 'write'))
		$r++;
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Delete objects of Smartauth'; // Permission label
		$this->rights[$r][4] = 'auth';

		$this->rights[$r][5] = 'delete'; // In php code, permission will be checked by test if ($user->rights->smartauth->auth->delete)
		$r++;*/




		/* END MODULEBUILDER PERMISSIONS */

		// Main menu entries to add
		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools',      // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',                          // This is a Top menu entry
			'titre' => 'SmartAuthMainMenu',
			'prefix' => "",
			'mainmenu' => 'tools',
			'leftmenu' => 'smartauth',
			'url' => '/smartauth/index.php',
			'langs' => 'smartauth@smartauth',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => '$conf->smartauth->enabled',  // Define condition to show or hide menu entry. Use '$conf->smartauth->enabled' if entry must be visible if module is enabled.
			'perms' => '$user->rights->smartauth->read',			                // Use 'perms'=>'$user->rights->smartauth->level1->level2' if you want your menu with a permission rules
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools,fk_leftmenu=smartauth',      // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',                          // This is a Top menu entry
			'titre' => 'SmartAuthTokensMenu',
			'prefix' => "",
			'mainmenu' => 'tools',
			'leftmenu' => 'smartauthtokens',
			'url' => '/smartauth/auth_list.php',
			'langs' => 'smartauth@smartauth',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => '$conf->smartauth->enabled',  // Define condition to show or hide menu entry. Use '$conf->smartauth->enabled' if entry must be visible if module is enabled.
			'perms' => '$user->rights->smartauth->read',			                // Use 'perms'=>'$user->rights->smartauth->level1->level2' if you want your menu with a permission rules
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools,fk_leftmenu=smartauth',      // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',                          // This is a Top menu entry
			'titre' => 'SmartAuthLogsMenu',
			'prefix' => "",
			'mainmenu' => 'tools',
			'leftmenu' => 'smartauthlogs',
			'url' => '/smartauth/logs_list.php',
			'langs' => 'smartauth@smartauth',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => '$conf->smartauth->enabled',  // Define condition to show or hide menu entry. Use '$conf->smartauth->enabled' if entry must be visible if module is enabled.
			'perms' => '$user->rights->smartauth->read',			                // Use 'perms'=>'$user->rights->smartauth->level1->level2' if you want your menu with a permission rules
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools,fk_leftmenu=smartauth',      // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',                          // This is a Top menu entry
			'titre' => 'SmartAuthPushLogsMenu',
			'prefix' => "",
			'mainmenu' => 'tools',
			'leftmenu' => 'smartauthlogs',
			'url' => '/smartauth/push_logs_list.php',
			'langs' => 'smartauth@smartauth',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => '$conf->smartauth->enabled',  // Define condition to show or hide menu entry. Use '$conf->smartauth->enabled' if entry must be visible if module is enabled.
			'perms' => '$user->rights->smartauth->read',			                // Use 'perms'=>'$user->rights->smartauth->level1->level2' if you want your menu with a permission rules
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools,fk_leftmenu=smartauth',      // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',                          // This is a Top menu entry
			'titre' => 'SmartAuthDevicesMenu',
			'prefix' => "",
			'mainmenu' => 'tools',
			'leftmenu' => 'smartauthlogs',
			'url' => '/smartauth/smartauthdevices_list.php',
			'langs' => 'smartauth@smartauth',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => '$conf->smartauth->enabled',  // Define condition to show or hide menu entry. Use '$conf->smartauth->enabled' if entry must be visible if module is enabled.
			'perms' => '$user->rights->smartauth->read',			                // Use 'perms'=>'$user->rights->smartauth->level1->level2' if you want your menu with a permission rules
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
		);
	}

	/**
	 *  Function called when module is enabled.
	 *  The init function add constants, boxes, permissions and menus (defined in constructor) into Dolibarr database.
	 *  It also creates data directories
	 *
	 *  @param      string  $options    Options when enabling module ('', 'noboxes')
	 *  @return     int             	1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		// Version last activated: drives the replayable-migration blocks
		// below (versioncompare). Empty on a fresh install, which makes
		// every block fire once - they are written to be no-ops there.
		$installedVersion = explode('.', getDolGlobalString('SMARTAUTH_MODULE_VERSION', ''));

		//$result = $this->_load_tables('/install/mysql/', 'smartauth');
		$result = $this->_load_tables('/smartauth/sql/');
		if ($result < 0) {
			return -1; // Do not activate module if error 'not allowed' returned when loading module SQL queries (the _load_table run sql with run_sql with the error allowed parameter set to 'default')
		}
		if (!$this->checkDeclaredTables()) {
			return -1;
		}
		$this->dropLegacyIndexNames();

		// Create extrafields during init.
		// `smartmaker_annotations` is the shared primitive used by all SmartMaker
		// modules (smartInterventions, dsd, scanInvoices, ...) to persist photo
		// annotations attached to an ECM file. Managed at runtime through
		// \SmartAuth\Api\AnnotationsHelper. Position 1900 keeps it at the bottom
		// of the ECM admin extrafields list since it is technical, not user-edited.
		// Declared as "text": llx_extrafields.type is a varchar(8), so the
		// declaration of a "mediumtext" extrafield failed ("Data too long for
		// column 'type'", or a truncated "mediumte" without strict mode) while
		// its column was created. Without a declaration, updateExtraField()
		// writes nothing and no annotation was ever saved.
		// A new install gets a "text" column (64 KB on MySQL/MariaDB), which
		// AnnotationsHelper::MAX_PAYLOAD_BYTES matches; an existing install
		// keeps the mediumtext column created back then, which is left as is.
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		$result = $extrafields->addExtraField(
			'smartmaker_annotations',
			'Photo annotations (JSON, managed by SmartAuth AnnotationsHelper)',
			'text',
			1900,
			'',
			'ecm_files',
			0, 0, '', '', 0, '', 0, 0, '', '', 'smartauth@smartauth'
		);
		if ($result < 0) {
			dol_syslog('modSmartauth::init - addExtraField smartmaker_annotations failed: '.$extrafields->error, LOG_ERR);
		}
		$this->repairAnnotationsDeclaration();

		// Pre-create the geo columns on llx_ecm_files that land natively in
		// Dolibarr 23.0. Managed at runtime by \SmartAuth\Api\GeoHelper.
		// DDLAddField returns -1 silently when the column already exists,
		// which makes this idempotent across module re-activations and a
		// no-op on Dolibarr versions where the schema is already up to date.
		// On Dolibarr 23+, all four columns are part of core llx_ecm_files
		// already, so we skip the pre-creation entirely.
		if (defined('DOL_VERSION') && version_compare(DOL_VERSION, '23.0.0', '<')) {
			// SQLite has no spatial 'point' type; fall back to text and store
			// the WKT string. The remap should eventually move into
			// cap-rel/dolibarr-integration-sqlite, alongside mediumtext->text.
			$pointType = (isset($this->db->type) && $this->db->type === 'sqlite3') ? 'text' : 'point';
			$ecmTable = MAIN_DB_PREFIX.'ecm_files';
			$this->db->DDLAddField($ecmTable, 'geolat',        ['type'=>'double',     'value'=>'24,8', 'null'=>'NULL']);
			$this->db->DDLAddField($ecmTable, 'geolong',       ['type'=>'double',     'value'=>'24,8', 'null'=>'NULL']);
			$this->db->DDLAddField($ecmTable, 'geopoint',      ['type'=>$pointType,   'value'=>'',     'null'=>'NULL']);
			$this->db->DDLAddField($ecmTable, 'georesultcode', ['type'=>'varchar',    'value'=>'16',   'null'=>'NULL']);
		}

		// Permissions
		$this->remove($options);

		$sql = array();

		// Replayable migrations by activation-version bounds. The bound is
		// the version that introduced the fix; the block stays inert once
		// SMARTAUTH_MODULE_VERSION has reached it.
		$fixon = explode('.', '2.0.39');
		if (versioncompare($installedVersion, $fixon) < 0) {
			dol_syslog('SmartAuth init: applying migrations for versions < 2.0.39', LOG_NOTICE);
			// Security hardening batch (audit 2026-08): the route cache
			// signature changed with the new auth gates, drop any stale
			// compiled routes so a re-activation rebuilds from source.
			if (class_exists('\SmartAuth\Api\RouteCache')) {
				\SmartAuth\Api\RouteCache::flushAll();
			}
		}

		$this->migrateLegacyTokenStatus();
		$this->registerOAuthBackendCallbackUris();

		// Check if a more recent version is available (best-effort, non-blocking on failure)
		$langs->load("smartauth@smartauth");
		$checkRes = $this->checkForUpdate();
		if ($checkRes > 0) {
			setEventMessages($langs->trans('SmartAuthNewVersionAvailable', $this->version, $this->lastVersion), null, 'warnings');
		}

		// Publish running version so SmartAuthApp::smartauthVersion() (and any
		// other consumer) can read it via getDolGlobalString() instead of
		// parsing this file. Same convention as PEPPOL_MODULE_VERSION etc.
		dolibarr_set_const($this->db, 'SMARTAUTH_MODULE_VERSION', $this->version, 'chaine', 0, 'Active module version', $conf->entity);

		// Generate the VAPID key pair for Web Push once, at install/enable time.
		// ensureKeys() is re-entrant (no-op if keys already exist) and never
		// aborts install if generation fails (it logs and leaves push
		// unconfigured). Keys are global (entity 0). Voluntary rotation goes
		// through the admin button (VapidKeyHelper::regenerateKeys).
		dol_include_once('/smartauth/api/VapidKeyHelper.php');
		\SmartAuth\Api\VapidKeyHelper::ensureKeys($this->db);

		// Flush Memcached last, so everything this method wrote (constants,
		// schema, VAPID keys) is already in place when the cached copies go.
		if (isModEnabled('memcached') && class_exists('Memcached')) {
			$m = new Memcached();
			list($host, $port) = self::memcachedEndpoint(getDolGlobalString('MEMCACHED_SERVER'));
			$result = $m->addServer($host, $port);
			if ($result) {
				/* Invalidate all items in 1 second */
				$m->flush(1);
			} else {
				dol_syslog('modSmartauth::init - could not reach memcached at ' . $host . ':' . $port, LOG_WARNING);
			}
		}

		return $this->_init($sql, $options);
	}

	/**
	 * Every table declared in sql/ must exist once _load_tables() ran.
	 * run_sql() tolerates a failing CREATE, so a statement the database
	 * driver could not convert left the module activated with tables
	 * missing, and the code using them failed far from the cause (a refresh
	 * read as a token replay when llx_smartauth_jti_used was absent).
	 *
	 * @return bool True if all declared tables exist, false (error set and logged) otherwise
	 */
	private function checkDeclaredTables()
	{
		$sqlDir = dol_buildpath('/smartauth/sql', 0);
		$files = glob($sqlDir . '/llx_*.sql');
		if (empty($files)) {
			$this->error = 'SmartAuth SQL files not found in ' . $sqlDir;
			dol_syslog('[SmartAuth] init: ' . $this->error, LOG_ERR);
			return false;
		}

		$missing = array();
		foreach ($files as $file) {
			if (substr($file, -8) === '.key.sql') {
				continue;
			}
			preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?llx_(\w+)/i', (string) preg_replace('/--[^\n]*/', '', (string) file_get_contents($file)), $matches);
			foreach ($matches[1] as $name) {
				if (!$this->db->query("SELECT COUNT(*) FROM " . MAIN_DB_PREFIX . $name . " WHERE 1 = 0")) {
					$missing[] = MAIN_DB_PREFIX . $name;
				}
			}
		}
		if (!empty($missing)) {
			$this->error = 'SmartAuth tables not created: ' . implode(', ', $missing);
			dol_syslog('[SmartAuth] init: ' . $this->error, LOG_ERR);
			return false;
		}

		return true;
	}

	/**
	 * Drop the generic index names replaced by table-specific ones.
	 *
	 * Several key files used the same index name (idx_fk_user, idx_status...)
	 * on different tables. Index names are global under SQLite, so only the
	 * first of each was created there; they are now named after their table.
	 * A MySQL install made before keeps the old index next to the new one:
	 * the old one is dropped once the new one exists, so the column is never
	 * left unindexed.
	 *
	 * @return	void
	 */
	private function dropLegacyIndexNames()
	{
		if (!in_array($this->db->type, array('mysql', 'mysqli'), true)) {
			return;
		}

		// Table without prefix, former name, current name
		$renamed = array(
			array('smartauth_email_validation', 'idx_fk_user', 'idx_smartauth_email_validation_fk_user'),
			array('smartauth_email_validation', 'idx_expires_at', 'idx_smartauth_email_validation_expires_at'),
			array('smartauth_oauth_clients', 'idx_entity', 'idx_smartauth_oauth_clients_entity'),
			array('smartauth_oauth_clients', 'idx_status', 'idx_smartauth_oauth_clients_status'),
			array('smartauth_oauth_codes', 'idx_fk_client', 'idx_smartauth_oauth_codes_fk_client'),
			array('smartauth_oauth_codes', 'idx_fk_user', 'idx_smartauth_oauth_codes_fk_user'),
			array('smartauth_oauth_codes', 'idx_expires', 'idx_smartauth_oauth_codes_expires'),
			array('smartauth_oauth_tokens', 'idx_fk_client', 'idx_smartauth_oauth_tokens_fk_client'),
			array('smartauth_oauth_tokens', 'idx_fk_user', 'idx_smartauth_oauth_tokens_fk_user'),
			array('smartauth_oauth_tokens', 'idx_expires', 'idx_smartauth_oauth_tokens_expires'),
			array('smartauth_oauth_consents', 'idx_fk_user', 'idx_smartauth_oauth_consents_fk_user'),
			array('smartauth_revoked_jti', 'idx_expires_at', 'idx_smartauth_revoked_jti_expires_at'),
			array('smartauth_revoked_jti', 'idx_entity', 'idx_smartauth_revoked_jti_entity'),
			array('smartauth_sync_clients', 'idx_status', 'idx_smartauth_sync_clients_status'),
			array('smartauth_sync_conflicts', 'idx_fk_client', 'idx_smartauth_sync_conflicts_fk_client'),
			array('smartauth_sync_conflicts', 'idx_status', 'idx_smartauth_sync_conflicts_status'),
			array('smartauth_sync_conflicts', 'idx_table_object', 'idx_smartauth_sync_conflicts_table_object'),
			array('smartauth_sync_events', 'idx_fk_client', 'idx_smartauth_sync_events_fk_client'),
			array('smartauth_sync_events', 'idx_table_object', 'idx_smartauth_sync_events_table_object'),
			array('smartauth_sync_tombstones', 'idx_table_object', 'idx_smartauth_sync_tombstones_table_object'),
			array('smartauth_token_family', 'idx_fk_user', 'idx_smartauth_token_family_fk_user'),
		);

		$indexesByTable = array();
		foreach ($renamed as $index) {
			list($table, $oldName, $newName) = $index;
			if (!isset($indexesByTable[$table])) {
				$indexesByTable[$table] = array();
				$resql = $this->db->query("SHOW INDEX FROM ".MAIN_DB_PREFIX.$table);
				if (!$resql) {
					dol_syslog(get_class($this).'::dropLegacyIndexNames cannot list indexes of '.MAIN_DB_PREFIX.$table.': '.$this->db->lasterror(), LOG_ERR);
					continue;
				}
				while ($obj = $this->db->fetch_object($resql)) {
					$indexesByTable[$table][$obj->Key_name] = true;
				}
				$this->db->free($resql);
			}
			if (isset($indexesByTable[$table][$oldName]) && isset($indexesByTable[$table][$newName])) {
				if (!$this->db->query("ALTER TABLE ".MAIN_DB_PREFIX.$table." DROP INDEX ".$oldName)) {
					dol_syslog(get_class($this).'::dropLegacyIndexNames cannot drop '.$oldName.' on '.MAIN_DB_PREFIX.$table.': '.$this->db->lasterror(), LOG_ERR);
				}
			}
		}
	}

	/**
	 * Tokens of the first releases were canceled with status -1, the
	 * canceled status is 9 since. Data fix run at each activation (update
	 * files hold ALTER TABLE only), a no-op once no such row is left.
	 *
	 * @return void
	 */
	private function migrateLegacyTokenStatus()
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."smartauth_auth SET status = 9 WHERE status = -1";
		if (!$this->db->query($sql)) {
			dol_syslog('modSmartauth::migrateLegacyTokenStatus - query failed: '.$this->db->lasterror(), LOG_ERR);
		}
	}

	/**
	 * Without strict mode, MySQL/MariaDB stored the former "mediumtext"
	 * declaration of smartmaker_annotations truncated to "mediumte", which
	 * is no Dolibarr type: values are still written, but the extrafields
	 * admin page and forms do not know the type. addExtraField() leaves an existing
	 * declaration untouched, so the type is set back to "text" here. Run at each
	 * activation, a no-op once the declaration is right.
	 *
	 * @return void
	 */
	private function repairAnnotationsDeclaration()
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."extrafields SET type = 'text'";
		$sql .= " WHERE name = 'smartmaker_annotations' AND elementtype = 'ecm_files' AND type <> 'text'";
		if (!$this->db->query($sql)) {
			dol_syslog('modSmartauth::repairAnnotationsDeclaration - query failed: '.$this->db->lasterror(), LOG_ERR);
		}
	}

	/**
	 * Host and port of MEMCACHED_SERVER ("host" or "host:port").
	 *
	 * @param string $server Configured value
	 * @return array{0:string,1:int}
	 */
	private static function memcachedEndpoint($server)
	{
		$parts = explode(':', (string) $server, 2);
		$port = isset($parts[1]) ? (int) $parts[1] : 0;

		return array($parts[0], $port > 0 ? $port : 11211);
	}

	/**
	 * Register the SSO callback of the back office on the internal Dolibarr
	 * client: next to every ".../index.php" redirect URI, add the same URI with
	 * ?afteroauthloginreturn=1, the one functions_smartauthoauth.php sends.
	 * Re-entrant: an URI already present is not added again.
	 *
	 * @return void
	 */
	private function registerOAuthBackendCallbackUris()
	{
		$sql = "SELECT rowid, redirect_uris FROM ".MAIN_DB_PREFIX."smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('SmartAuth init: cannot read the dolibarr-erp OAuth client: '.$this->db->lasterror(), LOG_ERR);
			return;
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$uris = json_decode((string) $obj->redirect_uris, true);
			if (!is_array($uris)) {
				dol_syslog('SmartAuth init: redirect_uris of OAuth client '.((int) $obj->rowid).' is not a JSON array, left untouched', LOG_WARNING);
				continue;
			}
			$updated = $uris;
			foreach ($uris as $uri) {
				if (is_string($uri) && preg_match('#/index\.php$#', $uri) && !in_array($uri.'?afteroauthloginreturn=1', $updated, true)) {
					$updated[] = $uri.'?afteroauthloginreturn=1';
				}
			}
			if ($updated === $uris) {
				continue;
			}
			$sqlu = "UPDATE ".MAIN_DB_PREFIX."smartauth_oauth_clients SET redirect_uris = '".$this->db->escape(json_encode($updated, JSON_UNESCAPED_SLASHES))."'";
			$sqlu .= " WHERE rowid = ".((int) $obj->rowid);
			if (!$this->db->query($sqlu)) {
				dol_syslog('SmartAuth init: cannot register the SSO callback on OAuth client '.((int) $obj->rowid).': '.$this->db->lasterror(), LOG_ERR);
			}
		}
	}

	/**
	 *  Function called when module is disabled.
	 *  Remove from database constants, boxes and permissions from Dolibarr database.
	 *  Data directories are not deleted
	 *
	 *  @param      string	$options    Options when enabling module ('', 'noboxes')
	 *  @return     int                 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
