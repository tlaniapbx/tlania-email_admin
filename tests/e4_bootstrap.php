<?php
/*
 * Shared fixture for the e4_* tests (web side of email_admin: paloEmail,
 * email_accounts, email_domains, vacations, antispam, email_stats, webmail
 * plugin). Plain PHP CLI, no Issabel installation, network, root or docker:
 *  - framework classes (paloDB, paloForm, paloSantoGrid, paloACL, Smarty,
 *    cyradm) are small recording fakes defined here;
 *  - every process paloEmail would start goes through paloEmail::$runner,
 *    which records argv and stdin;
 *  - the shared validators come from the repository copy of
 *    setup/usr/share/issabel/libs/email/emailValidate.php when present, or
 *    from a stub with the same function names written to the scratch dir;
 *  - index.php functions are extracted with token_get_all() and eval'd.
 *
 * E4_REPO=<checkout> tests another tree (used to observe RED on the base).
 * Scratch files live in a mktemp-like directory under the system temp dir
 * and are removed at exit.
 */

error_reporting(E_ALL);
$php_messages = array();
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    if (!(error_reporting() & $errno)) return true;
    $GLOBALS['php_messages'][] = "$errstr at ".basename($errfile).":$errline";
    return true;
});

$repo = getenv('E4_REPO') ? rtrim(getenv('E4_REPO'), '/') : dirname(__DIR__);
$failures = 0;

function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL').": $name".((!$ok && $detail !== '') ? "\n  $detail" : '')."\n";
    if (!$ok) $failures++;
}

/* Run one group of checks; an uncaught error fails the group, not the run. */
function section($name, callable $fn)
{
    $GLOBALS['php_messages'] = array();
    try {
        $fn();
    } catch (Throwable $e) {
        check("$name: checks ran without errors", FALSE,
            get_class($e).': '.$e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine());
    }
    check("$name: no PHP warnings, notices or deprecations", count($GLOBALS['php_messages']) == 0,
        implode("\n  ", $GLOBALS['php_messages']));
}

function finish()
{
    global $failures;
    echo ($failures == 0) ? "ALL PASS\n" : "$failures FAILURE(S)\n";
    exit($failures == 0 ? 0 : 1);
}

/* Source of a top-level function from $file (keyword to closing brace), or NULL. */
function extract_function($file, $name)
{
    if (!is_file($file)) return NULL;
    $tokens = token_get_all(file_get_contents($file));
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] != T_FUNCTION) continue;
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] == T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || $tokens[$j][0] != T_STRING || $tokens[$j][1] !== $name) continue;
        $src = ''; $depth = 0; $opened = FALSE;
        for ($k = $i; $k < $n; $k++) {
            $t = $tokens[$k];
            $src .= is_array($t) ? $t[1] : $t;
            if ($t === '{' || (is_array($t) && in_array($t[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES)))) {
                $depth++; $opened = TRUE;
            } elseif ($t === '}') {
                $depth--;
                if ($opened && $depth == 0) return $src;
            }
        }
    }
    return NULL;
}

/* Names of all top-level functions in $file. */
function file_functions($file)
{
    $names = array();
    $tokens = token_get_all(file_get_contents($file));
    $depth = 0;
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if ($t === '{' || (is_array($t) && in_array($t[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES)))) $depth++;
        elseif ($t === '}') $depth--;
        elseif ($depth == 0 && is_array($t) && $t[0] == T_FUNCTION) {
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] == T_WHITESPACE) $j++;
            if (is_array($tokens[$j]) && $tokens[$j][0] == T_STRING) $names[] = $tokens[$j][1];
        }
    }
    return $names;
}

/*
 * Load every function of a module index.php under a prefix-free name. The
 * modules all define getAction(), createFieldForm()... so each module is
 * loaded in its own process (one module per test section is not enough);
 * callers load only one index.php per process, or rename with $suffix.
 */
function load_module($file)
{
    foreach (file_functions($file) as $name) {
        if (function_exists($name)) continue;
        $src = extract_function($file, $name);
        if (!is_null($src)) eval($src);
    }
}

/* ------------------------------------------------------------- scratch */

$scratch = sys_get_temp_dir().'/e4_test_'.getmypid().'_'.bin2hex(random_bytes(4));
mkdir($scratch, 0700);
register_shutdown_function(function () use ($scratch) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($scratch);
});

/* Root-owned libraries: repository copy when W2's files exist, else stubs. */
$libdir = "$repo/setup/usr/share/issabel/libs/email";
if (!is_file("$libdir/emailValidate.php")) {
    $libdir = "$scratch/libs-email";
    mkdir($libdir);
    file_put_contents("$libdir/emailValidate.php", <<<'PHP'
<?php
// Stub with the D8 names, used only when the real library is absent
function email_valid_domain($s) { return is_string($s) && strlen($s) <= 253 && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD', $s) === 1; }
function email_valid_user($s) { return is_string($s) && preg_match('/^[a-z0-9]+([._-]?[a-z0-9]+[_-]?)*$/iD', $s) === 1 && strlen($s) <= 64; }
function email_valid_quota($s) { return is_string($s) && preg_match('/^[1-9][0-9]{0,9}$/D', $s) === 1; }
function email_valid_network($s) { return FALSE; }
function email_valid_relayhost($s) { return FALSE; }
function email_valid_listname($s) { return FALSE; }
function email_valid_header_text($s) { return is_string($s) && $s !== '' && strlen($s) <= 200 && preg_match('/[\x00-\x1F\x7F]/', $s) === 0; }
PHP
    );
}
$GLOBALS['EMAIL_ADMIN_PATHS'] = array('libdir' => $libdir);

/* Include path: stub framework files first, then the repository. */
$stubs = "$scratch/stubs";
foreach (array('libs', 'configs', 'modules/email_accounts/libs', 'modules/userlist/libs') as $d)
    mkdir("$stubs/$d", 0700, TRUE);
foreach (array('libs/paloSantoDB.class.php', 'libs/misc.lib.php', 'libs/paloSantoGrid.class.php',
    'libs/paloSantoForm.class.php', 'libs/paloSantoConfig.class.php', 'libs/paloSantoACL.class.php',
    'libs/paloSantoGraphImage.lib.php', 'configs/email.conf.php', 'libs/cyradm.php') as $f)
    file_put_contents("$stubs/$f", "<?php\n");
// The web copy of paloEmail lives in email_accounts/libs (W1 spec); on the
// base tree it is setup/paloSantoEmail.class.php installed to libs/.
file_put_contents("$stubs/modules/email_accounts/libs/paloSantoEmail.class.php",
    "<?php\nrequire_once ".var_export("$repo/setup/paloSantoEmail.class.php", TRUE).";\n");
file_put_contents("$stubs/libs/paloSantoEmail.class.php",
    "<?php\nrequire_once ".var_export("$repo/setup/paloSantoEmail.class.php", TRUE).";\n");
set_include_path("$stubs".PATH_SEPARATOR.$repo);
chdir($scratch);

/* ------------------------------------------------- framework stand-ins */

function _tr($s) { return $s; }
function load_language_module($m) {}
function load_language($p = '') {}
function isPostfixToIssabel2() { return TRUE; }
// The framework returns NULL when cyrususerpwd is not configured
function obtenerClaveCyrusAdmin($p = '') { return array_key_exists('e4_cyrus_pw', $GLOBALS) ? $GLOBALS['e4_cyrus_pw'] : 'adminpass'; }
function getParameter($p)
{
    if (isset($_POST[$p])) return $_POST[$p];
    if (isset($_GET[$p])) return $_GET[$p];
    return NULL;
}
function displayGraph() {}

$db_log = array();          // array(method, sql, params)
$db_handler = NULL;         // callable(method, sql, params) => result
class paloDB
{
    public $errMsg = '';
    public $connStatus = FALSE;
    function __construct($dsn = '') {}
    private function _q($m, $sql, $params)
    {
        $GLOBALS['db_log'][] = array($m, $sql, $params);
        if (is_callable($GLOBALS['db_handler'])) {
            $r = call_user_func($GLOBALS['db_handler'], $m, $sql, $params);
            if (!is_null($r)) return $r;
        }
        return ($m == 'genQuery') ? TRUE : array();
    }
    function fetchTable($sql, $assoc = FALSE, $params = array()) { return $this->_q('fetchTable', $sql, $params); }
    function getFirstRowQuery($sql, $assoc = FALSE, $params = array()) { return $this->_q('getFirstRowQuery', $sql, $params); }
    function genQuery($sql, $params = array()) { return $this->_q('genQuery', $sql, $params); }
    function beginTransaction() { return TRUE; }
    function commit() { return TRUE; }
    function rollBack() { return TRUE; }
    function getLastInsertId() { return 1; }
}

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL)
    {
        if (is_array($k)) $this->vars = array_merge($this->vars, $k);
        else $this->vars[$k] = $v;
    }
    function fetch($tpl) { return 'TPL:'.basename($tpl); }
    function display($tpl) { return 'TPL:'.basename($tpl); }
}

$form_log = array();
class paloForm
{
    public $modo = 'input';
    public $arrErroresValidacion = array();
    function __construct($smarty, $fields) {}
    function validateForm($d) { return TRUE; }
    function setViewMode() { $this->modo = 'view'; }
    function setEditMode() { $this->modo = 'edit'; }
    function fetchForm($tpl, $title, $values)
    {
        $GLOBALS['form_log'][] = array(basename($tpl), $values);
        return 'FORM:'.basename($tpl);
    }
}

$grid_data = NULL;
class paloSantoGrid
{
    private $_data = array();
    function __construct($smarty) {}
    function __call($m, $a) { return NULL; }
    function calculateOffset() { return 0; }
    function setData($d) { $this->_data = $d; }
    function fetchGrid($a = array(), $d = NULL)
    {
        $GLOBALS['grid_data'] = is_null($d) ? $this->_data : $d;
        return 'GRID';
    }
}

class paloACL
{
    // By reference, as the framework class: catches "new paloACL(new paloDB())"
    function __construct(&$db = NULL) {}
    function getIdUser($u) { return 1; }
    function getUserProfile($id, $r) { return isset($GLOBALS['acl_profile']) ? $GLOBALS['acl_profile'] : FALSE; }
    function hasModulePrivilege($u, $m, $p) { return !empty($GLOBALS['acl_setany']); }
    function getIdResource($r) { return 5; }
    function saveUserProfile($id, $r, $props) { $GLOBALS['acl_saved'] = $props; return TRUE; }
}

/* IMAP is never reached: login always fails. */
class cyradm
{
    function imap_login() { return FALSE; }
    function imap_logout() {}
    function getMessage() { return ''; }
    function command($c) { $GLOBALS['imap_commands'][] = $c; return FALSE; }
}

$arrConf = array(
    'basePath' => $stubs, 'theme' => 'default', 'issabel_dbdir' => $scratch,
    'issabel_dsn' => array('acl' => 'sqlite3:///acl.db'),
);
$_SERVER['SCRIPT_FILENAME'] = "$repo/index.php";
$_SESSION = array('issabel_user' => 'admin');

/* ------------------------------------------------------- process runner */

$run_log = array();         // array(argv, stdin)
$run_handler = NULL;        // callable(argv, stdin) => array(exit, lines)

require_once "$repo/setup/paloSantoEmail.class.php";
if (property_exists('paloEmail', 'runner')) {
    paloEmail::$runner = function (array $argv, $stdin) {
        $GLOBALS['run_log'][] = array($argv, $stdin);
        if (is_callable($GLOBALS['run_handler'])) return call_user_func($GLOBALS['run_handler'], $argv, $stdin);
        return array(0, array());
    };
}
check('paloEmail exposes an injectable process runner', property_exists('paloEmail', 'runner'));

function reset_state()
{
    $GLOBALS['run_log'] = array();
    $GLOBALS['run_handler'] = NULL;
    $GLOBALS['db_log'] = array();
    $GLOBALS['db_handler'] = NULL;
    $GLOBALS['form_log'] = array();
    $GLOBALS['grid_data'] = NULL;
    $_POST = array();
    $_GET = array();
    $_FILES = array();
}

/* Calls to issabel-helper recorded since the last reset. */
function helper_calls()
{
    $r = array();
    foreach ($GLOBALS['run_log'] as $c)
        if ($c[0][0] === '/usr/bin/issabel-helper') $r[] = $c;
    return $r;
}

function csrf_token()
{
    return method_exists('paloEmail', 'csrfToken') ? paloEmail::csrfToken() : 'none';
}
