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
 * Soporte compartido de las pruebas de relay, remote SMTP y mailman (helpers remotesmtp,
 * relayconfig, mailman_config y los módulos email_relay, remote_smtp,
 * email_list). No se necesita root, red, docker ni Postfix.
 *
 *  - check()/finish(): líneas PASS/FAIL, salida 1 ante cualquier fallo
 *  - directorio temporal bajo sys_get_temp_dir(), eliminado al salir
 *  - la biblioteca de validadores compartida: la copia del repositorio
 *    setup/usr/share/tlania/libs/email/emailValidate.php cuando existe,
 *    si no un stub local con los mismos nombres de función
 *  - programas simulados (postconf, postmap, systemctl, make-dummy-cert) que
 *    registran su argv y stdin como líneas JSON
 *  - run_helper(): ejecuta la función main de un helper privilegiado en un proceso PHP
 *    hijo con $GLOBALS['TLANIA_PRIV_PATHS'] apuntando al directorio temporal
 *
 * E3_TEST_ROOT=/path/to/tree ejecuta las mismas comprobaciones contra otro árbol.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = getenv('E3_TEST_ROOT') ? rtrim(getenv('E3_TEST_ROOT'), '/') : dirname(__DIR__);
$PRIV = "$ROOT/setup/usr/share/tlania/privileged";
$failures = 0;
$passes = 0;

function check($cond, $name)
{
    global $failures, $passes;
    if ($cond) { $passes++; echo "PASS: $name\n"; }
    else { $failures++; echo "FAIL: $name\n"; }
}

function finish()
{
    global $failures, $passes;
    echo "\n$passes passed, $failures failed\n";
    exit($failures ? 1 : 0);
}

function e3_rrmdir($d)
{
    if (!is_dir($d) || is_link($d)) return;
    foreach (scandir($d) as $f) {
        if ($f == '.' || $f == '..') continue;
        $p = "$d/$f";
        (is_dir($p) && !is_link($p)) ? e3_rrmdir($p) : unlink($p);
    }
    rmdir($d);
}

$E3_TMP = rtrim(sys_get_temp_dir(), '/').'/tlania-email-e3-'.basename($_SERVER['SCRIPT_FILENAME'], '.php').'-'.getmypid();
e3_rrmdir($E3_TMP);
mkdir($E3_TMP, 0700, TRUE);
register_shutdown_function(function () use ($E3_TMP) { e3_rrmdir($E3_TMP); });

// ---------------------------------------------------------------- validator
$E3_VALIDATE_LIB = "$ROOT/setup/usr/share/tlania/libs/email/emailValidate.php";
if (!is_file($E3_VALIDATE_LIB)) {
    $E3_VALIDATE_LIB = "$E3_TMP/emailValidate_stub.php";
    file_put_contents($E3_VALIDATE_LIB, <<<'PHP'
<?php
// Stub de prueba con los nombres de los validadores compartidos.
function email_valid_domain($s) { return is_string($s) && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/Di', $s) === 1; }
function email_valid_user($s) { return is_string($s) && preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/Di', $s) === 1; }
function email_valid_quota($s) { return is_string($s) && preg_match('/^[0-9]{1,9}$/D', $s) === 1; }
function email_valid_network($s)
{
    if (!is_string($s) || !preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\/(\d{1,2}))?$/D', $s, $m)) return FALSE;
    if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === FALSE) return FALSE;
    return !isset($m[2]) || (int)$m[2] <= 32;
}
function email_valid_relayhost($s)
{
    return is_string($s) && preg_match('/^(?:\[)?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\])?(?::[0-9]{1,5})?$/Di', $s) === 1;
}
function email_valid_listname($s) { return is_string($s) && preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/Di', $s) === 1; }
function email_valid_header_text($s) { return is_string($s) && preg_match('/^[\x20-\x7e]{0,128}$/D', $s) === 1; }
PHP
    );
}

// ---------------------------------------------------------------- program stubs
$E3_BIN = "$E3_TMP/bin";
mkdir($E3_BIN, 0700);
file_put_contents("$E3_TMP/stub.php", <<<'STUB'
<?php
$args = array_slice($argv, 1);
$args[0] = basename($args[0]);
$in = stream_get_contents(STDIN);
file_put_contents(getenv('STUB_LOG'), json_encode(array('argv' => $args, 'stdin' => $in, 'umask' => umask()))."\n", FILE_APPEND);
// postmap lmdb:ARCHIVO crea ARCHIVO.lmdb según la umask, como el real
if ($args[0] == 'postmap' && isset($args[1]) && strncmp($args[1], 'lmdb:', 5) == 0) {
    $f = substr($args[1], 5).'.lmdb';
    file_put_contents($f, 'lmdb');
    chmod($f, 0666 & ~umask());
}
if ($args[0] == 'make-dummy-cert' && isset($args[1])) file_put_contents($args[1], "CERT\n");
$fail = getenv('STUB_FAIL');
if ($fail !== FALSE && $fail === $args[0]) { fwrite(STDERR, "stub failure\n"); exit(1); }
exit(0);
STUB
);
foreach (array('postconf', 'postmap', 'systemctl', 'make-dummy-cert') as $c) {
    file_put_contents("$E3_BIN/$c", "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' '.escapeshellarg("$E3_TMP/stub.php")." \"\$0\" \"\$@\"\n");
    chmod("$E3_BIN/$c", 0755);
}
putenv("STUB_LOG=$E3_TMP/calls.log");

function e3_calls()
{
    global $E3_TMP;
    $r = array();
    if (!file_exists("$E3_TMP/calls.log")) return $r;
    foreach (file("$E3_TMP/calls.log") as $l) $r[] = json_decode($l, TRUE);
    return $r;
}

function e3_reset_calls()
{
    global $E3_TMP;
    @unlink("$E3_TMP/calls.log");
}

/** Las llamadas cuyo programa es $prog. */
function e3_calls_of($prog)
{
    return array_values(array_filter(e3_calls(), function ($c) use ($prog) { return $c['argv'][0] === $prog; }));
}

// ---------------------------------------------------------------- helper runner
file_put_contents("$E3_TMP/runner.php", <<<'RUNNER'
<?php
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return FALSE;
    fwrite(STDERR, "PHPWARN: $str at $file:$line\n");
    return FALSE;
});
$spec = json_decode(getenv('RUN_SPEC'), TRUE);
$GLOBALS['TLANIA_PRIV_PATHS'] = $spec['paths'];
$argv = $spec['argv'];
$_SERVER['argv'] = $argv;
$argc = count($argv);
ob_start();
require $spec['helper'];
ob_end_clean();
if (!function_exists($spec['main'])) {
    fwrite(STDERR, "helper has no {$spec['main']}() entry point\n");
    exit(99);
}
$f = $spec['main'];
exit($f($argv, STDIN));
RUNNER
);

/**
 * Ejecuta el helper $name (archivo en el directorio privilegiado) mediante su función
 * $main. Devuelve array(código de salida, stdout, stderr).
 */
function run_helper($name, $main, array $args, array $paths, $stdin = '', array $env = array())
{
    global $PRIV, $E3_TMP;
    $spec = array(
        'helper' => "$PRIV/$name",
        'main'   => $main,
        'argv'   => array_merge(array($name), $args),
        'paths'  => $paths,
    );
    $envs = array_merge(getenv(), array('RUN_SPEC' => json_encode($spec), 'STUB_LOG' => "$E3_TMP/calls.log"), $env);
    $pipes = NULL;
    $proc = proc_open(array(PHP_BINARY, "$E3_TMP/runner.php"), array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $pipes, $E3_TMP, $envs);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($proc), $out, $err);
}

/** Todos los archivos regulares bajo $dir (rutas relativas), para comprobaciones de "no se escribió nada". */
function e3_tree($dir)
{
    $r = array();
    if (!is_dir($dir)) return $r;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) $r[] = substr($f->getPathname(), strlen($dir) + 1);
    sort($r);
    return $r;
}
?>
