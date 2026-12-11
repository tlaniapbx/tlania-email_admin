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
 * cuando SpamAssassin está en ejecución, da a las cuentas nuevas su carpeta Spam y
 * su script sieve antispam (spamconfig --refreshspamfilter).
 * Instalado con dueño root como /usr/share/tlania/email/checkSpamFolder.php.
 */

$__emailLib = (isset($GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir']))
    ? $GLOBALS['TLANIA_PRIV_PATHS']['email_lib_dir'] : '/usr/share/tlania/libs/email';
require_once $__emailLib.'/emailHelper.php';
unset($__emailLib);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(csf_main($argv));
}

function csf_main(array $argv)
{
    if (email_systemctl('is-active --quiet', email_unit('spamd')) != 0) {
        fwrite(STDERR, "ERROR: spamassassin is not running\n");
        return 1;
    }
    $out = $err = NULL;
    $rc = email_run(array(email_path('spamconfig', '/usr/share/tlania/privileged/spamconfig'),
        '--refreshspamfilter'), '', $out, $err);
    if ($rc != 0) fwrite(STDERR, $out.$err);
    return $rc;
}
