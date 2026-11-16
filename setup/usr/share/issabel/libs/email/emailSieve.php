<?php
/*
 * Sieve scripts managed by Issabel (antispam "scriptTest.sieve" and
 * vacation "vacations.sieve") and the per-account operations on them,
 * shared by spamconfig and the disable_vacations cron.
 *
 * Installed root-owned 0644 as /usr/share/issabel/libs/email/emailSieve.php.
 * User text (vacation subject and body) is escaped as sieve quoted strings,
 * so it can never close the string and add sieve commands.
 */

require_once __DIR__.'/emailHelper.php';

define('EMAIL_SIEVE_ANTISPAM', 'scriptTest.sieve');
define('EMAIL_SIEVE_VACATION', 'vacations.sieve');

/** Sieve quoted-string body: backslash and double quote escaped. */
function email_sieve_escape($s)
{
    return str_replace(array('\\', '"'), array('\\\\', '\\"'), (string)$s);
}

function email_sieve_antispam_script()
{
    return <<<SCRIPT
require "fileinto";
if exists "X-Spam-Flag" {
    if header :is "X-Spam-Flag" "YES" {
        fileinto "Spam";
        stop;
    }
}
if exists "X-Spam-Status" {
    if header :contains "X-Spam-Status" "Yes," {
        fileinto "Spam";
        stop;
    }
}
SCRIPT;
}

/**
 * Vacation script; with $bAntispam the antispam rules go first. The
 * subject is one line (CR/LF become spaces), the body keeps its lines.
 */
function email_sieve_vacation_script($subject, $body, $bAntispam)
{
    $head = $bAntispam
        ? str_replace('require "fileinto";', 'require ["fileinto","vacation"];', email_sieve_antispam_script())
        : 'require ["fileinto","vacation"];';
    $subject = email_sieve_escape(preg_replace('/[\r\n]+/', ' ', (string)$subject));
    $body = email_sieve_escape(str_replace("\r\n", "\n", (string)$body));
    return $head."\n".<<<SCRIPT

 vacation
        # Reply at most once a day to a same sender
        :days 1
        :subject "$subject"
        # Use 'mime' parameter to compose utf-8 message, you can use
        # Non-English characters in mail body.
        :mime
"MIME-Version: 1.0
Content-Type: text/plain; charset=utf-8
Content-Transfer-Encoding: 8bit

$body
";

SCRIPT;
}

/** Replace {END_DATE} in vacation text. */
function email_sieve_expand($text, $endDate)
{
    return str_replace('{END_DATE}', (string)$endDate, (string)$text);
}

/**
 * Scripts of the session's account: array('active' => name|NULL,
 * 'names' => list). An account without scripts gives an empty list.
 */
function email_sieve_scripts($sieve)
{
    $r = array('active' => NULL, 'names' => array());
    if (!$sieve->sieve_listscripts()) return $r;
    foreach ($sieve->response as $k => $v) {
        if ($k === 'ACTIVE') $r['active'] = $v;
        $r['names'][] = $v;
    }
    return $r;
}

/** Upload and activate $name. */
function email_sieve_put_active($sieve, $name, $script, $email)
{
    if (!$sieve->sieve_sendscript($name, $script)) {
        fwrite(STDERR, "WARN: failed to upload $name for $email: {$sieve->error_raw}\n");
        return FALSE;
    }
    if (!$sieve->sieve_setactivescript($name)) {
        fwrite(STDERR, "WARN: failed to activate $name for $email: {$sieve->error_raw}\n");
        return FALSE;
    }
    return TRUE;
}
