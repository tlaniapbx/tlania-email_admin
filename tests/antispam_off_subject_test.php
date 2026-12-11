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
 * EM-3 (F-06): con el Estado en «No» y la política «Marcar Asunto», Guardar exigía el
 * «Texto del asunto» y, si estaba vacío (como de fábrica), no guardaba nada ni apagaba el
 * filtro. Con el filtro apagado el texto no se aplica: vacío, se guarda el nivel, el texto
 * guardado queda como está y el filtro se apaga. Con el filtro encendido sigue siendo
 * obligatorio (T3-37) y un texto inválido se rechaza en ambos casos.
 * Uso: php tests/antispam_off_subject_test.php
 */
require __DIR__.'/e4_bootstrap.php';

load_module("$repo/modules/antispam/index.php");
require_once "$repo/modules/antispam/libs/paloSantoAntispam.class.php";
$spamd = $GLOBALS['scratch'].'/spamd';
file_put_contents($spamd, "#!/bin/sh\n");
chmod($spamd, 0755);
$GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $spamd;

/* Ejecuta la página con $post y devuelve (smarty, llamadas a spamconfig que cambian algo). */
function save_antispam(array $post)
{
    global $repo;
    reset_state();
    $_POST = $post + array('update' => '1', 'levelnum' => '5', 'politica' => 'marcar_asusto',
        'time_spam' => 'one_week', 'email_csrf' => paloEmail::csrfToken());
    $smarty = new FakeSmarty();
    chdir($repo);
    _moduleContent($smarty, 'antispam');
    chdir(sys_get_temp_dir());
    $argvs = array();
    foreach (helper_calls() as $c) if (!in_array('--getdeleteperiod', $c[0])) $argvs[] = $c[0];
    return array($smarty, $argvs);
}
$set = function ($subject = NULL) {
    $a = array('/usr/bin/tlania-helper', 'spamconfig', '--setlevelheader', '--requiredhits', '5');
    if (!is_null($subject)) { $a[] = '--headersubject'; $a[] = $subject; }
    return $a;
};
$disable = array('/usr/bin/tlania-helper', 'spamconfig', '--disablespamfilter');

section('filter off, Mark Subject, empty subject text', function () use ($set, $disable) {
    list($smarty, $argvs) = save_antispam(array('status' => 'off', 'header' => ''));
    check('level saved, subject text left as it is', in_array($set(), $argvs, TRUE)
        && strpos(json_encode($argvs), 'headersubject') === FALSE, var_export($argvs, TRUE));
    check('filter switched off', in_array($disable, $argvs, TRUE), var_export($argvs, TRUE));
    check('success message', ($smarty->vars['mb_message'] ?? '') === 'Successfully Desactivated Service Antispam',
        var_export($smarty->vars['mb_message'] ?? NULL, TRUE));
    list(, $argvs) = save_antispam(array('status' => 'off', 'header' => '   '));
    check('blank subject text treated as empty', in_array($set(), $argvs, TRUE) && in_array($disable, $argvs, TRUE),
        var_export($argvs, TRUE));
});

section('filter off, Mark Subject, subject text given (unchanged)', function () use ($set, $disable) {
    list($smarty, $argvs) = save_antispam(array('status' => 'off', 'header' => '[VI-SPAM]'));
    check('level and subject text saved, filter off', $argvs === array($set('[VI-SPAM]'), $disable), var_export($argvs, TRUE));
    list($smarty, $argvs) = save_antispam(array('status' => 'off', 'header' => "x\nloadplugin Evil"));
    check('invalid subject text still refused, nothing changed', count($argvs) == 0, var_export($argvs, TRUE));
    check('invalid subject text: error names the field', stripos($smarty->vars['mb_message'] ?? '', 'subject text') !== FALSE);
});

section('filter on, Mark Subject, empty subject text (unchanged, T3-37)', function () {
    list($smarty, $argvs) = save_antispam(array('status' => 'on', 'header' => ''));
    check('nothing changed', count($argvs) == 0, var_export($argvs, TRUE));
    check('error asks for the subject text', ($smarty->vars['mb_message'] ?? '') === 'Subject text is required with Mark Subject',
        var_export($smarty->vars['mb_message'] ?? NULL, TRUE));
});

finish();
