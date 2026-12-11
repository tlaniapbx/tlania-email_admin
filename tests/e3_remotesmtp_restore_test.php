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
 * A7G-01: habilitar y luego deshabilitar SMTP remoto devuelve los parámetros de
 * Postfix que maneja el helper remotesmtp al estado que tenían antes de habilitar
 * (misma salida de "postconf -n"). Se usa un postconf simulado con estado: guarda
 * main.cf como líneas "parámetro = valor" y entiende -e, -X y -n.
 * Ejecutar: php tests/e3_remotesmtp_restore_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/e3_lib.inc.php';

$etc = "$E3_TMP/etc/postfix";
mkdir($etc, 0755, TRUE);
$db = "$E3_TMP/email.db";
$maincf = "$etc/main.cf";
$CA = '/etc/ssl/certs/ca-certificates.crt';

// postconf con estado sobre $maincf (el orden de "postconf -n" es alfabético, como el real)
file_put_contents("$E3_TMP/postconf_state.php", <<<'PCONF'
<?php
$file = getenv('FAKE_MAINCF');
$args = array_slice($argv, 1);
file_put_contents(getenv('STUB_LOG'), json_encode(array('argv' => array_merge(array('postconf'), $args), 'stdin' => '', 'umask' => umask()))."\n", FILE_APPEND);
$cf = array();
foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : array() as $l)
    if (preg_match('/^([A-Za-z0-9_]+) = ?(.*)$/', $l, $m)) $cf[$m[1]] = $m[2];
$op = array_shift($args);
if ($op === '-e') {
    foreach ($args as $kv) { list($k, $v) = explode('=', $kv, 2); $cf[trim($k)] = trim($v); }
} elseif ($op === '-X') {
    foreach ($args as $k) unset($cf[$k]);
} elseif ($op === '-n') {
    ksort($cf);
    foreach ($cf as $k => $v) if (!$args || in_array($k, $args, TRUE)) echo "$k = $v\n";
    exit(0);
} else {
    fwrite(STDERR, "fake postconf: unsupported $op\n");
    exit(1);
}
$out = '';
foreach ($cf as $k => $v) $out .= "$k = $v\n";
file_put_contents($file, $out);
exit(0);
PCONF
);
file_put_contents("$E3_TMP/postconf_state",
    "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' '.escapeshellarg("$E3_TMP/postconf_state.php")." \"\$@\"\n");
chmod("$E3_TMP/postconf_state", 0755);

$paths = array(
    'validate_lib'    => $E3_VALIDATE_LIB,
    'email_db'        => $db,
    'postconf'        => "$E3_TMP/postconf_state",
    'postmap'         => "$E3_BIN/postmap",
    'systemctl'       => "$E3_BIN/systemctl",
    'sasl_dir'        => "$etc/sasl",
    'root_uid'        => getmyuid(),
);

function fresh_db($db)
{
    @unlink($db);
    $c = new PDO("sqlite:$db");
    $c->exec('CREATE TABLE email_relay (id INTEGER PRIMARY KEY, name varchar(150), value varchar(150))');
}

function rs($args, $stdin = '')
{
    global $paths, $maincf;
    e3_reset_calls();
    return run_helper('remotesmtp', 'rs_main', $args, $paths, $stdin, array('FAKE_MAINCF' => $maincf));
}

/** Salida de "postconf -n" del main.cf simulado. */
function postconf_n()
{
    global $maincf;
    $cf = array();
    foreach (file($maincf, FILE_IGNORE_NEW_LINES) as $l) {
        list($k, $v) = explode(' = ', $l, 2);
        $cf[$k] = $v;
    }
    ksort($cf);
    $r = '';
    foreach ($cf as $k => $v) $r .= "$k = $v\n";
    return $r;
}

function set_maincf(array $cf)
{
    global $maincf;
    $s = '';
    foreach ($cf as $k => $v) $s .= "$k = $v\n";
    file_put_contents($maincf, $s);
}

/** Compara dos salidas de "postconf -n"; si difieren, las muestra. */
function same_postconf($expected, $actual)
{
    if ($expected === $actual) return TRUE;
    echo "--- expected\n$expected--- actual\n$actual";
    return FALSE;
}

/** Archivos del directorio sasl distintos de smtpd.conf. */
function sasl_files()
{
    global $etc;
    return array_values(array_diff(e3_tree("$etc/sasl"), array('smtpd.conf')));
}

// main.cf de fábrica de Debian 13 con los ajustes de Tlania (los parámetros de TLS saliente
// que trae Debian) más un valor que el administrador cambió a mano (smtpd_tls_loglevel = 1)
$factory = array(
    'mynetworks'               => '/etc/postfix/network_table',
    'relayhost'                => '',
    'smtp_tls_CAfile'          => $CA,
    'smtp_tls_security_level'  => 'may',
    'smtpd_tls_security_level' => 'may',
    'virtual_transport'        => 'lmtp:unix:/run/cyrus/socket/lmtp',
);
$secret = 'S3cret pass!';
$enable587 = array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--password-stdin', '--tls');
// así lo envía la página al deshabilitar: mismo relay y usuario, --keep-password
$disablePage = array('--relay', 'smtp.example.com', '--port', '587', '--user', 'bob@example.com', '--keep-password', '--tls');

// ------------------------------------------------ 1. se restaura el estado registrado al habilitar
fresh_db($db);
set_maincf($factory + array('smtpd_tls_loglevel' => '1'));
$before = postconf_n();
list($rc, $out, $err) = rs($enable587, "$secret\n");
check($rc === 0 && strpos(postconf_n(), 'relayhost = smtp.example.com:587') !== FALSE,
    'A7G-01: enable writes the relay to main.cf', trim($err));
$files = sasl_files();
$record = '';
foreach ($files as $f) if ($f !== 'passwd' && $f !== 'passwd.lmdb') $record = "$etc/sasl/$f";
clearstatcache();
check($record !== '' && (fileperms($record) & 0777) === 0600,
    'A7G-01: enable records the previous Postfix values in a private (0600) file next to sasl/passwd');
check($record !== '' && strpos((string)file_get_contents($record), 'S3cret') === FALSE
    && strpos((string)file_get_contents($record), 'bob@example.com') === FALSE,
    'A7G-01: the record holds no credential');
// un segundo guardado con el relay activo no reemplaza el registro
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp2.example.com', '--port', '465',
    '--user', 'bob@example.com', '--keep-password', '--tls'));
check($rc === 0 && strpos(postconf_n(), 'smtp_tls_wrappermode = yes') !== FALSE,
    'A7G-01: a second save while enabled (port 465) still sets the wrapper mode', trim($err));
list($rc, $out, $err) = rs(array('--relay', 'smtp2.example.com', '--port', '465', '--user', 'bob@example.com', '--keep-password', '--tls'));
$after = postconf_n();
check($rc === 0 && same_postconf($before, $after),
    'A7G-01: enable -> disable restores the exact previous postconf -n (set and values)', trim($err));
check(strpos($after, "smtp_tls_CAfile = $CA\n") !== FALSE, 'A7G-01: smtp_tls_CAfile keeps the factory CA bundle after disable');
check(sasl_files() === array(), 'A7G-01: disable removes sasl/passwd, its map and the record (no credential left on disk)');

// el ciclo se puede repetir: el nuevo registro parte del estado restaurado
list($rc) = rs($enable587, "$secret\n");
list($rc2, $out, $err) = rs($disablePage);
check($rc === 0 && $rc2 === 0 && postconf_n() === $before, 'A7G-01: a second enable -> disable cycle restores the same state', trim($err));

// ------------------------------------------------ 2. sin registro (habilitado por una versión anterior)
fresh_db($db);
e3_rrmdir("$etc/sasl");
mkdir("$etc/sasl", 0755);
file_put_contents("$etc/sasl/passwd", "smtp.example.com:587 bob@example.com:$secret\n");
file_put_contents("$etc/sasl/passwd.lmdb", 'lmdb');
// lo que dejaba la versión anterior con el relay activo (auth + TLS, 587)
set_maincf(array_merge($factory, array(
    'relayhost'                    => 'smtp.example.com:587',
    'smtp_sasl_auth_enable'        => 'yes',
    'smtp_sasl_password_maps'      => "lmdb:$etc/sasl/passwd",
    'smtp_sasl_security_options'   => 'noanonymous',
    'broken_sasl_auth_clients'     => 'yes',
    'smtpd_tls_auth_only'          => 'no',
    'smtp_tls_security_level'      => 'encrypt',
    'smtp_tls_note_starttls_offer' => 'yes',
    'smtpd_tls_loglevel'           => '2',
    'smtpd_tls_received_header'    => 'yes',
)));
ksort($factory);
$factoryN = '';
foreach ($factory as $k => $v) $factoryN .= "$k = $v\n";
// volver a guardar con el relay activo no registra los valores del relay como "anteriores"
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '587',
    '--user', 'bob@example.com', '--keep-password', '--tls'));
check($rc === 0, 'A7G-01: re-saving a relay enabled by an older version succeeds', trim($err));
list($rc, $out, $err) = rs($disablePage);
$after = postconf_n();
check($rc === 0 && same_postconf($factoryN, $after),
    'A7G-01: without a record, disable falls back to the package factory values', trim($err));
check(sasl_files() === array(), 'A7G-01: without a record, disable still removes the credentials');

// ------------------------------------------------ 3. comportamientos previos
fresh_db($db);
set_maincf($factory);
list($rc, $out, $err) = rs(array('--enableremote', '--relay', 'smtp.example.com', '--port', '465',
    '--user', 'bob@example.com', '--password-stdin', '--tls'), "$secret\n");
$n = postconf_n();
check($rc === 0 && strpos($n, "smtp_tls_wrappermode = yes\n") !== FALSE && strpos($n, "smtp_tls_security_level = encrypt\n") !== FALSE
    && strpos($n, "relayhost = smtp.example.com:465\n") !== FALSE, 'SR-01: enable on port 465 sets the wrapper mode', trim($err));
check(@file_get_contents("$etc/sasl/passwd") === "smtp.example.com:465 bob@example.com:$secret\n", 'enable on 465 stores the credential');
list($rc, $out, $err) = rs(array('--relay', 'smtp.example.com', '--port', '465', '--user', 'bob@example.com', '--keep-password', '--tls'));
clearstatcache();
check($rc === 0 && !file_exists("$etc/sasl/passwd") && !file_exists("$etc/sasl/passwd.lmdb"),
    'disable removes the stored credential', trim($err));
check(strpos(postconf_n(), 'smtp_tls_wrappermode') === FALSE && postconf_n() === $factoryN,
    'disable removes the wrapper mode and leaves the factory state');
check((fileperms("$etc/sasl") & 0777) === 0755, 'the sasl directory stays 0755');

// ------------------------------------------------ 4. un habilitar fallido no deja registro (VA7G1-01)
fresh_db($db);
e3_rrmdir("$etc/sasl");
mkdir("$etc/sasl", 0755);
mkdir("$etc/sasl/passwd");      // el mapa no se puede escribir: habilitar falla antes de tocar main.cf
set_maincf($factory);
$before = postconf_n();
list($rc, $out, $err) = rs($enable587, "$secret\n");
clearstatcache();
check($rc !== 0 && postconf_n() === $before, 'VA7G1-01: an enable that fails before changing main.cf leaves main.cf untouched');
check(!file_exists("$etc/sasl/tlania-remotesmtp.previous"),
    'VA7G1-01: an enable that fails before changing main.cf leaves no state record behind');
rmdir("$etc/sasl/passwd");
set_maincf(array_merge($factory, array('smtp_tls_security_level' => 'encrypt')));
$before = postconf_n();
list($rc, $out, $err) = rs($enable587, "$secret\n");
list($rc2, $out, $err2) = rs($disablePage);
check($rc === 0 && $rc2 === 0 && same_postconf($before, postconf_n()),
    'VA7G1-01: after a failed enable, the next enable -> disable restores the state of that moment', trim($err.$err2));

finish();
