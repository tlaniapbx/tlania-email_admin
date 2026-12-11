<?php
/*
 * Tlania PBX
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modified by Tlania: portado a PHP 8.5 y reescrito en buena parte (constructor, propiedades
 * declaradas, hash_hmac en lugar de mhash, mb_convert_encoding en lugar de utf8_encode, lectura
 * de literales por número de bytes); se restituyó el aviso original de sieve-php 0.1.0.
 * Modifications Copyright (c) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * SPDX-FileCopyrightText: Copyright 2001-2003 Dan Ellis <danellis@rushmore.com>
 * SPDX-FileCopyrightText: Copyright (c) 1999-2003 The SquirrelMail Project Team
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: LGPL-2.0-or-later
 */
/**
 * sieve-php.lib.php
 *
 * $Id: sieve-php.lib.php,v 1.5 2003/12/18 13:23:19 avel Exp $ 
 *
 * Copyright 2001-2003 Dan Ellis <danellis@rushmore.com>
 *
 * This program is released under the GNU Public License.  See the enclosed
 * file COPYING for license information. If you did not receive this file, see
 * http://www.fsf.org/copyleft/gpl.html.
 *
 * You should have received a copy of the GNU Public License along with this
 * package; if not, write to the Free Software Foundation, Inc., 59 Temple
 * Place - Suite 330, Boston, MA 02111-1307, USA.        
 *
 * See CHANGES for updates since last release
 *
 * @author Dan Ellis
 * @package sieve-php
 * @copyright Copyright 2002-2003, Dan Ellis, All Rights Reserved.  
 * @version 0.1.0
 */

/**
 * sieve-php.lib.php - cliente MANAGESIEVE.
 *
 * Portado para Tlania en EL10 / PHP 8.5: __construct en lugar del constructor
 * PHP4, propiedades declaradas, mb_convert_encoding en lugar de
 * utf8_encode y hash_hmac/md5 en lugar de mhash (resultados idénticos byte a byte),
 * nombres de script entre comillas (un nombre con un carácter de control se rechaza), cuerpos
 * de script enviados tal cual como literales (sin stripslashes: los llamadores escapan
 * las cadenas sieve por sí mismos), literales de respuesta leídos por número de bytes, errores
 * de conexión devueltos en lugar de impresos.
 *
 * Instalado con dueño root 0644 como /usr/share/tlania/libs/email/sieve-php.lib.php.
 *
 * Uso: $s = new sieve($host, $port, $adminUser, $adminPass, $forUser);
 *        $s->sieve_login(); $s->sieve_sendscript(...); $s->sieve_logout();
 * Todos los métodos devuelven TRUE/FALSE; $s->error contiene un código EC_*, $s->error_raw
 * el texto del servidor, $s->response los datos del último comando (líneas del script
 * para GETSCRIPT, nombres y ['ACTIVE'] para LISTSCRIPTS).
 */

require_once __DIR__.'/emailTransport.php';

if (!defined('F_NO')) define('F_NO', 0);
if (!defined('F_OK')) define('F_OK', 1);
if (!defined('F_DATA')) define('F_DATA', 2);
if (!defined('F_HEAD')) define('F_HEAD', 3);

if (!defined('EC_NOT_LOGGED_IN')) define('EC_NOT_LOGGED_IN', 0);
if (!defined('EC_QUOTA')) define('EC_QUOTA', 10);
if (!defined('EC_NOSCRIPTS')) define('EC_NOSCRIPTS', 20);
if (!defined('EC_UNKNOWN')) define('EC_UNKNOWN', 255);

class sieve
{
    public $host;
    public $port;
    public $user;
    public $pass;
    public $auth;
    /** Mecanismos SASL permitidos separados por espacios, en orden de preferencia. */
    public $auth_types;
    public $auth_in_use = NULL;

    public $line = '';
    public $len = 0;
    public $script = '';
    public $loggedin = FALSE;
    public $capabilities = array();
    public $error = '';
    public $error_raw = '';
    public $response = array();
    public $found_script = FALSE;
    public $timeout = 30;
    /**
     * Socket de la sesión (los llamadores heredados le escriben comandos y leen
     * la respuesta con get_response()); NULL con un transporte inyectado.
     */
    public $fp = NULL;

    private $transport;

    /**
     * @param string $host       servidor ManageSieve
     * @param int    $port       normalmente 4190
     * @param string $user       identidad de autenticación (p. ej. el admin de Cyrus)
     * @param string $pass       su contraseña
     * @param string $auth       identidad cuyos scripts se gestionan ("" = $user)
     * @param string $auth_types mecanismos permitidos, el preferido primero
     * @param object $transport  objeto tipo email_transport (pruebas)
     */
    public function __construct($host, $port, $user, $pass, $auth = "", $auth_types = 'PLAIN', $transport = NULL)
    {
        $this->host = $host;
        $this->port = $port;
        $this->user = $user;
        $this->pass = $pass;
        $this->auth = ((string)$auth === '') ? $user : $auth;
        $this->auth_types = $auth_types;
        $this->transport = is_null($transport) ? new email_socket_transport() : $transport;
    }

    /** Cadena entre comillas de ManageSieve, FALSE cuando $s tiene un carácter de control. */
    private function quote($s)
    {
        if (!is_string($s) || preg_match('/[\x00-\x1f\x7f]/', $s)) return FALSE;
        return '"'.addcslashes($s, '"\\').'"';
    }

    private function fail($code, $raw)
    {
        $this->error = $code;
        $this->error_raw = $raw;
        return FALSE;
    }

    private function send($data)
    {
        if (!$this->transport->write($data)) {
            $this->loggedin = FALSE;
            return $this->fail(EC_NOT_LOGGED_IN, 'connection lost: '.$this->transport->lastError());
        }
        return TRUE;
    }

    private function readline()
    {
        $l = $this->transport->readLine();
        $this->line = ($l === FALSE) ? '' : $l;
        return $l;
    }

    /** Lee un literal "{n}" o "{n+}" anunciado al final de $line. */
    private function read_literal($line)
    {
        if (!preg_match('/\{(\d+)\+?\}\r?\n?$/', $line, $m)) return FALSE;
        $n = (int)$m[1];
        if ($n == 0) return '';
        $data = $this->transport->read($n);
        if ($data === FALSE || strlen($data) != $n) return FALSE;
        return $data;
    }

    /** Lee la respuesta de un comando; TRUE si es OK. */
    public function get_response()
    {
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        $this->response = array();
        $this->error = '';
        $this->error_raw = '';
        for (;;) {
            $l = $this->readline();
            if ($l === FALSE) {
                $this->loggedin = FALSE;
                return $this->fail(EC_NOT_LOGGED_IN, 'connection lost');
            }
            $t = rtrim($l, "\r\n");
            if (preg_match('/^OK\b/i', $t)) return TRUE;
            if (preg_match('/^(NO|BYE)\b ?(.*)$/is', $t, $m)) {
                $rest = $m[2];
                $code = EC_UNKNOWN;
                if (preg_match('/^\(\s*"?QUOTA/i', $rest)) $code = EC_QUOTA;
                $msg = $rest;
                if (preg_match('/\{\d+\+?\}$/', $rest)) {
                    $lit = $this->read_literal($t);
                    $msg = ($lit === FALSE) ? $rest : $lit;
                    $this->readline();  // CRLF después del literal
                }
                if (strtoupper($m[1]) == 'BYE') $this->loggedin = FALSE;
                return $this->fail($code, trim($msg));
            }
            if (preg_match('/^\{\d+\+?\}$/', $t)) {
                // GETSCRIPT: el script como literal, conservado como líneas
                $data = $this->read_literal($t);
                if ($data === FALSE) return $this->fail(EC_UNKNOWN, 'short literal from server');
                $this->script = $data;
                foreach (preg_split('/(?<=\n)/', $data, -1, PREG_SPLIT_NO_EMPTY) as $sl) $this->response[] = $sl;
                continue;
            }
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"(?:\s+(ACTIVE))?\s*$/i', $t, $m)) {
                // LISTSCRIPTS entry
                $this->found_script = TRUE;
                $name = stripcslashes($m[1]);
                if (isset($m[2]) && $m[2] !== '') $this->response['ACTIVE'] = $name;
                else $this->response[] = $name;
                continue;
            }
            if ($t === '') continue;
            return $this->fail(EC_UNKNOWN, $t);
        }
    }

    /** Divide una línea en sus cadenas entre comillas. */
    public function parse_for_quotes($string)
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', (string)$string, $m);
        return count($m[1]) ? array_map('stripcslashes', $m[1]) : FALSE;
    }

    /** F_NO, F_OK, F_HEAD ("{") o F_DATA para una línea de respuesta. */
    public function status($string)
    {
        $string = (string)$string;
        if (strncasecmp($string, 'NO', 2) == 0 || strncasecmp($string, 'BYE', 3) == 0) return F_NO;
        if (strncasecmp($string, 'OK', 2) == 0) return F_OK;
        if ($string !== '' && $string[0] == '{') return F_HEAD;
        return F_DATA;
    }

    /** Líneas de capacidades hasta OK; FALSE ante NO/EOF. */
    private function read_capabilities()
    {
        $this->capabilities = array();
        for (;;) {
            $l = $this->readline();
            if ($l === FALSE) return $this->fail(EC_UNKNOWN, 'no answer from server');
            $st = $this->status($l);
            if ($st == F_OK) return TRUE;
            if ($st == F_NO) return $this->fail(EC_UNKNOWN, 'Server not allowing connections.');
            $item = $this->parse_for_quotes($l);
            if ($item === FALSE) continue;
            $key = strtoupper($item[0]);
            $val = isset($item[1]) ? $item[1] : '';
            if ($key == 'IMPLEMENTATION') {
                $this->capabilities['implementation'] = $val;
            } elseif ($key == 'SIEVE' || $key == 'SASL') {
                $type = ($key == 'SIEVE') ? 'modules' : 'auth';
                foreach (preg_split('/\s+/', $val, -1, PREG_SPLIT_NO_EMPTY) as $mod)
                    $this->capabilities[$type][$mod] = TRUE;
            } elseif ($key == 'STARTTLS') {
                $this->capabilities['starttls'] = TRUE;
            } else {
                $this->capabilities['unknown'][] = rtrim($l, "\r\n");
            }
        }
    }

    /** Conecta, lee las capacidades y autentica. */
    public function sieve_login()
    {
        foreach (array($this->user, $this->pass, $this->auth) as $v) {
            if (!is_string($v) || preg_match('/[\x00\r\n]/', $v))
                return $this->fail(EC_UNKNOWN, 'invalid credentials');
        }
        if (!$this->transport->open($this->host, $this->port, $this->timeout))
            return $this->fail(EC_UNKNOWN, 'connection failed: '.$this->transport->lastError());
        $this->fp = method_exists($this->transport, 'stream') ? $this->transport->stream() : NULL;
        if (!$this->read_capabilities()) {
            $this->transport->close();
            return FALSE;
        }
        $this->auth_in_use = NULL;
        foreach (preg_split('/\s+/', (string)$this->auth_types, -1, PREG_SPLIT_NO_EMPTY) as $t) {
            if (isset($this->capabilities['auth'][$t])) {
                $this->auth_in_use = $t;
                break;
            }
        }
        if (is_null($this->auth_in_use)) {
            $this->transport->close();
            return $this->fail(EC_UNKNOWN, 'no allowed authentication mechanism offered by the server');
        }
        if (!$this->authenticate()) {
            $this->transport->close();
            return FALSE;
        }
        return TRUE;
    }

    public function sieve_logout()
    {
        if (!$this->loggedin) return FALSE;
        $this->transport->write("LOGOUT\r\n");
        $this->transport->close();
        $this->fp = NULL;
        $this->loggedin = FALSE;
        return TRUE;
    }

    /** Sube $script como $scriptname (sin activar). */
    public function sieve_sendscript($scriptname, $script)
    {
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        $q = $this->quote($scriptname);
        if ($q === FALSE || $scriptname === '') return $this->fail(EC_UNKNOWN, 'invalid script name');
        $this->script = (string)$script;
        $this->len = strlen($this->script);
        if (!$this->send("PUTSCRIPT $q {".$this->len."+}\r\n".$this->script."\r\n")) return FALSE;
        return $this->get_response();
    }

    public function sieve_havespace($scriptname, $scriptsize)
    {
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        $q = $this->quote($scriptname);
        if ($q === FALSE || !preg_match('/^[0-9]{1,10}$/D', (string)$scriptsize))
            return $this->fail(EC_UNKNOWN, 'invalid arguments');
        if (!$this->send("HAVESPACE $q $scriptsize\r\n")) return FALSE;
        return $this->get_response();
    }

    /** Activa $scriptname; "" desactiva todos los scripts. */
    public function sieve_setactivescript($scriptname)
    {
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        $q = $this->quote($scriptname);
        if ($q === FALSE) return $this->fail(EC_UNKNOWN, 'invalid script name');
        if (!$this->send("SETACTIVE $q\r\n")) return FALSE;
        return $this->get_response();
    }

    public function sieve_getscript($scriptname)
    {
        $this->script = '';
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        $q = $this->quote($scriptname);
        if ($q === FALSE || $scriptname === '') return $this->fail(EC_UNKNOWN, 'invalid script name');
        if (!$this->send("GETSCRIPT $q\r\n")) return FALSE;
        return $this->get_response();
    }

    public function sieve_deletescript($scriptname)
    {
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        $q = $this->quote($scriptname);
        if ($q === FALSE || $scriptname === '') return $this->fail(EC_UNKNOWN, 'invalid script name');
        if (!$this->send("DELETESCRIPT $q\r\n")) return FALSE;
        return $this->get_response();
    }

    /**
     * Lista los scripts en $this->response (['ACTIVE'] = script activo). FALSE
     * con EC_NOSCRIPTS cuando la cuenta no tiene ninguno.
     */
    public function sieve_listscripts()
    {
        $this->found_script = FALSE;
        if (!$this->loggedin) return $this->fail(EC_NOT_LOGGED_IN, 'You are not logged in.');
        if (!$this->send("LISTSCRIPTS\r\n")) return FALSE;
        if (!$this->get_response()) return FALSE;
        if ($this->found_script) return TRUE;
        return $this->fail(EC_NOSCRIPTS, 'No scripts found for this account.');
    }

    public function sieve_alive()
    {
        if (!$this->loggedin) {
            $this->error = EC_NOT_LOGGED_IN;
            return FALSE;
        }
        return TRUE;
    }

    /** Desafío del servidor: una cadena entre comillas o una línea literal. */
    private function read_challenge()
    {
        $l = $this->readline();
        if ($l === FALSE) return FALSE;
        $t = rtrim($l, "\r\n");
        if (preg_match('/^\{\d+\+?\}$/', $t)) {
            $data = $this->read_literal($t);
            $this->readline();
            return $data;
        }
        if (preg_match('/^"(.*)"$/s', $t, $m)) return $m[1];
        return ($this->status($t) == F_NO) ? FALSE : $t;
    }

    /** Líneas hasta OK/NO tras un intercambio AUTHENTICATE. */
    private function finish_auth()
    {
        for (;;) {
            $l = $this->readline();
            if ($l === FALSE) return $this->fail(EC_UNKNOWN, 'connection lost during authentication');
            $st = $this->status($l);
            if ($st == F_OK) {
                $this->loggedin = TRUE;
                return TRUE;
            }
            if ($st == F_NO) return $this->fail(EC_UNKNOWN, rtrim($l, "\r\n"));
        }
    }

    /** Autenticación SASL con $this->auth_in_use. */
    public function authenticate()
    {
        switch ($this->auth_in_use) {
        case 'PLAIN':
            $auth = base64_encode("{$this->auth}\0{$this->user}\0{$this->pass}");
            $this->len = strlen($auth);
            if (!$this->transport->write("AUTHENTICATE \"PLAIN\" \"$auth\"\r\n"))
                return $this->fail(EC_UNKNOWN, 'write failed');
            return $this->finish_auth();

        case 'DIGEST-MD5':
            // Respuesta RFC 2831 al desafío del servidor
            if (!$this->transport->write("AUTHENTICATE \"DIGEST-MD5\"\r\n")) return $this->fail(EC_UNKNOWN, 'write failed');
            $challenge = $this->read_challenge();
            if ($challenge === FALSE) return $this->fail(EC_UNKNOWN, 'no DIGEST-MD5 challenge');
            $cnonce = base64_encode(bin2hex(hmac_md5(microtime())));
            $ncount = '00000001';
            $qop_value = 'auth';
            $digest_uri_value = "sieve/{$this->host}";
            $result = decode_challenge($challenge);
            if (!in_array($qop_value, explode(',', $result['qop']))) return $this->fail(EC_UNKNOWN, 'qop=auth not offered');
            $string_a1 = sieve_latin1_to_utf8($this->user).':'.sieve_latin1_to_utf8($result['realm']).':'.
                sieve_latin1_to_utf8($this->pass);
            $string_a1 = hmac_md5($string_a1);
            $A1 = $string_a1.':'.$result['nonce'].':'.$cnonce.':'.sieve_latin1_to_utf8($this->auth);
            $A1 = bin2hex(hmac_md5($A1));
            $A2 = bin2hex(hmac_md5("AUTHENTICATE:$digest_uri_value"));
            $string_response = $result['nonce'].':'.$ncount.':'.$cnonce.':'.$qop_value;
            $response_value = bin2hex(hmac_md5($A1.':'.$string_response.':'.$A2));
            $reply = 'charset=utf-8,username="'.$this->user.'",realm="'.$result['realm'].'",';
            $reply .= 'nonce="'.$result['nonce']."\",nc=$ncount,cnonce=\"$cnonce\",";
            $reply .= "digest-uri=\"$digest_uri_value\",response=$response_value,";
            $reply .= "qop=$qop_value,authzid=\"".sieve_latin1_to_utf8($this->auth).'"';
            if (!$this->transport->write('"'.base64_encode($reply)."\"\r\n")) return $this->fail(EC_UNKNOWN, 'write failed');
            return $this->finish_auth();

        case 'CRAM-MD5':
            // RFC 2195; sin autorización de proxy
            if (!$this->transport->write("AUTHENTICATE \"CRAM-MD5\"\r\n")) return $this->fail(EC_UNKNOWN, 'write failed');
            $challenge = $this->read_challenge();
            if ($challenge === FALSE) return $this->fail(EC_UNKNOWN, 'no CRAM-MD5 challenge');
            $hash = bin2hex(hmac_md5(base64_decode($challenge), $this->pass));
            if (!$this->transport->write('"'.base64_encode($this->user.' '.$hash)."\"\r\n")) return $this->fail(EC_UNKNOWN, 'write failed');
            return $this->finish_auth();

        case 'LOGIN':
            $login = base64_encode($this->user);
            $pass = base64_encode($this->pass);
            if (!$this->transport->write("AUTHENTICATE \"LOGIN\"\r\n{".strlen($login)."+}\r\n$login\r\n{".
                strlen($pass)."+}\r\n$pass\r\n")) return $this->fail(EC_UNKNOWN, 'write failed');
            return $this->finish_auth();

        default:
            return $this->fail(EC_UNKNOWN, 'unsupported authentication mechanism');
        }
    }

    /** Relee las capacidades de una sesión iniciada. */
    public function sieve_get_capability()
    {
        if (!$this->loggedin) return FALSE;
        if (!$this->send("CAPABILITY\r\n")) return FALSE;
        if (!$this->read_capabilities()) return FALSE;
        return isset($this->capabilities['modules']) ? array_keys($this->capabilities['modules']) : array();
    }
}

/** Reemplazo de utf8_encode(): bytes ISO-8859-1 a UTF-8 (misma salida). */
function sieve_latin1_to_utf8($s)
{
    return mb_convert_encoding((string)$s, 'UTF-8', 'ISO-8859-1');
}

if (!function_exists('hmac_md5')) {
    /**
     * Resumen MD5 binario de $data, o HMAC-MD5 con $key (RFC 2104), los
     * mismos bytes que devolvía mhash(MHASH_MD5, $data[, $key]).
     */
    function hmac_md5($data, $key = '')
    {
        if ((string)$key === '') return md5((string)$data, TRUE);
        return hash_hmac('md5', (string)$data, (string)$key, TRUE);
    }
}

/** Campos de un desafío DIGEST-MD5 en base64 (nonce, realm, qop). */
function decode_challenge($input)
{
    $input = base64_decode((string)$input);
    $resp = array('nonce' => '', 'realm' => '', 'qop' => '');
    foreach (array_keys($resp) as $k) {
        if (preg_match('/'.$k.'="(.*)"/U', $input, $m)) $resp[$k] = $m[1];
    }
    return $resp;
}
