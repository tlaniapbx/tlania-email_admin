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
 * Las vacaciones que activa la tarea programada (disable_vacations.php) y las que
 * regenera spamconfig pasan por email_sieve_expand() de emailSieve.php, que escribía
 * {END_DATE} con el mes en inglés («18 Dec 2026») aunque la interfaz estuviera en español.
 * Ahora escriben la fecha como la pantalla («18 dic 2026»): vacation_end_date.php la
 * calcula con paloSantoVacations::endDateText() como el usuario de la web, nunca como root.
 * En inglés, y con fechas sin mes en letras, no cambia.
 * Se usa el framework real: TLANIA_FRAMEWORK=<framework/html>, o el clon hermano
 * ../tlania-framework/framework/html, o /var/www/html.
 * Uso: php tests/vacations_scheduled_end_date_language_test.php
 */
require __DIR__.'/root_helpers_testlib.inc.php';

$fw = NULL;
foreach (array(getenv('TLANIA_FRAMEWORK'), dirname(dirname(__DIR__)).'/tlania-framework/framework/html', '/var/www/html') as $d) {
    if (is_string($d) && $d !== '' && is_file("$d/libs/paloSantoForm.class.php") && is_file("$d/lang/es.lang")) { $fw = rtrim($d, '/'); break; }
}
if (is_null($fw)) {
    echo "FAIL: framework not found (set TLANIA_FRAMEWORK to tlania-framework/framework/html)\n";
    exit(1);
}
echo "NOTE: framework $fw\n";

$tmp = e2_setup(array());

/*
 * Raíz web de prueba como la instalada: libs y lang del framework (TlaniaPlatform de la capa
 * de plataforma, como el que la copia de la web carga desde /usr/share/tlania/libs), el módulo vacations y
 * paloSantoEmail (debian/rules lo instala en email_accounts/libs) de este repositorio, y una
 * configuración cuyo idioma es $lang (sin settings.db, get_language() toma $arrConf['language']).
 */
function make_webroot($lang)
{
    global $tmp, $fw, $ROOT, $PLATFORM_CLASS;
    $w = "$tmp/www-$lang";
    mkdir("$w/configs", 0700, TRUE);
    mkdir("$w/libs", 0700, TRUE);
    mkdir("$w/modules/email_accounts/libs", 0700, TRUE);
    foreach (scandir("$fw/libs") as $f) {
        if ($f !== '.' && $f !== '..' && $f !== 'TlaniaPlatform.class.php') symlink("$fw/libs/$f", "$w/libs/$f");
    }
    symlink($PLATFORM_CLASS, "$w/libs/TlaniaPlatform.class.php");
    symlink("$fw/lang", "$w/lang");
    symlink("$ROOT/modules/vacations", "$w/modules/vacations");
    symlink("$ROOT/setup/paloSantoEmail.class.php", "$w/modules/email_accounts/libs/paloSantoEmail.class.php");
    file_put_contents("$w/configs/default.conf.php", "<?php\nglobal \$arrConf;\n\$arrConf['basePath'] = ".var_export($w, TRUE).";\n".
        "\$arrConf['language'] = ".var_export($lang, TRUE).";\n".
        "\$arrConf['tlania_dsn'] = array('settings' => 'sqlite3:///".$w."/missing/settings.db');\n");
    file_put_contents("$w/configs/languages.conf.php", "<?php\n\$languages = array('en' => 'English', 'es' => 'Español');\n");
    return $w;
}

// runuser simulado: anota el usuario y ejecuta el resto sin cambiar de usuario
file_put_contents("$tmp/bin/runuser", "#!/bin/sh\necho \"\$2\" >> ".escapeshellarg("$tmp/runuser.log")."\n".
    "[ \"\$1\" = -u ] && shift 2\n[ \"\$1\" = -- ] && shift\nexec \"\$@\"\n");
chmod("$tmp/bin/runuser", 0755);

function paths()
{
    global $tmp, $SCRIPTS;
    return array('runuser' => "$tmp/bin/runuser", 'php' => PHP_BINARY,
        'vacation_end_date' => "$SCRIPTS/vacation_end_date.php");
}

/* email_sieve_expand() en un proceso root simulado (runner de e2): devuelve [rc, salida, errores]. */
function expand($webRoot, $text, $endDate)
{
    global $tmp, $LIBDIR;
    putenv("TLANIA_WEBROOT=$webRoot");
    file_put_contents("$tmp/expand.php", '<?php function expand_main(array $argv) { echo email_sieve_expand($argv[1], $argv[2]); return 0; }');
    return run_file("$tmp/expand.php", 'expand_main', array($text, $endDate), paths(), '',
        array('preload' => "$LIBDIR/emailSieve.php"));
}

$es = make_webroot('es');
$en = make_webroot('en');

@unlink("$tmp/runuser.log");
list($rc, $out, $err) = expand($es, 'Estaré fuera de la oficina hasta {END_DATE}.', '18 Dec 2026');
check($out === 'Estaré fuera de la oficina hasta 18 dic 2026.', "es: scheduled reply says the date with the Spanish month (got ".json_encode($out)." $err)");
check(trim((string)@file_get_contents("$tmp/runuser.log")) === 'asterisk', 'es: the date text is computed as the web user (user.php), not root');
list($rc, $out, $err) = expand($es, 'Fuera hasta {END_DATE}', '01 May 2026');
check($out === 'Fuera hasta 01 may 2026', "es: May written as the date field shows it (got ".json_encode($out).")");

list($rc, $out, $err) = expand($en, 'I will be out of the office until {END_DATE}.', '18 Dec 2026');
check($out === 'I will be out of the office until 18 Dec 2026.' && strpos($err, 'WARN') === FALSE, "en: reply keeps 18 Dec 2026 (got ".json_encode($out)." $err)");

@unlink("$tmp/runuser.log");
list($rc, $out, $err) = expand($es, 'Hasta {END_DATE}.', '2026-12-18');
check($out === 'Hasta 2026-12-18.' && !file_exists("$tmp/runuser.log"), 'es: an ISO end date is written as stored, without running the helper');

list($rc, $out, $err) = expand("$tmp/no-such-webroot", 'Hasta {END_DATE}.', '18 Dec 2026');
check($rc === 0 && $out === 'Hasta 18 Dec 2026.' && strpos($err, 'WARN: end date kept as stored') !== FALSE,
    "helper failure keeps the stored date and warns (got ".json_encode($out).")");

// el auxiliar se niega a correr como root (carga código del árbol web)
$h = file_get_contents("$SCRIPTS/vacation_end_date.php");
check(strpos($h, 'posix_geteuid() === 0') !== FALSE, 'vacation_end_date.php refuses to run as root');

// la tarea programada completa: disable_vacations activa las vacaciones con la fecha en español
if (!in_array('sqlite', PDO::getAvailableDrivers(), TRUE)) {
    check(FALSE, 'pdo_sqlite is available (disable_vacations case)');
} else {
    putenv("TLANIA_WEBROOT=$es");
    file_put_contents("$tmp/imapd.conf", "virtdomains: yes\n");
    file_put_contents("$tmp/tlania.conf", "cyrususerpwd=adminpw\n");
    $db = new PDO("sqlite:$tmp/email.db");
    $db->exec("CREATE TABLE messages_vacations (id integer primary key, account varchar(150), subject varchar(150), body text, vacation varchar(5), ini_date date, end_date date)");
    $db->exec("INSERT INTO messages_vacations (account, subject, body, vacation, ini_date, end_date) VALUES ".
        "('ana@example.com', 'Fuera hasta {END_DATE}', 'Estaré fuera hasta {END_DATE}.', 'yes', '12 Dec 2026', '18 Dec 2026')");
    net_fixtures(array('/^LISTSCRIPTS/' => "\"scriptTest.sieve\" ACTIVE\r\n"));
    list($rc, $out, $err) = run_file("$SCRIPTS/disable_vacations.php", 'dv_main', array(), paths() + array(
        'sqlite_dsn' => "sqlite:$tmp/email.db", 'imapd_conf' => "$tmp/imapd.conf", 'tlania_conf' => "$tmp/tlania.conf",
        'sieve_transport_factory' => 'e2_sieve_factory', 'now' => mktime(12, 0, 0, 12, 13, 2026)),
        '', array('preload' => __DIR__.'/root_helpers_testlib.inc.php'));
    $put = array_values(preg_grep('/^PUTSCRIPT "vacations.sieve"/', net_cmds()));
    check($rc === 0 && count($put) == 1 && strpos($put[0], ':subject "Fuera hasta 18 dic 2026"') !== FALSE
        && strpos($put[0], 'Estaré fuera hasta 18 dic 2026.') !== FALSE && strpos($put[0], 'Dec') === FALSE,
        "disable_vacations: scheduled vacation written with 18 dic 2026 ($err)");
}

finish();
