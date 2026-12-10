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
 * vacations: script Sieve construido a partir de asunto/cuerpo validados con escape de cadenas
 * RFC 5228 (comillas, barras invertidas, saltos de línea), subido desde memoria mediante
 * una sesión ManageSieve (sin shell, sin archivo fijo en /tmp), aviso degradado cuando
 * ManageSieve no está disponible, CSRF en activate/disactivate.
 *
 * Uso: php tests/e4_vacations_test.php   (E4_REPO=<tree> para probar otro)
 */
require __DIR__.'/e4_bootstrap.php';

$lib = "$repo/modules/vacations/libs/paloSantoVacations.class.php";
$index = "$repo/modules/vacations/index.php";
require_once $lib;
load_module($index);

/* Decodifica las cadenas entre comillas de un script Sieve (RFC 5228 2.4.2). */
function sieve_strings($script)
{
    $out = array();
    $n = strlen($script);
    for ($i = 0; $i < $n; $i++) {
        if ($script[$i] == '#') { while ($i < $n && $script[$i] != "\n") $i++; continue; }
        if ($script[$i] != '"') continue;
        $s = '';
        for ($i++; $i < $n && $script[$i] != '"'; $i++) {
            if ($script[$i] == '\\' && $i + 1 < $n) $i++;
            $s .= $script[$i];
        }
        $out[] = $s;
    }
    return $out;
}

/* Sesión ManageSieve falsa que registra cada operación. */
class FakeSieve
{
    public $log = array();
    public $scripts = array();
    public $active = '';
    function listScripts() { $this->log[] = 'list'; return array('scripts' => array_keys($this->scripts), 'active' => $this->active); }
    function putScript($n, $c) { $this->log[] = "put $n"; $this->scripts[$n] = $c; return TRUE; }
    function setActive($n) { $this->log[] = "active $n"; $this->active = $n; return TRUE; }
    function deleteScript($n) { $this->log[] = "delete $n"; unset($this->scripts[$n]); return TRUE; }
    function close() {}
}

section('script escaping', function () {
    if (!method_exists('paloSantoVacations', 'buildScript')) { check('paloSantoVacations::buildScript exists', FALSE); return; }
    $subject = 'Out "of" office \\ back {soon}';
    $body = "Line \"one\" with \\ backslash\nLine two\n\n\"; fileinto \"x\"; #\n";
    $script = paloSantoVacations::buildScript($subject, $body, FALSE);
    $strings = sieve_strings($script);
    check('subject string decodes to the input', in_array($subject, $strings, TRUE), var_export($strings, TRUE));
    $mime = '';
    foreach ($strings as $s) if (strpos($s, 'MIME-Version') === 0) $mime = $s;
    check('body decodes inside the :mime string', $mime !== '' && strpos(str_replace("\r\n", "\n", $mime), "\n\n".$body) !== FALSE,
        var_export($mime, TRUE));
    check('quotes escaped', strpos($script, ':subject "Out \\"of\\" office \\\\ back {soon}"') !== FALSE);
    $code = preg_replace('/"(?:\\\\.|[^"\\\\])*"/s', '""', $script);
    check('a body cannot add commands: one vacation action only', substr_count($code, 'fileinto') == 0
        && preg_match_all('/^\s*vacation\b/m', $code) == 1, $code);
    check('script uses CRLF line endings', strpos(str_replace("\r\n", '', $script), "\n") === FALSE);
    $s2 = paloSantoVacations::buildScript("Bad\r\nX-Header: y", 'b', FALSE);
    check('stored subject with CRLF stays on one line', in_array('Bad X-Header: y', sieve_strings($s2), TRUE));
    $s3 = paloSantoVacations::buildScript('S', 'B', TRUE);
    check('spam capture rules kept', strpos($s3, 'fileinto "Spam"') !== FALSE && strpos($s3, 'require ["fileinto","vacation"];') === 0);
});

section('subject/body validation', function () {
    if (!method_exists('paloSantoVacations', 'validSubject')) { check('validators exist', FALSE); return; }
    check('subject ok', paloSantoVacations::validSubject('Auto-Reply: Fuera de la oficina ñ'));
    check('subject newline refused', !paloSantoVacations::validSubject("a\nb"));
    check('subject control char refused', !paloSantoVacations::validSubject("a\x07b"));
    check('subject 255 chars ok', paloSantoVacations::validSubject(str_repeat('é', 255)));
    check('subject 256 chars refused', !paloSantoVacations::validSubject(str_repeat('a', 256)));
    check('subject invalid UTF-8 refused', !paloSantoVacations::validSubject("\xff"));
    check('body newlines ok', paloSantoVacations::validBody("a\r\nb\nc"));
    check('body control char refused', !paloSantoVacations::validBody("a\x01b"));
    check('body tab refused', !paloSantoVacations::validBody("a\tb"));
    check('body over 8192 bytes refused', !paloSantoVacations::validBody(str_repeat('a', 8193)));
    check('empty body refused', !paloSantoVacations::validBody(''));
    check('index: message check rejects a newline subject',
        function_exists('emailVacationsCheckMessage') && !is_null(emailVacationsCheckMessage("x\ny", 'b'))
        && is_null(emailVacationsCheckMessage('x', "b\nc")));
});

section('upload over ManageSieve, no fixed temp file', function () {
    if (!property_exists('paloSantoVacations', 'sieveFactory')) { check('sieve session is injectable', FALSE); return; }
    reset_state();
    $fake = new FakeSieve();
    $fake->scripts['scriptTest.sieve'] = 'x';
    $fake->active = 'scriptTest.sieve';
    paloSantoVacations::$sieveFactory = function ($email) use ($fake) { $GLOBALS['sieve_user'] = $email; return $fake; };
    $today = date('Y-m-d');
    $GLOBALS['db_handler'] = function ($m, $sql, $p) use ($today) {
        if ($m == 'getFirstRowQuery' && strpos($sql, 'messages_vacations') !== FALSE)
            return array('account' => 'ana@example.com', 'ini_date' => $today, 'end_date' => $today,
                'subject' => 'Away "now"', 'body' => "Back on {END_DATE}\\", 'vacation' => 'yes');
        return NULL;
    };
    $db = new paloDB();
    $v = new paloSantoVacations($db);
    $r = $v->updateVacationMessageAccount('ana@example.com');
    check('activation succeeds', $r === TRUE, (string)$v->errMsg);
    check('session opened for the account', isset($GLOBALS['sieve_user']) && $GLOBALS['sieve_user'] === 'ana@example.com');
    check('vacations.sieve uploaded and activated', in_array('put vacations.sieve', $fake->log)
        && $fake->active === 'vacations.sieve', implode(', ', $fake->log));
    $script = isset($fake->scripts['vacations.sieve']) ? $fake->scripts['vacations.sieve'] : '';
    check('uploaded script keeps spam rules and escapes', strpos($script, 'fileinto "Spam"') !== FALSE
        && in_array('Away "now"', sieve_strings($script), TRUE));
    foreach ($GLOBALS['run_log'] as $c)
        check('only argv helper calls: '.implode(' ', $c[0]), $c[0][0] === '/usr/bin/tlania-helper' && is_null($c[1]));
    check('no /tmp/vacations.sieve left', !file_exists('/tmp/vacations.sieve') || filemtime('/tmp/vacations.sieve') < time() - 60);

    // fin de las vacaciones: script eliminado, script de spam reactivado
    $fake->log = array();
    $GLOBALS['db_handler'] = function ($m, $sql, $p) {
        if ($m == 'getFirstRowQuery') return array('account' => 'ana@example.com', 'ini_date' => '2001-01-01',
            'end_date' => '2001-01-02', 'subject' => 's', 'body' => 'b', 'vacation' => 'yes');
        return NULL;
    };
    $r = $v->updateVacationMessageAccount('ana@example.com');
    check('deactivation succeeds', $r === TRUE, (string)$v->errMsg);
    check('deactivation: removed, spam reactivated', in_array('delete vacations.sieve', $fake->log)
        && $fake->active === 'scriptTest.sieve', implode(', ', $fake->log));
    paloSantoVacations::$sieveFactory = NULL;
});

section('Cyrus admin password not configured', function () {
    // obtenerClaveCyrusAdmin() devuelve NULL en lugar de una contraseña por defecto:
    // open() debe negarse sin intentar iniciar sesión con una contraseña vacía.
    if (!class_exists('sieve', FALSE)) {
        eval('class sieve { static $logins = 0; public $error; public $response;
            function __construct($h, $p, $u, $pw, $auth = "", $mech = "") {}
            function sieve_login() { self::$logins++; return FALSE; }
            function sieve_logout() {} }');
    }
    $GLOBALS['e4_cyrus_pw'] = NULL;
    $before = sieve::$logins ?? 0;
    $r = paloVacationsManageSieve::open('ana@example.com');
    check('open() refused with a "not configured" notice', is_string($r) && stripos($r, 'not configured') !== FALSE, var_export($r, TRUE));
    check('no ManageSieve login attempted', (sieve::$logins ?? 0) === $before);
    $GLOBALS['e4_cyrus_pw'] = '';
    $r = paloVacationsManageSieve::open('ana@example.com');
    check('empty password refused too', is_string($r) && stripos($r, 'not configured') !== FALSE, var_export($r, TRUE));
    unset($GLOBALS['e4_cyrus_pw']);
});

section('ManageSieve unavailable', function () {
    if (!property_exists('paloSantoVacations', 'sieveFactory')) { check('sieve session is injectable', FALSE); return; }
    paloSantoVacations::$sieveFactory = function ($email) { return 'Vacation messages are not available: the ManageSieve library is not installed'; };
    $db = new paloDB();
    $v = new paloSantoVacations($db);
    check('existScriptSieve: NULL', is_null($v->existScriptSieve('ana@example.com', 'scriptTest.sieve')));
    check('flagged unavailable with a notice', $v->sieveUnavailable && strpos($v->errMsg, 'not available') !== FALSE);
    check('hostile account refused before connecting', is_null($v->existScriptSieve("a@b.com\r\nLOGOUT", 'x')) && !$v->sieveUnavailable);
    paloSantoVacations::$sieveFactory = NULL;
});

section('grid filter is not SQL', function () {
    reset_state();
    $db = new paloDB();
    $v = new paloSantoVacations($db);
    $v->getVacations(10, 0, 'username = 1 OR 1; --', 'x');
    $v->getVacations('10; DROP', '0', 'username', 'ab');
    $sqls = array();
    foreach ($GLOBALS['db_log'] as $q) $sqls[] = $q[1];
    check('unknown filter field ignored', strpos($sqls[0], 'OR 1') === FALSE, $sqls[0]);
    check('limit forced to int', strpos($sqls[1], 'DROP') === FALSE && $GLOBALS['db_log'][1][2] === array('%ab%'));
    // A-17: el filtro de cuenta coincide en cualquier parte del texto, no solo al inicio
    reset_state();
    $v->getNumVacations('username', 'm1');
    $v->getVacations(10, 0, 'username', 'example');
    check('A-17: account filter matches anywhere (count and rows)', $GLOBALS['db_log'][0][2] === array('%m1%')
        && $GLOBALS['db_log'][1][2] === array('%example%'), json_encode($GLOBALS['db_log']));
});

section('index: csrf on activate', function () use ($repo) {
    if (!function_exists('_moduleContent')) { check('index loaded', FALSE); return; }
    $fake = new FakeSieve();
    paloSantoVacations::$sieveFactory = function ($email) use ($fake) { return $fake; };
    $GLOBALS['acl_profile'] = array('login' => 'ana', 'domain' => 'example.com');
    $GLOBALS['acl_setany'] = FALSE;
    $smarty = new FakeSmarty();
    chdir($repo);
    $post = array('activate' => '1', 'email' => 'ana@example.com', 'subject' => 'S',
        'body' => 'B', 'ini_date' => date('d M Y'), 'end_date' => date('d M Y'));

    reset_state();
    $_POST = $post;
    _moduleContent($smarty, 'vacations');
    $writes = 0;
    foreach ($GLOBALS['db_log'] as $q) if ($q[0] == 'genQuery') $writes++;
    check('no token: nothing written', $writes == 0 && !in_array('put vacations.sieve', $fake->log));
    check('no token: error shown', isset($smarty->vars['mb_message']) && strpos($smarty->vars['mb_message'], 'token') !== FALSE);

    reset_state();
    $_POST = $post + array('email_csrf' => csrf_token());
    $_POST['subject'] = "Bad\nsubject";
    _moduleContent($smarty, 'vacations');
    $writes = 0;
    foreach ($GLOBALS['db_log'] as $q) if ($q[0] == 'genQuery') $writes++;
    check('token + bad subject: refused before saving', $writes == 0);

    reset_state();
    $_POST = $post + array('email_csrf' => csrf_token());
    $html = _moduleContent($smarty, 'vacations');
    $writes = 0;
    foreach ($GLOBALS['db_log'] as $q) if ($q[0] == 'genQuery') $writes++;
    check('token: message saved', $writes >= 2, var_export($GLOBALS['db_log'], TRUE));
    check('form carries the token', strpos((string)$html, csrf_token()) !== FALSE);
    paloSantoVacations::$sieveFactory = NULL;
    chdir(sys_get_temp_dir());
});

section('index: account list with accounts that never had a vacation', function () use ($repo) {
    if (!function_exists('_moduleContent')) { check('index loaded', FALSE); return; }
    $GLOBALS['acl_profile'] = array('login' => 'ana', 'domain' => 'example.com');
    $GLOBALS['acl_setany'] = TRUE;
    $smarty = new FakeSmarty();
    chdir($repo);
    reset_state();
    // LEFT JOIN messages_vacations: sin fila -> fechas, asunto, cuerpo y vacation en NULL
    $GLOBALS['db_handler'] = function ($m, $sql, $params) {
        if ($m == 'getFirstRowQuery' && strpos($sql, 'COUNT(*)') !== FALSE) return array(1);
        if ($m == 'fetchTable' && strpos($sql, 'LEFT JOIN') !== FALSE)
            return array(array('id' => NULL, 'username' => 'bob@example.com', 'subject' => NULL, 'body' => NULL,
                'vacation' => NULL, 'ini_date' => NULL, 'end_date' => NULL));
        return NULL;
    };
    $_POST = array();
    $_GET = array('action' => 'showAllEmails');
    $html = (string)_moduleContent($smarty, 'vacations');
    $_GET = array();
    $grid = isset($GLOBALS['grid_data']) ? serialize($GLOBALS['grid_data']) : '';
    check('account list shows the account, not in vacation', strpos($grid, 'bob@example.com') !== FALSE && strpos($grid, '"no"') !== FALSE, $grid);
    chdir(sys_get_temp_dir());
});

section('IMAP status: unit.imap of the platform layer', function () {
    global $PLATFORM_EL10, $PLATFORM_DEBIAN;
    $pDB = new paloDB('x');
    $v = new paloSantoVacations($pDB);
    reset_state();
    $r = $v->verifySieveStatus();
    check('Debian data: cyrus-imapd.service checked', $r['response'] === TRUE && count($GLOBALS['run_log']) == 1
        && $GLOBALS['run_log'][0][0] === array('/usr/bin/systemctl', 'is-active', '--quiet', 'cyrus-imapd.service'));
    $GLOBALS['TLANIA_PLATFORM'] = array('unit.imap' => 'imap-x');
    reset_state();
    $v->verifySieveStatus();
    check('unit from the platform layer', count($GLOBALS['run_log']) == 1
        && $GLOBALS['run_log'][0][0] === array('/usr/bin/systemctl', 'is-active', '--quiet', 'imap-x.service'));
    unset($GLOBALS['TLANIA_PLATFORM']);
    $GLOBALS['TLANIA_PLATFORM_FILE'] = $PLATFORM_EL10;
    reset_state();
    $GLOBALS['run_handler'] = function ($argv, $stdin) { return array(3, array()); };
    $r = $v->verifySieveStatus();
    check('EL10 platform data: cyrus-imapd.service, "Cyrus Imap is down" as before', $r === array('response' => false, 'message' => 'Cyrus Imap is down')
        && $GLOBALS['run_log'][0][0] === array('/usr/bin/systemctl', 'is-active', '--quiet', 'cyrus-imapd.service'));
    $GLOBALS['TLANIA_PLATFORM_FILE'] = $GLOBALS['scratch'].'/missing.conf';
    reset_state();
    $r = $v->verifySieveStatus();
    check('unreadable platform data: reported down, nothing run', $r['response'] === FALSE && count($GLOBALS['run_log']) == 0);
    $GLOBALS['TLANIA_PLATFORM_FILE'] = $PLATFORM_DEBIAN;
});

section('COR-002: other account link', function () use ($index) {
    $src = file_get_contents($index);
    check('link #getEmails still opens the account list',
        strpos($src, 'href=\'javascript: popup_get_emails(\"?menu=$module_name&action=showAllEmails&rawmode=yes\");\' name=\'getEmails\' id=\'getEmails\'') !== FALSE);
    check('link #getEmails is a padded inline block, not a box hugging the text',
        preg_match("/id='getEmails' style='[^']*display: inline-block;[^']*padding: 4px 2px;[^']*line-height: 1\\.5;[^']*white-space: nowrap;/", $src) === 1);
});

section('source', function () use ($lib, $index) {
    foreach (array($lib, $index) as $f) {
        $src = file_get_contents($f);
        check(basename(dirname($f)).'/'.basename($f).': no shell', !preg_match('/\b(exec|shell_exec|system|passthru|popen)\s*\(/', $src));
        check(basename($f).': no fixed /tmp path', strpos($src, '/tmp/') === FALSE);
        check(basename($f).': no sudo service', strpos($src, 'sudo') === FALSE);
    }
});

finish();
