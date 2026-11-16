#!/usr/bin/php
<?php
/*
 * Root cron (/etc/cron.d/checkSpamFolder.cron, written by spamconfig):
 * delete the messages older than DAYS (1-365) from every account's Spam
 * folder, as the Cyrus admin over IMAP.
 * Usage: deleteSpam.php DAYS
 * Installed root-owned as /usr/share/issabel/email/deleteSpam.php.
 */

$__emailLib = (isset($GLOBALS['ISSABEL_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['ISSABEL_PRIV_PATHS']['email_lib_dir'] : '/usr/share/issabel/libs/email';
require_once $__emailLib.'/emailHelper.php';
unset($__emailLib);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(ds_main($argv));
}

function ds_main(array $argv)
{
    if (count($argv) != 2 || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$argv[1]) || (int)$argv[1] > 365) {
        fwrite(STDERR, "Usage: deleteSpam.php DAYS (1-365)\n");
        return 1;
    }
    $days = (int)$argv[1];
    if (email_systemctl('is-active --quiet', 'spamassassin.service') != 0) {
        fwrite(STDERR, "ERROR: spamassassin is not running\n");
        return 1;
    }
    $sinceDate = date('d-M-Y', email_now() - $days * 86400);
    try {
        $accounts = email_db()->query('SELECT username FROM accountuser ORDER BY username')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        fwrite(STDERR, 'ERROR: failed to read accounts - '.$e->getMessage()."\n");
        return 1;
    }
    if (count($accounts) == 0) return 0;
    $cyr = email_imap_admin_login();
    if ($cyr === FALSE) return 1;
    $bVirt = email_virtdomains();
    foreach ($accounts as $email) {
        if (!email_valid_account($email, $bVirt)) continue;
        $folder = email_spam_folder($email);
        if (!$cyr->select($folder)) {
            fwrite(STDERR, "WARN: cannot select $folder: ".$cyr->getMessage()."\n");
            continue;
        }
        $uids = $cyr->search_before($sinceDate);
        if ($uids === FALSE) {
            fwrite(STDERR, "WARN: search failed in $folder: ".$cyr->getMessage()."\n");
            continue;
        }
        if (count($uids) == 0) continue;
        if (!$cyr->store_deleted($uids) || !$cyr->expunge())
            fwrite(STDERR, "WARN: cannot delete old spam of $email: ".$cyr->getMessage()."\n");
    }
    $cyr->imap_logout();
    return 0;
}
