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
  | Issabel version 0.5                                                  |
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
  $Id: paloSantoEmail.class.php, Thu 20 May 2021 08:19:35 AM EDT, nicolas@issabel.com
*/

if (isset($arrConf['basePath'])) {
    include_once($arrConf['basePath'] . "/libs/paloSantoDB.class.php");
    include_once($arrConf['basePath'] . "/libs/misc.lib.php");
} else {
    include_once("libs/paloSantoDB.class.php");
    include_once("libs/misc.lib.php");
}

class paloEmail {

    const HELPER = '/usr/bin/tlania-helper';

    /* Bibliotecas compartidas propiedad de root (cyradm.php, sieve-php.lib.php,
     * emailValidate.php). Las pruebas la sobrescriben con
     * $GLOBALS['EMAIL_ADMIN_PATHS']['libdir']. */
    const LIBDIR = '/usr/share/tlania/libs/email';

    /* Clave de sesión y campo de formulario del token CSRF compartido por los módulos. */
    const CSRF_SESSION = 'email_admin_csrf';
    const CSRF_FIELD = 'email_csrf';

    /**
     * Reemplazo opcional de la ejecución de procesos:
     * callable(array $argv, string|NULL $stdin) que devuelve
     * array(int $exitcode, array $outputLines).
     */
    public static $runner = NULL;

    private $_DB; // instancia de la clase paloDB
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

    /* ------------------------------------------------------------ helpers */

    /** Ruta de una de las bibliotecas de correo propiedad de root. */
    static function libPath($file)
    {
        $dir = isset($GLOBALS['EMAIL_ADMIN_PATHS']['libdir'])
            ? $GLOBALS['EMAIL_ADMIN_PATHS']['libdir'] : self::LIBDIR;
        return rtrim($dir, '/').'/'.$file;
    }

    /**
     * Ejecuta uno de los validadores compartidos de emailValidate.php
     * (email_valid_<kind>). Falla de forma cerrada cuando falta la biblioteca.
     */
    static function valid($kind, $value)
    {
        if (!is_string($value) && !is_int($value)) return FALSE;
        $fn = 'email_valid_'.$kind;
        if (!function_exists($fn)) {
            $f = self::libPath('emailValidate.php');
            if (is_readable($f)) require_once $f;
        }
        if (!function_exists($fn)) return FALSE;
        return (bool)call_user_func($fn, (string)$value);
    }

    /**
     * Nombre de cuenta de correo como se guarda en accountuser: user@domain (dominios
     * virtuales) o la forma heredada user.domain.
     */
    static function validAccountName($username)
    {
        if (!is_string($username) || $username === '') return FALSE;
        $p = strrpos($username, '@');
        if ($p === FALSE) return self::valid('user', $username);
        return self::valid('user', substr($username, 0, $p))
            && self::valid('domain', substr($username, $p + 1));
    }

    /** Las contraseñas viajan por el stdin del helper: una línea, sin NUL. */
    static function validPassword($password)
    {
        return is_string($password) && $password !== ''
            && strlen($password) <= 1024
            && strpbrk($password, "\r\n\0") === FALSE;
    }

    /** Asegura que la clase cyradm esté cargada (primero la copia propiedad de root). */
    static function loadCyradm()
    {
        if (class_exists('cyradm', FALSE)) return TRUE;
        $f = self::libPath('cyradm.php');
        if (is_readable($f)) require_once $f;
        return class_exists('cyradm', FALSE);
    }

    /**
     * Ejecuta un comando desde un array argv (sin shell). $stdin, cuando no es NULL, se
     * escribe en la entrada estándar del proceso (usado para contraseñas, que nunca
     * van en la línea de comandos). $output recibe stdout+stderr en líneas.
     * Devuelve el código de salida, -1 si el proceso no pudo iniciarse.
     */
    static function runCommand(array $argv, $stdin = NULL, &$output = NULL)
    {
        $argv = array_map('strval', array_values($argv));
        $output = array();

        if (is_callable(self::$runner)) {
            $r = call_user_func(self::$runner, $argv, $stdin);
            $output = isset($r[1]) ? (array)$r[1] : array();
            return isset($r[0]) ? (int)$r[0] : -1;
        }

        $spec = array(
            0 => is_null($stdin) ? array('file', '/dev/null', 'r') : array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('redirect', 1),
        );
        $proc = @proc_open($argv, $spec, $pipes);
        if (!is_resource($proc)) return -1;
        if (!is_null($stdin)) {
            fwrite($pipes[0], (string)$stdin);
            fclose($pipes[0]);
        }
        $data = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $ret = proc_close($proc);
        $data = rtrim((string)$data, "\n");
        $output = ($data === '') ? array() : explode("\n", $data);
        return $ret;
    }

    /** Ejecuta tlania-helper con los argumentos dados (primero el nombre del helper). */
    static function runHelper(array $args, $stdin = NULL, &$output = NULL)
    {
        array_unshift($args, self::HELPER);
        return self::runCommand($args, $stdin, $output);
    }

    /** Error en texto plano de la salida del helper: la última línea "ERR: ..." o toda la salida. */
    static function helperError(array $output)
    {
        $msg = '';
        foreach ($output as $s) {
            $regs = NULL;
            if (preg_match('/^ERR: (.+)$/', trim($s), $regs)) $msg = $regs[1];
        }
        if ($msg == '') $msg = trim(implode(' ', $output));
        return $msg;
    }

    private function _helper(array $args, $stdin = NULL)
    {
        $output = NULL;
        $ret = self::runHelper($args, $stdin, $output);
        if ($ret != 0) {
            $this->errMsg = self::helperError($output);
            if ($this->errMsg == '') $this->errMsg = 'Helper failed ('.$ret.')';
            return FALSE;
        }
        return TRUE;
    }

    /* ---------------------------------------------------------------- CSRF */

    /** Token por sesión que envía de vuelta cada formulario de escritura de email_admin. */
    static function csrfToken()
    {
        if (!isset($_SESSION[self::CSRF_SESSION]) || !is_string($_SESSION[self::CSRF_SESSION])
            || strlen($_SESSION[self::CSRF_SESSION]) < 32) {
            $_SESSION[self::CSRF_SESSION] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::CSRF_SESSION];
    }

    static function csrfValid($token)
    {
        return is_string($token) && $token !== ''
            && isset($_SESSION[self::CSRF_SESSION]) && is_string($_SESSION[self::CSRF_SESSION])
            && $_SESSION[self::CSRF_SESSION] !== ''
            && hash_equals($_SESSION[self::CSRF_SESSION], $token);
    }

    /** Token enviado con la solicitud actual (primero POST, luego GET). */
    static function csrfRequestValid()
    {
        $t = NULL;
        if (isset($_POST[self::CSRF_FIELD])) $t = $_POST[self::CSRF_FIELD];
        elseif (isset($_GET[self::CSRF_FIELD])) $t = $_GET[self::CSRF_FIELD];
        return self::csrfValid($t);
    }

    static function csrfField()
    {
        return '<input type="hidden" name="'.self::CSRF_FIELD.'" value="'.
            htmlspecialchars(self::csrfToken(), ENT_QUOTES, 'UTF-8').'" />';
    }

    /* ------------------------------------------------------------- domains */

    /**
     * Procedimiento para obtener el listado de los dominios existentes. Si
     * se especifica el id de dominio, el listado contendrá únicamente el dominio
     * indicado por su respectivo. De otro modo, se listarán todos los dominios.
     *
     * @param int   $id_domain    Si != NULL, indica el id del dominio a recoger
     *
     * @return array    Listado de dominios en el siguiente formato, o FALSE en caso de error:
     *  array(
     *      array(id, domain_name),
     *      ...
     *  )
     */
    function getDomains($id_domain = NULL)
    {
        $this->errMsg = '';
        $arr_result = FALSE;
        if (!is_null($id_domain) && !ctype_digit("$id_domain")) {
            $this->errMsg = "Domain ID is not valid";
        } else {
            $sPeticionSQL = 'SELECT id, domain_name FROM domain';
            $paramSQL = array();
            if (!is_null($id_domain)) {
                $sPeticionSQL .= ' WHERE id = ?';
                $paramSQL[] = $id_domain;
            }
            $sPeticionSQL .= ' ORDER BY domain_name';
            $arr_result = $this->_DB->fetchTable($sPeticionSQL, FALSE, $paramSQL);
            if (!is_array($arr_result)) {
                $arr_result = FALSE;
                $this->errMsg = $this->_DB->errMsg;
            }
        }
        return $arr_result;
    }

    /**
     * Procedimiento para crear un nuevo dominio. La ejecución del script
     * privilegiado ya se encarga de actualizar la base de datos así que no es
     * necesario hacerlo aquí.
     *
     * @param string    $domain_name       nombre para el dominio
     *
     * @return bool     VERDADERO si el dominio se crea correctamente, FALSO en error
     */
    function createDomain($domain_name)
    {
        $this->errMsg = '';
        if (!self::valid('domain', $domain_name)) {
            $this->errMsg = 'Domain name is not valid';
            return FALSE;
        }
        return $this->_helper(array('email_account', '--createdomain', $domain_name));
    }

    /**
     * Procedimiento para borrar un dominio y todas sus cuentas asociadas.
     *
     * @param string    $domain_name       nombre para el dominio
     *
     * @return bool     VERDADERO si el dominio se borra correctamente, FALSO en error
     */
    function deleteDomain($domain_name)
    {
        $this->errMsg = '';
        if (!self::valid('domain', $domain_name)) {
            $this->errMsg = 'Domain name is not valid';
            return FALSE;
        }
        return $this->_helper(array('email_account', '--deletedomain', $domain_name));
    }

    function getNumberOfAccounts($id_domain)
    {
        $number = 0;
        $arr_result = $this->_DB->getFirstRowQuery(
            'SELECT COUNT(*) FROM accountuser WHERE id_domain = ?',
            FALSE, array($id_domain));
        if (is_array($arr_result) && count($arr_result) > 0) {
            $number = $arr_result[0];
        }
        return $number;
    }

    /* ------------------------------------------------------------ accounts */

    function getAccount($username)
    {
        $arr_result = FALSE;
        if (!is_null($username) && !self::validAccountName("$username")) {
            $this->errMsg = "Username is not valid";
        } else {
            $this->errMsg = "";
            $sPeticionSQL = 'SELECT username, password, id_domain, quota FROM accountuser';
            $paramSQL = array();
            if (!is_null($username)) {
                $sPeticionSQL .= ' WHERE username = ?';
                $paramSQL[] = $username;
            }
            $sPeticionSQL .= ' ORDER BY username';
            $arr_result = $this->_DB->fetchTable($sPeticionSQL, FALSE, $paramSQL);
            if (!is_array($arr_result)) {
                $arr_result = FALSE;
                $this->errMsg = $this->_DB->errMsg;
            }
        }
        return $arr_result;
    }

    function getAccountsByDomain($id_domain = NULL)
    {
        $this->errMsg = '';
        if (!is_null($id_domain)) {
            if (!ctype_digit("$id_domain")) {
                $this->errMsg = "Domain ID is not valid";
                return FALSE;
            }
        }

        $sPeticionSQL = 'SELECT username, password, id_domain, quota FROM accountuser';
        $paramSQL = array();
        if (!is_null($id_domain)) {
            $sPeticionSQL .= ' WHERE id_domain = ? ORDER BY id_domain';
            $paramSQL[] = $id_domain;
        } else
            $sPeticionSQL .= ' ORDER BY username';
        $arr_result = $this->_DB->fetchTable($sPeticionSQL, FALSE, $paramSQL);
        if (!is_array($arr_result)) {
            $arr_result = FALSE;
            $this->errMsg = $this->_DB->errMsg;
        }
        return $arr_result;
    }

    /**
     * Procedimiento para crear una nueva cuenta en la base de datos y en el
     * sistema. La contraseña va al helper por stdin.
     *
     * @param   string  $domain     Dominio donde crear la cuenta
     * @param   string  $username   Usuario SIN DOMINIO
     * @param   string  $password   Password inicial para la cuenta de correo
     * @param   int     $quota      Cuota inicial de la cuenta de correo
     *
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function createAccount($domain, $username, $password, $quota)
    {
        $this->errMsg = '';
        if (!self::valid('domain', $domain)) {
            $this->errMsg = 'Domain name is not valid';
            return FALSE;
        }
        if (!self::valid('user', $username)) {
            $this->errMsg = 'Username is not valid';
            return FALSE;
        }
        if (!self::valid('quota', "$quota")) {
            $this->errMsg = 'Quota is not valid';
            return FALSE;
        }
        if (!self::validPassword($password)) {
            $this->errMsg = 'Password is not valid';
            return FALSE;
        }
        return $this->_helper(array('email_account', '--createaccount',
            '--domain', $domain, '--username', $username, '--quota', "$quota",
            '--password-stdin'), $password."\n");
    }

    /**
     * Procedimiento para actualizar la contraseña de una cuenta de correo en
     * el sistema y en la base de datos. The password goes on stdin.
     *
     * @param   string  $username   Usuario completo usuario@dominio.com
     * @param   string  $password   Password nuevo para la cuenta de correo
     *
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function setAccountPassword($username, $password)
    {
        $this->errMsg = '';
        if (!self::validAccountName($username)) {
            $this->errMsg = 'Username is not valid';
            return FALSE;
        }
        if (!self::validPassword($password)) {
            $this->errMsg = 'Password is not valid';
            return FALSE;
        }
        return $this->_helper(array('email_account', '--setaccountpassword',
            '--username', $username, '--password-stdin'), $password."\n");
    }

    /**
     * Procedimiento para borrar completamente una cuenta de la base de datos y
     * del sistema.
     *
     * @param   string  $username   Usuario completo usuario@dominio.com
     *
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function deleteAccount($username)
    {
        $this->errMsg = '';
        if (!self::validAccountName($username)) {
            $this->errMsg = 'Username is not valid';
            return FALSE;
        }
        return $this->_helper(array('email_account', '--deleteaccount',
            '--username', $username));
    }

    //***** nuevas funciones de email_functions.lib.php ***************************************************************/

    function getListByDomain($id_domain)
    {
        $number = 0;
        $sPeticionSQL = "SELECT id FROM email_list WHERE id_domain = ?";
        $arr_result = $this->_DB->fetchTable($sPeticionSQL, TRUE, array($id_domain));
        if (is_array($arr_result) && count($arr_result) > 0) {
            $number = $arr_result[0];
        }
        return $number;
    }

    function accountExists($account)
    {
        $query = "SELECT COUNT(*) FROM accountuser WHERE username=?";
        $result = $this->_DB->getFirstRowQuery($query, FALSE, array($account));
        if (!is_array($result)) {
            $this->errMsg = $this->_DB->errMsg;
            return FALSE;
        }
        return (count($result) > 0 && $result[0] > 0);
    }

    function resconstruirMailBox($username)
    {
        $this->errMsg = '';
        if (is_null($username)) {
            $this->errMsg = "Username must not be null";
            return FALSE;
        }
        if (!self::validAccountName($username)) {
            $this->errMsg = "Username format is not valid";
            return FALSE;
        }
        return $this->_helper(array('email_account', '--reconstruct_mailbox',
            '--mailbox', $username));
    }

    /**
     * Obtener la cuota del correo del usuario indicado.
     *
     * @param string    $username   Correo completo usuario@dominio.com
     *
     * @return mixed    Arreglo (used,qmax) o NULL en caso de error
     */
    function getAccountQuota($username)
    {
        $this->errMsg = '';
        if (!self::validAccountName($username)) {
            $this->errMsg = _tr('Username is not valid');
            return NULL;
        }
        if (!self::loadCyradm()) {
            $this->errMsg = _tr('Failed to login to IMAP');
            return NULL;
        }

        $cyr_conn = new cyradm;
        if (!$cyr_conn->imap_login()) {
            $this->errMsg = _tr('Failed to login to IMAP');
            return NULL;
        }
        $quota = $cyr_conn->getquota('user/'.$username);
        $cyr_conn->imap_logout();
        return $quota;
    }

    /**
     * Actualizar la cuota del usuario indicado, tanto en cyrus como en la DB.
     *
     * @param string    $username   Correo completo usuario@dominio.com
     * @param int       $newquota   Nueva cuota de correo a asignar
     *
     * @return bool     VERDADERO en caso de éxito, FALSO en caso de error.
     */
    function setAccountQuota($username, $newquota)
    {
        $this->errMsg = '';
        if (!self::validAccountName($username)) {
            $this->errMsg = _tr('Username is not valid');
            return FALSE;
        }
        if (!self::valid('quota', "$newquota")) {
            $this->errMsg = _tr('Quota is not valid');
            return FALSE;
        }
        if (!self::loadCyradm()) {
            $this->errMsg = _tr('Failed to login to IMAP');
            return FALSE;
        }

        $cyr_conn = new cyradm;
        if (!$cyr_conn->imap_login()) {
            $this->errMsg = _tr('Failed to login to IMAP');
            return FALSE;
        }

        $this->_DB->beginTransaction();
        $sPeticionSQL = 'UPDATE accountuser SET quota = ? WHERE username = ?';
        $bExito = $this->_DB->genQuery($sPeticionSQL, array($newquota, $username));
        if (!$bExito) {
            $this->errMsg = $this->_DB->errMsg;
        } else {
            $bExito = $cyr_conn->setmbquota('user/'.$username, $newquota);
            if (!$bExito) $this->errMsg = $cyr_conn->getMessage();
        }
        if ($bExito) {
            $this->_DB->commit();
        } else {
            $this->_DB->rollback();
        }
        $cyr_conn->imap_logout();
        return $bExito;
    }
}
?>
