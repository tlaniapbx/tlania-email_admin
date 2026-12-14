<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * Fixture compartido de las pruebas de los módulos web (lado web de email_admin: paloEmail,
 * email_accounts, email_domains, vacations, antispam, email_stats, plugin
 * webmail). PHP CLI simple, sin instalación de Tlania, red, root ni docker:
 *  - las clases del framework (paloDB, paloForm, paloSantoGrid, paloACL, Smarty,
 *    cyradm) son pequeños falsos que registran, definidos aquí;
 *  - todo proceso que paloEmail iniciaría pasa por paloEmail::$runner,
 *    que registra argv y stdin;
 *  - los validadores compartidos vienen de la copia del repositorio de
 *    setup/usr/share/tlania/libs/email/emailValidate.php cuando existe, o
 *    de un stub con los mismos nombres de función escrito en el directorio temporal;
 *  - las funciones de index.php se extraen con token_get_all() y se evalúan con eval.
 *
 * E4_REPO=<checkout> prueba otro árbol (usado para observar RED sobre la base).
 * Los archivos temporales viven en un directorio tipo mktemp bajo el directorio temporal del sistema
 * y se eliminan al salir.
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

/* Ejecuta un grupo de comprobaciones; un error no capturado hace fallar el grupo, no la ejecución. */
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

/* Código fuente de una función de nivel superior de $file (desde la palabra clave hasta la llave de cierre), o NULL. */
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

/* Nombres de todas las funciones de nivel superior de $file. */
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
 * Carga cada función de un index.php de módulo bajo un nombre sin prefijo. Los
 * módulos definen todos getAction(), createFieldForm()... así que cada módulo se
 * carga en su propio proceso (un módulo por sección de prueba no basta);
 * los llamadores cargan solo un index.php por proceso, o renombran con $suffix.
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

$scratch = sys_get_temp_dir().'/web_test_'.getmypid().'_'.bin2hex(random_bytes(4));
mkdir($scratch, 0700);
register_shutdown_function(function () use ($scratch) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($scratch);
});

/* Bibliotecas propiedad de root: copia del repositorio cuando existen los archivos, si no stubs. */
$libdir = "$repo/setup/usr/share/tlania/libs/email";
if (!is_file("$libdir/emailValidate.php")) {
    $libdir = "$scratch/libs-email";
    mkdir($libdir);
    file_put_contents("$libdir/emailValidate.php", <<<'PHP'
<?php
// Stub con los nombres de los validadores compartidos, usado solo cuando falta la biblioteca real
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

/* Ruta de include: primero los archivos stub del framework, luego el repositorio. */
$stubs = "$scratch/stubs";
foreach (array('libs', 'configs', 'modules/email_accounts/libs', 'modules/userlist/libs') as $d)
    mkdir("$stubs/$d", 0700, TRUE);
foreach (array('libs/paloSantoDB.class.php', 'libs/misc.lib.php', 'libs/paloSantoGrid.class.php',
    'libs/paloSantoForm.class.php', 'libs/paloSantoConfig.class.php', 'libs/paloSantoACL.class.php',
    'libs/paloSantoGraphImage.lib.php', 'configs/email.conf.php', 'libs/cyradm.php') as $f)
    file_put_contents("$stubs/$f", "<?php\n");
// La copia web de paloEmail vive en email_accounts/libs; en el
// árbol base es setup/paloSantoEmail.class.php instalado en libs/.
file_put_contents("$stubs/modules/email_accounts/libs/paloSantoEmail.class.php",
    "<?php\nrequire_once ".var_export("$repo/setup/paloSantoEmail.class.php", TRUE).";\n");
file_put_contents("$stubs/libs/paloSantoEmail.class.php",
    "<?php\nrequire_once ".var_export("$repo/setup/paloSantoEmail.class.php", TRUE).";\n");
/* Capa de plataforma: el stub web libs/TlaniaPlatform.class.php de tlania-framework carga la clase
 * propiedad de root; aquí carga la copia hermana de tlania-config_helpers (solo lectura)
 * con el archivo de datos de Debian. Las pruebas inyectan $GLOBALS['TLANIA_PLATFORM'] en cada caso. */
$cfgh = getenv('TLANIA_CONFIG_HELPERS') ? rtrim(getenv('TLANIA_CONFIG_HELPERS'), '/') : dirname(dirname(__DIR__)).'/tlania-config_helpers';
$PLATFORM_CLASS = "$cfgh/platform/TlaniaPlatform.class.php";
$PLATFORM_DEBIAN = "$cfgh/platform/platform.d/debian13.conf";
$PLATFORM_EL10 = "$cfgh/tests/fixtures/platform.d/test-el10.conf";
foreach (array($PLATFORM_CLASS, $PLATFORM_DEBIAN, $PLATFORM_EL10) as $f) {
    if (!is_file($f)) {
        echo "FAIL: the platform layer is not at $cfgh (clone tlania-config_helpers next to this repository or set TLANIA_CONFIG_HELPERS): $f missing\n";
        exit(1);
    }
}
file_put_contents("$stubs/libs/TlaniaPlatform.class.php", "<?php\nrequire_once ".var_export($PLATFORM_CLASS, TRUE).";\n");
$GLOBALS['TLANIA_PLATFORM_FILE'] = $PLATFORM_DEBIAN;
set_include_path("$stubs".PATH_SEPARATOR.$repo);
chdir($scratch);

/* sustitutos del framework */

function _tr($s) { return $s; }
function load_language_module($m) {}
function load_language($p = '') {}
function isPostfixToTlania2() { return TRUE; }
// El framework devuelve NULL cuando cyrususerpwd no está configurado
function obtenerClaveCyrusAdmin($p = '') { return array_key_exists('e4_cyrus_pw', $GLOBALS) ? $GLOBALS['e4_cyrus_pw'] : 'adminpass'; }
function getParameter($p)
{
    if (isset($_POST[$p])) return $_POST[$p];
    if (isset($_GET[$p])) return $_GET[$p];
    return NULL;
}
function displayGraph() {}

$db_log = array();          // array(método, sql, parámetros)
$db_handler = NULL;         // callable(método, sql, parámetros) => resultado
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
    // Por referencia, como la clase del framework: detecta "new paloACL(new paloDB())"
    function __construct(&$db = NULL) {}
    function getIdUser($u) { return 1; }
    function getUserProfile($id, $r) { return isset($GLOBALS['acl_profile']) ? $GLOBALS['acl_profile'] : FALSE; }
    function hasModulePrivilege($u, $m, $p) { return !empty($GLOBALS['acl_setany']); }
    function getIdResource($r) { return 5; }
    function saveUserProfile($id, $r, $props) { $GLOBALS['acl_saved'] = $props; return TRUE; }
}

/* Nunca se llega a IMAP: el login siempre falla. */
class cyradm
{
    function imap_login() { return FALSE; }
    function imap_logout() {}
    function getMessage() { return ''; }
    function command($c) { $GLOBALS['imap_commands'][] = $c; return FALSE; }
}

$arrConf = array(
    'basePath' => $stubs, 'theme' => 'default', 'tlania_dbdir' => $scratch,
    'tlania_dsn' => array('acl' => 'sqlite3:///acl.db'),
);
$_SERVER['SCRIPT_FILENAME'] = "$repo/index.php";
$_SESSION = array('tlania_user' => 'admin');

/* ------------------------------------------------------- process runner */

$run_log = array();         // array(argv, stdin)
$run_handler = NULL;        // callable(argv, stdin) => array(salida, líneas)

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

/* Llamadas a tlania-helper registradas desde el último reinicio. */
function helper_calls()
{
    $r = array();
    foreach ($GLOBALS['run_log'] as $c)
        if ($c[0][0] === '/usr/bin/tlania-helper') $r[] = $c;
    return $r;
}

function csrf_token()
{
    return method_exists('paloEmail', 'csrfToken') ? paloEmail::csrfToken() : 'none';
}
