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
 * Pruebas de los scripts de email propiedad de root en setup/usr/share/tlania/email/
 * (checkSpamFolder, deleteSpam, disable_vacations, postfix_stats) y de
 * la regla "ningún código root desde el árbol web" sobre cada archivo root.
 * Ejecutar: php tests/email_root_scripts_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/root_helpers_testlib.inc.php';

// ---- sin includes del árbol web
$rootFiles = array_merge(
    glob("$SCRIPTS/*.php") ?: array(),
    glob("$LIBDIR/*.php") ?: array(),
    array("$PRIV/email_account", "$PRIV/spamconfig", "$PRIV/vacationconfig"));
check(count($rootFiles) >= 10, 'root files present ('.count($rootFiles).')');
foreach ($rootFiles as $f) {
    $s = file_get_contents($f);
    $b = basename($f);
    if ($b === 'vacation_end_date.php') {
        // única excepción: carga el árbol web para escribir la fecha como la pantalla, por eso se
        // niega a correr como root y emailSieve.php solo lo ejecuta con runuser como el usuario de la web
        check(strpos($s, 'posix_geteuid() === 0') !== FALSE, "$b: refuses to run as root");
        check(preg_match("/email_path\('runuser'.*'-u', email_platform\('user\.php'\)/", (string)@file_get_contents("$LIBDIR/emailSieve.php")) === 1,
            "$b: run only through runuser as the web user");
    } else {
        check(strpos($s, '/var/www/html') === FALSE, "$b: no /var/www/html reference");
    }
    check(!preg_match('/\b(include|require)(_once)?\b[^;]*(TLANIA_ROOT|documentRoot|basePath)/', $s), "$b: no include through a web root variable");
    check(!preg_match('/\b(system|exec|shell_exec|passthru|popen)\s*\(/', $s), "$b: no shell command execution");
    check(!preg_match('#/tmp/#', $s), "$b: no fixed /tmp paths");
    check(strpos($s, '/sbin/service') === FALSE && strpos($s, '/etc/init.d') === FALSE, "$b: no SysV service calls");
}
foreach (array('setup/checkSpamFolder.php', 'setup/deleteSpam.php', 'setup/disable_vacations.php',
    'setup/stats/postfix_stats.php', 'modules/antispam/libs/sieve-php.lib.php') as $old)
    check(!file_exists("$ROOT/$old"), "$old moved away");

$tmp = e2_setup(array('systemctl', 'spamconfig', 'journalctl'));
$bin = "$tmp/bin";
$extra = array('preload' => __DIR__.'/root_helpers_testlib.inc.php');

function base_paths()
{
    global $tmp, $bin;
    file_put_contents("$tmp/imapd.conf", "virtdomains: yes\n");
    file_put_contents("$tmp/tlania.conf", "cyrususerpwd=adminpw\n");
    return array(
        'sqlite_dsn' => "sqlite:$tmp/email.db",
        'imapd_conf' => "$tmp/imapd.conf",
        'tlania_conf' => "$tmp/tlania.conf",
        'systemctl' => "$bin/systemctl",
        'spamconfig' => "$bin/spamconfig",
        'imap_transport_factory' => 'e2_imap_factory',
        'sieve_transport_factory' => 'e2_sieve_factory',
    );
}
$db = new PDO("sqlite:$tmp/email.db");
$db->exec(file_get_contents(dirname(__DIR__).'/setup/db/install/email/1_schema.sql'));
$db->exec("CREATE TABLE messages_vacations (id integer primary key, account varchar(150), subject varchar(150), body text, vacation varchar(5), ini_date date, end_date date)");
$db->exec("CREATE TABLE statistics (id integer primary key, date datetime, unix_time integer, total integer, type integer)");
$db->exec("INSERT INTO accountuser (username, password, id_domain, quota) VALUES ('john@example.com', 'jpw', 1, 100)");

$el10 = $extra + array('platform_file' => $PLATFORM_EL10);

// ------------------------------------------------- checkSpamFolder
fixtures(array('systemctl is-active --quiet spamd.service' => array('rc' => 3)));
list($rc, $out, $err) = run_file("$SCRIPTS/checkSpamFolder.php", 'csf_main', array(), base_paths(), '', $extra);
check($rc !== 0 && !in_array('spamconfig --refreshspamfilter', call_argvs()), 'checkSpamFolder: spamd.service (unit.spamd) inactive, nothing refreshed');
check(strpos($err, "ERROR: spamassassin is not running\n") !== FALSE, 'checkSpamFolder: message unchanged');
fixtures(array('systemctl is-active --quiet spamassassin.service' => array('rc' => 3)));
list($rc, $out, $err) = run_file("$SCRIPTS/checkSpamFolder.php", 'csf_main', array(), base_paths(), '', $el10);
check($rc !== 0 && call_argvs() === array('systemctl is-active --quiet spamassassin.service'),
    'checkSpamFolder, EL10 platform data: spamassassin.service checked as before');
fixtures(array());
list($rc, $out, $err) = run_file("$SCRIPTS/checkSpamFolder.php", 'csf_main', array(), base_paths(), '', $extra);
check($rc === 0 && in_array('spamconfig --refreshspamfilter', call_argvs()), "checkSpamFolder runs spamconfig --refreshspamfilter ($err)");

// ------------------------------------------------- deleteSpam
date_default_timezone_set('America/Bogota');
$now = mktime(12, 0, 0, 11, 15, 2026);
foreach (array(array(), array('abc'), array('0'), array('7; rm -rf /'), array('99999'), array('7', 'x')) as $a) {
    fixtures(array());
    net_fixtures(array());
    list($rc, $out, $err) = run_file("$SCRIPTS/deleteSpam.php", 'ds_main', $a, base_paths() + array('now' => $now), '', $extra);
    check($rc === 1 && net_log() === '', 'deleteSpam refuses argv '.json_encode($a));
}
fixtures(array());
net_fixtures(array('/UID SEARCH BEFORE/' => "* SEARCH 4 9\r\n"));
list($rc, $out, $err) = run_file("$SCRIPTS/deleteSpam.php", 'ds_main', array('14'), base_paths() + array('now' => $now), '', $extra);
check($rc === 0, "deleteSpam rc 0 ($err)");
$n = net_log();
check(strpos($n, 'SELECT "user/john/Spam@example.com"') !== FALSE, 'deleteSpam selects the Spam folder');
check(strpos($n, 'UID SEARCH BEFORE 01-Nov-2026') !== FALSE, 'deleteSpam searches messages older than 14 days');
check(strpos($n, 'UID STORE 4,9 +FLAGS.SILENT (\\Deleted)') !== FALSE && strpos($n, 'EXPUNGE') !== FALSE, 'deleteSpam deletes exactly the found UIDs');
fixtures(array('systemctl is-active --quiet spamd.service' => array('rc' => 3)));
net_fixtures(array());
list($rc, $out, $err) = run_file("$SCRIPTS/deleteSpam.php", 'ds_main', array('14'), base_paths() + array('now' => $now), '', $extra);
check($rc === 1 && net_log() === '', 'deleteSpam does nothing when spamd.service (unit.spamd) is inactive');
fixtures(array('systemctl is-active --quiet spamassassin.service' => array('rc' => 3)));
net_fixtures(array());
list($rc, $out, $err) = run_file("$SCRIPTS/deleteSpam.php", 'ds_main', array('14'), base_paths() + array('now' => $now), '', $el10);
check($rc === 1 && net_log() === '' && call_argvs() === array('systemctl is-active --quiet spamassassin.service'),
    'deleteSpam, EL10 platform data: spamassassin.service checked as before');

// ------------------------------------------------- disable_vacations
$db->exec("INSERT INTO messages_vacations (account, subject, body, vacation, ini_date, end_date) VALUES ('john@example.com', 'Away', 'Back {END_DATE}', 'yes', '2026-11-01', '2026-11-10')");
fixtures(array());
net_fixtures(array('/^LISTSCRIPTS/' => "\"vacations.sieve\" ACTIVE\r\n\"scriptTest.sieve\"\r\n"));
list($rc, $out, $err) = run_file("$SCRIPTS/disable_vacations.php", 'dv_main', array(), base_paths() + array('now' => $now), '', $extra);
check($rc === 0, "disable_vacations rc 0 ($err)");
check(strpos($err, 'PHPWARN') === FALSE, 'disable_vacations without PHP warnings');
$n = net_cmds();
check(in_array('DELETESCRIPT "vacations.sieve"', $n), 'expired vacation script deleted');
check(count(preg_grep('/^PUTSCRIPT "scriptTest.sieve"/', $n)) == 1 && in_array('SETACTIVE "scriptTest.sieve"', $n), 'antispam script restored');
check($db->query("SELECT vacation FROM messages_vacations WHERE account='john@example.com'")->fetchColumn() === 'no', 'vacation ended in DB');

$db->exec("UPDATE messages_vacations SET vacation='yes', ini_date='2026-11-14', end_date='2026-11-20'");
net_fixtures(array('/^LISTSCRIPTS/' => "\"scriptTest.sieve\" ACTIVE\r\n"));
list($rc, $out, $err) = run_file("$SCRIPTS/disable_vacations.php", 'dv_main', array(), base_paths() + array('now' => $now), '', $extra);
$n = net_cmds();
$put = array_values(preg_grep('/^PUTSCRIPT "vacations.sieve"/', $n));
check($rc === 0 && count($put) == 1 && in_array('SETACTIVE "vacations.sieve"', $n), "starting vacation uploads and activates vacations.sieve ($err)");
check(count($put) == 1 && strpos($put[0], 'Back 2026-11-20') !== FALSE && strpos($put[0], 'fileinto "Spam"') !== FALSE, 'vacation script merges antispam, {END_DATE} expanded');

// ------------------------------------------------- postfix_stats
$log = "$tmp/log";
mkdir($log);
// formato tradicional de rsyslog; la hora objetivo es 2026-11-15 10:00 (ahora 12:xx - 2h)
file_put_contents("$log/maillog-20261108",
    "Nov 15 09:59:59 pbx postfix/smtpd[1]: connect from a[192.0.2.1]\n".
    "Nov 15 10:00:01 pbx postfix/smtpd[1]: connect from b[192.0.2.2]\n");
file_put_contents("$log/maillog-20261101.gz", "not read\n");
file_put_contents("$log/maillog",
    "Nov 15 10:10:00 pbx postfix/smtpd[2]: connect from c[192.0.2.3]\n".
    "Nov 15 10:10:01 pbx postfix/smtpd[2]: disconnect from c[192.0.2.3]\n".
    "Nov 15 10:30:00 pbx postfix/submission/smtpd[3]: connect from d[192.0.2.4]\n".
    "2026-11-15T10:45:00.123456-05:00 pbx postfix/smtpd[4]: connect from e[192.0.2.5]\n".
    "Nov 15 11:00:00 pbx postfix/smtpd[5]: connect from f[192.0.2.6]\n");
touch("$log/maillog", $now);
touch("$log/maillog-20261108", mktime(10, 5, 0, 11, 15, 2026));   // rotado a las 10:05
$sp = base_paths() + array('maillog' => "$log/maillog", 'now' => $now, 'timezone' => 'America/Bogota');
// log.mail_source=file (datos de plataforma EL10, etiqueta el10-final): archivos de rsyslog
$extra = $el10;
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), $sp, '', $extra);
check($rc === 0, "postfix_stats rc 0 ($err)");
check(strpos($err, 'PHPWARN') === FALSE, 'postfix_stats without PHP warnings');
$rows = $db->query("SELECT date, unix_time, total, type FROM statistics WHERE type=0 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$h = mktime(10, 0, 0, 11, 15, 2026);
check(count($rows) == 1 && $rows[0]['date'] === '2026-11-15 10:00:00' && (int)$rows[0]['unix_time'] === $h
    && (int)$rows[0]['total'] === 4 && (int)$rows[0]['type'] === 0, 'hourly row: 4 connections in 10:00-11:00 across rotated logs');
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), $sp, '', $extra);
check($db->query("SELECT COUNT(*) FROM statistics WHERE type=0")->fetchColumn() == 1, 'second run in the same hour does not duplicate');
check($db->query("SELECT COUNT(*) FROM statistics WHERE type=1")->fetchColumn() == 1 &&
    $db->query("SELECT total FROM statistics WHERE type=1")->fetchColumn() == 4, 'at 12:xx (hour multiple of 6) the 6-hour aggregate is stored');

// agregado de 6 horas cuando la hora actual es múltiplo de 6 (18:05: fila horaria
// de las 16:00, suma de las filas desde las 11:00)
$db->exec('DELETE FROM statistics');
for ($i = 11; $i <= 15; $i++)
    $db->exec("INSERT INTO statistics (date, unix_time, total, type) VALUES ('x', ".mktime($i, 0, 0, 11, 15, 2026).", 1, 0)");
$now2 = mktime(18, 5, 0, 11, 15, 2026);
touch("$log/maillog", $now2);
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), array_merge($sp, array('now' => $now2)), '', $extra);
$t1 = $db->query("SELECT total FROM statistics WHERE type=1")->fetchAll(PDO::FETCH_COLUMN);
check($rc === 0 && count($t1) == 1 && (int)$t1[0] === 5, "6-hour aggregate stored at 18:05 (".json_encode($t1)." $err)");

// log grande, memoria acotada
$big = fopen("$log/maillog", 'w');
$line = "Nov 15 10:20:00 pbx postfix/smtpd[9]: connect from x[192.0.2.9]\n";
for ($i = 0; $i < 200000; $i++) fwrite($big, $line);
fclose($big);
touch("$log/maillog", $now);
$db->exec('DELETE FROM statistics');
$sp['memory_report'] = TRUE;
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), $sp, '', $extra);
$tot = $db->query("SELECT total FROM statistics WHERE type=0")->fetchColumn();
check($rc === 0 && (int)$tot === 200001, "large log counted ($tot)");
check(preg_match('/peak_memory=(\d+)/', $out, $m) && (int)$m[1] < 8 * 1024 * 1024, 'peak memory under 8 MiB for a 13 MB log'.(isset($m[1]) ? " ({$m[1]})" : ''));

// log.mail_source=journal (datos de la plataforma Debian): los mismos eventos registrados por journalctl
// --output=short-iso dan los mismos contadores; file.mail_log no se lee
$extra = array('preload' => __DIR__.'/root_helpers_testlib.inc.php');
$db->exec('DELETE FROM statistics');
$journal = "2026-11-15T09:59:59-05:00 pbx postfix/smtpd[1]: connect from a[192.0.2.1]\n".
    "2026-11-15T10:00:01-05:00 pbx postfix/smtpd[1]: connect from b[192.0.2.2]\n".
    "2026-11-15T10:10:00-05:00 pbx postfix/smtpd[2]: connect from c[192.0.2.3]\n".
    "2026-11-15T10:10:01-05:00 pbx postfix/smtpd[2]: disconnect from c[192.0.2.3]\n".
    "2026-11-15T10:30:00-05:00 pbx postfix/submission/smtpd[3]: connect from d[192.0.2.4]\n".
    "2026-11-15T10:45:00-05:00 pbx postfix/smtpd[4]: connect from e[192.0.2.5]\n".
    "2026-11-15T11:00:00-05:00 pbx postfix/smtpd[5]: connect from f[192.0.2.6]\n";
$jkey = 'journalctl -u postfix.service --output=short-iso --no-pager --quiet --since @'.$h.' --until @'.($h + 3600);
fixtures(array($jkey => $journal));
$jp = base_paths() + array('journalctl' => "$bin/journalctl", 'maillog' => "$log/maillog", 'now' => $now, 'timezone' => 'America/Bogota');
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), $jp, '', $extra);
check($rc === 0 && call_argvs() === array($jkey), "journal: one journalctl argv call for the hour (".json_encode(call_argvs())." $err)");
$rows = $db->query("SELECT date, unix_time, total, type FROM statistics WHERE type=0 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
check(count($rows) == 1 && $rows[0]['date'] === '2026-11-15 10:00:00' && (int)$rows[0]['unix_time'] === $h
    && (int)$rows[0]['total'] === 4, 'journal: the same hourly counter as the file fixture (4)');
check($db->query("SELECT total FROM statistics WHERE type=1")->fetchColumn() == 4, 'journal: the same 6-hour aggregate');
// journalctl failing: nothing stored, exit 1
$db->exec('DELETE FROM statistics');
fixtures(array($jkey => array('rc' => 1, 'err' => 'Failed to open journal')));
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), $jp, '', $extra);
check($rc === 1 && $db->query("SELECT COUNT(*) FROM statistics")->fetchColumn() == 0, 'journal: journalctl error, nothing stored, exit 1');
// una fuente desconocida se rechaza antes de que se ejecute nada
fixtures(array());
list($rc, $out, $err) = run_file("$SCRIPTS/postfix_stats.php", 'ps_main', array(), $jp, '', $extra + array('platform' => array('log.mail_source' => 'syslog')));
check($rc === 1 && count(calls()) == 0 && strpos($err, 'log.mail_source') !== FALSE, 'unknown log.mail_source: exit 1, nothing run');

finish();
