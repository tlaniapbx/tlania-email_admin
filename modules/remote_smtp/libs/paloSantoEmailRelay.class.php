<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-21.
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

    /**
     * Prueba el servidor remoto: conexión, EHLO, STARTTLS opcional, autenticación
     * opcional (AUTH PLAIN). Devuelve TRUE o
     * array('ERROR' => ..., 'SMTP_ERROR' => ...). Cliente integrado sobre
     * stream_socket_client (php-PHPMailer no está empaquetado para EL10).
     */
    function checkSMTP($smtp_server, $smtp_port, $username, $password, $auth_enabled = false, $tls_enabled = true)
    {
        $helo = gethostname();
        if (!is_string($helo) || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D', $helo)) $helo = 'localhost';
        return $this->nativeCheckSMTP((string)$smtp_server, (int)$smtp_port, (string)$username, (string)$password,
            $auth_enabled, $tls_enabled, $helo);
    }

    private function nativeCheckSMTP($server, $port, $username, $password, $auth_enabled, $tls_enabled, $helo)
    {
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("tcp://$server:$port", $errno, $errstr, 10);
        if (!is_resource($fp))
            return array("ERROR" => "Failed to connect to server", "SMTP_ERROR" => trim("$errstr ($errno)"));
        stream_set_timeout($fp, 10);

        $r = self::smtpReply($fp);
        if ($r[0] != 220) {
            fclose($fp);
            return array("ERROR" => "Failed to connect to server", "SMTP_ERROR" => $r[1]);
        }
        $r = self::smtpCommand($fp, "EHLO $helo");
        if ($r[0] != 250) {
            fclose($fp);
            return array("ERROR" => "Failed to send hello command", "SMTP_ERROR" => $r[1]);
        }
        if ($tls_enabled) {
            $r = self::smtpCommand($fp, 'STARTTLS');
            if ($r[0] != 220 || !@stream_socket_enable_crypto($fp, TRUE, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($fp);
                return array("ERROR" => "Failed to start TLS", "SMTP_ERROR" => $r[1]);
            }
            $r = self::smtpCommand($fp, "EHLO $helo");
            if ($r[0] != 250) {
                fclose($fp);
                return array("ERROR" => "Failed to send hello command", "SMTP_ERROR" => $r[1]);
            }
        }
        if ($auth_enabled) {
            $r = self::smtpCommand($fp, 'AUTH PLAIN '.base64_encode("\0$username\0$password"));
            if ($r[0] != 235) {
                @fwrite($fp, "QUIT\r\n");
                fclose($fp);
                return (stripos($r[1], 'STARTTLS') !== FALSE)
                    ? array("ERROR" => "Authenticate Error, TLS must be activated", "SMTP_ERROR" => $r[1])
                    : array("ERROR" => "Authenticate not accepted from server", "SMTP_ERROR" => $r[1]);
            }
        }
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return true;
    }

    /** Envía un comando SMTP, devuelve la respuesta como array(código, texto). */
    private static function smtpCommand($fp, $cmd)
    {
        if (@fwrite($fp, "$cmd\r\n") === FALSE) return array(0, 'write error');
        return self::smtpReply($fp);
    }

    /** Lee una respuesta SMTP (posiblemente multilínea): array(código, texto). */
    private static function smtpReply($fp)
    {
        $text = '';
        $line = '';
        for ($i = 0; $i < 100; $i++) {
            $line = fgets($fp, 1024);
            if ($line === FALSE) return array(0, trim($text) === '' ? 'no reply from server' : trim($text));
            $text .= $line;
            if (strlen($line) < 4 || $line[3] != '-') break;
        }
        return array((int)substr($line, 0, 3), trim($text));
    }
}
?>
