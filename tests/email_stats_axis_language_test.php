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
 * EM-1 (F-04): en Correo › Estadísticas el eje x de las gráficas decía el día y el mes en inglés
 * («Fri 12:00», «Dec 01») aunque la interfaz estuviera en español. Las etiquetas ahora usan los
 * nombres de día y mes del idioma activo que ya da el framework (paloForm, los mismos del campo de
 * fecha y del calendario): «vie 12:00» y «01 dic». En inglés las etiquetas no cambian.
 * Se usan las clases reales del framework: TLANIA_FRAMEWORK=<framework/html>, o el clon hermano
 * ../tlania-framework, o /var/www/html.
 * Uso: php tests/email_stats_axis_language_test.php
 */
$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL'), ": $name", ($ok || $detail === '' ? '' : " ($detail)"), "\n";
    if (!$ok) $failures++;
}

$repo = dirname(__DIR__);
$fw = NULL;
foreach (array(getenv('TLANIA_FRAMEWORK'), dirname($repo).'/tlania-framework/framework/html', '/var/www/html') as $d) {
    if (is_string($d) && $d !== '' && is_file("$d/libs/paloSantoForm.class.php") && is_file("$d/lang/es.lang")) { $fw = rtrim($d, '/'); break; }
}
if (is_null($fw)) {
    echo "FAIL: framework not found (set TLANIA_FRAMEWORK to tlania-framework/framework/html)\n";
    exit(1);
}
echo "NOTE: framework $fw\n";
date_default_timezone_set('UTC');

global $arrConf, $arrLang;
$arrConf = array('basePath' => $fw);
$arrLang = array();
require_once "$fw/libs/paloSantoForm.class.php";
require_once "$repo/modules/email_stats/libs/paloSantoPostfixStats.class.php";

/* Catálogo del framework en el idioma pedido (inglés: sin catálogo, _tr() devuelve la clave). */
function use_language($lang)
{
    global $arrLang, $fw;
    $arrLang = array();
    if ($lang == 'es') include "$fw/lang/es.lang";
}

/* Sustituto de paloDB: devuelve las muestras de la tabla statistics. */
class FakeStatsDB
{
    public $errMsg = '';
    public $rows = array();
    function fetchTable($sql, $assoc = FALSE, $params = array()) { return $this->rows; }
}

$friday18 = gmmktime(18, 0, 0, 12, 11, 2026);    // viernes 11 dic 2026, 18:00
$hour17 = gmmktime(17, 0, 0, 12, 11, 2026);      // hora sin día
$first = gmmktime(0, 0, 0, 12, 1, 2026);         // día 1 a las 00:00: lleva el mes

$db = new FakeStatsDB();
$db->rows = array(array('unix_time' => $hour17, 'total' => 0), array('unix_time' => $friday18, 'total' => 2));
$stats = new paloSantoPostfixStats($db);

use_language('es');
check('es: hour mark shows the Spanish day name', $stats->functionCallback($friday18) === 'vie 18:00',
    var_export($stats->functionCallback($friday18), TRUE));
check('es: 1st of the month shows the day and the Spanish month', $stats->functionCallback($first) === '01 dic',
    var_export($stats->functionCallback($first), TRUE));
check('es: plain hour stays HH:MM', $stats->functionCallback($hour17) === '17:00');
$chart = $stats->chartData(0);
check('es: by-hour chart labels in Spanish', $chart['labels'] === array('17:00', 'vie 18:00') && $chart['has_data'] === TRUE,
    json_encode($chart['labels']));

use_language('en');
check('en: labels unchanged (Fri 18:00, Dec 01, 17:00)', $stats->functionCallback($friday18) === 'Fri 18:00'
    && $stats->functionCallback($first) === 'Dec 01' && $stats->functionCallback($hour17) === '17:00',
    json_encode(array($stats->functionCallback($friday18), $stats->functionCallback($first))));

// el aviso de «aún no hay datos» sigue saliendo con menos de dos horas contadas
use_language('es');
$db->rows = array(array('unix_time' => $friday18, 'total' => 0));
$chart = $stats->chartData(0);
check('one counted hour: no chart, the by-hour wait notice', $chart['has_data'] === FALSE
    && strpos($chart['empty_text'], 'two counted hours') !== FALSE, json_encode($chart));

echo $failures ? "$failures FAILED\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
