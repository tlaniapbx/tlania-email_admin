#!/usr/bin/php
<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-27.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/*
  vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 4.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
*/

/*
 * Asterisk (nunca root), cada hora en el minuto 01 (tlania-postfix-stats.timer, con los
 * grupos systemd-journal y adm para leer el journal o el log de correo): estadísticas de
 * conexiones SMTP para el módulo email_stats, en la tabla "statistics" de email.db (existente:
 * email_db() nunca la crea; si falta, exit 1 con el motivo en stderr)
 * table:
 *   type 0  conexiones ("...]: connect from ...") durante la hora que
 *           comenzó hace dos horas, una fila por hora
 *   type 1  suma de las filas type 0 de las últimas 6 horas, cuando la hora
 *           actual es múltiplo de 6 (se conserva 10 días)
 *   type 2  suma de las filas type 0 desde mediados/fin de mes, a las 00:xx del
 *           día 1 y 16 (se conserva 380 días; las filas type 0 más antiguas se eliminan)
 *
 * Fuente elegida por log.mail_source de la capa de plataforma:
 *   file     la bitácora de correo de rsyslog (file.mail_log) y sus rotaciones sin comprimir
 *            (maillog-YYYYMMDD, maillog.N), leídas línea por línea (memoria acotada), con las marcas de tiempo
 *            tradicionales "Mmm dd HH:MM:SS" o las de RFC 3339;
 *   journal  el journal de systemd de unit.postfix (trixie: postfix.service ejecuta el maestro;
 *            postfix@-.service permanece inactivo, medido), solo la hora objetivo:
 *            journalctl --output=short-iso mediante una llamada con argv, leída línea por línea.
 * Instalado con dueño root como /usr/share/tlania/email/postfix_stats.php.
 */

$__emailLib = (isset($GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir'] : '/usr/share/tlania/libs/email';
require_once $__emailLib.'/emailHelper.php';
unset($__emailLib);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(ps_main($argv));
}

function ps_main(array $argv)
{
    ps_set_timezone();
    $now = email_now();
    $hourNow = mktime((int)date('H', $now), 0, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
    $target = $hourNow - 2 * 3600;

    $source = email_platform_path('mail_source', 'log.mail_source');
    if ($source === 'journal') {
        $count = ps_count_journal($target, $target + 3600);
        if (is_null($count)) return 1;
        $have = TRUE;
    } elseif ($source === 'file') {
        $files = ps_log_files(email_platform_path('maillog', 'file.mail_log'));
        $count = 0;
        foreach ($files as $f) $count += ps_count_connections($f, $target, $target + 3600);
        $have = (count($files) > 0);
    } else {
        fwrite(STDERR, 'ERR: unknown log.mail_source '.json_encode($source)." (file or journal)\n");
        return 1;
    }
    $rc = 0;
    if ($have) {
        try {
            $db = email_db();
            $db->beginTransaction();
            ps_store($db, date('Y-m-d H:00:00', $target), $target, $count, 0);

            if ((int)date('G', $now) % 6 == 0) ps_aggregate_6h($db, $target);
            if (in_array(date('d', $now), array('01', '16'), TRUE) && date('H', $now) === '00')
                ps_aggregate_month($db, $target);
            $db->commit();
        } catch (PDOException $e) {
            if (isset($db) && $db->inTransaction()) $db->rollBack();
            fwrite(STDERR, 'ERR: '.$e->getMessage()."\n");
            $rc = 1;
        }
    }
    if (email_path('memory_report', FALSE)) echo 'peak_memory='.memory_get_peak_usage()."\n";
    return $rc;
}

/** Zona horaria del sistema cuando php.ini no define ninguna. */
function ps_set_timezone()
{
    $tz = email_path('timezone', NULL);
    if (is_null($tz) && ini_get('date.timezone') == '') {
        $l = @readlink('/etc/localtime');
        if (is_string($l) && preg_match('#zoneinfo/(.+)$#', $l, $m)) $tz = $m[1];
    }
    if (is_string($tz) && in_array($tz, timezone_identifiers_list(), TRUE)) date_default_timezone_set($tz);
}

/** El log y sus rotaciones sin comprimir, de la más antigua a la más reciente. */
function ps_log_files($base)
{
    $files = array();
    foreach (array_merge(glob($base.'-*') ?: array(), glob($base.'.[0-9]*') ?: array()) as $f) {
        if (is_file($f) && !preg_match('/\.(gz|xz|bz2|zst)$/', $f)) $files[] = $f;
    }
    if (is_file($base)) $files[] = $base;
    usort($files, function ($a, $b) { return filemtime($a) - filemtime($b); });
    return $files;
}

/** Marca de tiempo de una línea de log, NULL si no tiene. */
function ps_line_time($line, $fileYear, $fileMonth)
{
    static $months = array('Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6,
        'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12);
    if (preg_match('/^([A-Z][a-z]{2}) +([0-9]{1,2}) ([0-9]{2}):([0-9]{2}):([0-9]{2}) /', $line, $m)) {
        if (!isset($months[$m[1]])) return NULL;
        $month = $months[$m[1]];
        // sin año en la línea: un mes posterior a la última escritura del archivo es del año anterior
        $year = ($month > $fileMonth) ? $fileYear - 1 : $fileYear;
        return mktime((int)$m[3], (int)$m[4], (int)$m[5], $month, (int)$m[2], $year);
    }
    if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.[0-9]+)?(Z|[+-][0-9]{2}:[0-9]{2})? /', $line, $m)) {
        $t = strtotime($m[1].(isset($m[2]) ? $m[2] : ''));
        return ($t === FALSE) ? NULL : $t;
    }
    return NULL;
}

/** Conexiones SMTP registradas en [$from, $to) en $file, leídas línea por línea. */
function ps_count_connections($file, $from, $to)
{
    $mtime = filemtime($file);
    if ($mtime === FALSE || $mtime < $from) return 0;
    $fh = @fopen($file, 'r');
    if ($fh === FALSE) return 0;
    $fileYear = (int)date('Y', $mtime);
    $fileMonth = (int)date('n', $mtime);
    $n = 0;
    while (($line = fgets($fh, 8192)) !== FALSE) {
        $t = ps_line_time($line, $fileYear, $fileMonth);
        if (is_null($t) || $t < $from) continue;
        if ($t >= $to + 3600) break;    // log cronológico, una hora de margen
        if ($t < $to && strpos($line, ']: connect from ') !== FALSE) $n++;
    }
    fclose($fh);
    return $n;
}

/**
 * Conexiones SMTP registradas en [$from, $to) por la unidad postfix, leídas de
 * journalctl línea por línea; NULL (con el motivo en stderr) cuando journalctl falla.
 */
function ps_count_journal($from, $to)
{
    $argv = array(email_path('journalctl', '/usr/bin/journalctl'),
        '-u', email_unit('postfix'), '--output=short-iso', '--no-pager', '--quiet',
        '--since', '@'.(int)$from, '--until', '@'.(int)$to);
    $pipes = NULL;
    $proc = @proc_open($argv, array(
        0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w'),
    ), $pipes);
    if (!is_resource($proc)) {
        fwrite(STDERR, "ERR: cannot run journalctl\n");
        return NULL;
    }
    $n = 0;
    while (($line = fgets($pipes[1], 8192)) !== FALSE) {
        $t = ps_line_time($line, 0, 0);
        if (!is_null($t) && $t >= $from && $t < $to && strpos($line, ']: connect from ') !== FALSE) $n++;
    }
    fclose($pipes[1]);
    $rc = proc_close($proc);
    if ($rc != 0) {
        fwrite(STDERR, "ERR: journalctl failed ($rc)\n");
        return NULL;
    }
    return $n;
}

/** Inserta (o reemplaza, en una re-ejecución) la fila de $type para $unixTime. */
function ps_store($db, $date, $unixTime, $total, $type)
{
    $db->prepare('DELETE FROM statistics WHERE unix_time = ? AND type = ?')->execute(array($unixTime, $type));
    $db->prepare('INSERT INTO statistics (date, unix_time, total, type) VALUES (?, ?, ?, ?)')
        ->execute(array($date, $unixTime, $total, $type));
}

/** Filas de type 0 desde $since, de la más antigua a la más reciente. */
function ps_hourly_since($db, $since)
{
    $sth = $db->prepare('SELECT date, unix_time, total FROM statistics WHERE unix_time >= ? AND type = 0 ORDER BY unix_time');
    $sth->execute(array($since));
    return $sth->fetchAll(PDO::FETCH_ASSOC);
}

function ps_aggregate_6h($db, $target)
{
    $rows = ps_hourly_since($db, $target - 5 * 3600);
    if (count($rows) == 0) return;
    $total = array_sum(array_map('intval', array_column($rows, 'total')));
    $ts = (int)$rows[0]['unix_time'];
    ps_store($db, $rows[0]['date'], $ts, $total, 1);
    $db->prepare('DELETE FROM statistics WHERE unix_time < ? AND type = 1')->execute(array($ts - 10 * 86400));
}

function ps_aggregate_month($db, $target)
{
    $back = array('28' => 12, '29' => 13, '30' => 14, '15' => 14, '31' => 15);
    $d = date('d', $target);
    $rows = ps_hourly_since($db, $target - (isset($back[$d]) ? $back[$d] : 14) * 86400);
    if (count($rows) == 0) return;
    $total = array_sum(array_map('intval', array_column($rows, 'total')));
    $ts = (int)$rows[0]['unix_time'];
    ps_store($db, $rows[0]['date'], $ts, $total, 2);
    $db->prepare('DELETE FROM statistics WHERE unix_time < ? AND type = 0')->execute(array($ts));
    $db->prepare('DELETE FROM statistics WHERE unix_time < ? AND type = 2')->execute(array($ts - 380 * 86400));
}
