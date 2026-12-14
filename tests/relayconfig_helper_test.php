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
 * helper relayconfig: cada red se comprueba con el validador
 * anclado compartido antes de escribir nada; network_table se escribe
 * con root 0644 mediante un archivo temporal y un rename; mynetworks se define con
 * argv de "postconf -e"; postfix se recarga con argv de systemctl.
 * Ejecutar: php tests/relayconfig_helper_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/relay_smtp_mailman_lib.inc.php';

$etc = "$E3_TMP/etc/postfix";
mkdir($etc, 0755, TRUE);
$table = "$etc/network_table";
$paths = array(
    'validate_lib'  => $E3_VALIDATE_LIB,
    'postconf'      => "$E3_BIN/postconf",
    'systemctl'     => "$E3_BIN/systemctl",
    'network_table' => $table,
);

function rc(array $args, $env = array())
{
    global $paths;
    e3_reset_calls();
    return run_helper('relayconfig', 'rc_main', $args, $paths, '', $env);
}

list($rc, $out, $err) = rc(array('127.0.0.1/32', '192.168.1.0/24', '10.0.0.5'));
check($rc === 0, 'valid networks accepted (rc='.$rc.', err='.trim($err).')');
check(strpos($err, 'PHPWARN') === FALSE, 'no PHP warnings or notices');
check(@file_get_contents($table) === "127.0.0.1/32\n192.168.1.0/24\n10.0.0.5\n", 'network_table holds one network per line');
clearstatcache();
check((fileperms($table) & 0777) === 0644, 'network_table is 0644');
check(count(glob("$etc/.network_table.tmp*")) == 0, 'no temporary file left behind');
$pc = e3_calls_of('postconf');
check(count($pc) == 1 && $pc[0]['argv'] === array('postconf', '-e', "mynetworks=$table"), 'mynetworks set with postconf -e argv');
$sc = e3_calls_of('systemctl');
check(count($sc) == 1 && $sc[0]['argv'] === array('systemctl', 'reload-or-restart', 'postfix.service'), 'postfix reloaded with systemctl argv');

// Postfix interpreta un patrón sin corchetes con dos puntos como una búsqueda
// type:table (smtpd termina con error fatal), así que IPv6 debe escribirse entre corchetes
list($rc) = rc(array('fe80::1/64', '[2001:db8::]/32', '::1', '192.168.1.0/24'));
check($rc === 0 && file_get_contents($table) === "[fe80::1]/64\n[2001:db8::]/32\n[::1]\n192.168.1.0/24\n",
    'IPv6 networks written in brackets');
list($rc) = rc(array('fe80::1/64', '[fe80::1]/64'));
check($rc === 0 && file_get_contents($table) === "[fe80::1]/64\n", 'bare and bracketed IPv6 de-duplicated');

list($rc) = rc(array('192.168.1.0/24', '192.168.1.0/24'));
check($rc === 0 && file_get_contents($table) === "192.168.1.0/24\n", 'duplicate networks written once');

list($rc) = rc(array());
check($rc === 0 && file_get_contents($table) === "127.0.0.1/32\n", 'no networks keeps 127.0.0.1/32');

file_put_contents($table, "127.0.0.1/32\n");
$hostile = array(
    'newline injection'    => "10.0.0.0/8\n0.0.0.0/0",
    'trailing newline'     => "10.0.0.0/8\n",
    'main.cf assignment'   => 'mynetworks=0.0.0.0/0',
    'bad octet'            => '300.1.1.1/32',
    'bad prefix'           => '10.0.0.0/33',
    'table reference'      => 'hash:/etc/passwd',
    'space separated'      => '10.0.0.0/8 0.0.0.0/0',
);
foreach ($hostile as $name => $n) {
    list($rc, $out, $err) = rc(array('127.0.0.1/32', $n));
    check($rc === 1 && strpos($err, 'ERR: invalid network/mask') !== FALSE, "$name is refused");
    check(count(e3_calls()) == 0, "$name runs no program");
}
check(file_get_contents($table) === "127.0.0.1/32\n", 'refused input leaves network_table untouched');

list($rc, $out, $err) = rc(array('10.0.0.0/8'), array('STUB_FAIL' => 'postconf'));
check($rc === 1 && strpos($err, 'ERR: failed to update main.cf') !== FALSE && count(e3_calls_of('systemctl')) == 0, 'postconf failure is reported, no reload');

// Un enlace simbólico plantado en la ruta de la tabla se reemplaza, nunca se sigue
unlink($table);
file_put_contents("$E3_TMP/victim", "keep\n");
symlink("$E3_TMP/victim", $table);
list($rc) = rc(array('10.0.0.0/8'));
check($rc === 0 && file_get_contents("$E3_TMP/victim") === "keep\n" && !is_link($table), 'symlink at network_table is replaced, not followed');

finish();
