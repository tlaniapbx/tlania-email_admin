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
 * Pruebas de la biblioteca root de administración IMAP
 * setup/usr/share/tlania/libs/email/cyradm.php sobre un transporte guionado
 * (sin socket): entrecomillado/literales RFC 3501, caracteres CR/LF y de control
 * rechazados antes de enviar nada, sin contraseña de admin por defecto, errores
 * de conexión devueltos en lugar de fatales.
 * Ejecutar: php tests/cyradm_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/root_helpers_testlib.inc.php';

$lib = "$LIBDIR/cyradm.php";
check(is_file($lib), 'cyradm.php exists in libs/email');
check(!file_exists("$ROOT/setup/cyradm.php"), 'old setup/cyradm.php removed');
if (!is_file($lib)) finish();

$warnings = array();
set_error_handler(function ($no, $str, $file, $line) use (&$warnings) {
    if (!(error_reporting() & $no)) return TRUE;    // silenciado con @
    $warnings[] = "$str at $file:$line";
    return TRUE;
});
require $lib;

$src = file_get_contents($lib);
check(stripos($src, 'palosanto') === FALSE, 'no default admin password in cyradm.php');
check(strpos($src, '/tmp') === FALSE, 'cyradm.php writes nothing to /tmp');
check(strpos($src, '/var/www/html') === FALSE, 'cyradm.php loads nothing from the web tree');

$CFG = array('HOST' => 'localhost', 'PORT' => 143, 'ADMIN' => 'cyrus', 'PASS' => 'secret');
$GREET = "* OK [CAPABILITY IMAP4rev1] fake ready\r\n";
$OK = "{TAG} OK done\r\n";

// --- login quoting
$t = new e2_fake_transport(array($GREET, $OK, "* BYE\r\n{TAG} OK bye\r\n"));
$c = new cyradm(array_merge($CFG, array('PASS' => 'pa"ss\\word')), $t);
check($c->imap_login() === TRUE, 'login succeeds on OK');
check(strpos($t->written, "A0001 LOGIN \"cyrus\" \"pa\\\"ss\\\\word\"\r\n") === 0,
    'LOGIN quotes and escapes the password');
$c->imap_logout();
check(strpos($t->written, "A0002 LOGOUT\r\n") !== FALSE, 'LOGOUT sent');

// --- una contraseña de 8 bits va como literal de sincronización
// Admin actuando por un usuario (authzid de SASL PLAIN): no se necesita contraseña de usuario
$t = new e2_fake_transport(array($GREET, $OK, "* BYE\r\n{TAG} OK bye\r\n"));
$c = new cyradm(array_merge($CFG, array('AUTHZ' => 'john@example.com')), $t);
check($c->imap_login() === TRUE, 'proxy login as the admin for a user');
check(strpos($t->written, "A0001 AUTHENTICATE PLAIN ".base64_encode("john@example.com\0cyrus\0".$CFG['PASS'])."\r\n") === 0
    && strpos($t->written, 'LOGIN') === FALSE,
    'proxy login uses AUTHENTICATE PLAIN with authzid, no LOGIN', $t->written);
$t = new e2_fake_transport(array($GREET));
$c = new cyradm(array_merge($CFG, array('AUTHZ' => "john\r\nA9 DELETE x")), $t);
check($c->imap_login() === FALSE && $t->written === '', 'control characters in the authzid refused before sending');

$t = new e2_fake_transport(array($GREET, "+ go ahead\r\n", $OK));
$c = new cyradm(array_merge($CFG, array('PASS' => 'pässwörd')), $t);
check($c->imap_login() === TRUE, 'login with 8-bit password succeeds');
check($t->written === "A0001 LOGIN \"cyrus\" {10}\r\npässwörd\r\n", '8-bit password sent as literal {10}');

// --- una contraseña con CR/LF se rechaza, no se envía nada
$t = new e2_fake_transport(array($GREET, $OK));
$c = new cyradm(array_merge($CFG, array('PASS' => "x\r\nA9 DELETE user/boss")), $t);
check($c->imap_login() === FALSE, 'login refuses a password with CR/LF');
check(strpos($t->written, 'DELETE') === FALSE, 'no injected command written');

// --- mailbox commands
$t = new e2_fake_transport(array($GREET, $OK, $OK, $OK, $OK, $OK, $OK));
$c = new cyradm($CFG, $t);
$c->imap_login();
check($c->createmb('user/john@example.com') === TRUE, 'createmb OK');
check(strpos($t->written, "A0002 CREATE \"user/john@example.com\"\r\n") !== FALSE, 'CREATE quoted');
check($c->setacl('user/john@example.com', 'cyrus', 'lrswipcda') === TRUE, 'setacl OK');
check(strpos($t->written, "A0003 SETACL \"user/john@example.com\" \"cyrus\" \"lrswipcda\"\r\n") !== FALSE, 'SETACL quoted');
check($c->setmbquota('user/john@example.com', '102400') === TRUE, 'setmbquota OK');
check(strpos($t->written, "A0004 SETQUOTA \"user/john@example.com\" (STORAGE 102400)\r\n") !== FALSE, 'SETQUOTA built');
$before = $t->written;
check($c->createmb("user/x\r\nA0099 DELETE \"user/boss\"") === FALSE, 'createmb refuses CR/LF');
check($c->createmb("user/x\ny") === FALSE, 'createmb refuses bare LF');
check($c->createmb("user/x\0") === FALSE, 'createmb refuses NUL');
check($c->createmb('') === FALSE, 'createmb refuses empty name');
check($c->setmbquota('user/x', '10) (STORAGE 1') === FALSE, 'setmbquota refuses non-numeric quota');
check($c->setacl('user/x', 'cyrus', "lrs\r\n") === FALSE, 'setacl refuses bad rights');
check($c->setacl('user/x', "cy\"rus\n", 'lrs') === FALSE, 'setacl refuses CR/LF in identifier');
check($t->written === $before, 'nothing written for refused commands');
check($c->getMessage() != '' && strpos($c->getMessage(), '<') === FALSE, 'error message is plain text');
check($c->deletemb('user/john@example.com') === TRUE, 'deletemb OK');
check(strpos($t->written, "SETACL \"user/john@example.com\" \"cyrus\" \"lrswipcda\"\r\nA0006 DELETE \"user/john@example.com\"\r\n") !== FALSE,
    'deletemb grants admin ACL then DELETE');

// --- respuesta NO
$t = new e2_fake_transport(array($GREET, $OK, "{TAG} NO Mailbox already exists\r\n"));
$c = new cyradm($CFG, $t);
$c->imap_login();
check($c->createmb('user/dup@example.com') === FALSE, 'createmb FALSE on NO');
check(strpos($c->getMessage(), 'Mailbox already exists') !== FALSE, 'NO text in getMessage()');
check(strpos($c->getMessage(), '<') === FALSE, 'no HTML in error message');

// --- quota parsing
$t = new e2_fake_transport(array($GREET, $OK,
    "* QUOTA \"user/john@example.com\" (STORAGE 10 102400)\r\n{TAG} OK done\r\n",
    "{TAG} NO Quota root does not exist\r\n"));
$c = new cyradm($CFG, $t);
$c->imap_login();
$q = $c->getquota('user/john@example.com');
check(is_array($q) && $q['used'] === '10' && $q['qmax'] === '102400', 'getquota parses STORAGE used/max');
$q = $c->getquota('user/none@example.com');
check(is_array($q) && $q['used'] === 'NOT-SET' && $q['qmax'] === 'NOT-SET', 'getquota NOT-SET on NO');

// --- LIST con un nombre de buzón literal, conversión GetFolders heredada
$t = new e2_fake_transport(array($GREET, $OK,
    "* LIST (\\HasNoChildren) \"/\" \"user/john@example.com\"\r\n".
    "* LIST (\\HasNoChildren) \"/\" {25}\r\nuser/john/Spam@example.com\r\n{TAG} OK done\r\n",
    "* LIST (\\HasNoChildren) \"/\" \"user/john@example.com\"\r\n{TAG} OK done\r\n"));
$c = new cyradm($CFG, $t);
$c->imap_login();
$l = $c->listmb('', 'user/john*');
check($l === array('user/john@example.com', 'user/john/Spam@example.com'), 'listmb returns names, literal included');
check(strpos($t->written, "A0002 LIST \"\" \"user/john*\"\r\n") !== FALSE, 'LIST quoted');
$g = $c->GetFolders('user/john');
check($g === array('user/john@example/com'), 'GetFolders keeps the legacy dot-to-slash output');

// --- primitivas de limpieza de spam
$t = new e2_fake_transport(array($GREET, $OK, "* 3 EXISTS\r\n{TAG} OK [READ-WRITE] done\r\n",
    "* SEARCH 3 5 7\r\n{TAG} OK done\r\n", $OK, $OK));
$c = new cyradm($CFG, $t);
$c->imap_login();
check($c->select('user/john/Spam@example.com') === TRUE, 'select OK');
check($c->search_before('01-Nov-2026') === array(3, 5, 7), 'search_before returns UIDs');
check(strpos($t->written, "UID SEARCH BEFORE 01-Nov-2026\r\n") !== FALSE, 'UID SEARCH BEFORE sent');
check($c->store_deleted(array(3, 5, 7)) === TRUE, 'store_deleted OK');
check(strpos($t->written, "UID STORE 3,5,7 +FLAGS.SILENT (\\Deleted)\r\n") !== FALSE, 'UID STORE exact set (no range)');
check($c->expunge() === TRUE, 'expunge OK');
check($c->search_before("01-Nov-2026\r\nA9 LOGOUT") === FALSE, 'search_before refuses a bad date');
check($c->store_deleted(array('3:*')) === FALSE, 'store_deleted refuses non-integer UIDs');

// --- command() heredado: etiqueta reemplazada, CR/LF rechazados
$t = new e2_fake_transport(array($GREET, $OK, $OK));
$c = new cyradm($CFG, $t);
$c->imap_login();
check($c->command('. subscribe Spam') !== FALSE, 'legacy command() OK');
check(strpos($t->written, "A0002 subscribe Spam\r\n") !== FALSE, 'legacy command tag replaced');
check($c->command(". subscribe Spam\r\nA9 DELETE x") === FALSE, 'legacy command refuses CR/LF');

// --- el error de conexión se devuelve, no es fatal
$t = new e2_fake_transport(array(), FALSE);
$c = new cyradm($CFG, $t);
check($c->imap_login() === FALSE, 'login FALSE when connect fails');
check($c->getMessage() != '', 'connect error message set');
check($c->createmb('user/x@example.com') === FALSE, 'commands FALSE when not connected');
$c->imap_logout();
check(TRUE, 'logout without connection does not crash');

// --- socket real a un puerto cerrado: sigue sin haber fatal/advertencia
$c = new cyradm(array_merge($CFG, array('HOST' => '127.0.0.1', 'PORT' => 1)));
check($c->imap_login() === FALSE, 'login FALSE against a closed port');

// --- sin contraseña configurada: no se intenta ninguna conexión, sin alternativa
unset($GLOBALS['CYRUS']);
$t = new e2_fake_transport(array($GREET, $OK));
$c = new cyradm(NULL, $t);
check($c->imap_login() === FALSE && !$t->opened, 'no admin password: login refused without connecting');
$GLOBALS['CYRUS'] = $CFG;
$t = new e2_fake_transport(array($GREET, $OK));
$c = new cyradm(NULL, $t);
check($c->imap_login() === TRUE, 'config taken from $GLOBALS[CYRUS] (web compatibility)');

// --- cyradm_load_config
$tmpd = rtrim(sys_get_temp_dir(), '/').'/e2-cyradm-'.getmypid();
@mkdir($tmpd, 0700);
file_put_contents("$tmpd/tlania.conf", "mysqlrootpwd=x\ncyrususerpwd=s3cr3t\n");
$cfg = cyradm_load_config("$tmpd/tlania.conf");
check(is_array($cfg) && $cfg['PASS'] === 's3cr3t' && $cfg['ADMIN'] === 'cyrus', 'cyradm_load_config reads cyrususerpwd');
file_put_contents("$tmpd/tlania.conf", "mysqlrootpwd=x\n");
check(cyradm_load_config("$tmpd/tlania.conf") === NULL, 'cyradm_load_config NULL without cyrususerpwd');
check(cyradm_load_config("$tmpd/missing.conf") === NULL, 'cyradm_load_config NULL without the file');
e2_rrmdir($tmpd);

check(count($warnings) == 0, 'no PHP warnings/deprecations'.(count($warnings) ? ': '.implode('; ', $warnings) : ''));
finish();
