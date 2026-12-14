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
 * helper mailman_config: Mailman no está empaquetado para EL10, por lo que cada
 * verbo se rechaza con código de salida 2 y un mensaje claro, no escribe nada y
 * no ejecuta ningún programa. Los verbos desconocidos mantienen el código de salida 1.
 * Ejecutar: php tests/mailman_config_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/relay_smtp_mailman_lib.inc.php';

$src = file_get_contents("$PRIV/mailman_config");
foreach (array('/etc/aliases', '/etc/postfix/virtual', '/tmp/', 'exec(', 'system(', 'file_put_contents', 'fopen', 'newaliases', 'postmap') as $s)
    check(strpos($src, $s) === FALSE, "helper source has no $s");

$verbs = array(
    'list_lists'         => array(),
    'newlist'            => array('sales', 'admin@example.com', 'secret', 'example.com'),
    'virtual_aliases'    => array('sales', 'example.com'),
    'add_members'        => array("a@example.com\nb@example.com", 'sales'),
    'remove_list'        => array('sales', 'example.com'),
    'remove_members'     => array('a@example.com', 'sales'),
    'check_postfix_file' => array(),
);
$before = e3_tree($E3_TMP);
foreach ($verbs as $verb => $args) {
    e3_reset_calls();
    list($rc, $out, $err) = run_helper('mailman_config', 'mm_main', array_merge(array($verb), $args), array());
    check($rc === 2, "$verb exits 2 (rc=$rc)");
    check(strpos($err, 'mailing lists are not available on this system') !== FALSE, "$verb explains that mailing lists are not available");
    check(strpos($err, 'PHPWARN') === FALSE, "$verb raises no PHP warning");
}
check(e3_tree($E3_TMP) === $before, 'no file written by any verb');
list($rc, $out, $err) = run_helper('mailman_config', 'mm_main', array('bogus'), array());
check($rc === 1 && strpos($err, 'usage') !== FALSE, 'unknown verb exits 1 with usage');
list($rc) = run_helper('mailman_config', 'mm_main', array(), array());
check($rc === 1, 'missing verb exits 1');

finish();
