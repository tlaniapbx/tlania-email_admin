#!/usr/bin/php
<?php
/*
 * Cron de root (/etc/cron.d/checkSpamFolder.cron, escrito por spamconfig):
 * cuando SpamAssassin está en ejecución, da a las cuentas nuevas su carpeta Spam y
 * su script sieve antispam (spamconfig --refreshspamfilter).
 * Instalado con dueño root como /usr/share/issabel/email/checkSpamFolder.php.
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
