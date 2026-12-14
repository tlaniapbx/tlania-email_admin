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
 * email.db nunca lo crean los trabajos ni los auxiliares de root: abrir una base de datos sqlite
 * ausente crea un archivo vacío, y un trabajo de root que lo hiciera antes de que tlania-dbprocess creara
 * email.db dejaría un archivo de 0 bytes propiedad de root en /var/www/db de asterisk (la condición de carrera corregida en
 * tlania-framework 5.0.0.53 para el cron del muestreador). email_db() y el auxiliar remotesmtp abren
 * solo una base de datos existente y no vacía, sin SQLITE_OPEN_CREATE, y fallan con un
 * error claro; postfix_stats.php, deleteSpam.php y disable_vacations.php lo informan y terminan con 1.
 * La unidad de estadísticas se ejecuta como asterisk (journal y bitácora de correo mediante sus grupos).
 * Ejecutar: php tests/email_db_nocreate_test.php   (termina con 1 ante cualquier fallo)
 */
require __DIR__.'/root_helpers_testlib.inc.php';

$tmp = e2_setup(array('systemctl', 'journalctl'));
$bin = "$tmp/bin";
$extra = array('preload' => __DIR__.'/root_helpers_testlib.inc.php');
$dbf = "$tmp/email.db";

function paths()
{
    global $tmp, $bin, $dbf;
    file_put_contents("$tmp/imapd.conf", "virtdomains: yes\n");
    file_put_contents("$tmp/tlania.conf", "cyrususerpwd=adminpw\n");
    return array(
        'sqlite_dsn' => "sqlite:$dbf",
        'imapd_conf' => "$tmp/imapd.conf",
        'tlania_conf' => "$tmp/tlania.conf",
        'systemctl' => "$bin/systemctl",
        'journalctl' => "$bin/journalctl",
        'now' => mktime(12, 0, 0, 11, 15, 2026),
        'timezone' => 'America/Bogota',
        'imap_transport_factory' => 'e2_imap_factory',
        'sieve_transport_factory' => 'e2_sieve_factory',
    );
}

/* una sonda que llama a email_db() e imprime el número de cuentas */
file_put_contents("$tmp/probe.php", "<?php\nrequire_once \$GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir'].'/emailHelper.php';\n".
    "function probe_main(\$argv) {\n    try { echo email_db()->query('SELECT COUNT(*) FROM accountuser')->fetchColumn(), \"\\n\"; return 0; }\n".
    "    catch (PDOException \$e) { fwrite(STDERR, 'ERR: '.\$e->getMessage().\"\\n\"); return 1; }\n}\n");

$jobs = array(
    'email_db()' => array("$tmp/probe.php", 'probe_main', array()),
    'postfix_stats.php' => array("$SCRIPTS/postfix_stats.php", 'ps_main', array()),
    'deleteSpam.php' => array("$SCRIPTS/deleteSpam.php", 'ds_main', array('7')),
    'disable_vacations.php' => array("$SCRIPTS/disable_vacations.php", 'dv_main', array()),
);

// ---------------------------------------------------------- missing email.db
foreach ($jobs as $name => $j) {
    @unlink($dbf);
    fixtures(array());
    net_fixtures(array());
    list($rc, $out, $err) = run_file($j[0], $j[1], $j[2], paths(), '', $extra);
    clearstatcache();
    check(!file_exists($dbf), "$name: a missing email.db is not created");
    check($rc === 1, "$name: missing email.db -> exit 1 (rc $rc)");
    check(strpos($err, "$dbf is missing or empty") !== FALSE, "$name: clear error naming the database (".trim($err).')');
    check(strpos($err, 'PHPWARN') === FALSE, "$name: no PHP warnings");
    check(net_log() === '', "$name: no IMAP/ManageSieve session without the database");
}

// ---------------------------------------------------------- email.db de 0 bytes (un resto antiguo)
foreach ($jobs as $name => $j) {
    file_put_contents($dbf, '');
    fixtures(array());
    net_fixtures(array());
    list($rc, $out, $err) = run_file($j[0], $j[1], $j[2], paths(), '', $extra);
    clearstatcache();
    check($rc === 1 && filesize($dbf) === 0, "$name: an empty email.db is refused and left empty");
    check(strpos($err, "$dbf is missing or empty") !== FALSE, "$name: empty database, clear error");
}

// ---------------------------------------------------------- normal case
@unlink($dbf);
$db = new PDO("sqlite:$dbf");
$db->exec(file_get_contents(dirname(__DIR__).'/setup/db/install/email/1_schema.sql'));
$db->exec("CREATE TABLE IF NOT EXISTS statistics (id integer primary key, date datetime, unix_time integer, total integer, type integer)");
$db->exec("INSERT INTO accountuser (username, password, id_domain, quota) VALUES ('john@example.com', '', 1, 100)");
$db = NULL;
list($rc, $out, $err) = run_file("$tmp/probe.php", 'probe_main', array(), paths(), '', $extra);
check($rc === 0 && trim($out) === '1', "email_db(): an existing database opens read/write ($err)");
fixtures(array());
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), paths(), '', $extra);
$db = new PDO("sqlite:$dbf");
check($rc === 0 && (int)$db->query('SELECT COUNT(*) FROM statistics WHERE type = 0')->fetchColumn() === 1,
    "postfix_stats.php: existing database, the hourly row is stored ($err)");
$db = NULL;

// ---------------------------------------------------------- remotesmtp (root helper, own opener)
$rs = "$PRIV/remotesmtp";
$rsPaths = array('validate_lib' => "$LIBDIR/emailValidate.php", 'email_db' => $dbf,
    'postconf' => "$bin/systemctl", 'postmap' => "$bin/systemctl", 'systemctl' => "$bin/systemctl",
    'sasl_dir' => "$tmp/sasl", 'tls_dir' => "$tmp/tls");
@unlink($dbf);
file_put_contents("$tmp/rsprobe.php", "<?php\nrequire ".var_export($rs, TRUE).";\nfunction rsp_main(\$argv) { return rs_main(\$argv, STDIN); }\n");
list($rc, $out, $err) = run_file("$tmp/rsprobe.php", 'rsp_main', array(), $rsPaths, '', $extra);
clearstatcache();
check(!file_exists($dbf), 'remotesmtp: a missing email.db is not created');
check($rc === 1 && strpos($err, "$dbf is missing or empty") !== FALSE, 'remotesmtp: clear error ('.trim($err).')');

// ---------------------------------------------------------- la unidad de estadísticas
$unit = file_get_contents("$ROOT/debian/tlania-email-admin.tlania-postfix-stats.service");
check(preg_match('/^User=asterisk$/m', $unit) === 1 && preg_match('/^Group=asterisk$/m', $unit) === 1,
    'tlania-postfix-stats.service runs as asterisk, not root');
check(preg_match('/^SupplementaryGroups=systemd-journal$/m', $unit) === 1 && !preg_match('/^SupplementaryGroups=.*\badm\b/m', $unit),
    'tlania-postfix-stats.service reads the journal through systemd-journal only (no adm: the other logs stay closed)');
check(preg_match('/^#.*\bdrop-in\b/m', $unit) === 1 && preg_match('/^#\s*SupplementaryGroups=adm$/m', $unit) === 1,
    'tlania-postfix-stats.service documents the adm drop-in for log.mail_source=file with rsyslog');
$posUnit = strpos($unit, '[Unit]');
$posService = strpos($unit, '[Service]');
$posCond = strpos($unit, "\nConditionFileNotEmpty=/var/www/db/email.db\n");
check($posCond !== FALSE && $posUnit < $posCond && $posCond < $posService,
    'tlania-postfix-stats.service skips (condition in [Unit], not a failure) while email.db is missing or empty');
foreach (array('NoNewPrivileges=yes', 'ProtectSystem=strict', 'ReadWritePaths=/var/www/db', 'PrivateTmp=yes',
        'ProtectHome=yes', 'CapabilityBoundingSet=', 'RestrictAddressFamilies=AF_UNIX') as $d) {
    $pos = strpos($unit, "\n$d\n");
    check($pos !== FALSE && $pos > $posService, "tlania-postfix-stats.service hardening in [Service]: $d");
}

finish();
