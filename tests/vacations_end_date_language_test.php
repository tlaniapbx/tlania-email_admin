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
 * EM-2 (F-05): la respuesta automática de vacaciones decía «Estaré fuera de la oficina hasta
 * 11 Dec 2026.»: {END_DATE} se reemplazaba con la fecha tal como la guarda el formulario, con
 * el mes en inglés. Ahora se escribe como la muestra el campo de fecha del framework en el
 * idioma activo («11 dic 2026»); en inglés, y con fechas sin mes en letras, no cambia.
 * Se usan las clases reales del framework: TLANIA_FRAMEWORK=<framework/html>, o el clon hermano
 * ../tlania-framework, o /var/www/html.
 * Uso: php tests/vacations_end_date_language_test.php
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

global $arrConf, $arrLang;
$arrConf = array('basePath' => $fw);
$arrLang = array();
require_once "$fw/libs/paloSantoForm.class.php";
// la capa de plataforma no se usa aquí; paloEmail es la clase real del repositorio
class TlaniaPlatform {}
$GLOBALS['EMAIL_ADMIN_PATHS'] = array('libdir' => "$repo/setup/usr/share/tlania/libs/email");
require_once "$repo/setup/paloSantoEmail.class.php";
require_once "$repo/modules/vacations/libs/paloSantoVacations.class.php";

/* Catálogo del framework en el idioma pedido (inglés: sin catálogo, _tr() devuelve la clave). */
function use_language($lang)
{
    global $arrLang, $fw;
    $arrLang = array();
    if ($lang == 'es') include "$fw/lang/es.lang";
}

/* Sustituto de paloDB: la fila de messages_vacations de la cuenta. */
class FakeVacationDB
{
    public $errMsg = '';
    public $row = array();
    function getFirstRowQuery($sql, $assoc = FALSE, $params = array()) { return $this->row; }
    function genQuery($sql, $params = array()) { return TRUE; }
}

/* Sesión ManageSieve falsa: guarda los scripts subidos. */
class FakeSieve
{
    public $scripts = array();
    public $active = '';
    function listScripts() { return array('scripts' => array_keys($this->scripts), 'active' => $this->active); }
    function putScript($n, $c) { $this->scripts[$n] = $c; return TRUE; }
    function setActive($n) { $this->active = $n; return TRUE; }
    function deleteScript($n) { unset($this->scripts[$n]); return TRUE; }
    function close() {}
}

/* Activa las vacaciones con $endDate y devuelve el script subido. */
function activate($endDate, $body, $subject = 'Fuera de la oficina')
{
    $db = new FakeVacationDB();
    $db->row = array('account' => 'ana@example.com', 'ini_date' => '2026-01-01', 'end_date' => $endDate,
        'subject' => $subject, 'body' => $body, 'vacation' => 'yes');
    $sieve = new FakeSieve();
    paloSantoVacations::$sieveFactory = function ($email) use ($sieve) { return $sieve; };
    paloEmail::$runner = function (array $argv, $stdin) { return array(0, array()); };
    $v = new paloSantoVacations($db);
    $ok = $v->updateVacationMessageAccount('ana@example.com', '2026-12-10');
    check("activation with end date $endDate succeeds", $ok === TRUE, (string)$v->errMsg);
    return isset($sieve->scripts['vacations.sieve']) ? $sieve->scripts['vacations.sieve'] : '';
}

use_language('es');
$script = activate('11 Dec 2026', "Estaré fuera de la oficina hasta {END_DATE}.");
check('es: reply says the date with the Spanish month (11 dic 2026)',
    strpos($script, 'hasta 11 dic 2026.') !== FALSE && strpos($script, 'Dec') === FALSE, $script);
$script = activate('11 Dec 2026', 'Cuerpo', 'Fuera hasta {END_DATE}');
check('es: {END_DATE} in the subject also translated', strpos($script, ':subject "Fuera hasta 11 dic 2026"') !== FALSE, $script);

use_language('en');
$script = activate('11 Dec 2026', "I will be out of the office until {END_DATE}.");
check('en: reply keeps 11 Dec 2026', strpos($script, 'until 11 Dec 2026.') !== FALSE, $script);

use_language('es');
$script = activate('2026-12-11', "Hasta {END_DATE}.");
check('es: an ISO end date is written as stored', strpos($script, 'Hasta 2026-12-11.') !== FALSE, $script);

echo $failures ? "$failures FAILED\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
