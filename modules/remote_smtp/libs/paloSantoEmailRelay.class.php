<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-12-10.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2021 Issabel Foundation
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
  /* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 4.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2021 Issabel Foundation                                |
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
  $Id: paloSantoEmailRelay.class.php, Thu 20 May 2021 08:20:51 AM EDT, nicolas@issabel.com
*/

class paloSantoEmailRelay {
    const HELPER = '/usr/bin/tlania-helper';
    const VALIDATE_LIB = '/usr/share/tlania/libs/email/emailValidate.php';

    /**
     * Reemplazo opcional de la llamada al helper (pruebas):
     * callable(array $argv, string $stdin) que devuelve array(int $exitcode, array $outputLines).
     */
    public static $runner = NULL;

    var $_DB;
    var $errMsg;

    function __construct(&$pDB)
    {
        // Se recibe como parámetro una referencia a una conexión paloDB
        if (is_object($pDB)) {
            $this->_DB =& $pDB;
            $this->errMsg = $this->_DB->errMsg;
        } else {
            $dsn = (string)$pDB;
            $this->_DB = new paloDB($dsn);

            if (!$this->_DB->connStatus) {
                $this->errMsg = $this->_DB->errMsg;
            }
        }
    }

    function getMainConfigByAll()
    {
        $query  = "SELECT id, name, value FROM email_relay ";
        $result = $this->_DB->fetchTable($query, true);

        if (!is_array($result)) {
            $this->errMsg = $this->_DB->errMsg;
            return array();
        }

        $arrData = array();
        foreach ($result as $data) $arrData[$data['name']] = $data['value'];
        return $arrData;
    }

    static function loadValidators()
    {
        require_once isset($GLOBALS['TLANIA_EMAIL_VALIDATE_LIB'])
            ? $GLOBALS['TLANIA_EMAIL_VALIDATE_LIB'] : self::VALIDATE_LIB;
    }

    /** Usuario SASL: ASCII imprimible sin espacios ni ':' (misma regla que el helper remotesmtp). */
    static function validUser($s)
    {
        return is_string($s) && preg_match('/^[\x21-\x39\x3b-\x7e]{1,255}$/D', $s) === 1;
    }

    /** Contraseña: imprimible, sin caracteres de control, sin espacio inicial/final, máximo 255 bytes (misma regla que el helper). */
    static function validPassword($s)
    {
        return is_string($s) && strlen($s) <= 255
            && preg_match('/^[^\x00-\x20\x7f](?:[^\x00-\x1f\x7f]*[^\x00-\x20\x7f])?$/D', $s) === 1;
    }

    /**
     * Comprueba la configuración con las reglas del helper remotesmtp.
     * Devuelve la lista de los campos (claves de $arrData) que no son válidos.
     */
    static function validateConfig(array $arrData)
    {
        self::loadValidators();
        $bad = array();
        $relay = isset($arrData['relayhost']) ? (string)$arrData['relayhost'] : '';
        $port = isset($arrData['port']) ? (string)$arrData['port'] : '';
        $user = isset($arrData['user']) ? (string)$arrData['user'] : '';
        $pass = isset($arrData['password']) ? (string)$arrData['password'] : '';
        $on = (isset($arrData['status']) && $arrData['status'] == 'on');

        if (($relay !== '' || $on) && (strpos($relay, ':') !== FALSE || !email_valid_relayhost($relay)))
            $bad[] = 'relayhost';
        if (!preg_match('/^[0-9]{1,5}$/D', $port) || (int)$port < 1 || (int)$port > 65535)
            $bad[] = 'port';
        if ($user !== '' && !self::validUser($user)) $bad[] = 'user';
        if ($pass !== '' && !self::validPassword($pass)) $bad[] = 'password';
        $keep = !empty($arrData['keep_password']);
        if (($user === '') != ($pass === '' && !$keep)) {
            if ($user === '') $bad[] = 'user'; else $bad[] = 'password';
        }
        return array_values(array_unique($bad));
    }

    /**
     * Método para actualizar la configuración de SMTP remoto.
     *
     * @param   array   $arrData    Arreglo con los parámetros de configuración:
     *  status          'on' para activar SMTP remoto, 'off' para desactivar
     *  relayhost       nombre de host del SMTP remoto
     *  port            puerto TCP a contactar en SMTP remoto
     *  user            nombre de usuario para autenticación
     *  password        contraseña para autenticación (se envía por stdin)
     *  autentification 'on' para activar TLS, 'off' para desactivar
     *
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function processUpdateConfiguration($arrData)
    {
        $this->errMsg = '';
        $args = array('remotesmtp',
            '--relay', (string)$arrData['relayhost'],
            '--port', (string)$arrData['port']);
        $stdin = '';
        if ((string)$arrData['user'] !== '' && (string)$arrData['password'] !== '') {
            $args[] = '--user';
            $args[] = (string)$arrData['user'];
            $args[] = '--password-stdin';
            $stdin = $arrData['password']."\n";
        } elseif ((string)$arrData['user'] !== '' && !empty($arrData['keep_password'])) {
            // la contraseña guardada permanece en el mapa de Postfix accesible solo por root
            $args[] = '--user';
            $args[] = (string)$arrData['user'];
            $args[] = '--keep-password';
        }
        if ($arrData['status'] == 'on') $args[] = '--enableremote';
        if ($arrData['autentification'] == 'on') $args[] = '--tls';

        $output = NULL;
        $retval = self::runHelper($args, $stdin, $output);
        if ($retval != 0) {
            $this->errMsg = _tr('Failed to update the remote SMTP configuration');
            foreach ($output as $s) {
                $regs = NULL;
                if (preg_match('/^ERR: (.+)$/', trim($s), $regs)) {
                    // los rechazos conocidos del helper tienen traducción; el resto se muestra tal cual
                    $this->errMsg = _tr($regs[1]);
                }
            }
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Ejecuta tlania-helper con un array argv (sin shell); $stdin se escribe en
     * su entrada estándar (la contraseña nunca va en la línea de comandos).
     * Devuelve el código de salida (-1 si el helper no pudo iniciarse).
     */
    static function runHelper(array $args, $stdin, &$output = NULL)
    {
        $argv = array(self::HELPER);
        foreach ($args as $a) $argv[] = (string)$a;
        $output = array();

        if (is_callable(self::$runner)) {
            $r = call_user_func(self::$runner, $argv, (string)$stdin);
            $output = isset($r[1]) ? (array)$r[1] : array();
            return isset($r[0]) ? (int)$r[0] : -1;
        }

        $proc = @proc_open($argv, array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('redirect', 1),
        ), $pipes);
        if (!is_resource($proc)) return -1;
        fwrite($pipes[0], (string)$stdin);
        fclose($pipes[0]);
        $data = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $ret = proc_close($proc);
        $data = rtrim((string)$data, "\n");
        $output = ($data === '') ? array() : explode("\n", $data);
        return $ret;
    }

    function setStatus($status)
    {
        // Existe name status
        $query  = "select count(*) existe from email_relay where name='status';";
        $result = $this->_DB->getFirstRowQuery($query,true);

        if(is_array($result) && count($result) >0){
            $query = ($result['existe'] >= 1)
                ? "update email_relay set value=? where name='status'"
                : "insert into email_relay(name,value) values('status', ?)";
            $ok = $this->_DB->genQuery($query, array($status));

            if(!$ok){
                $this->errMsg = $this->_DB->errMsg;
                return false;
            }
            return true;
        }
        else{
            $this->errMsg = $this->_DB->errMsg;
            return false;
        }
    }

    function getStatus()
    {
        // Existe name status
        $query  = "select value from email_relay where name='status';";
        $result = $this->_DB->getFirstRowQuery($query,true);

        if(is_array($result) && count($result) >0)
            return $result['value'];
        else return 0;
    }

    /** Paquete de autoridades del sistema (ca-certificates de Debian), el mismo que usa el helper remotesmtp. */
    const CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    /** Reemplazo del paquete de autoridades (solo pruebas). */
    public static $caBundle = NULL;

    /** Segundos de espera para conectar y para cada respuesta; la prueba completa dura como mucho el doble. */
    public static $timeout = 10;

    /** Motivo de error de checkSMTP => mensaje (claves de lang), con %s = host, puerto y segundos. */
    public static $reasonMessages = array(
        'dns'          => 'The name %s could not be resolved (port %s); check the Domain field and the DNS',
        'refused'      => 'The server %s refused the connection on port %s; check the port',
        'timeout'      => 'The server %s did not answer on port %s within %s seconds; check the port or the firewall',
        'connect'      => 'Could not connect to %s on port %s',
        'tls'          => 'The TLS negotiation with %s on port %s failed',
        'cert_expired' => 'The certificate of %s (port %s) has expired',
        'cert_notyet'  => 'The certificate of %s (port %s) is not valid yet',
        'cert_name'    => 'The certificate of %s (port %s) was issued for another name',
        'cert_ca'      => 'The certificate of %s (port %s) is signed by an unknown certificate authority',
        'no_starttls'  => 'The server %s (port %s) did not offer STARTTLS',
    );

    /**
     * Regla de TLS implícito (SMTPS): solo el puerto 465, el puerto conocido de SMTPS; en él
     * TLS va antes del saludo SMTP. Cualquier otro puerto usa STARTTLS. El helper remotesmtp
     * aplica la misma regla (rs_implicit_tls_port) al escribir smtp_tls_wrappermode.
     */
    static function implicitTLS($port)
    {
        return preg_match('/^[0-9]{1,5}$/D', (string)$port) === 1 && (int)$port === 465;
    }

    /**
     * Mensaje (traducido) para el resultado de error de checkSMTP: nombra el host y el
     * puerto; los fallos de autenticación conservan la respuesta del servidor.
     */
    static function errorMessage(array $r, $host, $port)
    {
        $reason = isset($r['REASON']) ? $r['REASON'] : '';
        if (isset(self::$reasonMessages[$reason]))
            return sprintf(_tr(self::$reasonMessages[$reason]), $host, $port, self::$timeout);
        $detail = isset($r['SMTP_ERROR']) ? $r['SMTP_ERROR'] : '';
        if (is_array($detail)) $detail = print_r($detail, TRUE);
        return _tr($r['ERROR']).': '.$detail;
    }

    /**
     * Prueba el servidor remoto: conexión, TLS implícito (puerto 465) o STARTTLS opcional,
     * EHLO y autenticación opcional (AUTH PLAIN). El certificado se verifica con el paquete
     * de autoridades del sistema y el nombre del host; la contraseña solo se envía por un
     * canal verificado. Devuelve TRUE o array('ERROR' => ..., 'SMTP_ERROR' => ...,
     * 'REASON' => clave de $reasonMessages o ''). Cliente integrado sobre
     * stream_socket_client (php-PHPMailer no está empaquetado para EL10).
     * $implicit_tls NULL aplica la regla de implicitTLS() al puerto.
     */
    function checkSMTP($smtp_server, $smtp_port, $username, $password, $auth_enabled = false, $tls_enabled = true, $implicit_tls = NULL)
    {
        $helo = gethostname();
        if (!is_string($helo) || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D', $helo)) $helo = 'localhost';
        if (is_null($implicit_tls)) $implicit_tls = self::implicitTLS($smtp_port);
        return $this->nativeCheckSMTP((string)$smtp_server, (int)$smtp_port, (string)$username, (string)$password,
            $auth_enabled, $tls_enabled, $tls_enabled && $implicit_tls, $helo);
    }

    private function nativeCheckSMTP($server, $port, $username, $password, $auth_enabled, $tls_enabled, $implicit, $helo)
    {
        // límite total: la página nunca espera más del doble de $timeout
        $deadline = microtime(TRUE) + 2 * self::$timeout;
        $fp = self::openSession($server, $port, $tls_enabled, $implicit, $helo, TRUE, $deadline);
        if (is_array($fp)) {
            if ($fp['REASON'] == 'tls') $fp['REASON'] = self::diagnoseTLS($server, $port, $implicit, $helo, $deadline);
            return $fp;
        }
        if ($auth_enabled) {
            $r = self::smtpCommand($fp, 'AUTH PLAIN '.base64_encode("\0$username\0$password"), $deadline);
            if ($r[0] != 235) {
                $timedOut = self::timedOut($fp);
                @fwrite($fp, "QUIT\r\n");
                fclose($fp);
                if ($timedOut) return array("ERROR" => "Failed to connect to server", "SMTP_ERROR" => $r[1], "REASON" => 'timeout');
                return (stripos($r[1], 'STARTTLS') !== FALSE)
                    ? array("ERROR" => "Authenticate Error, TLS must be activated", "SMTP_ERROR" => $r[1], "REASON" => '')
                    : array("ERROR" => "Authenticate not accepted from server", "SMTP_ERROR" => $r[1], "REASON" => '');
            }
        }
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return true;
    }

    /**
     * Abre la sesión SMTP hasta el EHLO posterior a TLS. Devuelve el flujo o un array de
     * error con REASON. Con $verify FALSO (solo para explicar un fallo de TLS) no se verifica
     * el certificado y se guarda en $peerCert; esa sesión nunca se usa para autenticar.
     */
    private static function openSession($server, $port, $tls, $implicit, $helo, $verify, $deadline, &$peerCert = NULL)
    {
        $ssl = array(
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'allow_self_signed' => FALSE,
            'peer_name'         => $server,
            'SNI_enabled'       => TRUE,
            'capture_peer_cert' => !$verify,
        );
        $ca = is_null(self::$caBundle) ? (is_readable(self::CA_BUNDLE) ? self::CA_BUNDLE : NULL) : self::$caBundle;
        if (!is_null($ca)) $ssl['cafile'] = $ca;
        $ctx = stream_context_create(array('ssl' => $ssl));

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("tcp://$server:$port", $errno, $errstr, self::remaining($deadline), STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($fp)) {
            if ($errno == 0 && stripos($errstr, 'getaddrinfo') !== FALSE) $reason = 'dns';
            elseif ($errno == 111 || stripos($errstr, 'refused') !== FALSE) $reason = 'refused';
            elseif ($errno == 110 || stripos($errstr, 'timed out') !== FALSE) $reason = 'timeout';
            else $reason = 'connect';
            return array("ERROR" => "Failed to connect to server", "SMTP_ERROR" => trim("$errstr ($errno)"), "REASON" => $reason);
        }

        if ($implicit) {
            // SMTPS: el servidor espera el saludo TLS, no envía el 220 antes
            $e = self::startTLS($fp, $deadline, $peerCert);
            if (!is_null($e)) return $e;
        }
        $r = self::smtpReply($fp, $deadline);
        if ($r[0] != 220) return self::fail($fp, "Failed to connect to server", $r[1]);
        $r = self::smtpCommand($fp, "EHLO $helo", $deadline);
        if ($r[0] != 250) return self::fail($fp, "Failed to send hello command", $r[1]);
        if ($tls && !$implicit) {
            $r = self::smtpCommand($fp, 'STARTTLS', $deadline);
            if ($r[0] != 220) {
                $e = self::fail($fp, "Failed to start TLS", $r[1]);
                if ($e['REASON'] == '') $e['REASON'] = 'no_starttls';
                return $e;
            }
            $e = self::startTLS($fp, $deadline, $peerCert);
            if (!is_null($e)) return $e;
            $r = self::smtpCommand($fp, "EHLO $helo", $deadline);
            if ($r[0] != 250) return self::fail($fp, "Failed to send hello command", $r[1]);
        }
        return $fp;
    }

    /** Negocia TLS como cliente; NULL si tuvo éxito, si no un array de error (el flujo queda cerrado). */
    private static function startTLS($fp, $deadline, &$peerCert)
    {
        stream_set_timeout($fp, self::remaining($deadline));
        $ok = @stream_socket_enable_crypto($fp, TRUE, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($ok === TRUE) {
            $params = stream_context_get_params($fp);
            if (isset($params['options']['ssl']['peer_certificate']))
                $peerCert = $params['options']['ssl']['peer_certificate'];
            return NULL;
        }
        $e = error_get_last();
        $timedOut = self::timedOut($fp);
        fclose($fp);
        return array("ERROR" => "Failed to start TLS", "SMTP_ERROR" => is_array($e) ? $e['message'] : 'TLS handshake failed',
            "REASON" => $timedOut ? 'timeout' : 'tls');
    }

    /**
     * Explica un fallo de TLS: repite la conexión sin verificar, solo para leer el
     * certificado (sin autenticar), y devuelve cert_expired, cert_notyet, cert_name,
     * cert_ca o tls cuando el certificado no explica el fallo.
     */
    private static function diagnoseTLS($server, $port, $implicit, $helo, $deadline)
    {
        if (self::remaining($deadline) < 1) return 'tls';
        $cert = NULL;
        $fp = self::openSession($server, $port, TRUE, $implicit, $helo, FALSE, $deadline, $cert);
        if (!is_resource($fp)) return 'tls';
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        $x = is_null($cert) ? FALSE : openssl_x509_parse($cert);
        if (!is_array($x)) return 'tls';
        if (isset($x['validTo_time_t']) && $x['validTo_time_t'] < time()) return 'cert_expired';
        if (isset($x['validFrom_time_t']) && $x['validFrom_time_t'] > time()) return 'cert_notyet';
        if (!self::certMatchesHost($x, $server)) return 'cert_name';
        return 'cert_ca';
    }

    /** ¿El certificado (openssl_x509_parse) corresponde a $host? subjectAltName, o CN si no hay nombres DNS. */
    private static function certMatchesHost(array $x, $host)
    {
        $host = strtolower(rtrim($host, '.'));
        $isIP = filter_var($host, FILTER_VALIDATE_IP) !== FALSE;
        $dns = array();
        $ips = array();
        $san = isset($x['extensions']['subjectAltName']) ? (string)$x['extensions']['subjectAltName'] : '';
        foreach (explode(',', $san) as $entry) {
            $entry = trim($entry);
            if (strncasecmp($entry, 'DNS:', 4) == 0) $dns[] = strtolower(substr($entry, 4));
            elseif (strncasecmp($entry, 'IP Address:', 11) == 0) $ips[] = trim(substr($entry, 11));
        }
        if ($isIP) {
            foreach ($ips as $ip) if (@inet_pton($ip) === @inet_pton($host)) return TRUE;
            return FALSE;
        }
        if (count($dns) == 0 && isset($x['subject']['CN'])) $dns = (array)$x['subject']['CN'];
        foreach ($dns as $name) {
            $name = strtolower($name);
            if ($name === $host) return TRUE;
            // comodín de una sola etiqueta a la izquierda: *.example.com
            if (strncmp($name, '*.', 2) == 0) {
                $dot = strpos($host, '.');
                if ($dot !== FALSE && substr($host, $dot) === substr($name, 1)) return TRUE;
            }
        }
        return FALSE;
    }

    /** Cierra el flujo y devuelve el error; una espera agotada se informa como timeout. */
    private static function fail($fp, $error, $detail)
    {
        $reason = self::timedOut($fp) ? 'timeout' : '';
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        if ($reason == 'timeout') $error = "Failed to connect to server";
        return array("ERROR" => $error, "SMTP_ERROR" => $detail, "REASON" => $reason);
    }

    private static function timedOut($fp)
    {
        $m = @stream_get_meta_data($fp);
        return is_array($m) && !empty($m['timed_out']);
    }

    /** Segundos de espera para la siguiente operación: $timeout, sin pasar del límite total. */
    private static function remaining($deadline)
    {
        return max(1, (int)min(self::$timeout, ceil($deadline - microtime(TRUE))));
    }

    /** Envía un comando SMTP, devuelve la respuesta como array(código, texto). */
    private static function smtpCommand($fp, $cmd, $deadline)
    {
        if (@fwrite($fp, "$cmd\r\n") === FALSE) return array(0, 'write error');
        return self::smtpReply($fp, $deadline);
    }

    /** Lee una respuesta SMTP (posiblemente multilínea): array(código, texto). */
    private static function smtpReply($fp, $deadline)
    {
        $text = '';
        $line = '';
        for ($i = 0; $i < 100; $i++) {
            stream_set_timeout($fp, self::remaining($deadline));
            $line = fgets($fp, 1024);
            if ($line === FALSE) return array(0, trim($text) === '' ? 'no reply from server' : trim($text));
            $text .= $line;
            if (strlen($line) < 4 || $line[3] != '-') break;
        }
        return array((int)substr($line, 0, 3), trim($text));
    }
}
?>
