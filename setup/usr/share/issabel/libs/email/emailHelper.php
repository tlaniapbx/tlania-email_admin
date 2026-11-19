<?php
/*
 * Common code for the root email helpers and crons (email_account,
 * spamconfig, vacationconfig, /usr/share/issabel/email/*): path overrides,
 * option parsing without PEAR, argv-only command execution, atomic file
 * replacement, password from stdin, Cyrus connections.
 *
 * Installed root-owned 0644 as /usr/share/issabel/libs/email/emailHelper.php.
 * Never loads anything from the web tree.
 */

require_once __DIR__.'/emailValidate.php';
require_once __DIR__.'/cyradm.php';
require_once __DIR__.'/sieve-php.lib.php';

/**
 * Path or setting $key, $default unless the including code (the test suite)
 * set $GLOBALS['ISSABEL_PRIV_PATHS'][$key]. Never from the command line.
 */
function email_path($key, $default)
{
    if (isset($GLOBALS['ISSABEL_PRIV_PATHS']) && is_array($GLOBALS['ISSABEL_PRIV_PATHS']) &&
        array_key_exists($key, $GLOBALS['ISSABEL_PRIV_PATHS']))
        return $GLOBALS['ISSABEL_PRIV_PATHS'][$key];
    return $default;
}

/** Current time (overridable by the tests). */
function email_now()
{
    return (int)email_path('now', time());
}

/**
 * Parse long options: "--name value" or "--name=value" for names in
 * $withValue, "--name" for names in $flags. Returns a list of
 * array(name, value|TRUE) in command line order, or an error string.
 */
function email_getopt(array $argv, array $withValue, array $flags)
{
    $r = array();
    $n = count($argv);
    for ($i = 1; $i < $n; $i++) {
        $a = $argv[$i];
        if (!is_string($a) || strncmp($a, '--', 2) != 0) return "unexpected argument ".json_encode($a);
        $eq = strpos($a, '=');
        $name = substr($a, 2, ($eq === FALSE) ? NULL : $eq - 2);
        if (in_array($name, $withValue, TRUE)) {
            if ($eq !== FALSE) {
                $r[] = array($name, (string)substr($a, $eq + 1));
            } elseif ($i + 1 < $n) {
                $r[] = array($name, (string)$argv[++$i]);
            } else {
                return "option --$name requires a value";
            }
        } elseif (in_array($name, $flags, TRUE) && $eq === FALSE) {
            $r[] = array($name, TRUE);
        } else {
            return "unrecognized option --$name";
        }
    }
    return $r;
}

/** Last value of option $name in an email_getopt() result, or NULL. */
function email_opt(array $opts, $name)
{
    $v = NULL;
    foreach ($opts as $o) if ($o[0] === $name) $v = $o[1];
    return $v;
}

/**
 * Run $argv (no shell). $stdin is written to the child's stdin; stdout and
 * stderr are captured. Returns the exit code (127 when it cannot start).
 */
function email_run(array $argv, $stdin = '', &$stdout = NULL, &$stderr = NULL)
{
    $stdout = $stderr = '';
    $pipes = NULL;
    $proc = @proc_open($argv, array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $pipes);
    if (!is_resource($proc)) return 127;
    if ((string)$stdin !== '') fwrite($pipes[0], (string)$stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc);
}

/** systemctl $verb $unit (argv). */
function email_systemctl($verb, $unit)
{
    $args = array(email_path('systemctl', '/usr/bin/systemctl'));
    foreach (explode(' ', $verb) as $v) $args[] = $v;
    $args[] = $unit;
    return email_run($args);
}

/**
 * Replace $path atomically: exclusive temporary file in the same directory
 * created with the final mode, lchown/lchgrp, rename (a symlink at $path is
 * replaced, never followed).
 */
function email_replace_file($path, $content, $mode, $uid = NULL, $gid = NULL)
{
    $tmp = NULL;
    $fh = FALSE;
    $oldmask = umask(0777 & ~$mode);
    for ($i = 0; $i < 10 && is_null($tmp); $i++) {
        $cand = dirname($path).'/.'.basename($path).'.tmp'.bin2hex(random_bytes(6));
        $fh = @fopen($cand, 'x');
        if ($fh !== FALSE) $tmp = $cand;
    }
    umask($oldmask);
    if (is_null($tmp)) {
        fwrite(STDERR, "ERR: cannot create a temporary file for $path\n");
        return FALSE;
    }
    $ok = (fwrite($fh, $content) === strlen($content)) && fflush($fh);
    fclose($fh);
    if ($ok) $ok = @chmod($tmp, $mode);
    if ($ok && !is_null($uid) && $uid !== fileowner($tmp)) $ok = @lchown($tmp, $uid);
    if ($ok && !is_null($gid) && $gid !== filegroup($tmp)) $ok = @lchgrp($tmp, $gid);
    if ($ok) $ok = @rename($tmp, $path);
    if (!$ok) {
        @unlink($tmp);
        fwrite(STDERR, "ERR: failed to write $path\n");
        return FALSE;
    }
    return TRUE;
}

/**
 * Root-owned 0644 file with fixed content (cron files): uid/gid 0 when
 * running as root, the current user otherwise (tests).
 */
function email_write_root_file($path, $content)
{
    $root = function_exists('posix_geteuid') ? (posix_geteuid() == 0) : FALSE;
    return email_replace_file($path, $content, 0644, $root ? 0 : NULL, $root ? 0 : NULL);
}

/**
 * Secret read from $stream (one line; a single trailing "\n" or "\r\n" is
 * dropped). FALSE when empty, longer than 1024 bytes, or containing NUL,
 * CR or LF.
 */
function email_read_stdin_secret($stream = NULL)
{
    if (is_null($stream)) $stream = STDIN;
    $s = stream_get_contents($stream, 1026);
    if (!is_string($s)) return FALSE;
    if (substr($s, -2) === "\r\n") $s = substr($s, 0, -2);
    elseif (substr($s, -1) === "\n") $s = substr($s, 0, -1);
    if ($s === '' || strlen($s) > 1024 || preg_match('/[\x00\r\n]/', $s)) return FALSE;
    return $s;
}

/** Is Cyrus configured with virtual domains (user@domain accounts)? */
function email_virtdomains()
{
    $lines = @file(email_path('imapd_conf', '/etc/imapd.conf'));
    foreach (is_array($lines) ? $lines : array() as $s) {
        if (preg_match('/^virtdomains\s*:\s*(yes|on|true|1|userid)\s*$/i', trim($s))) return TRUE;
    }
    return FALSE;
}

/** Cyrus admin settings, NULL when no admin password is configured. */
function email_cyrus_config()
{
    return cyradm_load_config(email_path('issabel_conf', '/etc/issabel.conf'));
}

/** Transport for a factory path key (tests), NULL for the TCP default. */
function email_transport_for($key)
{
    $f = email_path($key, NULL);
    return (is_string($f) && function_exists($f)) ? $f() : NULL;
}

/** Logged-in cyradm, or FALSE with the reason on stderr. */
function email_imap_admin_login()
{
    $cfg = email_cyrus_config();
    if (is_null($cfg)) {
        fwrite(STDERR, "ERR: Cyrus admin password (cyrususerpwd) is not configured in /etc/issabel.conf\n");
        return FALSE;
    }
    $c = new cyradm($cfg, email_transport_for('imap_transport_factory'));
    if (!$c->imap_login()) {
        fwrite(STDERR, "ERR: failed to login to IMAP: ".$c->getMessage()."\n");
        return FALSE;
    }
    return $c;
}

/** IMAP session as an account (user@domain): the Cyrus admin acting for it
 *  (SASL PLAIN authzid), so the account password is not needed. */
function email_imap_as_user($cyrusCfg, $email)
{
    $cfg = array('HOST' => 'localhost', 'PORT' => 143, 'ADMIN' => $cyrusCfg['ADMIN'],
        'PASS' => $cyrusCfg['PASS'], 'AUTHZ' => $email);
    $c = new cyradm($cfg, email_transport_for('imap_transport_factory'));
    return $c->imap_login() ? $c : FALSE;
}

/** ManageSieve session as the Cyrus admin acting for $email, or FALSE. */
function email_sieve_login($cyrusCfg, $email)
{
    $s = new sieve('localhost', 4190, $cyrusCfg['ADMIN'], $cyrusCfg['PASS'], $email, 'PLAIN',
        email_transport_for('sieve_transport_factory'));
    return $s->sieve_login() ? $s : FALSE;
}

/** PDO on the email database with exceptions enabled. */
function email_db()
{
    $conn = new PDO(email_path('sqlite_dsn', 'sqlite:/var/www/db/email.db'));
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $conn;
}

/**
 * Full account name as stored in accountuser.username: "user@domain" with
 * virtual domains, "user.domain" otherwise. Validated with the D8 rules.
 */
function email_valid_account($s, $bVirtDomains)
{
    if (!is_string($s)) return FALSE;
    if (!$bVirtDomains) return email_valid_user($s);
    $p = strrpos($s, '@');
    if ($p === FALSE) return FALSE;
    return email_valid_user(substr($s, 0, $p)) && email_valid_domain(substr($s, $p + 1));
}

/** Spam folder of an account ("user/NAME/Spam@DOMAIN" with virtual domains). */
function email_spam_folder($account)
{
    $p = strrpos($account, '@');
    if ($p === FALSE) return "user/$account/Spam";
    return 'user/'.substr($account, 0, $p).'/Spam@'.substr($account, $p + 1);
}
