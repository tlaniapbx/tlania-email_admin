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
 * QA-016: los interruptores de encendido y apagado de Antispam y SMTP Remoto decían «ON/OFF» en inglés
 * (las etiquetas estaban fijas en el JavaScript del módulo). Ahora index.php pasa las etiquetas traducidas
 * a la plantilla en dos campos ocultos y el JavaScript las lee de ahí; en español dicen «Sí» y «No», en
 * inglés siguen diciendo «On» y «Off», y sin los campos el interruptor conserva «On» y «Off».
 * Uso: php tests/onoff_labels_spanish_test.php
 */
$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL'), ": $name", ($ok || $detail === '' ? '' : " ($detail)"), "\n";
    if (!$ok) $failures++;
}
function lang($file) { $arrLangModule = array(); include $file; return $arrLangModule; }

$root = dirname(__DIR__);
$modules = array(
    'antispam'    => 'themes/default/js/javascript.js',
    'remote_smtp' => 'themes/default/js/remote.js',
);
foreach ($modules as $m => $jsfile) {
    $dir = "$root/modules/$m";
    $es = lang("$dir/lang/es.lang");
    $en = lang("$dir/lang/en.lang");
    check("$m es.lang: switch labels are «Sí» and «No»", ($es['Switch on'] ?? '') === 'Sí' && ($es['Switch off'] ?? '') === 'No');
    check("$m en.lang: switch labels stay «On» and «Off»", ($en['Switch on'] ?? '') === 'On' && ($en['Switch off'] ?? '') === 'Off');

    $php = (string)file_get_contents("$dir/index.php");
    check("$m index.php: passes the translated labels to the template",
        preg_match('/assign\(\s*["\']LBL_SWITCH_ON["\']\s*,\s*htmlspecialchars\(_tr\(["\']Switch on["\']\)/', $php)
        && preg_match('/assign\(\s*["\']LBL_SWITCH_OFF["\']\s*,\s*htmlspecialchars\(_tr\(["\']Switch off["\']\)/', $php));

    $tpl = (string)file_get_contents("$dir/themes/default/form.tpl");
    check("$m form.tpl: hidden fields carry the labels without a name (they are not submitted)",
        strpos($tpl, '<input type="hidden" id="LBL_SWITCH_ON" value="{$LBL_SWITCH_ON}" />') !== FALSE
        && strpos($tpl, '<input type="hidden" id="LBL_SWITCH_OFF" value="{$LBL_SWITCH_OFF}" />') !== FALSE);

    $js = (string)file_get_contents("$dir/$jsfile");
    check("$m $jsfile: no fixed English labels", !preg_match('/label(On|Off):\s*"(On|Off)"/', $js));
    check("$m $jsfile: labels read from the page, «On»/«Off» when missing",
        strpos($js, "labelOn: $('#LBL_SWITCH_ON').val() || 'On'") !== FALSE
        && strpos($js, "labelOff: $('#LBL_SWITCH_OFF').val() || 'Off'") !== FALSE);
}
echo $failures ? "$failures FAILED\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
