<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 5                                                    |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  +----------------------------------------------------------------------+
*/

/**
 * Networks allowed to relay through Postfix: parsing and validation with
 * the shared validators (the same rules the root helper applies) and the
 * relayconfig helper call through /usr/bin/issabel-helper with an argv
 * array (no shell). Tests replace the runner through $runner and the
 * validator library through $GLOBALS['ISSABEL_EMAIL_VALIDATE_LIB'].
 */
class paloSantoEmailRelayNetworks
{
    const HELPER = '/usr/bin/issabel-helper';
    const VALIDATE_LIB = '/usr/share/issabel/libs/email/emailValidate.php';
    const NETWORK_TABLE = '/etc/postfix/network_table';

    /** Optional replacement: callable(array $argv) returning array(int $exitcode, array $outputLines). */
    public static $runner = NULL;

    static function loadValidators()
    {
        require_once isset($GLOBALS['ISSABEL_EMAIL_VALIDATE_LIB'])
            ? $GLOBALS['ISSABEL_EMAIL_VALIDATE_LIB'] : self::VALIDATE_LIB;
    }

    /**
     * Split the textarea content into networks (one per line, blank lines
     * ignored). Returns array(valid networks, invalid entries).
     */
    static function parse($text)
    {
        self::loadValidators();
        $valid = $invalid = array();
        foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (email_valid_network($line)) {
                if (!in_array($line, $valid, TRUE)) $valid[] = $line;
            } else {
                $invalid[] = $line;
            }
        }
        return array($valid, $invalid);
    }

    /** Current content of the network table, or NULL when it cannot be read. */
    static function read()
    {
        $file = isset($GLOBALS['ISSABEL_EMAIL_NETWORK_TABLE'])
            ? $GLOBALS['ISSABEL_EMAIL_NETWORK_TABLE'] : self::NETWORK_TABLE;
        $s = is_readable($file) ? @file_get_contents($file) : FALSE;
        return ($s === FALSE) ? NULL : $s;
    }

    /** Write the validated networks through the root helper. Returns the exit code. */
    static function save(array $networks, &$output = NULL)
    {
        return self::run(array_merge(array('relayconfig'), $networks), $output);
    }

    static function run(array $args, &$output = NULL)
    {
        $argv = array(self::HELPER);
        foreach ($args as $a) $argv[] = (string)$a;
        $output = array();

        if (is_callable(self::$runner)) {
            $r = call_user_func(self::$runner, $argv);
            $output = isset($r[1]) ? (array)$r[1] : array();
            return isset($r[0]) ? (int)$r[0] : -1;
        }

        $proc = @proc_open($argv, array(
            0 => array('file', '/dev/null', 'r'),
            1 => array('pipe', 'w'),
            2 => array('redirect', 1),
        ), $pipes);
        if (!is_resource($proc)) return -1;
        $data = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $ret = proc_close($proc);
        $data = rtrim((string)$data, "\n");
        $output = ($data === '') ? array() : explode("\n", $data);
        return $ret;
    }
}
?>
