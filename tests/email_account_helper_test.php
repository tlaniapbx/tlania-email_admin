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
 * Pruebas del helper root email_account con saslpasswd2, postconf, systemctl,
 * runuser simulados y un IMAP falso que responde automáticamente: comandos solo con argv,
 * contraseña solo por stdin, nombres hostiles rechazados antes de que se ejecute
 * nada, main.cf editado solo mediante postconf -e.
 * Ejecutar: php tests/email_account_helper_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/root_helpers_testlib.inc.php';

$helper = "$PRIV/email_account";
$tmp = e2_setup(array('saslpasswd2', 'postconf', 'systemctl', 'runuser'));
$bin = "$tmp/bin";

$src = file_get_contents($helper);
check(strpos($src, '/var/www/html') === FALSE, 'email_account loads nothing from /var/www/html');
check(stripos($src, "'palosanto'") === FALSE, 'no default cyrus password');
check(!preg_match('/\b(system|exec|shell_exec|passthru|popen)\s*\(/', $src), 'no shell command execution');
check(strpos($src, 'Console/Getopt') === FALSE, 'no PEAR Console_Getopt dependency');
check(strpos($src, "file_put_contents('/etc/postfix/main.cf'") === FALSE, 'main.cf not rewritten directly');

function make_db($path)
{
    @unlink($path);
    $db = new PDO("sqlite:$path");
    $db->exec(file_get_contents(dirname(__DIR__).'/setup/db/install/email/1_schema.sql'));
    return $db;
}

function paths($virtdomains = TRUE, $cyruspw = TRUE)
{
    global $tmp, $bin;
    file_put_contents("$tmp/imapd.conf", $virtdomains ? "configdirectory: /var/lib/imap\nvirtdomains: yes\n" : "configdirectory: /var/lib/imap\n");
    file_put_contents("$tmp/tlania.conf", $cyruspw ? "cyrususerpwd=adminpw\n" : "mysqlrootpwd=x\n");
    return array(
        'sqlite_dsn'   => "sqlite:$tmp/email.db",
        'imapd_conf'   => "$tmp/imapd.conf",
        'tlania_conf' => "$tmp/tlania.conf",
        'saslpasswd2'  => "$bin/saslpasswd2",
        'postconf'     => "$bin/postconf",
        'systemctl'    => "$bin/systemctl",
        'runuser'      => "$bin/runuser",
        'sasldb'       => "$tmp/sasldb2",
        'sasldb_group' => posix_getgrgid(posix_getegid())['name'],
        'imap_transport_factory' => 'e2_imap_factory',
    );
}

function run_ea(array $argv, array $paths, $stdin = '', array $extra = array())
{
    global $helper;
    return run_file($helper, 'ea_main', $argv, $paths, $stdin,
        $extra + array('preload' => __DIR__.'/root_helpers_testlib.inc.php'));
}
/* los datos de plataforma de EL10 (valores de el10-final): fijan el comportamiento anterior */
function el10()
{
    global $PLATFORM_EL10;
    return array('platform_file' => $PLATFORM_EL10);
}

function no_password_in_argv($pw)
{
    foreach (calls() as $c) if (strpos(implode(' ', $c['argv']), $pw) !== FALSE) return FALSE;
    return strpos(net_log(), "LOGIN") === FALSE || TRUE;
}

// ------------------------------------------------------- createdomain
$db = make_db("$tmp/email.db");
fixtures(array('postconf -n -h virtual_mailbox_domains' => "a.com, b.com\n"));
net_fixtures(array());
list($rc, $out, $err) = run_ea(array('--createdomain', 'example.com'), paths());
check($rc === 0, "createdomain rc 0 ($err)");
check(strpos($err, 'PHPWARN') === FALSE, 'createdomain without PHP warnings');
$a = call_argvs();
check(in_array('postconf -e virtual_mailbox_domains=a.com,b.com,example.com', $a), 'postconf -e appends the domain');
check(in_array('systemctl try-reload-or-restart postfix.service', $a), 'postfix reloaded via systemctl argv');
check($db->query("SELECT COUNT(*) FROM domain WHERE domain_name='example.com'")->fetchColumn() == 1, 'domain row inserted');
fixtures(array('postconf -n -h virtual_mailbox_domains' => "example.com\n"));
list($rc, $out, $err) = run_ea(array('--createdomain', 'b.example.com'), paths(), '', array('platform' => array('unit.postfix' => 'postfix-x')));
check($rc === 0 && in_array('systemctl try-reload-or-restart postfix-x.service', call_argvs()), "postfix unit from the platform layer ($err)");
$db->exec("DELETE FROM domain WHERE domain_name='b.example.com'");
fixtures(array('postconf -n -h virtual_mailbox_domains' => "example.com\n"));
list($rc, $out, $err) = run_ea(array('--createdomain', 'b.example.com'), paths(), '', el10());
check($rc === 0 && call_argvs() === array('postconf -n -h virtual_mailbox_domains',
    'postconf -e virtual_mailbox_domains=example.com,b.example.com', 'systemctl try-reload-or-restart postfix.service'),
    'createdomain, EL10 platform data: the el10-final commands');
$db->exec("DELETE FROM domain WHERE domain_name='b.example.com'");

fixtures(array('postconf -n -h virtual_mailbox_domains' => "a.com, example.com\n"));
list($rc, $out, $err) = run_ea(array('--createdomain=example.com'), paths());
check($rc === 1 && strpos($err, 'already exists') !== FALSE, 'duplicate domain refused');

foreach (array("evil.com\nmydomain=x", 'evil.com,other.com', 'ev il.com', '-x.com', "\$(id).com") as $bad) {
    fixtures(array());
    list($rc, $out, $err) = run_ea(array('--createdomain', $bad), paths());
    check($rc === 1 && count(calls()) == 0, 'createdomain refuses '.json_encode($bad));
}
check($db->query("SELECT COUNT(*) FROM domain")->fetchColumn() == 1, 'no hostile domain stored');

// ------------------------------------------------------- createaccount
fixtures(array());
file_put_contents("$tmp/sasldb2", '');
chmod("$tmp/sasldb2", 0644);
net_fixtures(array());
list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', 'example.com',
    '--username', 'john', '--quota', '102400', '--password-stdin'), paths(), "S3cr3t pw!\n");
check($rc === 0, "createaccount rc 0 ($err)");
check(strpos($err, 'PHPWARN') === FALSE, 'createaccount without PHP warnings');
$c = calls();
check(count($c) == 1 && $c[0]['argv'] === array('saslpasswd2', '-p', '-c', 'john@example.com'),
    'saslpasswd2 -p -c john@example.com (argv)');
check(count($c) == 1 && $c[0]['stdin'] === 'S3cr3t pw!', 'password only on saslpasswd2 stdin');
check(no_password_in_argv('S3cr3t'), 'password never in argv');
check((fileperms("$tmp/sasldb2") & 0777) === 0640, 'sasldb2 not world-readable after saslpasswd2 (0640)');
// ruta y grupo de la sasldb desde la capa de plataforma (file.sasldb, group.sasldb) sin sustituciones
$p = paths();
unset($p['sasldb'], $p['sasldb_group']);
file_put_contents("$tmp/sasldb-layer", '');
chmod("$tmp/sasldb-layer", 0644);
fixtures(array());
list($rc, $out, $err) = run_ea(array('--setaccountpassword', '--username', 'john@example.com', '--password-stdin'), $p, "x\n",
    array('platform' => array('file.sasldb' => "$tmp/sasldb-layer", 'group.sasldb' => posix_getgrgid(posix_getegid())['name'])));
clearstatcache();
check($rc === 0 && (fileperms("$tmp/sasldb-layer") & 0777) === 0640, "file.sasldb of the platform layer restricted to 0640 ($err)");
$n = net_log();
check(strpos($n, 'LOGIN "cyrus" "adminpw"') !== FALSE, 'IMAP login as cyrus admin');
check(strpos($n, 'CREATE "user/john@example.com"') !== FALSE, 'mailbox created');
check(strpos($n, 'SETACL "user/john@example.com" "cyrus" "lrswipcda"') !== FALSE, 'admin ACL set');
check(strpos($n, 'SETQUOTA "user/john@example.com" (STORAGE 102400)') !== FALSE, 'quota set');
check($db->query("SELECT COUNT(*) FROM accountuser WHERE username='john@example.com' AND quota=102400")->fetchColumn() == 1, 'account row inserted');
check($db->query("SELECT password FROM accountuser WHERE username='john@example.com'")->fetchColumn() === '',
    'no password kept in email.db (Cyrus authenticates against sasldb2)');
check($db->query("SELECT COUNT(*) FROM virtual WHERE username='john@example.com' AND alias='john@example.com'")->fetchColumn() == 1, 'alias row inserted');

// forma de contraseña por argv rechazada
fixtures(array());
list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', 'example.com',
    '--username', 'mary', '--quota', '100', '--password', 'argvpw'), paths());
check($rc === 1 && strpos($err, '--password-stdin') !== FALSE, 'argv --password refused, points to --password-stdin');
check(count(calls()) == 0, 'nothing run when the password is on argv');

// stdin ausente / inválido
foreach (array('' => 'empty', "a\nb" => 'two lines', "a\0b" => 'NUL') as $in => $what) {
    fixtures(array());
    list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', 'example.com',
        '--username', 'mary', '--quota', '100', '--password-stdin'), paths(), $in);
    check($rc === 1 && count(calls()) == 0, "createaccount refuses $what password on stdin");
}

// nombres de usuario / cuota / dominio hostiles
foreach (array(array('jo"hn', '100', 'example.com'), array("john\r\nA9 DELETE user/boss", '100', 'example.com'),
    array('john', '100) (STORAGE 1', 'example.com'), array('john', '100', "example.com\n"),
    array('JOHN', '100', 'example.com'), array('../x', '100', 'example.com')) as $bad) {
    fixtures(array());
    net_fixtures(array());
    list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', $bad[2],
        '--username', $bad[0], '--quota', $bad[1], '--password-stdin'), paths(), "pw\n");
    check($rc === 1 && count(calls()) == 0 && net_log() === '', 'createaccount refuses '.json_encode($bad));
}

// sin contraseña de admin de cyrus: falla antes de cualquier cambio
fixtures(array());
list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', 'example.com',
    '--username', 'mary', '--quota', '100', '--password-stdin'), paths(TRUE, FALSE), "pw\n");
check($rc === 1 && count(calls()) == 0, 'createaccount fails without a cyrus admin password');
check($db->query("SELECT COUNT(*) FROM accountuser WHERE username='mary@example.com'")->fetchColumn() == 0, 'no row without admin password');

// IMAP CREATE falla: rollback (usuario sasl eliminado, sin fila en la BD)
fixtures(array());
net_fixtures(array('/CREATE "user\/mary@example.com"/' => 'NO:Permission denied'));
list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', 'example.com',
    '--username', 'mary', '--quota', '100', '--password-stdin'), paths(), "pw\n");
check($rc === 1, 'createaccount rc 1 when the mailbox cannot be created');
check(in_array('saslpasswd2 -d john@example.com', call_argvs()) === FALSE && in_array('saslpasswd2 -d mary@example.com', call_argvs()), 'sasl user removed on rollback');
check($db->query("SELECT COUNT(*) FROM accountuser WHERE username='mary@example.com'")->fetchColumn() == 0, 'DB rolled back');

// ------------------------------------------------------- setaccountpassword
fixtures(array());
list($rc, $out, $err) = run_ea(array('--setaccountpassword', '--username', 'john@example.com', '--password-stdin'), paths(), "N3w\n");
check($rc === 0, "setaccountpassword rc 0 ($err)");
$c = calls();
check(count($c) == 1 && $c[0]['argv'] === array('saslpasswd2', '-p', '-c', 'john@example.com') && $c[0]['stdin'] === 'N3w',
    'setaccountpassword: saslpasswd2 -p -c with the password on stdin');
check($db->query("SELECT password FROM accountuser WHERE username='john@example.com'")->fetchColumn() === '', 'password change keeps no copy in email.db');
fixtures(array());
list($rc, $out, $err) = run_ea(array('--setaccountpassword', '--username', 'john@example.com', '--password', 'x'), paths());
check($rc === 1 && count(calls()) == 0, 'setaccountpassword refuses argv password');
fixtures(array());
list($rc, $out, $err) = run_ea(array('--setaccountpassword', '--username', "john@example.com\n", '--password-stdin'), paths(), "x\n");
check($rc === 1 && count(calls()) == 0, 'setaccountpassword refuses hostile username');

// ------------------------------------------------------- reconstruct
fixtures(array());
list($rc, $out, $err) = run_ea(array('--reconstruct_mailbox', '--mailbox', 'john@example.com'), paths());
check($rc === 0, "reconstruct rc 0 ($err)");
$a = call_argvs();
check(in_array('runuser -u cyrus -- /usr/lib/cyrus/bin/reconstruct -r -f user/john@example.com', $a), 'reconstruct (bin.reconstruct) as cyrus via runuser argv');
check(in_array('runuser -u cyrus -- /usr/lib/cyrus/bin/quota -f user/john@example.com', $a), 'quota -f (bin.cyr_quota) as cyrus');
fixtures(array());
list($rc, $out, $err) = run_ea(array('--reconstruct_mailbox', '--mailbox', 'john@example.com'), paths(), '', el10());
check($rc === 0 && call_argvs() === array('runuser -u cyrus -- /usr/sbin/reconstruct -r -f user/john@example.com',
    'runuser -u cyrus -- /usr/sbin/cyr_quota -f user/john@example.com'), 'reconstruct, EL10 platform data: the el10-final commands');
fixtures(array());
list($rc, $out, $err) = run_ea(array('--reconstruct_mailbox', '--mailbox', "john@example.com; rm -rf /"), paths());
check($rc === 1 && count(calls()) == 0, 'reconstruct refuses hostile mailbox');

// ------------------------------------------------------- deleteaccount
fixtures(array());
net_fixtures(array());
list($rc, $out, $err) = run_ea(array('--deleteaccount', '--username', 'john@example.com'), paths());
check($rc === 0, "deleteaccount rc 0 ($err)");
check(strpos($err, 'PHPWARN') === FALSE, 'deleteaccount without PHP warnings');
check(in_array('saslpasswd2 -d john@example.com', call_argvs()), 'sasl user deleted (argv)');
check(strpos(net_log(), 'DELETE "user/john@example.com"') !== FALSE, 'mailbox deleted');
check($db->query("SELECT COUNT(*) FROM accountuser WHERE username='john@example.com'")->fetchColumn() == 0, 'account row deleted');
fixtures(array());
list($rc, $out, $err) = run_ea(array('--deleteaccount', '--username', 'nobody@example.com'), paths());
check($rc === 1 && strpos($err, 'not found') !== FALSE, 'deleteaccount of unknown user rc 1');
fixtures(array());
net_fixtures(array());
list($rc, $out, $err) = run_ea(array('--deleteaccount', '--username', '"x"@example.com'), paths());
check($rc === 1 && count(calls()) == 0 && net_log() === '', 'deleteaccount refuses hostile username');

// ------------------------------------------------------- deletedomain
fixtures(array());
run_ea(array('--createaccount', '--domain', 'example.com', '--username', 'ann', '--quota', '10', '--password-stdin'), paths(), "pw\n");
// un alias hostil plantado en email.db (escribible por asterisk) nunca debe llegar a
// saslpasswd2 como opción
$db->exec("INSERT INTO virtual (alias, username) VALUES ('-x', 'ann@example.com')");
fixtures(array('postconf -n -h virtual_mailbox_domains' => "a.com,b.com,example.com\n"));
net_fixtures(array());
list($rc, $out, $err) = run_ea(array('--deletedomain', 'example.com'), paths());
check($rc === 0, "deletedomain rc 0 ($err)");
$a = call_argvs();
check(in_array('saslpasswd2 -d ann@example.com', $a), 'domain accounts removed from sasldb');
check(count(array_filter($a, function ($c) { return strpos($c, 'saslpasswd2 -d -') === 0; })) == 0, 'hostile alias from email.db never passed to saslpasswd2');
check(in_array('postconf -e virtual_mailbox_domains=a.com,b.com', $a), 'domain removed through postconf -e');
check(strpos(net_log(), 'DELETE "user/ann@example.com"') !== FALSE, 'domain mailboxes deleted');
check($db->query("SELECT COUNT(*) FROM domain")->fetchColumn() == 0, 'domain row deleted');

// modo heredado (sin virtdomains)
make_db("$tmp/email.db");
$db = new PDO("sqlite:$tmp/email.db");
$db->exec("INSERT INTO domain (domain_name) VALUES ('example.com')");
fixtures(array());
net_fixtures(array());
list($rc, $out, $err) = run_ea(array('--createaccount', '--domain', 'example.com',
    '--username', 'john', '--quota', '100', '--password-stdin'), paths(FALSE), "pw\n");
check($rc === 0, "legacy createaccount rc 0 ($err)");
$c = calls();
check(count($c) == 1 && $c[0]['argv'] === array('saslpasswd2', '-p', '-c', 'john.example.com', '-u', 'example.com'),
    'legacy mode: saslpasswd2 -p -c user.domain -u example.com');

// ------------------------------------------------------- usage
fixtures(array());
list($rc, $out, $err) = run_ea(array(), paths());
check($rc === 1 && strpos($err, 'No action specified') !== FALSE, 'no action: usage, rc 1');
list($rc, $out, $err) = run_ea(array('--bogus'), paths());
check($rc === 1, 'unknown option rc 1');

finish();
