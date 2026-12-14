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
 * Pruebas de los helpers root spamconfig y vacationconfig con
 * postconf/systemctl simulados y falsos IMAP/ManageSieve que responden automáticamente: edición
 * de local.cf por clave (texto de encabezado hostil rechazado), master.cf solo mediante
 * postconf -M/-P, archivos cron con contenido fijo escritos con temp+rename,
 * spamassassin ausente -> salida 2, scripts sieve con texto escapado.
 * Ejecutar: php tests/spamconfig_vacationconfig_helpers_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/root_helpers_testlib.inc.php';

$spam = "$PRIV/spamconfig";
$vac = "$PRIV/vacationconfig";
$tmp = e2_setup(array('postconf', 'systemctl'));
$bin = "$tmp/bin";

foreach (array($spam, $vac) as $f) {
    $src = file_get_contents($f);
    $b = basename($f);
    check(strpos($src, '/var/www/html') === FALSE, "$b loads nothing from /var/www/html");
    check(stripos($src, "'palosanto'") === FALSE, "$b has no default cyrus password");
    check(!preg_match('/\b(system|exec|shell_exec|passthru|popen)\s*\(/', $src), "$b runs no shell commands");
    check(strpos($src, 'chkconfig') === FALSE && strpos($src, '/sbin/service') === FALSE, "$b uses no service/chkconfig");
    check(strpos($src, "'/var/www/") === FALSE || strpos($src, "'/var/www/db/") !== FALSE, "$b cron targets outside /var/www");
}

@mkdir("$tmp/cron.d", 0755);
$db = new PDO("sqlite:$tmp/email.db");
$db->exec(file_get_contents(dirname(__DIR__).'/setup/db/install/email/1_schema.sql'));
$db->exec("CREATE TABLE messages_vacations (id integer primary key, account varchar(150), subject varchar(150), body text, vacation varchar(5), ini_date date, end_date date)");
$db->exec("INSERT INTO accountuser (username, password, id_domain, quota) VALUES ('john@example.com', 'jpw', 1, 100)");
$db->exec("INSERT INTO messages_vacations (account, subject, body, vacation, ini_date, end_date) VALUES ('john@example.com', 'Out \"of\" office', 'Back on {END_DATE}\\ \"ok\"', 'yes', '2026-01-01', '2026-12-31')");

function spaths($installed = TRUE)
{
    global $tmp, $bin;
    file_put_contents("$tmp/imapd.conf", "virtdomains: yes\n");
    file_put_contents("$tmp/tlania.conf", "cyrususerpwd=adminpw\n");
    if ($installed) file_put_contents("$tmp/spamd", ''); else @unlink("$tmp/spamd");
    return array(
        'sqlite_dsn' => "sqlite:$tmp/email.db",
        'imapd_conf' => "$tmp/imapd.conf",
        'tlania_conf' => "$tmp/tlania.conf",
        'spamd' => "$tmp/spamd",
        'local_cf' => "$tmp/local.cf",
        'spam_cron' => "$tmp/cron.d/tlania-checkspamfolder",
        'vacation_cron' => "$tmp/cron.d/vacations",
        'postconf' => "$bin/postconf",
        'systemctl' => "$bin/systemctl",
        'imap_transport_factory' => 'e2_imap_factory',
        'sieve_transport_factory' => 'e2_sieve_factory',
    );
}
function run_sp(array $argv, array $paths, array $extra = array())
{
    global $spam;
    return run_file($spam, 'spam_main', $argv, $paths, '', $extra + array('preload' => __DIR__.'/root_helpers_testlib.inc.php'));
}
/* los datos de plataforma de EL10 (valores de el10-final): fijan el comportamiento anterior */
function el10()
{
    global $PLATFORM_EL10;
    return array('platform_file' => $PLATFORM_EL10);
}
function run_vac(array $argv, array $paths)
{
    global $vac;
    return run_file($vac, 'vac_main', $argv, $paths, '', array('preload' => __DIR__.'/root_helpers_testlib.inc.php'));
}

// ------------------------------------------------- setlevelheader
$orig = "# local.cf\nrequired_hits 5\nrewrite_header Subject [SPAM]\nreport_safe 0\n";
file_put_contents("$tmp/local.cf", $orig);
chmod("$tmp/local.cf", 0640);
foreach (array("[SPAM]\nloadplugin Evil /tmp/x.pm", "[SPAM]\r\nallow_user_rules 1", str_repeat('x', 200), '') as $bad) {
    fixtures(array());
    list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', '5', '--headersubject', $bad), spaths());
    check($rc === 1 && file_get_contents("$tmp/local.cf") === $orig, 'setlevelheader refuses '.json_encode(substr($bad, 0, 40)));
}
foreach (array('5x', '-1', "5\n", '1000') as $bad) {
    list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', $bad, '--headersubject', '[S]'), spaths());
    check($rc === 1 && file_get_contents("$tmp/local.cf") === $orig, 'setlevelheader refuses hits '.json_encode($bad));
}
fixtures(array());
list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', '7', '--headersubject', '[ПОЧТА СПАМ _SCORE_]'), spaths());
check($rc === 0, "setlevelheader rc 0 ($err)");
check(file_get_contents("$tmp/local.cf") === "# local.cf\nrequired_hits 7\nrewrite_header Subject [ПОЧТА СПАМ _SCORE_]\nreport_safe 0\n",
    'local.cf keyed edit: only required_hits and rewrite_header changed');
check((fileperms("$tmp/local.cf") & 0777) === 0640, 'local.cf mode preserved');
check(in_array('systemctl try-reload-or-restart spamd.service', call_argvs()), 'spamd reloaded via systemctl argv (unit.spamd)');
file_put_contents("$tmp/local.cf", $orig);
fixtures(array());
list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', '7', '--headersubject', '[S]'), spaths(), el10());
check($rc === 0 && in_array('systemctl try-reload-or-restart spamassassin.service', call_argvs()),
    'EL10 platform data: spamassassin.service reloaded as before');
file_put_contents("$tmp/local.cf", "report_safe 0\n#required_hits 3\n");
list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', '4', '--headersubject', '*SPAM*'), spaths());
check($rc === 0 && file_get_contents("$tmp/local.cf") === "report_safe 0\n#required_hits 3\nrequired_hits 4\nrewrite_header Subject *SPAM*\n",
    'missing keys appended, comments untouched');

// sin --headersubject (política «Capturar Spam»): solo cambia required_hits; rewrite_header queda igual
file_put_contents("$tmp/local.cf", $orig);
fixtures(array());
list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', '8'), spaths());
check($rc === 0 && file_get_contents("$tmp/local.cf") === "# local.cf\nrequired_hits 8\nrewrite_header Subject [SPAM]\nreport_safe 0\n",
    "setlevelheader without subject: only required_hits changed ($err)");
file_put_contents("$tmp/local.cf", "report_safe 0\n");
list($rc, $out, $err) = run_sp(array('--setlevelheader', '--requiredhits', '3'), spaths());
check($rc === 0 && file_get_contents("$tmp/local.cf") === "report_safe 0\nrequired_hits 3\n",
    'setlevelheader without subject: no rewrite_header line added');

// ruta de spamd desde la capa de plataforma (bin.spamd) cuando el auxiliar no tiene sustitución
$p = spaths();
unset($p['spamd']);
fixtures(array());
list($rc, $out, $err) = run_sp(array('--disablespamfilter'), $p, array('platform' => array('bin.spamd' => "$tmp/spamd")));
check($rc === 0, "bin.spamd from the platform layer: installed ($err)");
fixtures(array());
list($rc, $out, $err) = run_sp(array('--disablespamfilter'), $p, array('platform' => array('bin.spamd' => "$tmp/no-spamd")));
check($rc === 2 && stripos($out, 'not installed') !== FALSE && count(calls()) == 0, 'bin.spamd missing: exit 2, nothing run');

// no instalado: salida 2
foreach (array(array('--setlevelheader', '--requiredhits', '5', '--headersubject', 'x'),
    array('--enablespamfilter'), array('--disablespamfilter'), array('--refreshspamfilter')) as $a) {
    fixtures(array());
    list($rc, $out, $err) = run_sp($a, spaths(FALSE));
    check($rc === 2 && stripos($out.$err, 'not installed') !== FALSE && count(calls()) == 0, 'spamassassin missing: exit 2 for '.$a[0]);
}

// ------------------------------------------------- enable / cron
fixtures(array());
net_fixtures(array());
symlink("$tmp/victim", "$tmp/cron.d/tlania-checkspamfolder");
file_put_contents("$tmp/victim", "keep\n");
list($rc, $out, $err) = run_sp(array('--enablespamfilter', '--deleteperiod', '14'), spaths());
check($rc === 0, "enablespamfilter rc 0 ($err)");
check(strpos($err, 'PHPWARN') === FALSE, 'enablespamfilter without PHP warnings'.(strpos($err, 'PHPWARN') !== FALSE ? ": $err" : ''));
$cron = "$tmp/cron.d/tlania-checkspamfolder";
check(!is_link($cron) && file_get_contents("$tmp/victim") === "keep\n", 'cron symlink replaced, target untouched');
check(file_get_contents($cron) ===
    "55 23 * * * root /usr/bin/php -q /usr/share/tlania/email/checkSpamFolder.php\n".
    "59 23 * * * root /usr/bin/php -q /usr/share/tlania/email/deleteSpam.php 14\n", 'spam cron fixed content');
check((fileperms($cron) & 0777) === 0644 && fileowner($cron) === getmyuid(), 'spam cron mode 0644, owned by the helper user');
$a = call_argvs();
check(in_array('postconf -M spamfilter/unix=spamfilter unix - n n - - pipe flags=Rq user=spamfilter argv=/usr/lib/tlania-email/spamfilter.sh -f ${sender} -- ${recipient}', $a),
    'spamfilter service via postconf -M');
check(in_array('postconf -P smtp/inet/content_filter=spamfilter:dummy', $a), 'content_filter via postconf -P');
check(in_array('systemctl try-reload-or-restart postfix.service', $a), 'postfix reloaded');
check(in_array('systemctl enable spamd.service', $a) && in_array('systemctl restart spamd.service', $a), 'spamd enabled and restarted (unit.spamd)');
$n = net_cmds();
$joined = implode("\n", $n);
check(strpos($joined, 'CREATE "user/john/Spam@example.com"') !== FALSE, 'Spam folder created');
check(strpos($joined, 'SUBSCRIBE "Spam"') !== FALSE
    && count(preg_grep('/^A[0-9]+ AUTHENTICATE PLAIN '.preg_quote(base64_encode("john@example.com\0cyrus\0adminpw"), '/').'$/', $n)) == 1,
    'user subscribed to Spam through the admin acting for the user');
check(strpos($joined, '"jpw"') === FALSE, 'the stored account password is never used');
$put = preg_grep('/^PUTSCRIPT "scriptTest.sieve"/', $n);
check(count($put) == 1 && strpos(reset($put), 'fileinto "Spam";') !== FALSE, 'antispam sieve script uploaded');
check(in_array('SETACTIVE "scriptTest.sieve"', $n), 'antispam script activated');
check(preg_grep('/^AUTHENTICATE "PLAIN" "/', $n) && strpos($joined, base64_encode("john@example.com\0cyrus\0adminpw")) !== FALSE,
    'sieve proxy login as cyrus for the user');

foreach (array('0', '366', '7; rm -rf /', '1e3', '') as $bad) {
    fixtures(array());
    list($rc, $out, $err) = run_sp(array('--enablespamfilter', '--deleteperiod', $bad), spaths());
    check($rc === 1 && count(calls()) == 0, 'enablespamfilter refuses period '.json_encode($bad));
}

check(preg_match('/^[A-Za-z0-9_-]+$/D', basename($cron)) === 1, 'spam cron name is accepted by Debian cron (no dot)');

// migración del nombre anterior (con punto, ignorado por cron): contenido, modo y dueño se conservan
$legacy = "$tmp/cron.d/checkSpamFolder.cron";
fixtures(array());
$body = "59 23 * * * root /usr/bin/php -q /usr/share/tlania/email/deleteSpam.php 30\n";
@unlink($cron);
file_put_contents($legacy, $body);
chmod($legacy, 0640);
list($rc, $out, $err) = run_sp(array('--getdeleteperiod'), spaths());
check($rc === 0 && $out === "30\n" && !file_exists($legacy) && file_get_contents($cron) === $body
    && (fileperms($cron) & 0777) === 0640, "legacy cron renamed on getdeleteperiod, content and mode kept ($err)");
list($rc, $out, $err) = run_sp(array('--getdeleteperiod'), spaths());
check($rc === 0 && $out === "30\n" && file_get_contents($cron) === $body, 'migration idempotent');
file_put_contents($legacy, "stale\n");
list($rc, $out, $err) = run_sp(array('--getdeleteperiod'), spaths());
check($rc === 0 && !file_exists($legacy) && file_get_contents($cron) === $body, 'current cron wins, stale legacy removed');
file_put_contents($cron, "55 23 * * * root /usr/bin/php -q /usr/share/tlania/email/checkSpamFolder.php\n".
    "59 23 * * * root /usr/bin/php -q /usr/share/tlania/email/deleteSpam.php 14\n");
chmod($cron, 0644);

// getdeleteperiod
list($rc, $out, $err) = run_sp(array('--getdeleteperiod'), spaths());
check($rc === 0 && $out === "14\n", 'getdeleteperiod reads the cron');

// enable sin período: cron eliminado
fixtures(array());
net_fixtures(array('/^LISTSCRIPTS/' => "\"vacations.sieve\" ACTIVE\r\n"));
list($rc, $out, $err) = run_sp(array('--enablespamfilter'), spaths());
check($rc === 0 && !file_exists($cron), "enable without period removes the cron ($err)");
list($rc, $out, $err) = run_sp(array('--getdeleteperiod'), spaths());
check($rc === 0 && $out === "0\n", 'getdeleteperiod 0 without cron');
$n = net_cmds();
$put = array_values(preg_grep('/^PUTSCRIPT "vacations.sieve"/', $n));
check(count($put) == 1, 'active vacation script re-uploaded (antispam filing off without a delete period)');
if (count($put) == 1) {
    check(strpos($put[0], 'require ["fileinto","vacation"];') !== FALSE, 'vacation+antispam require line');
    check(strpos($put[0], ':subject "Out \\"of\\" office"') !== FALSE, 'vacation subject escaped for sieve');
    check(strpos($put[0], 'Back on 2026-12-31\\\\ \\"ok\\"') !== FALSE, 'vacation body {END_DATE} expanded and escaped');
}

// disable
fixtures(array());
list($rc, $out, $err) = run_sp(array('--disablespamfilter'), spaths());
check($rc === 0 && in_array('systemctl disable --now spamd.service', call_argvs()), 'disable via systemctl disable --now (unit.spamd)');
// smtpd debe dejar de entregar correo al pipe spamfilter una vez que spamd está apagado
check(in_array('postconf -PX smtp/inet/content_filter', call_argvs()), 'disable removes smtp/inet content_filter (postconf -PX)');
check(in_array('systemctl try-reload-or-restart postfix.service', call_argvs()), 'disable reloads postfix');

// las unidades provienen de la capa de plataforma: unit.postfix, unit.spamd
fixtures(array());
list($rc, $out, $err) = run_sp(array('--disablespamfilter'), spaths(),
    array('platform' => array('unit.postfix' => 'postfix-x', 'unit.spamd' => 'spamd-x')));
check($rc === 0 && in_array('systemctl try-reload-or-restart postfix-x.service', call_argvs())
    && in_array('systemctl disable --now spamd-x.service', call_argvs()), 'postfix and spamd units from the platform layer');
// Datos de plataforma EL10 (etiqueta el10-final): los comandos de la línea congelada
fixtures(array());
list($rc, $out, $err) = run_sp(array('--disablespamfilter'), spaths(), el10());
check($rc === 0 && call_argvs() === array('postconf -PX smtp/inet/content_filter',
    'systemctl try-reload-or-restart postfix.service', 'systemctl disable --now spamassassin.service'),
    'EL10 platform data: disable runs the el10-final commands');
fixtures(array());
net_fixtures(array());
list($rc, $out, $err) = run_sp(array('--enablespamfilter', '--deleteperiod', '14'), spaths(), el10());
$a = call_argvs();
check($rc === 0 && in_array('systemctl enable spamassassin.service', $a) && in_array('systemctl restart spamassassin.service', $a),
    'EL10 platform data: enable starts spamassassin.service as before');
// una clave de plataforma ausente se nombra, sale con 1, no se ejecuta nada
fixtures(array());
$bad = "$tmp/platform-nospamd.conf";
file_put_contents($bad, preg_replace('/^unit\.spamd=.*$/m', '', file_get_contents($PLATFORM_DEBIAN)));
list($rc, $out, $err) = run_sp(array('--disablespamfilter'), spaths(), array('platform_file' => $bad));
check($rc === 1 && strpos($err, "'unit.spamd'") !== FALSE && count(calls()) == 0,
    'unit.spamd missing from the platform data: exit 1, the key is named');

list($rc, $out, $err) = run_sp(array(), spaths());
check($rc === 1 && strpos($err, 'No action specified') !== FALSE, 'spamconfig without action rc 1');

// ------------------------------------------------- vacationconfig
$vc = "$tmp/cron.d/vacations";
list($rc, $out, $err) = run_vac(array('vacationconfig', 'exist_cron'), spaths());
check($rc === 1, 'exist_cron rc 1 without the cron');
list($rc, $out, $err) = run_vac(array('create_cron'), spaths());
check($rc === 0, "create_cron rc 0 ($err)");
check(file_get_contents($vc) === "59 00 * * * root /usr/bin/php -q /usr/share/tlania/email/disable_vacations.php\n", 'vacations cron fixed content');
check((fileperms($vc) & 0777) === 0644, 'vacations cron mode 0644');
list($rc, $out, $err) = run_vac(array('exist_cron'), spaths());
check($rc === 0, 'exist_cron rc 0 with the cron');
list($rc, $out, $err) = run_vac(array('create_cron', 'extra'), spaths());
check($rc === 1, 'create_cron refuses extra arguments');
list($rc, $out, $err) = run_vac(array('bogus'), spaths());
check($rc === 1, 'unknown vacationconfig action rc 1');

finish();
