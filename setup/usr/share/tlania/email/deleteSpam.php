#!/usr/bin/php
<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * Cron de root (/etc/cron.d/tlania-checkspamfolder, escrito por spamconfig):
 * elimina los mensajes con más de DAYS (1-365) días de la carpeta Spam de cada cuenta,
 * como el admin de Cyrus por IMAP.
 * Uso: deleteSpam.php DAYS
 * Root porque la contraseña del admin de Cyrus está en /etc/tlania.conf (root:root 0600);
 * email.db solo se abre si ya existe y no está vacía (email_db(): nunca la crea).
 * Instalado con dueño root como /usr/share/tlania/email/deleteSpam.php.
 */

$__emailLib = (isset($GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir'] : '/usr/share/tlania/libs/email';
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
    if (email_systemctl('is-active --quiet', email_unit('spamd')) != 0) {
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
