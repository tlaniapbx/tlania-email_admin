<?php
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
  $Id: paloSantoVacations.class.php, Thu 20 May 2021 08:21:50 AM EDT, nicolas@issabel.com
*/

if (!class_exists('paloEmail', FALSE)) include_once "modules/email_accounts/libs/paloSantoEmail.class.php";

/**
 * ManageSieve session (RFC 5804, port 4190) through the root-owned
 * sieve-php library, authenticated as the Cyrus admin on behalf of the
 * mailbox owner. No shell, no temporary files: scripts are sent from memory.
 */
class paloVacationsManageSieve
{
    const HOST = 'localhost';
    const PORT = 4190;
    const ADMIN = 'cyrus';

    private $_s;

    private function __construct($s) { $this->_s = $s; }

    /** Returns a session, or a string with the reason it is unavailable. */
    static function open($email)
    {
        if (!class_exists('sieve', FALSE)) {
            $lib = paloEmail::libPath('sieve-php.lib.php');
            if (is_readable($lib)) require_once $lib;
        }
        if (!class_exists('sieve', FALSE))
            return _tr('Vacation messages are not available: the ManageSieve library is not installed');

        // NULL when cyrususerpwd is missing from /etc/issabel.conf (no default)
        $pass = obtenerClaveCyrusAdmin('/var/www/html/');
        if (!is_string($pass) || $pass === '')
            return _tr('Vacation messages are not available: the Cyrus admin password is not configured');
        $s = new sieve(self::HOST, self::PORT, self::ADMIN, $pass, $email, 'PLAIN');
        if (!@$s->sieve_login())
            return _tr('Could not connect to the ManageSieve service');
        return new paloVacationsManageSieve($s);
    }

    /** array('scripts' => names, 'active' => name or '') or NULL on error. */
    function listScripts()
    {
        $r = array('scripts' => array(), 'active' => '');
        if (!$this->_s->sieve_listscripts()) {
            // sieve-php reports "no scripts" as a failure
            return (defined('EC_NOSCRIPTS') && isset($this->_s->error) && $this->_s->error == EC_NOSCRIPTS)
                ? $r : NULL;
        }
        $resp = isset($this->_s->response) ? (array)$this->_s->response : array();
        foreach ($resp as $k => $name) {
            if ($k === 'ACTIVE') {
                $r['active'] = (string)$name;
                $r['scripts'][] = (string)$name;
            } else {
                $r['scripts'][] = (string)$name;
            }
        }
        $r['scripts'] = array_values(array_unique($r['scripts']));
        return $r;
    }

    /*
     * PUTSCRIPT is written here on the authenticated socket with a literal,
     * instead of sieve_sendscript(), which historically ran stripslashes()
     * over the script and would undo the RFC 5228 string escaping.
     */
    function putScript($name, $script)
    {
        if (!is_resource($this->_s->fp)) return FALSE;
        fputs($this->_s->fp, 'PUTSCRIPT "'.$name.'" {'.strlen($script)."+}\r\n".$script."\r\n");
        return (bool)$this->_s->get_response();
    }

    function setActive($name)
    {
        return (bool)$this->_s->sieve_setactivescript($name);
    }

    function deleteScript($name)
    {
        return (bool)$this->_s->sieve_deletescript($name);
    }

    function close()
    {
        @$this->_s->sieve_logout();
    }
}

class paloSantoVacations {
    var $_DB;
    var $errMsg;

    /* TRUE when the last operation failed because ManageSieve is not usable. */
    var $sieveUnavailable = FALSE;

    const SCRIPT_VACATION = 'vacations.sieve';
    const SCRIPT_SPAM = 'scriptTest.sieve';
    const SUBJECT_MAX = 255;    // characters
    const BODY_MAX = 8192;      // bytes
    const SYSTEMCTL = '/usr/bin/systemctl';

    /**
     * Optional replacement for the ManageSieve session:
     * callable(string $email) returning an object with listScripts(),
     * putScript(), setActive(), deleteScript(), close(), or a string error.
     */
    public static $sieveFactory = NULL;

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

    /* ---------------------------------------------- validation / scripts */

    /** Subject: one line of UTF-8 text, no control characters. */
    static function validSubject($subject)
    {
        return is_string($subject) && $subject !== ''
            && mb_check_encoding($subject, 'UTF-8')
            && mb_strlen($subject, 'UTF-8') <= self::SUBJECT_MAX
            && !preg_match('/[\x00-\x1F\x7F]/', $subject);
    }

    /** Body with line endings normalized to "\n". */
    static function normalizeBody($body)
    {
        return str_replace(array("\r\n", "\r"), "\n", (string)$body);
    }

    /** Body: UTF-8 text, no control characters except newline. */
    static function validBody($body)
    {
        if (!is_string($body)) return FALSE;
        $body = self::normalizeBody($body);
        return $body !== '' && strlen($body) <= self::BODY_MAX
            && mb_check_encoding($body, 'UTF-8')
            && !preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $body);
    }

    /** RFC 5228 quoted string: backslash and double quote are escaped. */
    static function sieveQuote($s)
    {
        return '"'.str_replace(array('\\', '"'), array('\\\\', '\\"'), (string)$s).'"';
    }

    /**
     * Complete Sieve script for a vacation reply, optionally preceded by the
     * spam capture rules. Uses CRLF line endings.
     */
    static function buildScript($subject, $body, $spamCapture)
    {
        // A subject never spans lines, whatever was stored
        $subject = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$subject);
        $body = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', self::normalizeBody($body));

        if ($spamCapture) {
            $head = str_replace('require "fileinto";', 'require ["fileinto","vacation"];',
                self::_getContentScript());
        } else {
            $head = 'require ["fileinto","vacation"];';
        }
        $mime = "MIME-Version: 1.0\n".
            "Content-Type: text/plain; charset=utf-8\n".
            "Content-Transfer-Encoding: 8bit\n".
            "\n".
            $body."\n";
        $script = $head."\n".
            "vacation\n".
            "        # Reply at most once a day to a same sender\n".
            "        :days 1\n".
            "        :subject ".self::sieveQuote($subject)."\n".
            "        :mime\n".
            self::sieveQuote($mime).";\n";
        return str_replace("\n", "\r\n", $script);
    }

    private static function _getContentScript()
    {
        $script = <<<SCRIPT
require "fileinto";
if exists "X-Spam-Flag" {
    if header :is "X-Spam-Flag" "YES" {
        fileinto "Spam";
        stop;
    }
}
if exists "X-Spam-Status" {
    if header :contains "X-Spam-Status" "Yes," {
        fileinto "Spam";
        stop;
    }
}
SCRIPT;
        return $script;
    }

    /* ---------------------------------------------------------- sieve I/O */

    private function _openSieve($email)
    {
        $this->sieveUnavailable = FALSE;
        if (!paloEmail::validAccountName((string)$email) || strpos((string)$email, '@') === FALSE) {
            $this->errMsg = _tr('Email is empty or is not correct. Please write the email account.');
            return NULL;
        }
        $s = is_callable(self::$sieveFactory)
            ? call_user_func(self::$sieveFactory, $email)
            : paloVacationsManageSieve::open($email);
        if (!is_object($s)) {
            $this->sieveUnavailable = TRUE;
            $this->errMsg = is_string($s) ? $s : _tr('Could not connect to the ManageSieve service');
            return NULL;
        }
        return $s;
    }

    private function uploadVacationScript($email, $subject, $body, $spamCapture)
    {
        $existCron = $this->existCronFile();
        if (!$existCron) $this->createCronFile();

        $s = $this->_openSieve($email);
        if (is_null($s)) return FALSE;
        $content = self::buildScript($subject, $body, $spamCapture);
        $ok = $s->putScript(self::SCRIPT_VACATION, $content);
        if (!$ok) {
            $this->errMsg = _tr("Error: Impossible upload ").self::SCRIPT_VACATION;
        } elseif (!($ok = $s->setActive(self::SCRIPT_VACATION))) {
            $this->errMsg = _tr("Error: Impossible activate ").self::SCRIPT_VACATION;
        }
        $s->close();
        return $ok;
    }

    private function deleteVacationScript($email, $spamCapture)
    {
        $existCron = $this->existCronFile();
        if (!$existCron) $this->createCronFile();

        $s = $this->_openSieve($email);
        if (is_null($s)) return FALSE;
        $ok = $s->setActive('') && $s->deleteScript(self::SCRIPT_VACATION);
        if (!$ok) {
            $this->errMsg = _tr("Error: Impossible remove ").self::SCRIPT_VACATION;
        } elseif ($spamCapture) {
            if (!($ok = $s->putScript(self::SCRIPT_SPAM, str_replace("\n", "\r\n", self::_getContentScript())))) {
                $this->errMsg = _tr("Error: Impossible upload ").self::SCRIPT_SPAM;
            } elseif (!($ok = $s->setActive(self::SCRIPT_SPAM))) {
                $this->errMsg = _tr("Error: Impossible activate ").self::SCRIPT_SPAM;
            }
        }
        $s->close();
        return $ok;
    }

    /**
     * Scripts of an account: array('status' => TRUE when $search exists,
     * 'actived' => name of the active script or ''), or NULL on error.
     */
    function existScriptSieve($email, $search)
    {
        $s = $this->_openSieve($email);
        if (is_null($s)) return NULL;
        $list = $s->listScripts();
        $s->close();
        if (!is_array($list)) {
            $this->errMsg = _tr('Could not connect to the ManageSieve service');
            return NULL;
        }
        return array(
            'status'  => in_array($search, $list['scripts'], TRUE),
            'actived' => $list['active'],
        );
    }

    /* ---------------------------------------------------------- database */

    /* Grid filter: only these columns, never SQL from the request. */
    private static function _filterClause($filter_field, $filter_value, &$arrParam)
    {
        $arrParam = array();
        $filter_value = is_null($filter_value) ? '' : (string)$filter_value;
        if ($filter_value === '') return '';
        if ($filter_field === 'username') {
            $arrParam[] = "$filter_value%";
            return ' WHERE a.username LIKE ? ';
        }
        if ($filter_field === 'vacation') {
            $v = strtolower($filter_value);
            if ($v === strtolower(_tr("no")) || $v === 'no') {
                $arrParam[] = 'no%';
                return ' WHERE v.vacation IS NULL OR v.vacation LIKE ? ';
            }
            if ($v === strtolower(_tr("yes"))) $filter_value = 'yes';
            $arrParam[] = "$filter_value%";
            return ' WHERE v.vacation LIKE ? ';
        }
        return '';
    }

    function getNumVacations($filter_field, $filter_value)
    {
        $arrParam = array();
        $where = self::_filterClause($filter_field, $filter_value, $arrParam);
        $query = "SELECT COUNT(*) FROM accountuser a LEFT JOIN messages_vacations v ON a.username=v.account $where";
        $result = $this->_DB->getFirstRowQuery($query, false, $arrParam);
        if (!is_array($result) || count($result) == 0) {
            $this->errMsg = $this->_DB->errMsg;
            return 0;
        }
        return $result[0];
    }

    function getVacations($limit, $offset, $filter_field, $filter_value)
    {
        $arrParam = array();
        $where = self::_filterClause($filter_field, $filter_value, $arrParam);
        $limit = max(0, (int)$limit);
        $offset = max(0, (int)$offset);
        $query = "SELECT
                      a.username as username,
                      v.vacation as vacation,
                      v.subject as subject,
                      v.body as body,
                      v.ini_date as ini_date,
                      v.end_date as end_date
                   FROM accountuser a LEFT JOIN messages_vacations v ON a.username=v.account
                   $where
                   ORDER BY a.username
                   LIMIT $limit OFFSET $offset";
        $result = $this->_DB->fetchTable($query, true, $arrParam);
        if (!is_array($result)) {
            $this->errMsg = $this->_DB->errMsg;
            return array();
        }
        return $result;
    }

    /*********************************************************************************
    /* Funcion retorna el mensaje de vacaciones que se ha guardado dado un email:
    /* - $email:      email del usuario issabel en session
    /*********************************************************************************/
    function getMessageVacationByUser($email)
    {
        $query = "select * from messages_vacations where account=?";
        $result = $this->_DB->getFirstRowQuery($query, true, array($email));
        if (!is_array($result) || count($result) == 0) {
            $this->errMsg = $this->_DB->errMsg;
            return false;
        }
        return $result;
    }

    function setMessageAccount($email, $subject, $body, $ini_date, $end_date, $status)
    {
        $sqls = array(
            array(
                'DELETE FROM messages_vacations WHERE account = ?',
                array($email)),
            array(
                'INSERT INTO messages_vacations(account, subject, body, vacation, ini_date, end_date) '.
                    'VALUES(?,?,?,?,?,?)',
                array($email, $subject, $body, $status, $ini_date, $end_date)),
        );
        foreach ($sqls as $sql) {
            $r = $this->_DB->genQuery($sql[0], $sql[1]);
            if (!$r) {
                $this->errMsg = $this->_DB->errMsg;
                return FALSE;
            }
        }
        return TRUE;
    }

    /*********************************************************************************
    /* Funcion que verifica si el servicio IMAP (y su ManageSieve) esta corriendo.
    /*********************************************************************************/
    function verifySieveStatus()
    {
        $output = NULL;
        $ret = paloEmail::runCommand(
            array(self::SYSTEMCTL, 'is-active', '--quiet', 'cyrus-imapd.service'), NULL, $output);
        if ($ret != 0) {
            return array('response' => false, 'message' => _tr("Cyrus Imap is down"));
        }
        return array('response' => true, 'message' => _tr("Cyrus Imap is up"));
    }

    private function existCronFile()
    {
        $this->errMsg = '';
        $output = NULL;
        $ret = paloEmail::runHelper(array('vacationconfig', 'exist_cron'), NULL, $output);
        if ($ret != 0) {
            $this->errMsg = implode(' ', $output);
            return FALSE;
        }
        return TRUE;
    }

    private function createCronFile()
    {
        $this->errMsg = '';
        $output = NULL;
        $ret = paloEmail::runHelper(array('vacationconfig', 'create_cron'), NULL, $output);
        if ($ret != 0) {
            $this->errMsg = implode(' ', $output);
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Método para evaluar el estado de vacaciones de todas las cuentas con
     * vacación activa, y decidir, según la fecha, si finalizar la vacación.
     *
     * @param   string  $date           Fecha a evaluar, o NULL para hoy
     *
     * @return  boolean FALSE en error, o TRUE para éxito
     */
    function updateVacationMessageAll($date = NULL)
    {
        if (is_null($date)) $date = date('Y-m-d');

        $sql = 'SELECT account, ini_date, end_date, subject, body, vacation '.
            'FROM messages_vacations WHERE vacation = ?';
        $rs = $this->_DB->fetchTable($sql, TRUE, array('yes'));
        if (!is_array($rs)) {
            $this->errMsg = $this->_DB->errMsg;
            return FALSE;
        }
        foreach ($rs as $tupla) {
            if (!$this->_updateVacationMessageTupla($tupla, $date))
                return FALSE;
        }
        return TRUE;
    }

    /**
     * Método para evaluar el estado de vacaciones de la cuenta indicada, y
     * decidir, según la fecha, si iniciar o finalizar la vacación.
     *
     * @param   string  $email          Correo a evaluar para vacaciones
     * @param   string  $date           Fecha a evaluar, o NULL para hoy
     *
     * @return  boolean FALSE en error, o TRUE para éxito
     */
    function updateVacationMessageAccount($email, $date = NULL)
    {
        if (is_null($date)) $date = date('Y-m-d');

        $sql = 'SELECT account, ini_date, end_date, subject, body, vacation '.
            'FROM messages_vacations WHERE account = ?';
        $tupla = $this->_DB->getFirstRowQuery($sql, TRUE, array($email));
        if (!is_array($tupla)) {
            $this->errMsg = $this->_DB->errMsg;
            return FALSE;
        }
        if (count($tupla) <= 0) {
            $this->errMsg = 'Email account not found';
            return FALSE;
        }
        return $this->_updateVacationMessageTupla($tupla, $date);
    }

    private function _updateVacationMessageTupla($tupla, $date)
    {
        // Listar script activo. Se asume antispam si scriptTest.sieve presente.
        $scripts = $this->existScriptSieve($tupla['account'], self::SCRIPT_SPAM);
        if (!is_array($scripts)) return FALSE;
        $bVacacionActiva = ($scripts['actived'] === self::SCRIPT_VACATION);
        $bAntispamActivo = $scripts['status'];

        // Evaluar plantillas de fechas
        foreach (array('subject', 'body') as $k) {
            $tupla[$k] = str_replace("{END_DATE}", (string)$tupla['end_date'], (string)$tupla[$k]);
        }

        // Reformatear fechas a yyyy-mm-dd para comparar
        $tupla['ini_date'] = date('Y-m-d', (int)strtotime((string)$tupla['ini_date']));
        $tupla['end_date'] = date('Y-m-d', (int)strtotime((string)$tupla['end_date']));

        // Nuevo estado de vacaciones
        $bActivarVacacion = ($tupla['vacation'] == 'yes' &&
            $tupla['ini_date'] <= $date && $date <= $tupla['end_date']);

        // Finalizar vacación en DB si ya expiró
        if ($tupla['vacation'] == 'yes' && $date > $tupla['end_date']) {
            $sql = 'UPDATE messages_vacations SET vacation = ? WHERE account = ?';
            $r = $this->_DB->genQuery($sql, array('no', $tupla['account']));
            if (!$r) {
                $this->errMsg = $this->_DB->errMsg;
                return FALSE;
            }
        }

        $r = TRUE;
        if (!$bVacacionActiva && $bActivarVacacion) {
            $r = $this->uploadVacationScript(
                $tupla['account'], $tupla['subject'], $tupla['body'],
                $bAntispamActivo);
        } elseif ($bVacacionActiva && !$bActivarVacacion) {
            $r = $this->deleteVacationScript(
                $tupla['account'],
                $bAntispamActivo);
        }
        return $r;
    }
}
?>
