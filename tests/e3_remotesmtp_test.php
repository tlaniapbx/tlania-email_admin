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
 * helper remotesmtp: valores validados con reglas ancladas, la
 * contraseña solo por stdin, main.cf modificado con argv de "postconf -e", credenciales
 * SASL en sasl/passwd (0600) + "postmap lmdb:", postfix recargado
 * con argv de systemctl, base de datos revertida ante un fallo.
 * Ejecutar: php tests/e3_remotesmtp_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/e3_lib.inc.php';

$etc = "$E3_TMP/etc/postfix";
mkdir($etc, 0755, TRUE);
$db = "$E3_TMP/email.db";

function fresh_db($db)
{
    @unlink($db);
    $c = new PDO("sqlite:$db");
    $c->exec('CREATE TABLE email_relay (id INTEGER PRIMARY KEY, name varchar(150), value varchar(150))');
    $c->exec("INSERT INTO email_relay (name, value) VALUES ('relayhost', 'old.example.com'), ('status', 'on')");
}
function db_rows($db)
{
    $c = new PDO("sqlite:$db");
    $r = array();
    foreach ($c->query('SELECT name, value FROM email_relay') as $row) $r[$row['name']] = $row['value'];
    return $r;
}

$paths = array(
    'validate_lib'    => $E3_VALIDATE_LIB,
    'email_db'        => $db,
    'postconf'        => "$E3_BIN/postconf",
    'postmap'         => "$E3_BIN/postmap",
    'systemctl'       => "$E3_BIN/systemctl",
    'sasl_dir'        => "$etc/sasl",
);

function rs($args, $stdin = '', $env = array())
{
    global $paths;
    e3_reset_calls();
    return run_helper('remotesmtp', 'rs_main', $args, $paths, $stdin, $env);
}

/** Los ajustes de "postconf -e" como clave => valor. */
function postconf_settings()
{
    $r = array();
    foreach (e3_calls_of('postconf') as $c) {
        if (!isset($c['argv'][1]) || $c['argv'][1] !== '-e') continue;
        foreach (array_slice($c['argv'], 2) as $kv) {
            list($k, $v) = explode('=', $kv, 2);
            $r[$k] = $v;
        }
    }
    return $r;
}

function no_newline_in_argv()
{
    foreach (e3_calls() as $c) foreach ($c['argv'] as $a) if (strpbrk($a, "\r\n") !== FALSE) return FALSE;
    return TRUE;
}

function argv_contains($needle)
{
    foreach (e3_calls() as $c) foreach ($c['argv'] as $a) if (strpos($a, $needle) !== FALSE) return TRUE;
    return FALSE;
}

// habilitar relay con auth + TLS
fresh_db($db);
$secret = 'S3cret pass!';
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--password-stdin', '--tls'), "$secret\n");
check($rc === 0, "enable with auth and TLS succeeds (rc=$rc, err=".trim($err).")");
check(strpos($err, 'PHPWARN') === FALSE, 'no PHP warnings or notices');
check(!argv_contains('S3cret'), 'the password never appears in any argv');
$pm = e3_calls_of('postmap');
check(count($pm) == 1 && $pm[0]['argv'] === array('postmap', "lmdb:$etc/sasl/passwd"), 'postmap lmdb:/etc/postfix/sasl/passwd as argv');
check(count($pm) == 1 && ($pm[0]['umask'] & 077) == 077, 'postmap runs with a private umask');
check(@file_get_contents("$etc/sasl/passwd") === "smtp.example.com:587 bob@example.com:$secret\n", 'sasl/passwd holds relay:port user:password');
clearstatcache();
check((fileperms("$etc/sasl/passwd") & 0777) === 0600, 'sasl/passwd is 0600');
check((fileperms("$etc/sasl") & 0777) === 0700, 'sasl directory is 0700');
check((fileperms("$etc/sasl/passwd.lmdb") & 0777) === 0600, 'sasl/passwd.lmdb is 0600');
$s = postconf_settings();
check(isset($s['relayhost']) && $s['relayhost'] === 'smtp.example.com:587', 'postconf -e relayhost=host:port');
check(isset($s['smtp_sasl_auth_enable']) && $s['smtp_sasl_auth_enable'] === 'yes', 'SASL auth enabled');
check(isset($s['smtp_sasl_password_maps']) && $s['smtp_sasl_password_maps'] === "lmdb:$etc/sasl/passwd", 'password map is lmdb:');
check(isset($s['smtp_tls_security_level']) && $s['smtp_tls_security_level'] === 'encrypt', 'TLS required (smtp_tls_security_level=encrypt)');
check(!isset($s['smtp_use_tls']), 'obsolete smtp_use_tls is not set');
$x = array_values(array_filter(e3_calls_of('postconf'), function ($c) { return $c['argv'][1] === '-X'; }));
check(count($x) == 1 && $x[0]['argv'] === array('postconf', '-X', 'smtp_use_tls'), 'obsolete smtp_use_tls removed with postconf -X');
check(isset($s['smtp_tls_CAfile']) && $s['smtp_tls_CAfile'] === '/etc/ssl/certs/ca-certificates.crt',
    'TLS on: smtp_tls_CAfile is the Debian system CA bundle');
check(count(e3_calls_of('make-dummy-cert')) == 0 && !file_exists("$etc/tls"), 'TLS on: no self-signed certificate is generated');
$sc = e3_calls_of('systemctl');
check(count($sc) == 1 && $sc[0]['argv'] === array('systemctl', 'reload-or-restart', 'postfix.service'), 'postfix reloaded with systemctl argv');
$rows = db_rows($db);
check($rows['relayhost'] === 'smtp.example.com' && $rows['port'] === '587' && $rows['user'] === 'bob@example.com'
    && $rows['status'] === 'on' && $rows['autentification'] === 'on', 'email.db holds the new configuration');
check(no_newline_in_argv(), 'no argv value contains a newline');
check($rows['password'] === '', 'email.db keeps no copy of the relay password (only sasl/passwd, root 0600)');

// --keep-password: mismo usuario, se reutiliza la contraseña que ya está en sasl/passwd
e3_reset_calls();
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp2.example.com', '--port', '465',
    '--user', 'bob@example.com', '--keep-password', '--tls'));
check($rc === 0 && @file_get_contents("$etc/sasl/passwd") === "smtp2.example.com:465 bob@example.com:$secret\n",
    '--keep-password reuses the stored password for the same user (new relay/port)', trim($err));
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp2.example.com', '--user', 'other@example.com', '--keep-password'));
check($rc === 1 && strpos($err, 'no stored password') !== FALSE
    && @file_get_contents("$etc/sasl/passwd") === "smtp2.example.com:465 bob@example.com:$secret\n",
    '--keep-password for another user is refused, nothing changed');
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp2.example.com', '--user', 'bob@example.com', '--keep-password', '--password-stdin'), "x\n");
check($rc === 1, '--keep-password and --password-stdin together are refused');

// Una segunda ejecución conserva el mismo paquete de autoridades
list($rc) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--password-stdin', '--tls'), $secret);
$s = postconf_settings();
check($rc === 0 && $s['smtp_tls_CAfile'] === '/etc/ssl/certs/ca-certificates.crt', 'second TLS run keeps the system CA bundle');

// ------------------------------------------------ disable
fresh_db($db);
list($rc, $out, $err) = rs(array('--relay', '', '--port', '25'));
check($rc === 0, 'disable succeeds (rc='.$rc.', err='.trim($err).')');
$s = postconf_settings();
check(isset($s['relayhost']) && $s['relayhost'] === '' && $s['smtp_sasl_auth_enable'] === 'no' && $s['smtp_sasl_password_maps'] === '', 'disable clears relayhost and SASL');
clearstatcache();
check(!file_exists("$etc/sasl/passwd") && !file_exists("$etc/sasl/passwd.lmdb"),
    'disable removes sasl/passwd and its lmdb map (no relay credential left on disk)');
check(count(e3_calls_of('postmap')) == 0, 'disable runs no postmap');
check($s['smtp_tls_CAfile'] === '' && $s['smtp_tls_security_level'] === 'may',
    'disable leaves the previous TLS settings (empty smtp_tls_CAfile, security level may)');
check(db_rows($db)['status'] === 'off', 'status off in email.db');

// enable -> disable (como lo envía la página: mismo usuario, --keep-password) -> enable
fresh_db($db);
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--password-stdin', '--tls'), "$secret\n");
check($rc === 0 && @file_get_contents("$etc/sasl/passwd") === "smtp.example.com:587 bob@example.com:$secret\n",
    'cycle: enable writes the credentials', trim($err));
file_put_contents("$etc/sasl/passwd.db", 'legacy hash map');
list($rc, $out, $err) = rs(array('--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--keep-password', '--tls'));
clearstatcache();
check($rc === 0 && !file_exists("$etc/sasl/passwd") && !file_exists("$etc/sasl/passwd.lmdb")
    && !file_exists("$etc/sasl/passwd.db"),
    'cycle: disable with a stored user removes sasl/passwd, passwd.lmdb and a legacy passwd.db', trim($err));
$s = postconf_settings();
check($s['relayhost'] === '' && $s['smtp_sasl_password_maps'] === '', 'cycle: disable clears relayhost and the password map');
$rows = db_rows($db);
check($rows['status'] === 'off' && $rows['user'] === 'bob@example.com' && $rows['password'] === '',
    'cycle: email.db keeps the user, status off, no password');
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--keep-password'));
check($rc === 1 && strpos($err, 'ERR: no stored password') !== FALSE && !file_exists("$etc/sasl/passwd"),
    'cycle: after disable the password is no longer stored, --keep-password is refused');
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--password-stdin', '--tls'), "$secret\n");
clearstatcache();
check($rc === 0 && @file_get_contents("$etc/sasl/passwd") === "smtp.example.com:587 bob@example.com:$secret\n",
    'cycle: enable again recreates sasl/passwd', trim($err));
check((fileperms("$etc/sasl/passwd") & 0777) === 0600 && fileowner("$etc/sasl/passwd") === getmyuid(),
    'cycle: recreated sasl/passwd is 0600 and owned by the helper user');
check((fileperms("$etc/sasl/passwd.lmdb") & 0777) === 0600 && fileowner("$etc/sasl/passwd.lmdb") === getmyuid(),
    'cycle: recreated sasl/passwd.lmdb is 0600 and owned by the helper user');
check((fileperms("$etc/sasl") & 0777) === 0700, 'cycle: sasl directory stays 0700');
$s = postconf_settings();
check($s['smtp_sasl_password_maps'] === "lmdb:$etc/sasl/passwd", 'cycle: enable again sets the password map');

// habilitar sin autenticación conserva el comportamiento previo: sasl/passwd vacío
fresh_db($db);
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '25'));
check($rc === 0 && @file_get_contents("$etc/sasl/passwd") === '' && count(e3_calls_of('postmap')) == 1,
    'enable without auth still writes an empty sasl/passwd and runs postmap', trim($err));

// un fallo al borrar las credenciales se informa
fresh_db($db);
list($rc) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--password-stdin'), "$secret\n");
unlink("$etc/sasl/passwd.lmdb");
mkdir("$etc/sasl/passwd.lmdb/x", 0700, TRUE);   // un directorio: unlink() falla incluso como root
list($rc, $out, $err) = rs(array('--relay', '', '--port', '25'));
check($rc === 1 && strpos($err, 'ERR: failed to remove') !== FALSE && strpos($err, 'passwd.lmdb') !== FALSE,
    'a failure to remove the credentials is reported (rc=1, ERR on stderr)');
check(strpos($err, 'PHPWARN') === FALSE, 'removal failure raises no PHP warning');
$s = postconf_settings();
check($s['relayhost'] === '' && $s['smtp_sasl_password_maps'] === '' && db_rows($db)['status'] === 'off',
    'on a removal failure Postfix and email.db are still switched off');
e3_rrmdir("$etc/sasl/passwd.lmdb");

// ------------------------------------------------ hostile input
list($rc) = rs(array('--relay', '', '--port', '25'));
check($rc === 0 && !file_exists("$etc/sasl/passwd"), 'disable before the hostile cases leaves no sasl/passwd');
fresh_db($db);
$hostile = array(
    'relay with newline'   => array(array('--enableremote', '--relay', "evil.example.com\nrelayhost = attacker.example.com", '--port', '25'), ''),
    'relay with spaces'    => array(array('--enableremote', '--relay', 'evil.example.com smtpd_x=1', '--port', '25'), ''),
    'relay with a port'    => array(array('--enableremote', '--relay', 'evil.example.com:26', '--port', '25'), ''),
    'user with newline'    => array(array('--enableremote', '--relay', 'smtp.example.com', '--user', "bob\nsmtp.other:25 a", '--password-stdin'), 'pw'),
    'user with colon'      => array(array('--enableremote', '--relay', 'smtp.example.com', '--user', 'bob:x', '--password-stdin'), 'pw'),
    'password with newline'=> array(array('--enableremote', '--relay', 'smtp.example.com', '--user', 'bob', '--password-stdin'), "pw\nsmtp.other:25 a:b\n"),
    'port out of range'    => array(array('--enableremote', '--relay', 'smtp.example.com', '--port', '70000'), ''),
    'port not numeric'     => array(array('--enableremote', '--relay', 'smtp.example.com', '--port', '25;x'), ''),
    'enable without relay' => array(array('--enableremote', '--port', '25'), ''),
    'user without password'=> array(array('--enableremote', '--relay', 'smtp.example.com', '--user', 'bob'), ''),
    'unknown option'       => array(array('--relay', 'smtp.example.com', '--evil'), ''),
);
foreach ($hostile as $name => $case) {
    list($rc, $out, $err) = rs($case[0], $case[1]);
    check($rc !== 0 && strpos($err, 'ERR: ') !== FALSE, "$name is refused");
    check(count(e3_calls()) == 0, "$name runs no program");
}
clearstatcache();
check(!file_exists("$etc/sasl/passwd"), 'refused input leaves sasl/passwd untouched (not created)');
check(db_rows($db) === array('relayhost' => 'old.example.com', 'status' => 'on'), 'refused input leaves email.db untouched');

// La contraseña nunca se acepta en la línea de comandos
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--user', 'bob', '--pass', 'secret'));
check($rc !== 0 && strpos($err, 'password-stdin') !== FALSE && count(e3_calls()) == 0, '--pass is refused');
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--user', 'bob', '--pass=secret'));
check($rc !== 0 && count(e3_calls()) == 0, '--pass=VALUE is refused');

// un fallo revierte la base de datos
fresh_db($db);
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '25'), '', array('STUB_FAIL' => 'postconf'));
check($rc === 1 && strpos($err, 'ERR: failed to update main.cf') !== FALSE, 'postconf failure is reported');
check(db_rows($db) === array('relayhost' => 'old.example.com', 'status' => 'on'), 'postconf failure rolls email.db back');
check(count(e3_calls_of('systemctl')) == 0, 'no reload after a failure');

// El directorio sasl no debe ser un enlace simbólico
fresh_db($db);
e3_rrmdir("$etc/sasl");
mkdir("$E3_TMP/elsewhere", 0700);
symlink("$E3_TMP/elsewhere", "$etc/sasl");
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--user', 'bob', '--password-stdin'), 'pw');
check($rc === 1 && !file_exists("$E3_TMP/elsewhere/passwd"), 'a symlinked sasl directory is refused');
unlink("$etc/sasl");

finish();
