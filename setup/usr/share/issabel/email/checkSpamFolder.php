#!/usr/bin/php
<?php
/*
 * Root cron (/etc/cron.d/checkSpamFolder.cron, written by spamconfig):
 * when SpamAssassin is running, give new accounts their Spam folder and
 * antispam sieve script (spamconfig --refreshspamfilter).
 * Installed root-owned as /usr/share/issabel/email/checkSpamFolder.php.
 */

$__emailLib = (isset($GLOBALS['ISSABEL_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['ISSABEL_PRIV_PATHS']['email_lib_dir'] : '/usr/share/issabel/libs/email';
require_once $__emailLib.'/emailHelper.php';
unset($__emailLib);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(csf_main($argv));
}

function csf_main(array $argv)
{
    if (email_systemctl('is-active --quiet', 'spamassassin.service') != 0) {
        fwrite(STDERR, "ERROR: spamassassin is not running\n");
        return 1;
    }
    $out = $err = NULL;
    $rc = email_run(array(email_path('spamconfig', '/usr/share/issabel/privileged/spamconfig'),
        '--refreshspamfilter'), '', $out, $err);
    if ($rc != 0) fwrite(STDERR, $out.$err);
    return $rc;
}
