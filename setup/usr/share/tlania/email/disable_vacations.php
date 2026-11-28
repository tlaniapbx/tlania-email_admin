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
  $Id: disable_vacations.php,v 1.1 2011-05-01 05:09:57 Eduardo Cueva <ecueva@palosanto.com> Exp $ */

/*
 * Cron de root (/etc/cron.d/vacations, escrito por vacationconfig): para cada
 * cuenta con vacation = "yes", sube y activa vacations.sieve cuando
 * comenzó el período, lo elimina (restaurando el script antispam cuando la
 * cuenta tiene uno) y finaliza las vacaciones en email.db cuando expiraron.
 * Mismas reglas que el módulo vacations; solo bibliotecas propiedad de root.
 * Root porque la contraseña del admin de Cyrus está en /etc/tlania.conf (root:root 0600);
 * email.db solo se abre si ya existe y no está vacía (email_db(): nunca la crea).
 * Instalado con dueño root como /usr/share/tlania/email/disable_vacations.php.
 */

$__emailLib = (isset($GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir'] : '/usr/share/tlania/libs/email';
require_once $__emailLib.'/emailSieve.php';
unset($__emailLib);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(dv_main($argv));
}

function dv_main(array $argv)
{
    $today = date('Y-m-d', email_now());
    try {
        $conn = email_db();
        $rows = $conn->query("SELECT account, ini_date, end_date, subject, body, vacation ".
            "FROM messages_vacations WHERE vacation = 'yes'")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        fwrite(STDERR, 'ERR:'.$e->getMessage()."\n");
        return 1;
    }
    if (count($rows) == 0) return 0;
    $cfg = email_cyrus_config();
    if (is_null($cfg)) {
        fwrite(STDERR, "ERR: Cyrus admin password (cyrususerpwd) is not configured\n");
        return 1;
    }
    $rc = 0;
    foreach ($rows as $row) {
        if (!dv_update_account($conn, $cfg, $row, $today)) $rc = 1;
    }
    return $rc;
}

function dv_update_account($conn, $cfg, array $row, $today)
{
    $email = $row['account'];
    if (!email_valid_account($email, email_virtdomains())) {
        fwrite(STDERR, "ERR: invalid account name ".json_encode($email)."\n");
        return FALSE;
    }
    $ini = date('Y-m-d', strtotime($row['ini_date']));
    $end = date('Y-m-d', strtotime($row['end_date']));
    $bActivate = ($ini <= $today && $today <= $end);

    if ($today > $end) {
        try {
            $conn->prepare('UPDATE messages_vacations SET vacation = ? WHERE account = ?')->execute(array('no', $email));
        } catch (PDOException $e) {
            fwrite(STDERR, 'ERR:'.$e->getMessage()."\n");
            return FALSE;
        }
    }

    $sieve = email_sieve_login($cfg, $email);
    if ($sieve === FALSE) {
        fwrite(STDERR, "ERR: sieve login failed for $email\n");
        return FALSE;
    }
    $scripts = email_sieve_scripts($sieve);
    $bVacationActive = ($scripts['active'] === EMAIL_SIEVE_VACATION);
    $bAntispam = in_array(EMAIL_SIEVE_ANTISPAM, $scripts['names'], TRUE);
    $ok = TRUE;
    if (!$bVacationActive && $bActivate) {
        $ok = email_sieve_put_active($sieve, EMAIL_SIEVE_VACATION, email_sieve_vacation_script(
            email_sieve_expand($row['subject'], $row['end_date']),
            email_sieve_expand($row['body'], $row['end_date']), $bAntispam), $email);
    } elseif ($bVacationActive && !$bActivate) {
        $ok = $sieve->sieve_setactivescript('') && $sieve->sieve_deletescript(EMAIL_SIEVE_VACATION);
        if (!$ok) fwrite(STDERR, "ERR: cannot remove vacations.sieve for $email: {$sieve->error_raw}\n");
        elseif ($bAntispam)
            $ok = email_sieve_put_active($sieve, EMAIL_SIEVE_ANTISPAM, email_sieve_antispam_script(), $email);
    }
    $sieve->sieve_logout();
    return $ok;
}
