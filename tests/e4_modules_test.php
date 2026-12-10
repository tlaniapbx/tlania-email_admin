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
 * Páginas de módulos: CSRF rechazado en las escrituras de email_accounts / email_domains / antispam,
 * exportación CSV entrecomillada (RFC 4180) e importación CSV analizada con un escape explícito y leída en sitio (sin
 * copia fija en /tmp), grids escapados, aviso de antispam cuando SpamAssassin
 * falta (spamd ausente o spamconfig con salida 2), datos de Chart.js de email_stats
 * (JSON incrustado, sin JpGraph) limpio con E_ALL,
 * el plugin webmail nunca devuelve una contraseña.
 *
 * Los archivos index.php de los módulos definen funciones con los mismos nombres, así que cada
 * parte se ejecuta en su propio proceso PHP: `php tests/e4_modules_test.php` las ejecuta
 * todas; `php tests/e4_modules_test.php <parte>` ejecuta una.
 * E4_REPO=<tree> prueba otro checkout.
 */
$parts = array('accounts', 'domains', 'antispam', 'stats', 'webmail');

if ($argc < 2) {
    $rc = 0;
    foreach ($parts as $p) {
        echo "== $p\n";
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($p), $r);
        if ($r != 0) $rc = 1;
    }
    echo ($rc == 0) ? "ALL PARTS PASS\n" : "SOME PARTS FAILED\n";
    exit($rc);
}

require __DIR__.'/e4_bootstrap.php';
$part = $argv[1];

function run_module($module)
{
    global $repo;
    $smarty = new FakeSmarty();
    chdir($repo);
    $html = _moduleContent($smarty, $module);
    chdir(sys_get_temp_dir());
    return array($smarty, (string)$html);
}

function token_error($smarty)
{
    return isset($smarty->vars['mb_message']) && strpos($smarty->vars['mb_message'], 'token') !== FALSE;
}

if ($part == 'accounts') {
    load_module("$repo/modules/email_accounts/index.php");

    section('accounts: csrf', function () {
        $writes = array(
            'delete' => array('delete' => '1', 'username' => 'bob@example.com'),
            'save' => array('save' => '1', 'domain_name' => 'example.com', 'address' => 'bob',
                'password1' => 'pw-8char', 'password2' => 'pw-8char', 'quota' => '100'),
            'edit_quota' => array('edit_quota' => '1', 'username' => 'bob@example.com', 'quota' => '5', 'old_quota' => '1'),
        );
        foreach ($writes as $name => $post) {
            reset_state();
            $_POST = $post;
            list($smarty) = run_module('email_accounts');
            check("$name without token: no helper call", count(helper_calls()) == 0, var_export($GLOBALS['run_log'], TRUE));
            check("$name without token: error shown", token_error($smarty));
        }
        reset_state();
        $_GET = array('action' => 'reconstruir', 'username' => 'bob@example.com');
        run_module('email_accounts');
        check('reconstruct link without token: no helper call', count(helper_calls()) == 0);

        reset_state();
        $_GET = array('action' => 'reconstruir', 'username' => 'bob@example.com', 'email_csrf' => csrf_token());
        run_module('email_accounts');
        $c = helper_calls();
        check('reconstruct link with token: helper called', count($c) == 1, var_export($GLOBALS['run_log'], TRUE));
        $_GET = array();

        reset_state();
        $_POST = $writes['delete'] + array('email_csrf' => csrf_token());
        run_module('email_accounts');
        $c = helper_calls();
        check('delete with token: helper called', count($c) == 1 && in_array('--deleteaccount', $c[0][0]));

        reset_state();
        $_POST = $writes['save'] + array('email_csrf' => csrf_token());
        run_module('email_accounts');
        $c = helper_calls();
        check('save with token: account created, password on stdin', count($c) == 1
            && in_array('--password-stdin', $c[0][0]) && $c[0][1] === "pw-8char\n" && !in_array('pw-8char', $c[0][0], TRUE),
            var_export($GLOBALS['run_log'], TRUE));
    });

    section('accounts: minimum password length (A-03)', function () {
        $new = array('save' => '1', 'domain_name' => 'example.com', 'domain' => '1', 'address' => 'bob', 'quota' => '100');
        $domains = function ($m, $sql, $p) {
            return ($m == 'fetchTable' && strpos($sql, 'FROM domain') !== FALSE) ? array(array(1, 'example.com')) : NULL;
        };
        foreach (array('a', 'Abc-123') as $pw) {
            reset_state();
            $GLOBALS['db_handler'] = $domains;
            $_POST = $new + array('password1' => $pw, 'password2' => $pw, 'email_csrf' => csrf_token());
            list($smarty) = run_module('email_accounts');
            check("A-03: new account with a ".strlen($pw)."-character password refused before the helper", count(helper_calls()) == 0,
                var_export($GLOBALS['run_log'], TRUE));
            check("A-03: new account with a ".strlen($pw)."-character password: message names the minimum",
                isset($smarty->vars['mb_message']) && $smarty->vars['mb_message'] === 'The password must have at least 8 characters',
                var_export(isset($smarty->vars['mb_message']) ? $smarty->vars['mb_message'] : NULL, TRUE));
        }
        reset_state();
        $_POST = $new + array('password1' => 'Abc-1234', 'password2' => 'Abc-1234', 'email_csrf' => csrf_token());
        run_module('email_accounts');
        check('A-03: new account with an 8-character password created', count(helper_calls()) == 1);

        $edit = array('apply_changes' => '1', 'username' => 'bob@example.com', 'quota' => '100', 'old_quota' => '100');
        reset_state();
        $GLOBALS['db_handler'] = function ($m, $sql, $p) {
            return ($m == 'fetchTable' && strpos($sql, 'FROM accountuser') !== FALSE) ? array(array('bob@example.com', '', 1, 100)) : NULL;
        };
        $_POST = $edit + array('password1' => 'abc', 'password2' => 'abc', 'email_csrf' => csrf_token());
        list($smarty) = run_module('email_accounts');
        check('A-03: password change to 3 characters refused before the helper', count(helper_calls()) == 0
            && isset($smarty->vars['mb_message']) && $smarty->vars['mb_message'] === 'The password must have at least 8 characters',
            var_export(array($GLOBALS['run_log'], isset($smarty->vars['mb_message']) ? $smarty->vars['mb_message'] : NULL), TRUE));
        reset_state();
        $_POST = $edit + array('password1' => 'Abc-1234', 'password2' => 'Abc-1234', 'email_csrf' => csrf_token());
        run_module('email_accounts');
        $c = helper_calls();
        check('A-03: password change to 8 characters applied', count($c) == 1 && in_array('--setaccountpassword', $c[0][0]),
            var_export($GLOBALS['run_log'], TRUE));
        reset_state();
        $_POST = $edit + array('password1' => '', 'password2' => '', 'email_csrf' => csrf_token());
        list($smarty) = run_module('email_accounts');
        check('A-03: saving without a new password keeps working (no password change, no length error)', count(helper_calls()) == 0
            && isset($smarty->vars['mb_message']) && $smarty->vars['mb_message'] === 'Changes Applied successfully',
            var_export(isset($smarty->vars['mb_message']) ? $smarty->vars['mb_message'] : NULL, TRUE));

        $saved = isset($GLOBALS['arrLangModule']) ? $GLOBALS['arrLangModule'] : NULL;
        include $GLOBALS['repo'].'/modules/email_accounts/lang/es.lang';
        $es = $GLOBALS['arrLangModule'];
        $GLOBALS['arrLangModule'] = $saved;
        check('A-03: es.lang translates the minimum-length message', isset($es['The password must have at least 8 characters'])
            && $es['The password must have at least 8 characters'] === 'La contraseña debe tener al menos 8 caracteres');
    });

    section('accounts: csv import', function () {
        if (!function_exists('emailAccountsReadCsvRow')) { check('emailAccountsReadCsvRow exists', FALSE); return; }
        $f = $GLOBALS['scratch'].'/import.csv';
        file_put_contents($f, "u1,\"pass-pp\\\",100\nu2,\"pass,a,b\"\"c\",200\n");
        $h = fopen($f, 'r');
        $r1 = emailAccountsReadCsvRow($h);
        $r2 = emailAccountsReadCsvRow($h);
        fclose($h);
        check('backslash before the closing quote is data', $r1 === array('u1', 'pass-pp\\', '100'), var_export($r1, TRUE));
        check('RFC 4180 doubled quote', $r2 === array('u2', 'pass,a,b"c', '200'), var_export($r2, TRUE));

        if (!function_exists('emailAccountsCsvLine')) { check('emailAccountsCsvLine exists', FALSE); }
        else {
            $cells = array('u3', 'p,"q', '300');
            $h = fopen('php://memory', 'w+');
            fwrite($h, emailAccountsCsvLine($cells)."\n");
            rewind($h);
            $back = emailAccountsReadCsvRow($h);
            fclose($h);
            check('export row reads back unchanged (comma and quote in the password)', $back === $cells, var_export($back, TRUE));
        }

        reset_state();
        $name = 'e4_import_'.getmypid().'.csv';
        $GLOBALS['EMAIL_ADMIN_IS_UPLOAD'] = function ($p) use ($f) { return $p === $f; };
        $_FILES = array('file_accounts' => array('name' => $name, 'tmp_name' => $f, 'error' => 0));
        $_POST = array('save' => '1', 'option_create_account' => 'by_file', 'domain_name' => 'example.com',
            'email_csrf' => csrf_token());
        list($smarty) = run_module('email_accounts');
        $c = helper_calls();
        check('import: one createaccount per row, passwords on stdin', count($c) == 2
            && $c[0][1] === "pass-pp\\\n" && $c[1][1] === "pass,a,b\"c\n", var_export($GLOBALS['run_log'], TRUE));
        check('import: upload read in place, no /tmp copy', !file_exists("/tmp/$name") && is_file($f));

        // A-03: una fila con contraseña corta se rechaza con el motivo; las demás se crean
        reset_state();
        file_put_contents($f, "u4,short,100\nu5,Long-pass,100\n");
        $_FILES = array('file_accounts' => array('name' => $name, 'tmp_name' => $f, 'error' => 0));
        $_POST = array('save' => '1', 'option_create_account' => 'by_file', 'domain_name' => 'example.com',
            'email_csrf' => csrf_token());
        list($smarty) = run_module('email_accounts');
        $c = helper_calls();
        check('A-03 import: only the row with an 8+ character password is created', count($c) == 1 && $c[0][1] === "Long-pass\n",
            var_export($GLOBALS['run_log'], TRUE));
        check('A-03 import: the short password row names the minimum', strpos($smarty->vars['mb_message'],
            'u4@example.com : The password must have at least 8 characters') !== FALSE, $smarty->vars['mb_message']);

        reset_state();
        file_put_contents($f, "<script>x</script>,p,1\n");
        $_FILES = array('file_accounts' => array('name' => $name, 'tmp_name' => $f, 'error' => 0));
        $_POST = array('save' => '1', 'option_create_account' => 'by_file', 'domain_name' => 'example.com',
            'email_csrf' => csrf_token());
        list($smarty) = run_module('email_accounts');
        check('import: hostile name refused and escaped in the report', count(helper_calls()) == 0
            && strpos($smarty->vars['mb_message'], '<script>') === FALSE
            && strpos($smarty->vars['mb_message'], '&lt;script&gt;') !== FALSE, $smarty->vars['mb_message']);
        unset($GLOBALS['EMAIL_ADMIN_IS_UPLOAD']);
    });

    section('accounts: grid escaping', function () {
        reset_state();
        $GLOBALS['db_handler'] = function ($m, $sql, $p) {
            if ($m == 'fetchTable' && strpos($sql, 'FROM accountuser') !== FALSE)
                return array(array("x'><script>alert(1)</script>@example.com", 'p', 1, 10));
            return NULL;
        };
        run_module('email_accounts');
        $cells = is_array($GLOBALS['grid_data']) ? json_encode($GLOBALS['grid_data']) : '';
        check('grid: account name escaped', $cells !== '' && strpos($cells, '<script>') === FALSE
            && strpos($cells, "x'>") === FALSE, $cells);
        check('grid: reconstruct link carries the token', strpos($cells, csrf_token()) !== FALSE);
    });

    section('accounts: templates carry the token', function () use ($repo) {
        foreach (array('form_account.tpl', 'edit_quota.tpl') as $t) {
            $s = file_get_contents("$repo/modules/email_accounts/themes/default/$t");
            check("$t: email_csrf field", strpos($s, 'name="email_csrf" value="{$EMAIL_CSRF|escape}"') !== FALSE);
            check("$t: username escaped", strpos($s, '{$username}') === FALSE);
        }
    });
}

if ($part == 'domains') {
    load_module("$repo/modules/email_domains/index.php");

    section('domains: csrf', function () {
        foreach (array('save' => array('save' => '1', 'domain_name' => 'example.org'),
                       'delete' => array('delete' => '1')) as $name => $post) {
            reset_state();
            $_POST = $post;
            $_GET = array('id' => '1');
            list($smarty) = run_module('email_domains');
            check("$name without token: no helper call", count(helper_calls()) == 0);
            check("$name without token: error shown", token_error($smarty));
        }
        reset_state();
        $_POST = array('save' => '1', 'domain_name' => 'Example.ORG', 'email_csrf' => csrf_token());
        run_module('email_domains');
        $c = helper_calls();
        check('save with token: domain created lowercase', count($c) == 1
            && $c[0][0] === array('/usr/bin/tlania-helper', 'email_account', '--createdomain', 'example.org'),
            var_export($GLOBALS['run_log'], TRUE));

        reset_state();
        $_POST = array('save' => '1', 'domain_name' => "x.org\nrelayhost=evil", 'email_csrf' => csrf_token());
        run_module('email_domains');
        check('save with token: hostile domain refused before the helper', count(helper_calls()) == 0);
    });

    section('domains: duplicate domain message in Spanish (A-04)', function () {
        reset_state();
        $GLOBALS['run_handler'] = function ($argv, $stdin) { return array(1, array('ERR: Domain name already exists')); };
        $_POST = array('save' => '1', 'domain_name' => 'example.org', 'email_csrf' => csrf_token());
        list($smarty) = run_module('email_domains');
        check('A-04: helper error reaches _tr() as the bare key', $smarty->vars['mb_message'] === 'Domain name already exists',
            var_export($smarty->vars['mb_message'], TRUE));
        $saved = isset($GLOBALS['arrLangModule']) ? $GLOBALS['arrLangModule'] : NULL;
        include $GLOBALS['repo'].'/modules/email_domains/lang/es.lang';
        $es = $GLOBALS['arrLangModule'];
        $GLOBALS['arrLangModule'] = $saved;
        check('A-04: es.lang "Domain name already exists" => «El dominio ya existe»',
            isset($es['Domain name already exists']) && $es['Domain name already exists'] === 'El dominio ya existe');
    });

    section('domains: grid escaping', function () {
        reset_state();
        $GLOBALS['db_handler'] = function ($m, $sql, $p) {
            if ($m == 'fetchTable' && strpos($sql, 'FROM domain') !== FALSE) return array(array(1, '<b>x</b>.com'));
            if ($m == 'getFirstRowQuery') return array(0);
            return NULL;
        };
        run_module('email_domains');
        $cells = json_encode($GLOBALS['grid_data']);
        check('grid: domain escaped', strpos($cells, '<b>') === FALSE && strpos($cells, '&lt;b&gt;') !== FALSE, $cells);
    });
}

if ($part == 'antispam') {
    load_module("$repo/modules/antispam/index.php");
    require_once "$repo/modules/antispam/libs/paloSantoAntispam.class.php";
    $spamd = $GLOBALS['scratch'].'/spamd';
    file_put_contents($spamd, "#!/bin/sh\n");
    chmod($spamd, 0755);

    $post = array('update' => '1', 'status' => 'on', 'levelnum' => '5', 'header' => '[SPAM]',
        'politica' => 'capturar_spam', 'time_spam' => 'one_week');

    section('antispam: csrf', function () use ($post, $spamd) {
        $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $spamd;
        reset_state();
        $_POST = $post;
        list($smarty) = run_module('antispam');
        $sets = 0;
        foreach (helper_calls() as $c) if (!in_array('--getdeleteperiod', $c[0])) $sets++;
        check('update without token: no spamconfig change', $sets == 0, var_export($GLOBALS['run_log'], TRUE));
        check('update without token: error shown', token_error($smarty));

        reset_state();
        $_POST = $post + array('email_csrf' => csrf_token());
        list($smarty, $html) = run_module('antispam');
        $argvs = array_map(function ($c) { return $c[0]; }, helper_calls());
        check('update with token, capture policy: level argv without the hidden subject text', in_array(array('/usr/bin/tlania-helper', 'spamconfig',
            '--setlevelheader', '--requiredhits', '5'), $argvs, TRUE), var_export($argvs, TRUE));
        check('update with token: enable with delete period', in_array(array('/usr/bin/tlania-helper', 'spamconfig',
            '--enablespamfilter', '--deleteperiod', '7'), $argvs, TRUE));
        check('form carries the token', strpos($html, csrf_token()) !== FALSE);

        reset_state();
        $_POST = array_merge($post, array('header' => "x\nloadplugin Evil", 'politica' => 'marcar_asusto', 'email_csrf' => csrf_token()));
        run_module('antispam');
        $sets = 0;
        foreach (helper_calls() as $c) if (!in_array('--getdeleteperiod', $c[0])) $sets++;
        check('hostile header refused before spamconfig', $sets == 0);
    });

    section('antispam: subject text required only with Mark Subject (T3-37)', function () use ($post, $spamd) {
        $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $spamd;
        $sets = function () {
            $r = array();
            foreach (helper_calls() as $c) if (!in_array('--getdeleteperiod', $c[0])) $r[] = $c[0];
            return $r;
        };

        // Marcar Asunto con texto: se guarda nivel y texto, como antes
        reset_state();
        $_POST = array_merge($post, array('politica' => 'marcar_asusto', 'email_csrf' => csrf_token()));
        list($smarty) = run_module('antispam');
        $argvs = $sets();
        check('mark subject: level/header argv', in_array(array('/usr/bin/tlania-helper', 'spamconfig',
            '--setlevelheader', '--requiredhits', '5', '--headersubject', '[SPAM]'), $argvs, TRUE), var_export($argvs, TRUE));
        check('mark subject: enable without delete period', in_array(array('/usr/bin/tlania-helper', 'spamconfig',
            '--enablespamfilter'), $argvs, TRUE), var_export($argvs, TRUE));

        // Marcar Asunto con el texto vacío: mensaje que nombra el campo, sin llamar a spamconfig
        reset_state();
        $_POST = array_merge($post, array('politica' => 'marcar_asusto', 'header' => '', 'email_csrf' => csrf_token()));
        list($smarty) = run_module('antispam');
        check('mark subject, empty text: nothing changed', count($sets()) == 0, var_export($sets(), TRUE));
        check('mark subject, empty text: error names the field', $smarty->vars['mb_title'] === 'Error'
            && strpos($smarty->vars['mb_message'], 'Subject text') !== FALSE, var_export($smarty->vars['mb_message'], TRUE));

        // Marcar Asunto con texto inválido: también nombra el campo
        reset_state();
        $_POST = array_merge($post, array('politica' => 'marcar_asusto', 'header' => str_repeat('x', 200), 'email_csrf' => csrf_token()));
        list($smarty) = run_module('antispam');
        check('mark subject, invalid text: nothing changed', count($sets()) == 0);
        check('mark subject, invalid text: error names the field', stripos($smarty->vars['mb_message'], 'subject text') !== FALSE,
            var_export($smarty->vars['mb_message'], TRUE));

        // Capturar Spam con el campo oculto vacío o con basura: no se valida ni se envía; se guarda el nivel
        foreach (array('', "x\nloadplugin Evil") as $hidden) {
            reset_state();
            $_POST = array_merge($post, array('header' => $hidden, 'email_csrf' => csrf_token()));
            list($smarty) = run_module('antispam');
            $argvs = $sets();
            check('capture spam, hidden text '.json_encode($hidden).': level saved without subject text',
                in_array(array('/usr/bin/tlania-helper', 'spamconfig', '--setlevelheader', '--requiredhits', '5'), $argvs, TRUE)
                && strpos(json_encode($argvs), 'headersubject') === FALSE, var_export($argvs, TRUE));
            check('capture spam, hidden text '.json_encode($hidden).': enabled with delete period',
                in_array(array('/usr/bin/tlania-helper', 'spamconfig', '--enablespamfilter', '--deleteperiod', '7'), $argvs, TRUE));
            check('capture spam, hidden text '.json_encode($hidden).': success message',
                $smarty->vars['mb_message'] === 'Successfully Activated Service Antispam', var_export($smarty->vars['mb_message'], TRUE));
        }

        // el campo se identifica en la página con el mismo nombre que usa el mensaje
        $f = createFieldForm();
        check('subject text field carries placeholder and aria-label', is_array($f['header']['INPUT_EXTRA_PARAM'])
            && $f['header']['INPUT_EXTRA_PARAM']['placeholder'] === 'Subject text'
            && $f['header']['INPUT_EXTRA_PARAM']['aria-label'] === 'Subject text', var_export($f['header'], TRUE));

        // catálogo es_ES: el mensaje nombra «Texto del asunto»
        $saved = isset($GLOBALS['arrLangModule']) ? $GLOBALS['arrLangModule'] : NULL;
        include $GLOBALS['repo'].'/modules/antispam/lang/es.lang';
        $es = $GLOBALS['arrLangModule'];
        $GLOBALS['arrLangModule'] = $saved;
        check('es.lang: field name', isset($es['Subject text']) && $es['Subject text'] === 'Texto del asunto');
        foreach (array('Subject text is required with Mark Subject', 'Invalid subject text') as $k)
            check("es.lang: \"$k\" names «Texto del asunto»", isset($es[$k]) && strpos($es[$k], '«Texto del asunto»') !== FALSE,
                isset($es[$k]) ? $es[$k] : 'missing');
    });

    section('antispam: degrade without SpamAssassin', function () use ($post, $spamd) {
        $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $GLOBALS['scratch'].'/no-spamd';
        reset_state();
        $_POST = $post + array('email_csrf' => csrf_token());
        list($smarty) = run_module('antispam');
        $sets = 0;
        foreach (helper_calls() as $c) if (!in_array('--getdeleteperiod', $c[0])) $sets++;
        check('spamd missing: no change attempted', $sets == 0);
        check('spamd missing: notice', strpos($smarty->vars['mb_message'], 'not installed') !== FALSE);

        $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $spamd;
        reset_state();
        $GLOBALS['run_handler'] = function ($argv, $stdin) {
            return (isset($argv[1]) && $argv[1] == 'spamconfig') ? array(2, array('ERR: spamassassin missing')) : array(0, array());
        };
        $_POST = $post + array('email_csrf' => csrf_token());
        list($smarty) = run_module('antispam');
        check('spamconfig exit 2: notice', strpos($smarty->vars['mb_message'], 'not installed') !== FALSE,
            (string)$smarty->vars['mb_message']);
        foreach ($GLOBALS['run_log'] as $c) if ($c[0][0] !== '/usr/bin/tlania-helper')
            check('service status via systemctl argv (unit.spamd)', $c[0] === array('/usr/bin/systemctl', 'is-active', '--quiet', 'spamd.service'));
    });

    section('antispam: platform layer', function () use ($spamd) {
        global $PLATFORM_EL10;
        unset($GLOBALS['EMAIL_ADMIN_PATHS']['spamd']);
        $a = new paloSantoAntispam('/etc/postfix', '/etc/mail/spamassassin', '/etc/postfix/master.cf', '/etc/mail/spamassassin/local.cf');
        $GLOBALS['TLANIA_PLATFORM'] = array('bin.spamd' => $spamd);
        check('bin.spamd from the platform layer: available', $a->isSpamAssassinAvailable());
        $GLOBALS['TLANIA_PLATFORM'] = array('bin.spamd' => $GLOBALS['scratch'].'/no-spamd');
        check('bin.spamd of the platform layer missing: unavailable', !$a->isSpamAssassinAvailable());
        $GLOBALS['TLANIA_PLATFORM'] = array('bin.spamd' => $spamd, 'unit.spamd' => 'spamd-x');
        reset_state();
        $a->isActiveSpamFilter();
        check('unit.spamd from the platform layer', count($GLOBALS['run_log']) == 1
            && $GLOBALS['run_log'][0][0] === array('/usr/bin/systemctl', 'is-active', '--quiet', 'spamd-x.service'));
        // Datos de plataforma EL10 (etiqueta el10-final): el comando de la línea congelada
        $GLOBALS['TLANIA_PLATFORM'] = array('bin.spamd' => $spamd);
        $GLOBALS['TLANIA_PLATFORM_FILE'] = $PLATFORM_EL10;
        reset_state();
        $a->isActiveSpamFilter();
        check('EL10 platform data: spamassassin.service as before', count($GLOBALS['run_log']) == 1
            && $GLOBALS['run_log'][0][0] === array('/usr/bin/systemctl', 'is-active', '--quiet', 'spamassassin.service'));
        // una clave de plataforma que no se puede leer: no disponible, no se ejecuta nada
        $GLOBALS['TLANIA_PLATFORM'] = array();
        $GLOBALS['TLANIA_PLATFORM_FILE'] = $GLOBALS['scratch'].'/missing.conf';
        reset_state();
        check('unreadable platform data: SpamAssassin not available', !$a->isSpamAssassinAvailable() && !$a->isActiveSpamFilter()
            && count($GLOBALS['run_log']) == 0);
        global $PLATFORM_DEBIAN;
        $GLOBALS['TLANIA_PLATFORM_FILE'] = $PLATFORM_DEBIAN;
        unset($GLOBALS['TLANIA_PLATFORM']);
        $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $spamd;
    });

    section('antispam: status reflects the Postfix filter in master.cf (A-11)', function () use ($spamd) {
        $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'] = $spamd;
        $master = $GLOBALS['scratch'].'/master.cf';
        $a = new paloSantoAntispam('/etc/postfix', '/etc/mail/spamassassin', $master, '/etc/mail/spamassassin/local.cf');
        $smtp = "smtp      inet  n       -       y       -       -       smtpd\n";
        $filter = "  -o content_filter=spamfilter:dummy\n";
        $service = "spamfilter unix - n n - - pipe flags=Rq user=spamfilter\n"
            ."  argv=/usr/lib/tlania-email/spamfilter.sh -f \${sender} -- \${recipient}\n";
        $other = "submission inet n       -       y       -       -       smtpd\n  -o syslog_name=postfix/submission\n";
        $cases = array(
            'fresh install: no filter, no service' => array($smtp.$other, FALSE),
            'filter and spamfilter service' => array($smtp.$filter.$other.$service, TRUE),
            'filter without the spamfilter service' => array($smtp.$filter.$other, FALSE),
            'service without the filter' => array($smtp.$other.$service, FALSE),
            'filter commented out' => array($smtp."#".ltrim($filter).$other.$service, FALSE),
            'filter on another service, not smtp' => array($smtp."submission inet n - y - - smtpd\n".$filter.$service, FALSE),
        );
        foreach ($cases as $name => $c) {
            file_put_contents($master, $c[0]);
            reset_state();
            check("A-11: $name => ".($c[1] ? 'active' : 'inactive'), $a->isActiveSpamFilter() === $c[1]);
        }
        file_put_contents($master, $smtp.$filter.$other.$service);
        reset_state();
        $GLOBALS['run_handler'] = function ($argv, $stdin) { return array(3, array()); };
        check('A-11: filter configured but spamd stopped => inactive', $a->isActiveSpamFilter() === FALSE);
        unlink($master);
        reset_state();
        check('A-11: master.cf missing => inactive', $a->isActiveSpamFilter() === FALSE);
    });

    section('antispam: source', function () use ($repo) {
        $src = file_get_contents("$repo/modules/antispam/libs/paloSantoAntispam.class.php");
        check('no shell, no sudo service', !preg_match('/\b(exec|shell_exec|system|passthru)\s*\(/', $src) && strpos($src, 'sudo') === FALSE);
        check('nothing loaded from the module copy of sieve-php', strpos($src, 'antispam/libs/sieve-php') === FALSE);
    });
}

if ($part == 'stats') {
    section('email_stats', function () use ($repo) {
        reset_state();
        require_once "$repo/modules/email_stats/libs/paloSantoPostfixStats.class.php";
        // type 0 (hora): tres muestras desordenadas, type 1 (día): una, type 2 (mes): ninguna
        $GLOBALS['db_handler'] = function ($m, $sql, $p) {
            if ($m != 'fetchTable') return NULL;
            if ($p[1] === 0) return array(array('unix_time' => '1700010000', 'total' => '4'),
                array('unix_time' => '1700000000', 'total' => '3'), array('unix_time' => '1700020000', 'total' => '0'));
            if ($p[1] === 1) return array(array('unix_time' => '1700000000', 'total' => '9'));
            return array();
        };
        $pdb = new paloDB();
        $s = new paloSantoPostfixStats($pdb);
        check('chart data method exists', method_exists($s, 'chartData'));
        if (!method_exists($s, 'chartData')) return;
        $r = $s->chartData(7);
        check('out-of-range chart id falls back to by hour', $r['id'] === 0 && $r['title'] === 'Incoming Email by Hour', json_encode($r));
        check('statistics table read with placeholders', strpos($GLOBALS['db_log'][0][1], 'from statistics where unix_time>=? and type=?') !== FALSE
            && is_int($GLOBALS['db_log'][0][2][0]) && $GLOBALS['db_log'][0][2][1] === 0);
        check('samples sorted by time with labels', $r['timestamps'] === array(1700000000, 1700010000, 1700020000)
            && $r['values'] === array(3, 4, 0) && count($r['labels']) == 3
            && $r['labels'][0] === $s->functionCallback(1700000000), json_encode($r));
        check('series name, color and data flag', $r['label'] === 'Number of Emails' && $r['color'] === '#0000cc'
            && $r['has_data'] === TRUE, json_encode($r));
        $d = $s->chartData(1);
        check('one sample: nothing to show', $d['title'] === 'Incoming Email by Day' && $d['values'] === array(9)
            && $d['has_data'] === FALSE, json_encode($d));
        $mo = $s->chartData(2);
        check('no samples: nothing to show', $mo['title'] === 'Incoming Email by Month' && $mo['values'] === array()
            && $mo['labels'] === array() && $mo['has_data'] === FALSE, json_encode($mo));

        load_module("$repo/modules/email_stats/index.php");
        $smarty = new FakeSmarty();
        $_GET['image'] = '1';
        chdir($repo);
        $html = _moduleContent($smarty, 'email_stats');
        chdir(sys_get_temp_dir());
        check('page renders the template, no image endpoint', $html === 'TPL:form.tpl', var_export($html, TRUE));
        $json = isset($smarty->vars['CHART_DATA']) ? $smarty->vars['CHART_DATA'] : '';
        $charts = json_decode($json, TRUE);
        check('embedded chart JSON: three charts (hour, day, month)', is_array($charts) && count($charts) == 3
            && array_column($charts, 'id') === array(0, 1, 2), $json);
        if (is_array($charts) && count($charts) == 3) {
            $keys = array_keys($charts[0]);
            sort($keys);
            check('embedded chart JSON keys', $keys == array('color', 'empty_text', 'has_data', 'id', 'label', 'labels', 'timestamps', 'title', 'values'),
                implode(',', $keys));
            check('embedded chart JSON values', $charts[0]['values'] === array(3, 4, 0) && $charts[1]['has_data'] === FALSE
                && $charts[2]['values'] === array());
        }
        $src = file_get_contents("$repo/modules/email_stats/index.php");
        check('embedded chart JSON safe inside <script> (JSON_HEX_* flags, no <>&\')', $json !== ''
            && strpbrk($json, "<>&'") === FALSE && preg_match('/JSON_HEX_TAG\s*\|\s*JSON_HEX_AMP\s*\|\s*JSON_HEX_APOS\s*\|\s*JSON_HEX_QUOT/', $src), $json);
        check('nothing-to-show text assigned', isset($smarty->vars['NOTHING_TO_SHOW']) && $smarty->vars['NOTHING_TO_SHOW'] === 'Nothing to show yet');
        // COR-004: cada gráfica sin datos explica cuándo los tendrá (los datos salen del
        // conteo horario del registro de Postfix, con dos horas de retraso)
        $texts = is_array($charts) ? array_column($charts, 'empty_text') : array();
        check('COR-004: each chart explains when it will have data', count($texts) == 3
            && strpos($texts[0], 'two hours after it ends') !== FALSE
            && strpos($texts[1], 'every 6 hours') !== FALSE
            && strpos($texts[2], '1st and 16th') !== FALSE, json_encode($texts));
        $es = array();
        $arrLangModule = array();
        include "$repo/modules/email_stats/lang/es.lang";
        check('COR-004: wait explanations translated to Spanish', count($texts) == 3
            && count(array_filter($texts, function ($t) use ($arrLangModule) { return isset($arrLangModule[$t]) && $arrLangModule[$t] !== $t; })) == 3);
        $js = @file_get_contents("$repo/modules/email_stats/themes/default/js/javascript.js");
        check('COR-004: script shows the chart explanation, generic text as fallback', is_string($js)
            && strpos($js, 'c.empty_text || nothingText') !== FALSE);

        $tpl = file_get_contents("$repo/modules/email_stats/themes/default/form.tpl");
        check('template loads the framework Chart.js and the chart data', strpos($tpl, 'src="libs/js/chart.js/chart.umd.min.js"') !== FALSE
            && strpos($tpl, 'emailStatsCharts = {$CHART_DATA nofilter}') !== FALSE
            && substr_count($tpl, '<canvas id="email_stats_chart_') == 3 && strpos($tpl, '<img') === FALSE);
        $js = @file_get_contents("$repo/modules/email_stats/themes/default/js/javascript.js");
        check('module script draws the charts with Chart.js', is_string($js) && strpos($js, 'new Chart(') !== FALSE
            && strpos($js, 'stepped: true') !== FALSE);
        $live = '';
        foreach (array('index.php', 'libs/paloSantoPostfixStats.class.php', 'themes/default/form.tpl') as $f)
            $live .= file_get_contents("$repo/modules/email_stats/$f");
        check('no JpGraph, paloSantoGraphImage or displayGraph in email_stats', !preg_match('/jpgraph|paloSantoGraphImage|displayGraph|ATTRIBUTES/i', $live));
    });
}

if ($part == 'webmail') {
    section('webmail plugin', function () use ($repo) {
        eval('class paloSantoUserPluginBase { protected $_pACL; function __construct($pACL) { $this->_pACL = $pACL; } }');
        require_once "$repo/modules/userlist/plugins/webmail/index.php";
        $GLOBALS['acl_profile'] = array('login' => 'ana', 'domain' => 'example.com', 'password' => 'Real-Secret');
        $p = new paloUserPlugin_webmail(new paloACL());
        reset_state();
        $p->loadFormEditValues('ana', 2);
        check('stored password shown as placeholder', $_POST['webmailpassword1'] === '********');
        $smarty = new FakeSmarty();
        $oForm = new paloForm($smarty, array());
        $p->fetchForm($smarty, $oForm, '/tpl', array('webmailpassword1' => 'Typed-Secret', 'webmailuser' => 'ana'));
        $vals = end($GLOBALS['form_log'])[1];
        check('typed password not echoed back', $vals['webmailpassword1'] === '' && $vals['webmailuser'] === 'ana',
            var_export($vals, TRUE));
        $p->fetchForm($smarty, $oForm, '/tpl', array('webmailpassword1' => '********'));
        check('placeholder kept', end($GLOBALS['form_log'])[1]['webmailpassword1'] === '********');
        $_POST = array('webmailuser' => 'ana', 'webmailpassword1' => '********', 'webmaildomain' => 'example.com');
        check('placeholder submit keeps the stored password', $p->runPostUpdateUser($smarty, 'ana', 2, TRUE)
            && !array_key_exists('password', $GLOBALS['acl_saved']) && $GLOBALS['acl_saved']['login'] === 'ana');
        $_POST['webmailpassword1'] = 'New-Pass';
        $p->runPostUpdateUser($smarty, 'ana', 2, TRUE);
        check('new password stored', $GLOBALS['acl_saved']['password'] === 'New-Pass');
    });
}

finish();
