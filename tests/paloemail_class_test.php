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
 * paloEmail (setup/paloSantoEmail.class.php): las llamadas a helpers son arrays argv
 * mediante tlania-helper, las contraseñas van por stdin (--password-stdin) y nunca
 * en la línea de comandos, los nombres hostiles se rechazan antes de iniciar cualquier proceso,
 * helpers CSRF, limpio en PHP 8.
 *
 * Uso: php tests/paloemail_class_test.php   (E4_REPO=<tree> para probar otro)
 */
require __DIR__.'/web_bootstrap.php';

const H = '/usr/bin/tlania-helper';

function password_in_argv($pw)
{
    foreach ($GLOBALS['run_log'] as $c)
        foreach ($c[0] as $a) if (strpos($a, $pw) !== FALSE) return TRUE;
    return FALSE;
}

section('createAccount argv/stdin', function () {
    reset_state();
    $db = new paloDB();
    $e = new paloEmail($db);
    $r = $e->createAccount('example.com', 'alice', 'S3cret pass"$(id)', 1000);
    check('createAccount: returns TRUE', $r === TRUE, (string)$e->errMsg);
    $calls = helper_calls();
    check('createAccount: exactly one helper call', count($calls) == 1, var_export($GLOBALS['run_log'], TRUE));
    if (count($calls) == 1) {
        check('createAccount: argv shape', $calls[0][0] === array(H, 'email_account', '--createaccount',
            '--domain', 'example.com', '--username', 'alice', '--quota', '1000', '--password-stdin'),
            var_export($calls[0][0], TRUE));
        check('createAccount: password on stdin', $calls[0][1] === "S3cret pass\"\$(id)\n");
    }
    check('createAccount: password never in argv', !password_in_argv('S3cret'));
});

section('setAccountPassword argv/stdin', function () {
    reset_state();
    $db = new paloDB();
    $e = new paloEmail($db);
    $r = $e->setAccountPassword('alice@example.com', 'n3w-Pass');
    check('setAccountPassword: returns TRUE', $r === TRUE, (string)$e->errMsg);
    $calls = helper_calls();
    check('setAccountPassword: argv shape', count($calls) == 1 && $calls[0][0] === array(H, 'email_account',
        '--setaccountpassword', '--username', 'alice@example.com', '--password-stdin'),
        var_export($GLOBALS['run_log'], TRUE));
    check('setAccountPassword: password on stdin', count($calls) == 1 && $calls[0][1] === "n3w-Pass\n");
    check('setAccountPassword: password never in argv', !password_in_argv('n3w-Pass'));
});

section('other helper verbs', function () {
    $db = new paloDB();
    $e = new paloEmail($db);
    $cases = array(
        array(function () use ($e) { return $e->createDomain('example.org'); },
            array(H, 'email_account', '--createdomain', 'example.org')),
        array(function () use ($e) { return $e->deleteDomain('example.org'); },
            array(H, 'email_account', '--deletedomain', 'example.org')),
        array(function () use ($e) { return $e->deleteAccount('bob@example.org'); },
            array(H, 'email_account', '--deleteaccount', '--username', 'bob@example.org')),
        array(function () use ($e) { return $e->resconstruirMailBox('bob@example.org'); },
            array(H, 'email_account', '--reconstruct_mailbox', '--mailbox', 'bob@example.org')),
    );
    foreach ($cases as $c) {
        reset_state();
        $r = $c[0]();
        $calls = helper_calls();
        check($c[1][2].': TRUE and argv '.implode(' ', array_slice($c[1], 1)),
            $r === TRUE && count($calls) == 1 && $calls[0][0] === $c[1] && is_null($calls[0][1]),
            var_export($GLOBALS['run_log'], TRUE));
    }
});

section('helper failure', function () {
    reset_state();
    $GLOBALS['run_handler'] = function ($argv, $stdin) { return array(1, array('noise', 'ERR: domain exists')); };
    $db = new paloDB();
    $e = new paloEmail($db);
    check('failure: FALSE', $e->createDomain('example.net') === FALSE);
    check('failure: errMsg is the ERR line', $e->errMsg === 'domain exists', (string)$e->errMsg);
});

section('hostile input refused before any call', function () {
    $db = new paloDB();
    $e = new paloEmail($db);
    $hostile = array(
        'createDomain newline' => function () use ($e) { return $e->createDomain("evil.com\nmydestination = x"); },
        'createDomain shell' => function () use ($e) { return $e->createDomain('a.com;rm -rf /'); },
        'deleteDomain option' => function () use ($e) { return $e->deleteDomain('--deleteaccount'); },
        'createAccount domain' => function () use ($e) { return $e->createAccount("x.com\n", 'u', 'p', 10); },
        'createAccount IMAP injection' => function () use ($e) { return $e->createAccount('x.com', "u\"\r\nA1 DELETE user/x", 'p', 10); },
        'createAccount option user' => function () use ($e) { return $e->createAccount('x.com', '--password', 'p', 10); },
        'createAccount quota' => function () use ($e) { return $e->createAccount('x.com', 'u', 'p', '10; x'); },
        'createAccount password newline' => function () use ($e) { return $e->createAccount('x.com', 'u', "p\nq", 10); },
        'createAccount empty password' => function () use ($e) { return $e->createAccount('x.com', 'u', '', 10); },
        'setAccountPassword user' => function () use ($e) { return $e->setAccountPassword("u@x.com\n", 'p'); },
        'setAccountPassword password NUL' => function () use ($e) { return $e->setAccountPassword('u@x.com', "p\0"); },
        'deleteAccount space' => function () use ($e) { return $e->deleteAccount('u x@x.com'); },
        'reconstruct traversal' => function () use ($e) { return $e->resconstruirMailBox('../../etc'); },
        'setAccountQuota quota' => function () use ($e) { return $e->setAccountQuota('u@x.com', '1 2'); },
    );
    foreach ($hostile as $name => $fn) {
        reset_state();
        $r = $fn();
        check("$name: refused", $r === FALSE || is_null($r));
        check("$name: no process started", count($GLOBALS['run_log']) == 0, var_export($GLOBALS['run_log'], TRUE));
        check("$name: errMsg set", $e->errMsg != '');
    }
});

section('queries', function () {
    reset_state();
    $GLOBALS['db_handler'] = function ($m, $sql, $p) {
        if ($m == 'fetchTable' && strpos($sql, 'accountuser') !== FALSE) return array(array('a@x.com', 'p', 1, 100));
        if ($m == 'getFirstRowQuery') return array(0);
        return NULL;
    };
    $db = new paloDB();
    $e = new paloEmail($db);
    check('getAccount: invalid name refused', $e->getAccount("a'; DROP TABLE x--") === FALSE);
    check('getAccount: valid name uses a placeholder', is_array($e->getAccount('a@x.com'))
        && end($GLOBALS['db_log'])[2] === array('a@x.com'));
    check('getAccountsByDomain: non-numeric id refused', $e->getAccountsByDomain('1 OR 1') === FALSE);
    check('accountExists: zero count is FALSE', $e->accountExists('a@x.com') === FALSE);
    check('getAccountQuota: IMAP login failure gives NULL', is_null($e->getAccountQuota('a@x.com')));
});

section('csrf', function () {
    if (!method_exists('paloEmail', 'csrfToken')) { check('paloEmail::csrfToken exists', FALSE); return; }
    $_SESSION = array();
    $t = paloEmail::csrfToken();
    check('token: 64 hex chars', preg_match('/^[0-9a-f]{64}$/D', $t) === 1);
    check('token: stable within the session', paloEmail::csrfToken() === $t);
    check('valid token accepted', paloEmail::csrfValid($t));
    check('wrong token refused', !paloEmail::csrfValid(str_repeat('0', 64)));
    check('missing token refused', !paloEmail::csrfValid(NULL) && !paloEmail::csrfValid(''));
    check('array token refused', !paloEmail::csrfValid(array($t)));
    $_POST = array(paloEmail::CSRF_FIELD => $t);
    check('request token from POST', paloEmail::csrfRequestValid());
    $_POST = array();
    check('no request token refused', !paloEmail::csrfRequestValid());
    check('hidden field carries the token', strpos(paloEmail::csrfField(), $t) !== FALSE);
    $_SESSION = array();
    check('a new session gets a new token', paloEmail::csrfToken() !== $t);
});

section('source', function () use ($repo) {
    $src = file_get_contents("$repo/setup/paloSantoEmail.class.php");
    check('no exec()/shell in paloEmail', !preg_match('/\b(exec|shell_exec|system|passthru|popen)\s*\(/', $src));
    check('no --password argument', strpos($src, "'--password'") === FALSE && strpos($src, '--password ') === FALSE);
});

finish();
