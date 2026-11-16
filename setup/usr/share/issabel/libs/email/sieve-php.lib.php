<?php
/**
 * sieve-php.lib.php - MANAGESIEVE client.
 *
 * Based on sieve-php 0.1.0 (sieve-php.lib.php,v 1.5 2003/12/18 avel),
 * Copyright 2001-2003 Dan Ellis <danellis@rushmore.com>; hmac_md5() is
 * Copyright (c) 1999-2003 The SquirrelMail Project Team. Released under the
 * GNU General Public License.
 *
 * Ported for Issabel on EL10 / PHP 8.5: __construct instead of the PHP4
 * constructor, declared properties, mb_convert_encoding instead of
 * utf8_encode and hash_hmac/md5 instead of mhash (byte-identical results),
 * script names quoted (a name with a control character is refused), script
 * bodies sent verbatim as literals (no stripslashes: callers escape sieve
 * strings themselves), response literals read by byte count, connection
 * errors returned instead of printed.
 *
 * Installed root-owned 0644 as /usr/share/issabel/libs/email/sieve-php.lib.php.
 *
 * Usage: $s = new sieve($host, $port, $adminUser, $adminPass, $forUser);
 *        $s->sieve_login(); $s->sieve_sendscript(...); $s->sieve_logout();
 * All methods return TRUE/FALSE; $s->error holds an EC_* code, $s->error_raw
 * the server text, $s->response the data of the last command (script lines
 * for GETSCRIPT, names and ['ACTIVE'] for LISTSCRIPTS).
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
    /** Space separated allowed SASL mechanisms, in order of preference. */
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
     * Socket of the session (legacy callers write commands to it and read
     * the answer with get_response()); NULL with an injected transport.
     */
    public $fp = NULL;

    private $transport;

    /**
     * @param string $host       ManageSieve server
     * @param int    $port       usually 4190
     * @param string $user       authentication identity (e.g. the Cyrus admin)
     * @param string $pass       its password
     * @param string $auth       identity whose scripts are managed ("" = $user)
     * @param string $auth_types allowed mechanisms, preferred first
     * @param object $transport  email_transport-like object (tests)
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

    /** ManageSieve quoted string, FALSE when $s has a control character. */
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

    /** Read a "{n}" or "{n+}" literal announced at the end of $line. */
    private function read_literal($line)
    {
        if (!preg_match('/\{(\d+)\+?\}\r?\n?$/', $line, $m)) return FALSE;
        $n = (int)$m[1];
        if ($n == 0) return '';
        $data = $this->transport->read($n);
        if ($data === FALSE || strlen($data) != $n) return FALSE;
        return $data;
    }

    /** Read the answer of a command; TRUE on OK. */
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
                    $this->readline();  // CRLF after the literal
                }
                if (strtoupper($m[1]) == 'BYE') $this->loggedin = FALSE;
                return $this->fail($code, trim($msg));
            }
            if (preg_match('/^\{\d+\+?\}$/', $t)) {
                // GETSCRIPT: the script as a literal, kept as lines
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

    /** Split a line into its quoted strings. */
    public function parse_for_quotes($string)
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', (string)$string, $m);
        return count($m[1]) ? array_map('stripcslashes', $m[1]) : FALSE;
    }

    /** F_NO, F_OK, F_HEAD ("{") or F_DATA for a response line. */
    public function status($string)
    {
        $string = (string)$string;
        if (strncasecmp($string, 'NO', 2) == 0 || strncasecmp($string, 'BYE', 3) == 0) return F_NO;
        if (strncasecmp($string, 'OK', 2) == 0) return F_OK;
        if ($string !== '' && $string[0] == '{') return F_HEAD;
        return F_DATA;
    }

    /** Capability lines up to OK; FALSE on NO/EOF. */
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

    /** Connect, read capabilities and authenticate. */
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

    /** Upload $script as $scriptname (not activated). */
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

    /** Activate $scriptname; "" deactivates every script. */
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
     * List scripts into $this->response (['ACTIVE'] = active script). FALSE
     * with EC_NOSCRIPTS when the account has none.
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

    /** Server challenge: a quoted string or a literal line. */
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

    /** Lines up to OK/NO after an AUTHENTICATE exchange. */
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

    /** SASL authentication with $this->auth_in_use. */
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
            // RFC 2831 response to the server challenge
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
            // RFC 2195; no proxy authorization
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

    /** Re-read the capabilities of a logged-in session. */
    public function sieve_get_capability()
    {
        if (!$this->loggedin) return FALSE;
        if (!$this->send("CAPABILITY\r\n")) return FALSE;
        if (!$this->read_capabilities()) return FALSE;
        return isset($this->capabilities['modules']) ? array_keys($this->capabilities['modules']) : array();
    }
}

/** utf8_encode() replacement: ISO-8859-1 bytes to UTF-8 (same output). */
function sieve_latin1_to_utf8($s)
{
    return mb_convert_encoding((string)$s, 'UTF-8', 'ISO-8859-1');
}

if (!function_exists('hmac_md5')) {
    /**
     * Binary MD5 digest of $data, or HMAC-MD5 with $key (RFC 2104), the
     * same bytes mhash(MHASH_MD5, $data[, $key]) returned.
     */
    function hmac_md5($data, $key = '')
    {
        if ((string)$key === '') return md5((string)$data, TRUE);
        return hash_hmac('md5', (string)$data, (string)$key, TRUE);
    }
}

/** Fields of a base64 DIGEST-MD5 challenge (nonce, realm, qop). */
function decode_challenge($input)
{
    $input = base64_decode((string)$input);
    $resp = array('nonce' => '', 'realm' => '', 'qop' => '');
    foreach (array_keys($resp) as $k) {
        if (preg_match('/'.$k.'="(.*)"/U', $input, $m)) $resp[$k] = $m[1];
    }
    return $resp;
}
