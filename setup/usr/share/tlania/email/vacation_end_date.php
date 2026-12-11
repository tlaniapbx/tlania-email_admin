#!/usr/bin/php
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
 * Imprime la fecha de fin de vacaciones del argumento como la escribe la pantalla de
 * vacaciones en el idioma de la interfaz: paloSantoVacations::endDateText(), con la tabla
 * de meses del campo de fecha del framework («18 Dec 2026» -> «18 dic 2026»).
 *
 * Lo ejecuta email_sieve_end_date_text() (emailSieve.php) para el cron disable_vacations y
 * spamconfig, como el usuario de la web y nunca como root, porque carga código del árbol web.
 * Instalado como /usr/share/tlania/email/vacation_end_date.php.
 * Uso: vacation_end_date.php <fecha>
 */

if (PHP_SAPI !== 'cli') exit(1);
if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
    fwrite(STDERR, "ERR: vacation_end_date.php loads the web tree and must not run as root\n");
    exit(1);
}
if ($argc != 2) {
    fwrite(STDERR, "Usage: vacation_end_date.php <date>\n");
    exit(1);
}

// raíz de la interfaz web; las pruebas la cambian con TLANIA_WEBROOT
$webRoot = (getenv('TLANIA_WEBROOT') !== FALSE) ? getenv('TLANIA_WEBROOT') : '/var/www/html';
if (!@chdir($webRoot)) {
    fwrite(STDERR, "ERR: cannot enter $webRoot\n");
    exit(1);
}
ini_set('include_path', "$webRoot/libs:.:".ini_get('include_path'));

// el mismo arranque de idioma que index.php del framework y del módulo vacations
global $arrConf, $arrLang, $arrLangModule;
include_once 'libs/misc.lib.php';
include_once 'configs/default.conf.php';
include_once 'libs/paloSantoDB.class.php';
load_language();
load_language_module('vacations');
include_once 'modules/email_accounts/libs/paloSantoEmail.class.php';
include_once 'modules/vacations/libs/paloSantoVacations.class.php';

echo paloSantoVacations::endDateText($argv[1]), "\n";
exit(0);
