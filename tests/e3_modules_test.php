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
 * Módulos web email_relay, remote_smtp y email_list:
 *  - los guardados sin el token CSRF por sesión se rechazan, sin llamada al helper
 *  - valores validados con las reglas compartidas antes de la llamada al helper
 *  - forma del argv de tlania-helper; la contraseña SMTP va solo por stdin
 *  - salida escapada; comprobación SMTP integrada (sin PHPMailer)
 *  - email_list muestra el aviso "no disponible" y los datos existentes
 *    de solo lectura, sin llamar al helper de mailman
 * Cada módulo se ejecuta en su propio proceso hijo (todos definen
 * _moduleContent y getAction): php tests/e3_modules_test.php [sección]
 * Ejecutar: php tests/e3_modules_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/e3_lib.inc.php';

$section = isset($argv[1]) ? $argv[1] : '';
if ($section === '') {
    $rc = 0;
    foreach (array('relay', 'smtp', 'list') as $s) {
        $p = proc_open(array(PHP_BINARY, __FILE__, $s), array(1 => STDOUT, 2 => STDOUT), $pipes);
        $r = proc_close($p);
        if ($r !== 0) { echo "FAIL: section $s exited $r\n"; $rc = 1; }
    }
    exit($rc);
}

// ---------------------------------------------------------------- framework stubs
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return FALSE;
    throw new ErrorException($str, 0, $no, $file, $line);
});
$STUBS = "$E3_TMP/fw";
mkdir("$STUBS/libs", 0700, TRUE);
mkdir("$STUBS/modules/email_accounts/libs", 0700, TRUE);
file_put_contents("$STUBS/libs/paloSantoForm.class.php", <<<'PHP'
<?php
class paloForm {
    public $arrErroresValidacion = array();
    public $fields;
    function __construct($smarty, $fields) { $this->fields = $fields; }
    // como paloForm: un campo obligatorio enviado vacío es un error de validación
    function validateForm($post)
    {
        foreach ($post as $k => $v) {
            if (isset($this->fields[$k]) && $this->fields[$k]['REQUIRED'] == 'yes' && (string)$v === '')
                $this->arrErroresValidacion[$this->fields[$k]['LABEL']] = 'required';
        }
        return count($this->arrErroresValidacion) == 0;
    }
    function fetchForm($tpl, $title, $data) { $GLOBALS['FORM_DATA'] = $data; return 'FORM['.basename($tpl).']'; }
}
PHP
);
file_put_contents("$STUBS/libs/paloSantoConfig.class.php", "<?php\n");
file_put_contents("$STUBS/libs/paloSantoGrid.class.php", <<<'PHP'
<?php
class paloSantoGrid {
    function __construct($smarty) {}
    function __call($m, $a) { if ($m == 'setData') $GLOBALS['GRID_DATA'] = $a[0]; if ($m == 'addNew' || $m == 'deleteList') $GLOBALS['GRID_WRITE'][] = $m; if ($m == 'calculateOffset') return 0; return NULL; }
    function fetchGrid() { return '<form>GRID</form>'; }
}
PHP
);
file_put_contents("$STUBS/modules/email_accounts/libs/paloSantoEmail.class.php", <<<'PHP'
<?php
class paloEmail {
    public $db;
    function __construct($db) { $this->db = $db; }
    function getDomains() { return $this->db->fetchTable('SELECT id, domain_name FROM domain'); }
}
PHP
);
set_include_path($STUBS.PATH_SEPARATOR.$ROOT.PATH_SEPARATOR.get_include_path());

function _tr($s) { return $s; }
function load_language_module($m) {}
function construirURL($u) { return '?'.http_build_query($u); }
function getParameter($p)
{
    if (isset($_POST[$p])) return $_POST[$p];
    if (isset($_GET[$p])) return $_GET[$p];
    return NULL;
}

class FakeSmarty {
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($tpl) { return 'TPL['.basename($tpl).']'; }
}

/** Equivalente de paloDB sobre una única base de datos SQLite en memoria compartida. */
class paloDB {
    static $pdo = NULL;
    public $errMsg = '';
    public $connStatus = FALSE;
    function __construct($dsn = NULL)
    {
        if (is_null(self::$pdo)) {
            self::$pdo = new PDO('sqlite::memory:');
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
    }
    function exec($sql) { self::$pdo->exec($sql); }
    function fetchTable($q, $assoc = FALSE, $param = array())
    {
        try {
            $st = self::$pdo->prepare($q);
            $st->execute(is_array($param) ? array_values($param) : array());
            return $st->fetchAll($assoc ? PDO::FETCH_ASSOC : PDO::FETCH_NUM);
        } catch (PDOException $e) { $this->errMsg = $e->getMessage(); return FALSE; }
    }
    function getFirstRowQuery($q, $assoc = FALSE, $param = array())
    {
        $r = $this->fetchTable($q, $assoc, $param);
        if ($r === FALSE) return FALSE;
        return count($r) ? $r[0] : array();
    }
    function genQuery($q, $param = array()) { return $this->fetchTable($q, FALSE, $param) !== FALSE; }
}

$GLOBALS['TLANIA_EMAIL_VALIDATE_LIB'] = $E3_VALIDATE_LIB;
$_SERVER['SCRIPT_FILENAME'] = "$ROOT/index.php";
$arrConf = array('theme' => 'default', 'dsn_conn_database' => 'sqlite', 'tlania_dbdir' => $E3_TMP);
$arrConfModule = array();
$_SESSION = array();
$HELPER_CALLS = array();
$db = new paloDB();

// ---------------------------------------------------------------- email_relay
if ($section == 'relay') {
    require "$ROOT/modules/email_relay/index.php";
    require_once "$ROOT/modules/email_relay/libs/paloSantoEmailRelayNetworks.class.php";
    paloSantoEmailRelayNetworks::$runner = function (array $argv) {
        $GLOBALS['HELPER_CALLS'][] = $argv;
        return array(0, array());
    };
    $GLOBALS['TLANIA_EMAIL_NETWORK_TABLE'] = "$E3_TMP/network_table";
    file_put_contents("$E3_TMP/network_table", "127.0.0.1/32\n<script>x</script>\n");

    $sm = new FakeSmarty();
    $_POST = array();
    _moduleContent($sm, 'email_relay');
    $token = $_SESSION['email_relay_csrf'];
    check(strlen($token) == 64 && $sm->vars['CSRF_TOKEN'] === $token, 'form carries the per-session CSRF token');
    check(strpos($sm->vars['RELAY_CONTENT'], '<script>') === FALSE && strpos($sm->vars['RELAY_CONTENT'], '&lt;script&gt;') !== FALSE, 'network table content is escaped');
    $tpl = file_get_contents("$ROOT/modules/email_relay/themes/default/form_relay.tpl");
    check(strpos($tpl, "name='email_relay_csrf' value='{\$CSRF_TOKEN}'") !== FALSE, 'template posts the CSRF token');

    foreach (array('missing' => NULL, 'wrong' => str_repeat('a', 64)) as $name => $t) {
        $sm = new FakeSmarty();
        $HELPER_CALLS = array();
        $_POST = array('update_relay' => 'Apply', 'redes_relay' => "10.0.0.0/8");
        if (!is_null($t)) $_POST['email_relay_csrf'] = $t;
        _moduleContent($sm, 'email_relay');
        check(count($HELPER_CALLS) == 0 && $sm->vars['mb_message'] === 'The form has expired, please try again', "$name CSRF token rejected without a helper call");
    }

    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array('update_relay' => 'Apply', 'redes_relay' => "127.0.0.1/32\r\n\r\n 10.0.0.0/8 \n10.0.0.0/8", 'email_relay_csrf' => $token);
    _moduleContent($sm, 'email_relay');
    check(count($HELPER_CALLS) == 1 && $HELPER_CALLS[0] === array('/usr/bin/tlania-helper', 'relayconfig', '127.0.0.1/32', '10.0.0.0/8'), 'helper argv: relayconfig NETWORK... (trimmed, deduplicated)');
    check($sm->vars['mb_message'] === 'Configuration updated successfully', 'success message');

    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array('update_relay' => 'Apply', 'redes_relay' => "127.0.0.1/32\n10.0.0.0/8 <b>x</b>", 'email_relay_csrf' => $token);
    _moduleContent($sm, 'email_relay');
    check(count($HELPER_CALLS) == 0 && strpos($sm->vars['mb_message'], 'Validation Error') !== FALSE, 'invalid network refused before the helper');
    check(strpos($sm->vars['mb_message'], '<b>x</b>') === FALSE, 'invalid entry is escaped in the message');
    check(strpos($sm->vars['RELAY_CONTENT'], '10.0.0.0/8 &lt;b&gt;') !== FALSE, 'posted text is shown back escaped');

    $sm = new FakeSmarty();
    $_POST = array('update_relay' => 'Apply', 'redes_relay' => " \n", 'email_relay_csrf' => $token);
    _moduleContent($sm, 'email_relay');
    check(strpos($sm->vars['mb_message'], 'No network entered') !== FALSE, 'empty list refused');

    paloSantoEmailRelayNetworks::$runner = function (array $argv) { return array(1, array('ERR: <failed>')); };
    $sm = new FakeSmarty();
    $_POST = array('update_relay' => 'Apply', 'redes_relay' => "127.0.0.1/32", 'email_relay_csrf' => $token);
    _moduleContent($sm, 'email_relay');
    check(strpos($sm->vars['mb_message'], 'ERR: &lt;failed&gt;') !== FALSE, 'helper error shown escaped');
    finish();
}

// ---------------------------------------------------------------- remote_smtp
if ($section == 'smtp') {
    require "$ROOT/modules/remote_smtp/index.php";
    require_once "$ROOT/modules/remote_smtp/libs/paloSantoEmailRelay.class.php";
    $db->exec('CREATE TABLE email_relay (id INTEGER PRIMARY KEY, name varchar(150), value varchar(150))');
    $db->exec("INSERT INTO email_relay (name, value) VALUES ('relayhost', 'smtp.example.com'), ('port', '587'),
        ('user', 'bob@example.com'), ('password', 'Stored#pw'), ('status', 'off'), ('autentification', 'off')");
    paloSantoEmailRelay::$runner = function (array $argv, $stdin) {
        $GLOBALS['HELPER_CALLS'][] = array($argv, $stdin);
        return array(0, array());
    };
    $src = file_get_contents("$ROOT/modules/remote_smtp/libs/paloSantoEmailRelay.class.php");
    check(strpos($src, 'require_once("PHPMailer') === FALSE && strpos($src, 'exec(') === FALSE, 'no PHPMailer dependency and no shell exec');
    // el rechazo del helper al reactivar sin contraseña se muestra traducido
    $esLang = (string)file_get_contents("$ROOT/modules/remote_smtp/lang/es.lang");
    $helper = (string)file_get_contents("$ROOT/setup/usr/share/tlania/privileged/remotesmtp");
    check(strpos($helper, "rs_error('no stored password for this user')") !== FALSE
        && preg_match('/"no stored password for this user"\s*=>\s*"[^"]*contraseña[^"]*"/u', $esLang) === 1,
        'the helper refusal for a missing stored password has a Spanish translation');
    check(strpos($src, '$this->errMsg = _tr($regs[1]);') !== FALSE, 'helper ERR lines go through the translation table');

    $sm = new FakeSmarty();
    $_POST = array();
    $html = _moduleContent($sm, 'remote_smtp');
    $token = $_SESSION['remote_smtp_csrf'];
    check(strpos($html, "name='remote_smtp_csrf' value='$token'") !== FALSE, 'form carries the per-session CSRF token');
    check(strpos($html, "action='?menu=remote_smtp'") !== FALSE, 'form action attribute is well formed');
    check($GLOBALS['FORM_DATA']['password'] === '' && $GLOBALS['FORM_DATA']['relayhost'] === 'smtp.example.com', 'stored password is not sent back to the browser');

    $good = array('save' => 'Save', 'status' => 'off', 'SMTP_Server' => 'custom', 'relayhost' => 'smtp.example.com',
        'port' => '587', 'user' => 'bob@example.com', 'password' => 'N3w pass', 'autentification' => 'on');

    foreach (array('missing' => NULL, 'wrong' => str_repeat('b', 64)) as $name => $t) {
        $sm = new FakeSmarty();
        $HELPER_CALLS = array();
        $_POST = $good;
        if (!is_null($t)) $_POST['remote_smtp_csrf'] = $t;
        _moduleContent($sm, 'remote_smtp');
        check(count($HELPER_CALLS) == 0 && $sm->vars['mb_message'] === 'The form has expired, please try again', "$name CSRF token rejected without a helper call");
    }

    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = $good + array('remote_smtp_csrf' => $token);
    _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 1, 'valid save calls the helper once ('.(isset($sm->vars['mb_message']) ? $sm->vars['mb_message'] : '').')');
    if (count($HELPER_CALLS) == 1) {
        list($argv, $stdin) = $HELPER_CALLS[0];
        check($argv === array('/usr/bin/tlania-helper', 'remotesmtp', '--relay', 'smtp.example.com', '--port', '587',
            '--user', 'bob@example.com', '--password-stdin', '--tls'), 'helper argv shape (no --enableremote when disabled)');
        check(!in_array('N3w pass', $argv, TRUE) && strpos(implode(' ', $argv), 'N3w') === FALSE, 'password not in argv');
        check($stdin === "N3w pass\n", 'password written to the helper stdin');
    }

    // Una contraseña vacía conserva la guardada para el mismo usuario
    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array_merge($good, array('password' => '', 'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 1 && $HELPER_CALLS[0][1] === ''
        && in_array('--keep-password', $HELPER_CALLS[0][0], TRUE) && !in_array('--password-stdin', $HELPER_CALLS[0][0], TRUE),
        'empty password keeps the stored one through --keep-password (the GUI never handles it)',
        count($HELPER_CALLS) ? json_encode($HELPER_CALLS[0]) : 'no call');

    $hostile = array(
        'relay with newline' => array('relayhost' => "smtp.example.com\nrelayhost = evil"),
        'relay with port'    => array('relayhost' => 'smtp.example.com:25'),
        'user with newline'  => array('user' => "bob\nx"),
        'password newline'   => array('password' => "pw\nsmtp.other:25 a:b"),
        'port out of range'  => array('port' => '0'),
    );
    foreach ($hostile as $name => $over) {
        $sm = new FakeSmarty();
        $HELPER_CALLS = array();
        $_POST = array_merge($good, $over, array('remote_smtp_csrf' => $token));
        _moduleContent($sm, 'remote_smtp');
        check(count($HELPER_CALLS) == 0 && strpos($sm->vars['mb_message'], 'The following fields contain errors') !== FALSE, "$name refused before the helper");
    }

    paloSantoEmailRelay::$runner = function (array $argv, $stdin) { return array(1, array('ERR: <bad relay>')); };
    $sm = new FakeSmarty();
    $_POST = $good + array('remote_smtp_csrf' => $token);
    _moduleContent($sm, 'remote_smtp');
    check($sm->vars['mb_message'] === 'ERR: &lt;bad relay&gt;' || $sm->vars['mb_message'] === '&lt;bad relay&gt;', 'helper error shown escaped');

    // Comprobación SMTP integrada contra un servidor falso local (sin red)
    $srv = <<<'PHP'
<?php
$s = stream_socket_server('tcp://127.0.0.1:0', $e, $es);
$n = stream_socket_get_name($s, FALSE);
echo substr($n, strrpos($n, ':') + 1), "\n";
fflush(STDOUT);
$c = stream_socket_accept($s, 10);
fwrite($c, "220 fake ESMTP\r\n");
while (($l = fgets($c)) !== FALSE) {
    $l = rtrim($l);
    if (strncmp($l, 'EHLO ', 5) == 0) fwrite($c, "250-fake\r\n250 AUTH PLAIN\r\n");
    elseif (strncmp($l, 'AUTH PLAIN ', 11) == 0) fwrite($c, base64_decode(substr($l, 11)) === "\0bob\0pw" ? "235 ok\r\n" : "535 bad\r\n");
    elseif ($l == 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
    else fwrite($c, "502 no\r\n");
}
PHP;
    file_put_contents("$E3_TMP/fakesmtp.php", $srv);
    foreach (array(array('pw', TRUE), array('wrong', FALSE)) as $case) {
        $p = proc_open(array(PHP_BINARY, "$E3_TMP/fakesmtp.php"), array(1 => array('pipe', 'w')), $pp);
        $port = (int)trim(fgets($pp[1]));
        $r = (new paloSantoEmailRelay($db))->checkSMTP('127.0.0.1', $port, 'bob', $case[0], TRUE, FALSE);
        fclose($pp[1]);
        proc_close($p);
        if ($case[1]) check($r === TRUE, 'built-in SMTP check: EHLO + AUTH PLAIN accepted');
        else check(is_array($r) && $r['ERROR'] === 'Authenticate not accepted from server', 'built-in SMTP check: rejected credentials reported');
    }
    $r = (new paloSantoEmailRelay($db))->checkSMTP('127.0.0.1', 1, '', '', FALSE, FALSE);
    check(is_array($r) && $r['ERROR'] === 'Failed to connect to server', 'built-in SMTP check: connection failure reported');

    // A-12: la falla de conexión se muestra en español, sin el texto de PHP de stream_socket_client
    paloSantoEmailRelay::$runner = function (array $argv, $stdin) {
        $GLOBALS['HELPER_CALLS'][] = array($argv, $stdin);
        return array(0, array());
    };
    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array_merge($good, array('status' => 'on', 'relayhost' => '127.0.0.1', 'port' => '1',
        'user' => '', 'password' => '', 'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 0 && $sm->vars['mb_message'] === 'The server 127.0.0.1 refused the connection on port 1; check the port',
        'SR-02: a refused connection names host and port, without the PHP error text ('.$sm->vars['mb_message'].')');
    // SR-03: tras el error el formulario muestra lo que se escribió (estado Sí incluido), sin contraseña
    $fd = $GLOBALS['FORM_DATA'];
    check($fd['relayhost'] === '127.0.0.1' && $fd['port'] === '1' && $fd['status'] === 'on' && $fd['autentification'] === 'on'
        && $fd['password'] === '', 'SR-03: after a failed check the form shows the typed values and status, no password');

    // SR-01: 465 sin TLS se rechaza con un mensaje claro, sin probar la red ni llamar al helper
    $typed = array('status' => 'on', 'SMTP_Server' => 'custom', 'relayhost' => 'relay.typed.example', 'port' => '465',
        'user' => 'alice@example.com', 'password' => 'Typed#pw', 'autentification' => 'off');
    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array_merge($good, $typed, array('remote_smtp_csrf' => $token));
    $t = microtime(TRUE);
    $html = _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 0 && microtime(TRUE) - $t < 2
        && $sm->vars['mb_message'] === 'Port 465 uses implicit TLS (SMTPS): turn on TLS Enable or use port 587 or 25',
        'SR-01: port 465 with TLS off is refused at once with a clear message ('.$sm->vars['mb_message'].')');
    $fd = $GLOBALS['FORM_DATA'];
    check($fd['relayhost'] === 'relay.typed.example' && $fd['port'] === '465' && $fd['user'] === 'alice@example.com'
        && $fd['status'] === 'on' && $fd['autentification'] === 'off',
        'SR-03: the refused form keeps the typed host, port, user, TLS and status (not the stored smtp.example.com, status off)');
    check($fd['password'] === '' && strpos(json_encode($fd).$html, 'Typed#pw') === FALSE, 'SR-03: the typed password is never echoed back');
    // con el estado en No se puede guardar (desactivar) aunque el puerto sea 465 sin TLS
    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array_merge($good, $typed, array('status' => 'off', 'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 1 && !in_array('--enableremote', $HELPER_CALLS[0][0], TRUE),
        'SR-01: disabling with port 465 and TLS off is still saved');

    // SR-03: un error de validación también conserva lo escrito
    $sm = new FakeSmarty();
    $_POST = array_merge($good, $typed, array('port' => '70000', 'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    $fd = $GLOBALS['FORM_DATA'];
    check(strpos($sm->vars['mb_message'], 'Port') !== FALSE && $fd['port'] === '70000' && $fd['relayhost'] === 'relay.typed.example'
        && $fd['status'] === 'on' && $fd['password'] === '', 'SR-03: after a validation error the typed values are shown again');
    // ... y tras un rechazo del helper
    paloSantoEmailRelay::$runner = function (array $argv, $stdin) { return array(1, array('ERR: failed')); };
    $sm = new FakeSmarty();
    $_POST = array_merge($good, $typed, array('status' => 'off', 'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    $fd = $GLOBALS['FORM_DATA'];
    check($fd['relayhost'] === 'relay.typed.example' && $fd['user'] === 'alice@example.com' && $fd['password'] === '',
        'SR-03: after a helper refusal the typed values are shown again');
    paloSantoEmailRelay::$runner = function (array $argv, $stdin) {
        $GLOBALS['HELPER_CALLS'][] = array($argv, $stdin);
        return array(0, array());
    };
    // sin envío: se muestra la configuración guardada
    $sm = new FakeSmarty();
    $_POST = array();
    _moduleContent($sm, 'remote_smtp');
    check($GLOBALS['FORM_DATA']['relayhost'] === 'smtp.example.com' && $GLOBALS['FORM_DATA']['status'] === 'off',
        'SR-03: a plain page load shows the stored configuration');
    $f = createFieldForm();
    check(isset($f['password']['INPUT_EXTRA_PARAM']['placeholder'])
        && $f['password']['INPUT_EXTRA_PARAM']['placeholder'] === 'Leave empty to keep the stored password',
        'SR-03: the empty password field explains that it keeps the stored password');

    // A-12: con el estado en No se guarda sin Dominio
    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array_merge($good, array('status' => 'off', 'relayhost' => '', 'user' => '', 'password' => '',
        'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 1 && $HELPER_CALLS[0][0] === array('/usr/bin/tlania-helper', 'remotesmtp',
        '--relay', '', '--port', '587', '--tls'),
        'A-12: status off with an empty Domain is saved ('.(isset($sm->vars['mb_message']) ? $sm->vars['mb_message'] : '').')');
    // con el estado en Sí el Dominio sigue siendo obligatorio
    $sm = new FakeSmarty();
    $HELPER_CALLS = array();
    $_POST = array_merge($good, array('status' => 'on', 'relayhost' => '', 'remote_smtp_csrf' => $token));
    _moduleContent($sm, 'remote_smtp');
    check(count($HELPER_CALLS) == 0 && strpos($sm->vars['mb_message'], 'Domain') !== FALSE,
        'A-12: status on with an empty Domain is still refused');
    $es = file_get_contents("$ROOT/modules/remote_smtp/lang/es.lang");
    check(strpos($es, '"The server %s refused the connection on port %s; check the port" => "El servidor %s rechazó la conexión en el puerto %s; revise el puerto"') !== FALSE,
        'SR-02: es.lang translates the refused connection');
    check(preg_match('/^"Port 465 uses implicit TLS \(SMTPS\)[^"]*"\s*=>\s*"El puerto 465 usa TLS implícito[^"]*"/mu', $es) === 1,
        'SR-01: es.lang translates the port 465 refusal');
    finish();
}

// ---------------------------------------------------------------- email_list
if ($section == 'list') {
    $src = file_get_contents("$ROOT/modules/email_list/index.php").file_get_contents("$ROOT/modules/email_list/libs/paloSantoEmaillist.class.php");
    check(strpos($src, 'tlania-helper') === FALSE && strpos($src, 'exec(') === FALSE, 'email_list never calls the mailman helper');
    require "$ROOT/modules/email_list/index.php";
    $db->exec('CREATE TABLE domain (id INTEGER PRIMARY KEY, domain_name varchar(50))');
    $db->exec('CREATE TABLE email_list (id INTEGER PRIMARY KEY, id_domain int, listname varchar(50), password varchar(50), mailadmin varchar(50))');
    $db->exec('CREATE TABLE member_list (id INTEGER PRIMARY KEY, mailmember varchar(50), id_emaillist int, namemember varchar(50))');
    $db->exec("INSERT INTO domain (id, domain_name) VALUES (1, 'example.com')");
    $db->exec("INSERT INTO email_list (id, id_domain, listname) VALUES (1, 1, 'sales<x>')");
    $db->exec("INSERT INTO member_list (mailmember, id_emaillist, namemember) VALUES ('a@example.com', 1, '<b>Ann</b>'), ('b@example.com', 1, '')");
    $notice = 'Mailing lists are not available on this system (Mailman is not packaged)';

    $sm = new FakeSmarty();
    $_POST = $_GET = array();
    $GLOBALS['GRID_WRITE'] = array();
    _moduleContent($sm, 'email_list');
    check($sm->vars['mb_message'] === $notice, 'report shows the not-available notice');
    check(count($GLOBALS['GRID_DATA']) == 1 && strpos($GLOBALS['GRID_DATA'][0][0], 'sales&lt;x&gt;@example.com') !== FALSE, 'existing list shown, escaped');
    check($GLOBALS['GRID_DATA'][0][1] === 2, 'member count shown');
    check(count($GLOBALS['GRID_WRITE']) == 0, 'no New or Delete action offered');

    foreach (array('new_emaillist' => array('new_emaillist' => 'x'), 'save_newList' => array('save_newList' => 'x'),
                   'delete' => array('delete' => 'x', '1' => 'on'), 'new_memberlist' => array('action' => 'new_memberlist', 'id' => '1')) as $name => $post) {
        $sm = new FakeSmarty();
        $_POST = $post;
        $GLOBALS['GRID_DATA'] = NULL;
        _moduleContent($sm, 'email_list');
        check($sm->vars['mb_message'] === $notice && is_array($GLOBALS['GRID_DATA']), "$name action falls back to the read-only report");
    }
    $c = $db->getFirstRowQuery('SELECT COUNT(*) FROM email_list');
    check($c[0] == 1, 'list data kept');

    $sm = new FakeSmarty();
    $_POST = array();
    $_GET = array('action' => 'view_memberlist', 'id' => '1');
    _moduleContent($sm, 'email_list');
    check($sm->vars['mb_message'] === $notice, 'member view shows the notice');
    check(count($GLOBALS['GRID_DATA']) == 2 && $GLOBALS['GRID_DATA'][0][0] === '&lt;b&gt;Ann&lt;/b&gt;', 'members shown read-only, escaped');

    $_GET = array('action' => 'view_memberlist', 'id' => '1 OR 1=1');
    $sm = new FakeSmarty();
    _moduleContent($sm, 'email_list');
    check($sm->vars['mb_message'] === $notice && isset($GLOBALS['GRID_DATA'][0][0]) && strpos($GLOBALS['GRID_DATA'][0][0], 'sales') !== FALSE, 'non-numeric list id falls back to the report');

    $_GET = array('action' => 'export', 'id' => '1');
    $sm = new FakeSmarty();
    $txt = @_moduleContent($sm, 'email_list');   // CLI: los encabezados ya se enviaron
    check($txt === "<b>Ann</b> <a@example.com>\nb@example.com", 'export returns the members as text');
    finish();
}
