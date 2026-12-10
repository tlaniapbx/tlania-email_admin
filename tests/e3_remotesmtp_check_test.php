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
 * Prueba previa al guardado de «SMTP remoto» (paloSantoEmailRelay::checkSMTP) contra
 * servidores SMTP falsos locales, sin red: TLS implícito (SMTPS, puerto 465 en
 * producción), STARTTLS, certificados vencidos, de otro nombre o de una autoridad
 * desconocida, servidor que no contesta, conexión rechazada y nombre que no resuelve
 * (SR-01, SR-02). Las autoridades y certificados se crean en el directorio temporal.
 * Ejecutar: php tests/e3_remotesmtp_check_test.php   (salida 1 ante cualquier fallo)
 */
require __DIR__.'/e3_lib.inc.php';

if (!function_exists('_tr')) {
    function _tr($s) { return $s; }
}
require_once "$ROOT/modules/remote_smtp/libs/paloSantoEmailRelay.class.php";

// ---------------------------------------------------------------- certificados de prueba
$PKI = "$E3_TMP/pki";
mkdir($PKI, 0700);
file_put_contents("$PKI/openssl.cnf", <<<'CNF'
[req]
distinguished_name = dn
[dn]
[v3_ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
[v3_local]
basicConstraints = CA:FALSE
keyUsage = digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:localhost,IP:127.0.0.1
[v3_other]
basicConstraints = CA:FALSE
keyUsage = digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:other.example
CNF
);

function pki_key()
{
    return openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
}

function pki_ca($name)
{
    global $PKI;
    $key = pki_key();
    $csr = openssl_csr_new(array('commonName' => "Test CA $name"), $key, array('config' => "$PKI/openssl.cnf", 'digest_alg' => 'sha256'));
    $crt = openssl_csr_sign($csr, NULL, $key, 30, array('config' => "$PKI/openssl.cnf", 'x509_extensions' => 'v3_ca', 'digest_alg' => 'sha256'), 1);
    openssl_x509_export($crt, $pem);
    file_put_contents("$PKI/$name-ca.pem", $pem);
    return array($crt, $key);
}

/** Certificado de servidor firmado por $ca; con $days = 0 vence en el instante en que se crea. */
function pki_server($name, $ca, $ext, $days)
{
    global $PKI;
    static $serial = 10;
    $key = pki_key();
    $csr = openssl_csr_new(array('commonName' => ($ext == 'v3_local') ? 'localhost' : 'other.example'), $key,
        array('config' => "$PKI/openssl.cnf", 'digest_alg' => 'sha256'));
    $crt = openssl_csr_sign($csr, $ca[0], $ca[1], $days, array('config' => "$PKI/openssl.cnf", 'x509_extensions' => $ext, 'digest_alg' => 'sha256'), $serial++);
    openssl_x509_export($crt, $pem);
    openssl_pkey_export($key, $kpem);
    file_put_contents("$PKI/$name.pem", $pem.$kpem);
    return "$PKI/$name.pem";
}

$ca = pki_ca('good');
$caOther = pki_ca('other');
$certGood = pki_server('good', $ca, 'v3_local', 30);
// PHP 8.4 ya no acepta días negativos en openssl_csr_sign(): se firma con 0 días y se espera
// a que pase ese instante para que el certificado esté vencido cuando se pruebe.
$certExpired = pki_server('expired', $ca, 'v3_local', 0);
sleep(2);
$certOtherName = pki_server('othername', $ca, 'v3_other', 30);
$certOtherCA = pki_server('otherca', $caOther, 'v3_local', 30);

// ---------------------------------------------------------------- servidor SMTP falso
// modos: implicit (TLS antes del saludo, como el 465), starttls, plain (sin STARTTLS),
// silent (acepta y nunca saluda). Atiende varias conexiones (la prueba repite la conexión
// para explicar un certificado rechazado).
file_put_contents("$E3_TMP/fakesmtps.php", <<<'PHP'
<?php
list(, $mode, $pem) = $argv;
$ctx = stream_context_create(array('ssl' => array('local_cert' => $pem, 'verify_peer' => FALSE)));
$s = stream_socket_server('tcp://127.0.0.1:0', $e, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
$n = stream_socket_get_name($s, FALSE);
echo substr($n, strrpos($n, ':') + 1), "\n";
fflush(STDOUT);
for ($i = 0; $i < 4; $i++) {
    $c = @stream_socket_accept($s, 20);
    if (!$c) break;
    stream_set_timeout($c, 20);
    if ($mode == 'silent') { while (!feof($c) && fread($c, 1024) !== FALSE) {} fclose($c); continue; }
    if ($mode == 'implicit' && !@stream_socket_enable_crypto($c, TRUE, STREAM_CRYPTO_METHOD_TLS_SERVER)) { fclose($c); continue; }
    @fwrite($c, "220 fake ESMTP\r\n");   // el cliente puede haber cerrado ya (certificado rechazado)
    while (($l = fgets($c)) !== FALSE) {
        $l = rtrim($l);
        if (strncmp($l, 'EHLO ', 5) == 0) fwrite($c, "250-fake\r\n".($mode == 'starttls' ? "250-STARTTLS\r\n" : '')."250 AUTH PLAIN LOGIN\r\n");
        elseif ($l == 'STARTTLS' && $mode == 'starttls') {
            fwrite($c, "220 go ahead\r\n");
            if (!@stream_socket_enable_crypto($c, TRUE, STREAM_CRYPTO_METHOD_TLS_SERVER)) break;
        }
        elseif (strncmp($l, 'AUTH PLAIN ', 11) == 0) {
            file_put_contents(dirname(__FILE__).'/auth.log', "AUTH\n", FILE_APPEND);
            fwrite($c, base64_decode(substr($l, 11)) === "\0bob\0pw" ? "235 ok\r\n" : "535 bad\r\n");
        }
        elseif ($l == 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
        else fwrite($c, "502 no\r\n");
    }
    fclose($c);
}
PHP
);

/** Arranca el servidor falso; devuelve array(proceso, puerto). */
function fake_start($mode, $pem)
{
    global $E3_TMP;
    $p = proc_open(array(PHP_BINARY, "$E3_TMP/fakesmtps.php", $mode, $pem), array(1 => array('pipe', 'w')), $pp);
    $port = (int)trim(fgets($pp[1]));
    return array($p, $port, $pp);
}

function fake_stop($f)
{
    proc_terminate($f[0]);
    fclose($f[2][1]);
    proc_close($f[0]);
}

/** checkSMTP contra el servidor falso en $mode. */
function check_against($mode, $pem, $user, $pass, $tls, $implicit, $host = '127.0.0.1')
{
    $f = fake_start($mode, $pem);
    $db = new stdClass();
    $db->errMsg = '';
    $r = (new paloSantoEmailRelay($db))->checkSMTP($host, $f[1], $user, $pass, $user !== '', $tls, $implicit);
    fake_stop($f);
    return array($r, $f[1]);
}

function reason($r)
{
    return is_array($r) && isset($r['REASON']) ? $r['REASON'] : (is_array($r) ? json_encode($r) : var_export($r, TRUE));
}

$defaultTimeout = paloSantoEmailRelay::$timeout;
paloSantoEmailRelay::$caBundle = "$PKI/good-ca.pem";
paloSantoEmailRelay::$timeout = 2;

// ---------------------------------------------------------------- regla del puerto
check(paloSantoEmailRelay::implicitTLS(465) && paloSantoEmailRelay::implicitTLS('465'), 'SR-01: port 465 uses implicit TLS');
check(!paloSantoEmailRelay::implicitTLS(587) && !paloSantoEmailRelay::implicitTLS(25) && !paloSantoEmailRelay::implicitTLS(2465),
    'SR-01: ports 587, 25 and any other port use STARTTLS');

// ---------------------------------------------------------------- SR-01: TLS implícito
list($r) = check_against('implicit', $certGood, 'bob', 'pw', TRUE, TRUE);
check($r === TRUE, 'SR-01: implicit TLS: handshake first, then banner, EHLO and AUTH PLAIN accepted ('.reason($r).')');
list($r) = check_against('implicit', $certGood, 'bob', 'wrong', TRUE, TRUE);
check(is_array($r) && $r['ERROR'] === 'Authenticate not accepted from server', 'SR-01: implicit TLS: rejected credentials reported ('.reason($r).')');
list($r) = check_against('implicit', $certGood, '', '', TRUE, TRUE);
check($r === TRUE, 'SR-01: implicit TLS without authentication succeeds ('.reason($r).')');
// el comportamiento anterior (texto claro contra un puerto de TLS implícito) ya no espera 15 s en silencio
$t = microtime(TRUE);
list($r, $port) = check_against('implicit', $certGood, 'bob', 'pw', TRUE, FALSE);
check(reason($r) === 'timeout' && microtime(TRUE) - $t < 8,
    'SR-01: plain SMTP against an implicit-TLS port is reported as "did not answer" within the timeout ('.reason($r).')');

// ---------------------------------------------------------------- STARTTLS (caso que ya funcionaba)
list($r) = check_against('starttls', $certGood, 'bob', 'pw', TRUE, FALSE);
check($r === TRUE, 'STARTTLS with a trusted certificate and AUTH PLAIN still succeeds ('.reason($r).')');
list($r) = check_against('plain', $certGood, 'bob', 'pw', FALSE, FALSE);
check($r === TRUE, 'plain SMTP without TLS and with AUTH PLAIN still succeeds ('.reason($r).')');
list($r, $port) = check_against('plain', $certGood, 'bob', 'pw', TRUE, FALSE);
check(reason($r) === 'no_starttls' && $r['ERROR'] === 'Failed to start TLS', 'SR-02: a server without STARTTLS is reported as such ('.reason($r).')');
check(paloSantoEmailRelay::errorMessage($r, '127.0.0.1', $port) === sprintf('The server %s (port %s) did not offer STARTTLS', '127.0.0.1', $port),
    'SR-02: the STARTTLS message names host and port');

// ---------------------------------------------------------------- SR-02: certificados
foreach (array('implicit' => TRUE, 'starttls' => FALSE) as $mode => $implicit) {
    list($r, $port) = check_against($mode, $certExpired, 'bob', 'pw', TRUE, $implicit);
    check(reason($r) === 'cert_expired', "SR-02: $mode: expired certificate reported as expired (".reason($r).')');
    check(paloSantoEmailRelay::errorMessage($r, '127.0.0.1', $port) === sprintf('The certificate of %s (port %s) has expired', '127.0.0.1', $port),
        "SR-02: $mode: expired-certificate message names host and port");
    list($r) = check_against($mode, $certOtherName, 'bob', 'pw', TRUE, $implicit);
    check(reason($r) === 'cert_name', "SR-02: $mode: certificate for another name reported as a name mismatch (".reason($r).')');
    list($r) = check_against($mode, $certOtherCA, 'bob', 'pw', TRUE, $implicit);
    check(reason($r) === 'cert_ca', "SR-02: $mode: certificate from an unknown authority reported as such (".reason($r).')');
}
// por nombre: el certificado local también vale para "localhost"
list($r) = check_against('implicit', $certGood, 'bob', 'pw', TRUE, TRUE, 'localhost');
check($r === TRUE, 'SR-01: the host name is verified against the certificate (localhost) ('.reason($r).')');
// sin la autoridad de prueba en el paquete de autoridades el mismo certificado no es de confianza
paloSantoEmailRelay::$caBundle = "$PKI/other-ca.pem";
list($r) = check_against('implicit', $certGood, 'bob', 'pw', TRUE, TRUE);
check(reason($r) === 'cert_ca', 'SR-01: the certificate is checked against the configured CA bundle ('.reason($r).')');
paloSantoEmailRelay::$caBundle = "$PKI/good-ca.pem";
// la contraseña nunca se envía por un canal cuyo certificado no se pudo verificar (tampoco
// en la conexión que solo lee el certificado para explicar el fallo)
@unlink("$E3_TMP/auth.log");
foreach (array('starttls' => FALSE, 'implicit' => TRUE) as $mode => $implicit) check_against($mode, $certOtherCA, 'bob', 'pw', TRUE, $implicit);
check(!file_exists("$E3_TMP/auth.log"), 'SR-02: no AUTH is sent over an unverified TLS channel');
list($r) = check_against('implicit', $certGood, 'bob', 'pw', TRUE, TRUE);
check($r === TRUE && file_get_contents("$E3_TMP/auth.log") === "AUTH\n", 'SR-01: AUTH is sent once over the verified implicit-TLS channel');

// ---------------------------------------------------------------- SR-02: conexión
$f = fake_start('silent', $certGood);
$t = microtime(TRUE);
$db = new stdClass(); $db->errMsg = '';
$r = (new paloSantoEmailRelay($db))->checkSMTP('127.0.0.1', $f[1], '', '', FALSE, TRUE, FALSE);
$elapsed = microtime(TRUE) - $t;
fake_stop($f);
check(reason($r) === 'timeout' && $elapsed < 8, 'SR-02: a server that never answers is reported as a timeout, bounded ('.reason($r).', '.round($elapsed, 1).' s)');
check(paloSantoEmailRelay::errorMessage($r, '127.0.0.1', $f[1])
    === sprintf('The server %s did not answer on port %s within %s seconds; check the port or the firewall', '127.0.0.1', $f[1], 2),
    'SR-02: the timeout message names host, port and the seconds waited');

$s = stream_socket_server('tcp://127.0.0.1:0');
$n = stream_socket_get_name($s, FALSE);
$closed = (int)substr($n, strrpos($n, ':') + 1);
fclose($s);
$r = (new paloSantoEmailRelay($db))->checkSMTP('127.0.0.1', $closed, '', '', FALSE, TRUE, FALSE);
check(reason($r) === 'refused' && $r['ERROR'] === 'Failed to connect to server', 'SR-02: a refused connection is reported as refused ('.reason($r).')');
check(paloSantoEmailRelay::errorMessage($r, '127.0.0.1', $closed)
    === sprintf('The server %s refused the connection on port %s; check the port', '127.0.0.1', $closed),
    'SR-02: the refused message names host and port');

// "bad..host" falla en el resolvedor local, sin consultar ningún DNS
$r = (new paloSantoEmailRelay($db))->checkSMTP('bad..host', 587, '', '', FALSE, TRUE, FALSE);
check(reason($r) === 'dns', 'SR-02: a name that does not resolve is reported as a DNS failure ('.reason($r).')');
check(paloSantoEmailRelay::errorMessage($r, 'bad..host', 587)
    === 'The name bad..host could not be resolved (port 587); check the Domain field and the DNS',
    'SR-02: the DNS message names host and port');

// mensajes en español para cada motivo
$es = (string)file_get_contents("$ROOT/modules/remote_smtp/lang/es.lang");
foreach (paloSantoEmailRelay::$reasonMessages as $reason => $key) {
    check(preg_match('/^"'.preg_quote($key, '/').'"\s*=>\s*"[^"]+"/mu', $es) === 1, "SR-02: es.lang translates the $reason message");
}
check($defaultTimeout > 0 && $defaultTimeout <= 10, 'SR-02: the connection timeout stays at or below 10 seconds');

finish();
