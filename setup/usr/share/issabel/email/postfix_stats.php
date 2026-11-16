#!/usr/bin/php
<?php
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
 * Root cron (/etc/cron.d/postfix_stats.cron, hourly): SMTP connection
 * statistics for the email_stats module, in the email.db "statistics"
 * table:
 *   type 0  connections ("...]: connect from ...") during the hour that
 *           started two hours ago, one row per hour
 *   type 1  sum of the type 0 rows of the last 6 hours, when the current
 *           hour is a multiple of 6 (kept 10 days)
 *   type 2  sum of the type 0 rows since mid/end of month, at 00:xx on the
 *           1st and 16th (kept 380 days; older type 0 rows are dropped)
 *
 * Reads the rsyslog /var/log/maillog and its uncompressed rotations
 * (maillog-YYYYMMDD, maillog.N) line by line (bounded memory), both the
 * traditional "Mmm dd HH:MM:SS" and the RFC 3339 timestamp formats.
 * Installed root-owned as /usr/share/issabel/email/postfix_stats.php.
 */

$__emailLib = (isset($GLOBALS['ISSABEL_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['ISSABEL_PRIV_PATHS']['email_lib_dir'] : '/usr/share/issabel/libs/email';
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

    $files = ps_log_files(email_path('maillog', '/var/log/maillog'));
    $rc = 0;
    if (count($files) > 0) {
        $count = 0;
        foreach ($files as $f) $count += ps_count_connections($f, $target, $target + 3600);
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

/** Timezone of the system when php.ini sets none. */
function ps_set_timezone()
{
    $tz = email_path('timezone', NULL);
    if (is_null($tz) && ini_get('date.timezone') == '') {
        $l = @readlink('/etc/localtime');
        if (is_string($l) && preg_match('#zoneinfo/(.+)$#', $l, $m)) $tz = $m[1];
    }
    if (is_string($tz) && in_array($tz, timezone_identifiers_list(), TRUE)) date_default_timezone_set($tz);
}

/** The log and its uncompressed rotations, oldest first. */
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

/** Timestamp of a log line, NULL when it has none. */
function ps_line_time($line, $fileYear, $fileMonth)
{
    static $months = array('Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6,
        'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12);
    if (preg_match('/^([A-Z][a-z]{2}) +([0-9]{1,2}) ([0-9]{2}):([0-9]{2}):([0-9]{2}) /', $line, $m)) {
        if (!isset($months[$m[1]])) return NULL;
        $month = $months[$m[1]];
        // no year in the line: a month after the file's last write is last year
        $year = ($month > $fileMonth) ? $fileYear - 1 : $fileYear;
        return mktime((int)$m[3], (int)$m[4], (int)$m[5], $month, (int)$m[2], $year);
    }
    if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.[0-9]+)?(Z|[+-][0-9]{2}:[0-9]{2})? /', $line, $m)) {
        $t = strtotime($m[1].(isset($m[2]) ? $m[2] : ''));
        return ($t === FALSE) ? NULL : $t;
    }
    return NULL;
}

/** SMTP connections logged in [$from, $to) in $file, read line by line. */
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
        if ($t >= $to + 3600) break;    // chronological log, one hour of slack
        if ($t < $to && strpos($line, ']: connect from ') !== FALSE) $n++;
    }
    fclose($fh);
    return $n;
}

/** Insert (or replace, on a re-run) the row of $type for $unixTime. */
function ps_store($db, $date, $unixTime, $total, $type)
{
    $db->prepare('DELETE FROM statistics WHERE unix_time = ? AND type = ?')->execute(array($unixTime, $type));
    $db->prepare('INSERT INTO statistics (date, unix_time, total, type) VALUES (?, ?, ?, ?)')
        ->execute(array($date, $unixTime, $total, $type));
}

/** Rows of type 0 since $since, oldest first. */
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
