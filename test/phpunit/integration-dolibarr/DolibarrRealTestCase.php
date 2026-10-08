<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

use PHPUnit\Framework\TestCase;
use DoliDB;
use User;
use Societe;

/**
 * Base class for integration tests with real Dolibarr environment
 *
 * Uses cap-rel/dolibarr-integration-sqlite for a complete Dolibarr installation
 *
 * @requires PHP >= 8.2
 */
abstract class DolibarrRealTestCase extends TestCase
{
    /** @var DoliDB */
    protected $db;

    /** @var User */
    protected $testUser;

    /** @var object */
    protected $conf;

    /** @var \SmartAuthDevices Default test device for FK constraints */
    protected $testDevice;

    /** @var string Path to SQLite vendor directory for cleanup */
    private static $sqliteVendorPath;

    /**
     * Reset SQLite vendor files after all tests complete
     * This prevents "uncommitted changes" errors in CI
     */
    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();

        // do not reset after each class, only after / before all tests
        // // Find vendor path relative to this file
        // $vendorPath = dirname(__DIR__, 3) . '/vendor/cap-rel/dolibarr-integration-sqlite';
        // if (is_dir($vendorPath . '/.git')) {
        //     // The sqlite package has its own git repo, reset it directly
        //     exec('cd ' . escapeshellarg($vendorPath) . ' && git reset --hard HEAD 2>/dev/null');
        // } elseif (is_file($vendorPath . '/documents/database_dolibarr.sdb_save')) {
        //     copy($vendorPath . '/documents/database_dolibarr.sdb_save', $vendorPath . '/documents/database_dolibarr.sdb');
        // }
    }

    /**
     * Identifier of the account running the suite, used to keep the temp
     * directories of two users on the same machine apart.
     */
    private static function currentUserSuffix(): string
    {
        if (function_exists('posix_geteuid')) {
            return (string) posix_geteuid();
        }
        $uid = getmyuid();
        return $uid === false ? 'default' : (string) $uid;
    }

    /**
     * Set up before each test
     */
    protected function setUp(): void
    {
        global $db, $conf, $user, $langs;

        // Put back the real Dolibarr globals before anything else. The unit
        // tests share this process and some of them leave $db holding a
        // MockDatabase or $conf holding null; inheriting that turns every
        // assertion here into a TypeError unrelated to what is being tested.
        if (isset($GLOBALS['smartauth_test_real_db'])) {
            $db = $GLOBALS['smartauth_test_real_db'];
        }
        if (isset($GLOBALS['smartauth_test_real_conf'])) {
            $conf = $GLOBALS['smartauth_test_real_conf'];
        }
        if (isset($GLOBALS['smartauth_test_real_langs'])) {
            $langs = $GLOBALS['smartauth_test_real_langs'];
        }

        $this->db = $db;
        $this->conf = $conf;

        // Ensure user is properly loaded
        if ($user === null || !is_object($user) || empty($user->id)) {
            // Try to reload user if not initialized
            require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
            $user = new User($db);
            $user->fetch(1);
        }

        // Mirror production: RouteController loads the user's rights via
        // getrights() before any controller runs (RouteController.php:713/830).
        $user->getrights('', 1);

        // The in-RAM test schema does not seed llx_rights for the business
        // modules, and they are not flagged enabled, so hasRight() returns 0
        // even for the admin. Permission-gated paths (eg sync push, gated by
        // SyncController::userHasSyncRight) would then wrongly fail. Enable the
        // modules and grant the admin the rights those paths check, mirroring a
        // real instance where these modules are active. Keep in sync with the
        // 'rights' keys of SyncController::$syncableObjects.
        $this->grantBusinessModuleRights($user);

        $this->testUser = $user;

        // Clean SmartAuth tables before each test
        $this->cleanSmartAuthTables();

        // Create a default test device for FK constraints (fk_device_id is NOT NULL in many tables)
        $this->testDevice = $this->createTestDevice();
    }

    /**
     * Enable the business modules and grant the given (admin) user the
     * Dolibarr rights that the sync controller gates writes on. Test-only:
     * the in-RAM schema seeds neither the module-enabled flags nor llx_rights.
     *
     * Rights paths follow Dolibarr conventions: product permissions live under
     * the 'produit' rights class, contacts under the societe->contact subperm.
     *
     * @param User $user User to grant (modified in place)
     * @return void
     */
    protected function grantBusinessModuleRights(User $user): void
    {
        global $conf;

        if (!isset($conf->modules) || !is_array($conf->modules)) {
            $conf->modules = [];
        }
        // isModEnabled('produit') maps to module 'product'; 'category' maps to
        // 'categorie'. Enable under the keys hasRight()/isModEnabled() read.
        // Vague 2 adds the document/project/agenda modules the facade gates on.
        foreach ([
            'societe', 'product', 'categorie', 'commande', 'facture', 'propal', 'projet', 'agenda',
            'stock', 'adherent', 'expensereport', 'contrat', 'ticket', 'ficheinter',
            'fournisseur', 'supplier_proposal', 'expedition', 'reception',
            // Enabled on purpose: every real tenant runs with the bank module
            // on, and ObjectPaymentController only writes the llx_bank ledger
            // line when isModEnabled('banque') is true. Leaving it off here
            // made the payment tests green against a configuration nobody runs.
            'banque',
        ] as $mod) {
            $conf->modules[$mod] = 1;
        }

        // Document classes (Commande/Facture/Propal/...) read
        // $conf->{module}->multidir_output[entity] when deleting a record (to
        // remove its generated PDF directory). The in-RAM conf does not set it,
        // so delete() would fatal on an undefined property. Point every document
        // module at a temp output dir for both entity 1 and the active entity.
        $entity = (int) ($conf->entity ?? 1);
        // Scoped to the current user: sys_get_temp_dir() is shared on a
        // multi-user machine, so a fixed name means the first account to run
        // the suite owns the directory (mode 771) and every other account then
        // fails deep inside Dolibarr's document layer with an opaque
        // "Cannot create dir /tmp/smartauth_test_docs/facture/FA...".
        $docRoot = sys_get_temp_dir() . '/smartauth_test_docs_' . self::currentUserSuffix();
        if (!is_dir($docRoot) && !@mkdir($docRoot, 0700, true) && !is_dir($docRoot)) {
            throw new \RuntimeException('Cannot create the test document directory ' . $docRoot);
        }
        // Note: the project module stores its conf under $conf->project (English
        // key), while its enable flag / rights use 'projet'. Task::delete reads
        // $conf->project->dir_output, so both keys must be seeded.
        foreach ([
            'commande', 'facture', 'propal', 'projet', 'project', 'agenda', 'actioncomm', 'user',
            'stock', 'adherent', 'expensereport', 'contrat', 'ticket', 'ficheinter', 'fichinter',
            'fournisseur', 'supplier_proposal', 'commande_fournisseur', 'facturefourn',
            'banque',
        ] as $mod) {
            if (!isset($conf->$mod) || !is_object($conf->$mod)) {
                $conf->$mod = new \stdClass();
            }
            $dir = $docRoot . '/' . $mod;
            $conf->$mod->dir_output = $dir;
            $conf->$mod->multidir_output = [1 => $dir, $entity => $dir];
        }

        // Numbering models: document validate() (valid/validate) assigns a final
        // ref via getNextNumRef, which reads $conf->global->{MODULE}_ADDON. The
        // in-RAM conf sets none, so validate() would notice-fatal. Point each
        // module at a counter/mask model shipped with the vendored Dolibarr.
        if (!isset($conf->global) || !is_object($conf->global)) {
            $conf->global = new \stdClass();
        }
        $conf->global->PROPALE_ADDON = 'mod_propale_marbre';
        $conf->global->COMMANDE_ADDON = 'mod_commande_marbre';
        $conf->global->FACTURE_ADDON = 'mod_facture_terre';
        $conf->global->FACTURE_TERRE_MASK = 'FA{yy}{mm}-{0000}';
        // Vague 3 numbering models (counter/mask based).
        $conf->global->FICHINTER_ADDON = 'mod_pacific';
        $conf->global->CONTRACT_ADDON = 'mod_contract_serpis';
        $conf->global->CONTRACT_SERPIS_MASK = 'CT{yy}{mm}-{0000}';
        $conf->global->TICKET_ADDON = 'mod_ticket_simple';
        $conf->global->EXPENSEREPORT_ADDON = 'mod_expensereport_sand';
        $conf->global->COMMANDE_SUPPLIER_ADDON_NUMBER = 'mod_commande_fournisseur_muguet';
        $conf->global->INVOICE_SUPPLIER_ADDON_NUMBER = 'mod_facture_fournisseur_cactus';
        $conf->global->SUPPLIER_PROPOSAL_ADDON = 'mod_supplier_proposal_marbre';
        // SupplierProposal::cloture() reads these ODT template globals when it
        // regenerates the PDF; leave them empty so no notice-fatal under
        // stopOnDefect.
        $conf->global->SUPPLIER_PROPOSAL_ADDON_PDF_ODT_CLOSED = '';
        $conf->global->SUPPLIER_PROPOSAL_ADDON_PDF_ODT_TOBILL = '';

        if (!isset($user->rights) || !is_object($user->rights)) {
            $user->rights = new \stdClass();
        }

        $grants = [
            'societe'   => ['lire', 'creer', 'supprimer'],
            'produit'   => ['lire', 'creer', 'supprimer'],
            'categorie' => ['lire', 'creer', 'supprimer'],
            'commande'  => ['lire', 'creer', 'supprimer'],
            'facture'   => ['lire', 'creer', 'supprimer'],
            'propal'    => ['lire', 'creer', 'supprimer'],
            'projet'    => ['lire', 'creer', 'supprimer'],
            'user'      => ['lire', 'creer', 'supprimer'],
            'stock'     => ['lire', 'creer', 'supprimer'],
            'adherent'  => ['lire', 'creer', 'supprimer'],
            'expensereport' => ['lire', 'creer', 'supprimer'],
            'contrat'   => ['lire', 'creer', 'supprimer'],
            'ficheinter' => ['lire', 'creer', 'supprimer'],
            'ticket'    => ['read', 'write', 'delete'],
            'supplier_proposal' => ['lire', 'creer', 'supprimer'],
            'expedition' => ['lire', 'creer', 'supprimer'],
            'reception' => ['lire', 'creer', 'supprimer'],
            // modBanque declares no 'supprimer': deleting a transaction is
            // gated on 'modifier' (compta/bank/bankentries_list.php l.239).
            'banque'    => ['lire', 'modifier', 'configurer', 'consolidate', 'transfer'],
        ];
        foreach ($grants as $path => $perms) {
            if (!isset($user->rights->$path) || !is_object($user->rights->$path)) {
                $user->rights->$path = new \stdClass();
            }
            foreach ($perms as $perm) {
                $user->rights->$path->$perm = 1;
            }
        }

        // Nested sub-permissions the facade checks: societe->contact,
        // agenda->myactions->{read,create,delete}, user->user->{lire,creer,supprimer}.
        $nested = [
            ['societe', 'contact', ['lire', 'creer', 'supprimer']],
            ['agenda', 'myactions', ['read', 'create', 'delete']],
            ['user', 'user', ['lire', 'creer', 'supprimer']],
            ['fournisseur', 'commande', ['lire', 'creer', 'supprimer', 'approuver', 'commander']],
            ['fournisseur', 'facture', ['lire', 'creer', 'supprimer']],
            ['stock', 'mouvement', ['lire', 'creer']],
            ['adherent', 'cotisation', ['lire', 'creer']],
        ];
        foreach ($nested as $entry) {
            list($path, $sub, $perms) = $entry;
            if (!isset($user->rights->$path) || !is_object($user->rights->$path)) {
                $user->rights->$path = new \stdClass();
            }
            if (!isset($user->rights->$path->$sub) || !is_object($user->rights->$path->$sub)) {
                $user->rights->$path->$sub = new \stdClass();
            }
            foreach ($perms as $perm) {
                $user->rights->$path->$sub->$perm = 1;
            }
        }
    }

    /**
     * Create a test device for FK constraints
     */
    protected function createTestDevice(array $data = []): \SmartAuthDevices
    {
        require_once dirname(__DIR__, 3) . '/class/smartauthdevices.class.php';

        $device = new \SmartAuthDevices($this->db);
        $device->label = $data['label'] ?? 'Default Test Device';
        $device->uuid = $data['uuid'] ?? 'test-device-' . uniqid();
        $device->status = $data['status'] ?? \SmartAuthDevices::STATUS_VALIDATED;
        $device->entity = $data['entity'] ?? 1;

        $result = $device->create($this->testUser);
        if ($result < 0) {
            throw new \Exception("Failed to create test device: " . $device->error);
        }

        return $device;
    }

    /**
     * Wipe SmartAuth data tables between tests.
     *
     * Discovers tables at runtime by listing everything that matches
     * MAIN_DB_PREFIX . 'smartauth_%' in the live schema, which is
     * authoritative since modSmartauth::init() loaded it. We never
     * hard-code a list here: any new SQL file picked up by init() is
     * automatically wiped without touching this method.
     *
     * Skips:
     *   - *_extrafields tables: these hold extrafield DEFINITIONS, not
     *     runtime data, and are populated by init() itself.
     */
    protected function cleanSmartAuthTables(): void
    {
        $prefix = MAIN_DB_PREFIX;
        $like   = $prefix . 'smartauth_%';
        $isSqlite = (isset($this->db->type) && in_array($this->db->type, ['sqlite', 'sqlite3'], true));

        if ($isSqlite) {
            $resql = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE '" . $this->db->escape($like) . "'");
        } else {
            $resql = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape($like) . "'");
        }
        if (!$resql) {
            return;
        }

        while ($obj = $this->db->fetch_object($resql)) {
            // sqlite_master returns the column as "name"; SHOW TABLES
            // returns a single column whose name varies per server. Read
            // the first column whatever it is called.
            $row   = (array) $obj;
            $table = (string) reset($row);
            if ($table === '' || strpos($table, $prefix) !== 0) {
                continue;
            }
            if (substr($table, -strlen('_extrafields')) === '_extrafields') {
                continue;
            }
            $this->db->query("DELETE FROM " . $table);
        }
    }

    /**
     * Create a test user in the database
     */
    protected function createTestUser(array $data = []): User
    {
        $user = new User($this->db);

        $user->login = $data['login'] ?? 'testuser_' . uniqid();
        $user->lastname = $data['lastname'] ?? 'Test';
        $user->firstname = $data['firstname'] ?? 'User';
        $user->email = $data['email'] ?? 'test_' . uniqid() . '@example.com';
        $user->admin = $data['admin'] ?? 0;
        $user->employee = $data['employee'] ?? 1;
        $user->statut = $data['statut'] ?? 1;
        $user->entity = $data['entity'] ?? 1;

        $result = $user->create($this->testUser);

        if ($result < 0) {
            throw new \Exception("Failed to create test user: " . $user->error);
        }

        // Set password
        if (!empty($data['pass'])) {
            $user->setPassword($this->testUser, $data['pass']);
        }

        // Apply statut if different from default (1)
        // Dolibarr's create() doesn't include statut in INSERT, so we must update it separately
        $requestedStatut = $data['statut'] ?? 1;
        if ($requestedStatut != 1) {
            $sql = "UPDATE " . MAIN_DB_PREFIX . "user SET statut = " . (int) $requestedStatut;
            $sql .= " WHERE rowid = " . (int) $user->id;
            $this->db->query($sql);
            $user->statut = $requestedStatut;
        }

        return $user;
    }

    /**
     * Create a test third party in the database
     */
    protected function createTestSociete(array $data = []): Societe
    {
        $soc = new Societe($this->db);

        $soc->name = $data['name'] ?? 'Test Company ' . uniqid();
        $soc->email = $data['email'] ?? 'contact_' . uniqid() . '@testcompany.com';
        $soc->client = $data['client'] ?? 1;
        $soc->status = $data['status'] ?? 1;
        $soc->entity = $data['entity'] ?? 1;

        $result = $soc->create($this->testUser);

        if ($result <= 0) {
            throw new \Exception("Failed to create test societe: " . $soc->error);
        }

        return $soc;
    }

    /**
     * Create a test bank account in the database.
     *
     * Account::create() has three mandatory inputs that are NOT plain columns
     * of llx_bank_account: country_id, ref, and date_solde -- the last one
     * dates the opening llx_bank line the constructor writes for the initial
     * balance. Omitting any of them returns -1.
     *
     * @param  array<string,mixed> $data
     * @return \Account
     */
    protected function createTestBankAccount(array $data = []): \Account
    {
        require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';

        global $conf;

        $acc = new \Account($this->db);
        $acc->ref           = $data['ref'] ?? substr('BK' . uniqid(), 0, 12);
        $acc->label         = $data['label'] ?? 'Test bank account';
        $acc->bank          = $data['bank'] ?? 'Test Bank';
        $acc->iban          = $data['iban'] ?? 'FR7630006000011234567890189';
        $acc->bic           = $data['bic'] ?? 'AGRIFRPPXXX';
        $acc->number        = $data['number'] ?? '00012345678';
        $acc->code_banque   = $data['code_banque'] ?? '30006';
        $acc->code_guichet  = $data['code_guichet'] ?? '00001';
        $acc->cle_rib       = $data['cle_rib'] ?? '89';
        // 1 = current account, 2 = cash, 0 = savings. Account::fetch() reads
        // both properties back off the single `courant` column.
        $acc->courant       = $data['courant'] ?? \Account::TYPE_CURRENT;
        $acc->type          = $acc->courant;
        $acc->country_id    = $data['country_id'] ?? 1;
        $acc->currency_code = $data['currency_code'] ?? ($conf->currency ?? 'EUR');
        $acc->date_solde    = $data['date_solde'] ?? dol_now();
        $acc->balance       = $data['balance'] ?? 0;
        $acc->rappro        = $data['rappro'] ?? 1;
        $acc->entity        = $data['entity'] ?? (int) ($conf->entity ?? 1);

        $result = $acc->create($this->testUser);
        if ($result <= 0) {
            throw new \Exception('Failed to create test bank account: ' . $acc->error);
        }

        return $acc;
    }

    /**
     * Assert that a database table contains a row matching conditions
     */
    protected function assertDatabaseHas(string $table, array $conditions): void
    {
        $where = [];
        foreach ($conditions as $column => $value) {
            if ($value === null) {
                $where[] = "$column IS NULL";
            } else {
                $where[] = "$column = '" . $this->db->escape($value) . "'";
            }
        }

        $sql = "SELECT COUNT(*) as cnt FROM " . MAIN_DB_PREFIX . $table;
        $sql .= " WHERE " . implode(' AND ', $where);

        $result = $this->db->query($sql);

        $this->assertNotFalse($result, "SQL query failed: " . $this->db->lasterror() . " - Query: " . $sql);

        $obj = $this->db->fetch_object($result);

        $this->assertNotNull($obj, "Failed to fetch result from query: " . $sql);

        $this->assertGreaterThan(
            0,
            (int) $obj->cnt,
            "Failed asserting that table '$table' contains a row matching: " . json_encode($conditions)
        );
    }

    /**
     * Assert that a database table does NOT contain a row matching conditions
     */
    protected function assertDatabaseMissing(string $table, array $conditions): void
    {
        $where = [];
        foreach ($conditions as $column => $value) {
            if ($value === null) {
                $where[] = "$column IS NULL";
            } else {
                $where[] = "$column = '" . $this->db->escape($value) . "'";
            }
        }

        $sql = "SELECT COUNT(*) as cnt FROM " . MAIN_DB_PREFIX . $table;
        $sql .= " WHERE " . implode(' AND ', $where);

        $result = $this->db->query($sql);
        $obj = $this->db->fetch_object($result);

        $this->assertEquals(
            0,
            (int) $obj->cnt,
            "Failed asserting that table '$table' does NOT contain a row matching: " . json_encode($conditions)
        );
    }

    /**
     * Get count of rows in a table
     */
    protected function getTableCount(string $table, array $conditions = []): int
    {
        $sql = "SELECT COUNT(*) as cnt FROM " . MAIN_DB_PREFIX . $table;

        if (!empty($conditions)) {
            $where = [];
            foreach ($conditions as $column => $value) {
                if ($value === null) {
                    $where[] = "$column IS NULL";
                } else {
                    $where[] = "$column = '" . $this->db->escape($value) . "'";
                }
            }
            $sql .= " WHERE " . implode(' AND ', $where);
        }

        $result = $this->db->query($sql);
        $obj = $this->db->fetch_object($result);

        return (int) $obj->cnt;
    }

    /**
     * Enable a Dolibarr core module the SQLite baseline leaves off, through
     * activateModule() like the admin page does: its init() creates the
     * tables from install/mysql and sets its constants, dictionaries and
     * rights. No-op once $table exists.
     *
     * @param string $moduleClass Core descriptor class, e.g. 'modTicket'
     * @param string $table       Table the test needs, without prefix
     */
    protected function activateCoreModule(string $moduleClass, string $table): void
    {
        if ($this->tableExists($table)) {
            return;
        }

        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        $ret = activateModule($moduleClass);
        if (!empty($ret['errors'])) {
            throw new \RuntimeException($moduleClass . ' activation failed: ' . implode(', ', $ret['errors']));
        }
        if (!$this->tableExists($table)) {
            throw new \RuntimeException($moduleClass . ' activated but ' . MAIN_DB_PREFIX . $table . ' was not created');
        }
    }

    private function tableExists(string $table): bool
    {
        $resql = $this->db->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='" . $this->db->escape(MAIN_DB_PREFIX . $table) . "'"
        );

        return $resql && $this->db->num_rows($resql) > 0;
    }
}
