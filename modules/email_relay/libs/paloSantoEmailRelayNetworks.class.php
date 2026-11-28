<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-21.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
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
 * Redes autorizadas a hacer relay mediante Postfix: análisis y validación con
 * los validadores compartidos (las mismas reglas que aplica el helper root) y la
 * llamada al helper relayconfig mediante /usr/bin/tlania-helper con un array
 * argv (sin shell). Las pruebas reemplazan el runner mediante $runner y la
 * biblioteca de validadores mediante $GLOBALS['TLANIA_EMAIL_VALIDATE_LIB'].
 */
class paloSantoEmailRelayNetworks
{
    const HELPER = '/usr/bin/tlania-helper';
    const VALIDATE_LIB = '/usr/share/tlania/libs/email/emailValidate.php';
    const NETWORK_TABLE = '/etc/postfix/network_table';

    /** Reemplazo opcional: callable(array $argv) que devuelve array(int $exitcode, array $outputLines). */
    public static $runner = NULL;

    static function loadValidators()
    {
        require_once isset($GLOBALS['TLANIA_EMAIL_VALIDATE_LIB'])
            ? $GLOBALS['TLANIA_EMAIL_VALIDATE_LIB'] : self::VALIDATE_LIB;
    }

    /**
     * Divide el contenido del textarea en redes (una por línea, líneas en blanco
     * ignoradas). Devuelve array(redes válidas, entradas inválidas).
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

    /** Contenido actual de la tabla de redes, o NULL si no se puede leer. */
    static function read()
    {
        $file = isset($GLOBALS['TLANIA_EMAIL_NETWORK_TABLE'])
            ? $GLOBALS['TLANIA_EMAIL_NETWORK_TABLE'] : self::NETWORK_TABLE;
        $s = is_readable($file) ? @file_get_contents($file) : FALSE;
        return ($s === FALSE) ? NULL : $s;
    }

    /** Escribe las redes validadas mediante el helper root. Devuelve el código de salida. */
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
