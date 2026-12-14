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
 * Tablas de aceptar/rechazar de los validadores compartidos en
 * setup/usr/share/tlania/libs/email/emailValidate.php.
 * Ejecutar: php tests/email_validate_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/root_helpers_testlib.inc.php';

$lib = "$LIBDIR/emailValidate.php";
check(is_file($lib), 'emailValidate.php exists in libs/email');
if (!is_file($lib)) finish();
require $lib;

$names = array('email_valid_domain', 'email_valid_user', 'email_valid_quota',
    'email_valid_network', 'email_valid_relayhost', 'email_valid_listname',
    'email_valid_header_text');
foreach ($names as $f) check(function_exists($f), "$f is defined");

$long63 = str_repeat('a', 63);
$tables = array(
    'email_valid_domain' => array(
        'accept' => array('example.com', 'mail.example.co', 'a-b.example.org',
            'x1.y2.z3', "$long63.com", 'xn--bcher-kva.example'),
        'reject' => array('', 'localhost', 'example', '-example.com', 'example-.com',
            'exa_mple.com', 'example..com', '.example.com', 'example.com.',
            "example.com\n", "example.com\r\nmydomain = evil", 'exa mple.com',
            'Example.COM', 'ex\xc3\xa1mple.com', 'exámple.com', str_repeat('a', 64).'.com',
            str_repeat('abcdefghi.', 26).'com', 'example.com,evil.com', 'a$b.com',
            "example.com\0"),
    ),
    'email_valid_user' => array(
        'accept' => array('john', 'john.doe', 'john_doe', 'john-doe', 'j0hn',
            'a', 'john_', 'john-', '123', str_repeat('a', 64)),
        'reject' => array('', '.john', 'john.', 'jo..hn', '_john', '-john', 'John',
            'jo hn', 'john@example.com', "john\n", "john\r\n. delete user/x",
            'jo"hn', 'jo\\hn', 'jöhn', 'john*', 'john%', 'john/x', str_repeat('a', 65),
            "john\0", 'jo_-hn'),
    ),
    'email_valid_quota' => array(
        'accept' => array('0', '1', '102400', '4294967295'),
        'reject' => array('', '-1', '1.5', '01', 'abc', "100\n", ' 100', '100 ',
            '12345678901', '1e5', '0'.'x10'),
    ),
    'email_valid_network' => array(
        'accept' => array('127.0.0.1', '192.168.1.0/24', '10.0.0.0/8', '0.0.0.0/0',
            '192.168.1.10/32', '[::1]', '[::1]/128', '[2001:db8::]/32',
            '2001:db8::/32', '::1', 'fe80::1/64'),
        'reject' => array('', '192.168.1.0/33', '192.168.1/24', '256.1.1.1',
            '192.168.1.0/', '192.168.1.0/-1', '[192.168.1.0]', '2001:db8::/129',
            "127.0.0.1\n", "127.0.0.1\r\nrelayhost = evil", '127.0.0.1 10.0.0.0/8',
            'example.com', '[::1', '::1]/128', '1.2.3.4/024', '[::1]/1x'),
    ),
    'email_valid_relayhost' => array(
        'accept' => array('smtp.example.com', 'smtp.example.com:587',
            '[smtp.example.com]', '[smtp.example.com]:25', '[192.0.2.1]',
            '[192.0.2.1]:2525', '192.0.2.1:25', '[ipv6:2001:db8::1]:587',
            'Smtp.Gmail.com:587', 'mail:25'),
        'reject' => array('', 'smtp.example.com:0', 'smtp.example.com:65536',
            'smtp.example.com:', '[smtp.example.com', 'smtp.example.com]',
            "smtp.example.com\n", "smtp.example.com:25\r\nmynetworks = 0.0.0.0/0",
            'smtp example.com', 'smtp.example.com:25:25', '[]:25', 'smtp.example.com,x',
            '[ipv6:zz::1]', '-smtp.example.com', 'smtp.example.com:01x'),
    ),
    'email_valid_listname' => array(
        'accept' => array('sales', 'sales-team', 'sales.team', 'sales_2026', 'a'),
        'reject' => array('', '-sales', '.sales', 'Sales', 'sales team', "sales\n",
            'sales|/bin/sh', 'sales@example.com', 'sales/x', str_repeat('a', 65),
            '"sales"', 'sales;rm'),
    ),
    'email_valid_header_text' => array(
        'accept' => array('[SPAM]', '*****SPAM*****', '[SPAM _SCORE_]', 'Correo no deseado',
            '[ПОЧТА СПАМ]', '[スパム]', 'x', str_repeat('a', 128)),
        'reject' => array('', '   ', "[SPAM]\n", "[SPAM]\r\nloadplugin Evil /tmp/x.pm",
            "[SPAM]\rx", "[SPAM]\tx", "[SPAM]\0", "\x7f", str_repeat('a', 129),
            "\xff\xfe invalid utf-8", "\xc3"),
    ),
);
foreach ($tables as $f => $t) {
    if (!function_exists($f)) continue;
    foreach ($t['accept'] as $v) check($f($v) === TRUE, "$f accepts ".json_encode($v));
    foreach ($t['reject'] as $v) check($f($v) === FALSE, "$f rejects ".json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE));
    foreach (array(NULL, 123, array('a'), TRUE) as $v)
        check($f($v) === FALSE, "$f rejects non-string ".gettype($v));
}

// La entrada patológica no debe colgarse (backtracking catastrófico) ni coincidir
$t0 = microtime(TRUE);
$evil = str_repeat('a', 60).'!';
if (function_exists('email_valid_user')) check(email_valid_user($evil) === FALSE, 'email_valid_user rejects long non-matching input');
if (function_exists('email_valid_domain')) check(email_valid_domain(str_repeat('a.', 120).'!') === FALSE, 'email_valid_domain rejects long non-matching input');
check(microtime(TRUE) - $t0 < 1.0, 'validators answer pathological input quickly');

finish();
