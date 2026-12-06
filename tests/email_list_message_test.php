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
 * La página de listas de correo avisa que las listas no están disponibles porque Mailman no viene
 * empaquetado. El mensaje mencionaba «EL10», un sistema operativo en el que Tlania no se ejecuta (usa
 * Debian 13), lo que confundía a quien administra la central (se detectó al redactar el manual web).
 * El mensaje no debe nombrar ningún sistema operativo, y los archivos de idioma deben tener la misma
 * clave que index.php.
 * Uso: php tests/email_list_message_test.php
 */
$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL'), ": $name", ($ok || $detail === '' ? '' : " ($detail)"), "\n";
    if (!$ok) $failures++;
}

$mod = dirname(__DIR__).'/modules/email_list';
$php = file_get_contents("$mod/index.php");
preg_match('/emailListH\(_tr\("([^"]+not available on this system[^"]*)"\)\)/', $php, $m);
$key = $m[1] ?? '';
check('index.php has the not-available message', $key !== '');
check('the message does not name an operating system', $key !== '' && !preg_match('/\bEL\d+\b|CentOS|RHEL|Rocky|Alma/i', $key), $key);
foreach (array('en', 'es') as $lang) {
    $file = "$mod/lang/$lang.lang";
    $src = file_get_contents($file);
    check("$lang.lang carries the key used by index.php", $key !== '' && strpos($src, '"'.$key.'" =>') !== false);
    check("$lang.lang no longer names EL10 in that message", !preg_match('/not available on this system[^\n]*EL10|no están disponibles en este sistema[^\n]*EL10/', $src));
}

echo $failures === 0 ? "RESULT: all passed\n" : "RESULT: $failures failed\n";
exit($failures === 0 ? 0 : 1);
