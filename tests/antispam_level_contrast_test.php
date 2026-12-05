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
 * NUEVA-10 (parte de Antispam): el valor del nivel («Nivel: 1») era naranja fijo #f6931f, 2.3:1 sobre el
 * blanco del tema claro. Ahora toma el token de texto dorado del tema (--tl-gold-text, >= 4.5:1 en claro y
 * en oscuro), con un respaldo que también cumple 4.5:1 sobre blanco para un tema sin tokens.
 * Uso: php tests/antispam_level_contrast_test.php
 */
$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL'), ": $name", ($ok || $detail === '' ? '' : " ($detail)"), "\n";
    if (!$ok) $failures++;
}

// relación de contraste WCAG entre dos colores #rrggbb
function luminance($hex)
{
    $l = 0;
    foreach (array(0.2126, 0.7152, 0.0722) as $i => $w) {
        $c = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
        $l += $w * ($c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4));
    }
    return $l;
}
function contrast($a, $b)
{
    $x = luminance($a); $y = luminance($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

$tpl = file_get_contents(dirname(__DIR__).'/modules/antispam/themes/default/form.tpl');
$ok = (bool)preg_match('/<span id="amount"[^>]*style="([^"]*)"/', $tpl, $m);
check('form.tpl has the #amount level value', $ok);
$style = $ok ? $m[1] : '';
check('#amount no longer uses the fixed orange #f6931f', stripos($style, '#f6931f') === false, $style);
$ok = (bool)preg_match('/color:\s*var\(--tl-gold-text,\s*(#[0-9a-fA-F]{6})\)/', $style, $c);
check('#amount takes its color from the theme token --tl-gold-text', $ok, $style);
if ($ok) {
    $ratio = contrast($c[1], '#ffffff');
    check('the fallback color reaches 4.5:1 on white', $ratio >= 4.5, sprintf('%.2f:1', $ratio));
}
check('#amount stays bold', strpos($style, 'font-weight:bold') !== false, $style);

echo $failures === 0 ? "RESULT: all passed\n" : "RESULT: $failures failed\n";
exit($failures === 0 ? 0 : 1);
