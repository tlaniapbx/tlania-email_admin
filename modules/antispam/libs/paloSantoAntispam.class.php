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
  $Id: paloSantoAntispam.class.php, Thu 20 May 2021 08:21:22 AM EDT, nicolas@issabel.com
*/

if (!class_exists('paloEmail', FALSE)) include_once "modules/email_accounts/libs/paloSantoEmail.class.php";
if (!class_exists('TlaniaPlatform', FALSE)) require_once 'libs/TlaniaPlatform.class.php';

class paloSantoAntispam {
    var $fileMaster;
    var $fileLocal;
    var $folderPostfix;
    var $folderSpamassassin;
    var $errMsg;

    /* TRUE después de que un helper respondió "SpamAssassin not installed" (salida 2). */
    var $unavailable = FALSE;

    const SYSTEMCTL = '/usr/bin/systemctl';

    function __construct($pathPostfix,$pathSpamassassin,$fileMaster,$fileLocal)
    {
        $this->fileLocal     = $fileLocal;
        $this->fileMaster    = $fileMaster;
        $this->folderPostfix = $pathPostfix;
        $this->folderSpamassassin = $pathSpamassassin;
    }

    /**
     * SpamAssassin es una dependencia débil: TRUE cuando spamd (bin.spamd de la capa de
     * plataforma) está instalado. Las pruebas sobrescriben la ruta con
     * $GLOBALS['EMAIL_ADMIN_PATHS']['spamd']. Datos de plataforma que no se pueden leer: FALSE.
     */
    function isSpamAssassinAvailable()
    {
        if (isset($GLOBALS['EMAIL_ADMIN_PATHS']['spamd'])) {
            $spamd = $GLOBALS['EMAIL_ADMIN_PATHS']['spamd'];
        } else {
            try {
                $spamd = TlaniaPlatform::get('bin.spamd');
            } catch (RuntimeException $e) {
                return FALSE;
            }
        }
        return is_file($spamd) && is_executable($spamd);
    }

    function isActiveSpamFilter()
    {
        if (!$this->isSpamAssassinAvailable()) return FALSE;
        try {
            $unit = TlaniaPlatform::unit('spamd');
        } catch (RuntimeException $e) {
            return FALSE;
        }
        $output = NULL;
        $ret = paloEmail::runCommand(
            array(self::SYSTEMCTL, 'is-active', '--quiet', $unit),
            NULL, $output);
        return ($ret == 0) && $this->isPostfixFiltering();
    }

    /**
     * TRUE cuando master.cf entrega el correo a SpamAssassin: el servicio smtp/inet lleva
     * "-o content_filter=spamfilter:..." y existe el servicio spamfilter/unix (los dos los
     * escribe spamconfig --enablespamfilter). Con spamd activo pero sin ese filtro el correo
     * no se revisa, así que el estado debe mostrarse como apagado.
     */
    function isPostfixFiltering()
    {
        $lines = is_readable($this->fileMaster) ? @file($this->fileMaster, FILE_IGNORE_NEW_LINES) : FALSE;
        if (!is_array($lines)) return FALSE;
        // líneas lógicas: una línea que empieza con espacio continúa la anterior; '#' es comentario
        $entries = array();
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '' || $t[0] === '#') continue;
            if (ctype_space($line[0]) && count($entries) > 0) $entries[count($entries) - 1] .= ' '.$t;
            else $entries[] = $t;
        }
        $filter = $service = FALSE;
        foreach ($entries as $e) {
            $f = preg_split('/\s+/', $e);
            if (count($f) < 2) continue;
            if ($f[0] === 'spamfilter' && $f[1] === 'unix') $service = TRUE;
            if ($f[0] === 'smtp' && $f[1] === 'inet'
                    && preg_match('/(^|\s)-o\s+content_filter=spamfilter:/', $e)) $filter = TRUE;
        }
        return $filter && $service;
    }

    function getValueRequiredHits()
    {
        $data = array('level' => '', 'header' => '');
        if (is_readable($this->fileLocal) && ($fh = @fopen($this->fileLocal, "r"))) {
            while (($line_file = fgets($fh, 4096)) !== FALSE) {
                $arrReg = $arrReg2 = NULL;
                //línea a validar: required_hits 5
                if (preg_match("/^[[:space:]]*required_hits[[:space:]]+([[:digit:]]{0,2})/", $line_file, $arrReg)) {
                    $data['level'] = $arrReg[1];
                }
                if (preg_match("/^[[:space:]]*rewrite_header[[:space:]]*Subject[[:space:]]+(.*)/", $line_file, $arrReg2)) {
                    $data['header'] = rtrim($arrReg2[1]);
                }
            }
            fclose($fh);
        }
        return $data;
    }

    /* Ejecuta spamconfig; el código de salida 2 significa que SpamAssassin no está instalado. */
    private function _spamconfig(array $args)
    {
        $this->errMsg = '';
        $output = NULL;
        array_unshift($args, 'spamconfig');
        $ret = paloEmail::runHelper($args, NULL, $output);
        if ($ret == 2) {
            $this->unavailable = TRUE;
            $this->errMsg = _tr('SpamAssassin is not installed on this system');
            return FALSE;
        }
        if ($ret != 0) {
            $this->errMsg = paloEmail::helperError($output);
            return FALSE;
        }
        return TRUE;
    }

    function activateSpamFilter($time_spam = NULL)
    {
        if (!is_null($time_spam)) switch ($time_spam) {
        case 'one_week': $time_spam = 7; break;
        case 'two_week': $time_spam = 14; break;
        case 'one_month':
        default:         $time_spam = 30; break;
        }
        $args = array('--enablespamfilter');
        if (!is_null($time_spam)) {
            $args[] = '--deleteperiod';
            $args[] = (string)$time_spam;
        }
        return $this->_spamconfig($args);
    }

    function disactivateSpamFilter()
    {
        return $this->_spamconfig(array('--disablespamfilter'));
    }

    /* Con $header NULL (política «Capturar Spam») solo se guarda el nivel y el texto del asunto
       guardado queda como está. */
    function changeFileLocal($level, $header)
    {
        $this->errMsg = '';
        if (!is_string($level) || !preg_match('/^\d{1,2}$/D', $level)) {
            $this->errMsg = _tr('Invalid spam level');
            return FALSE;
        }
        $args = array('--setlevelheader', '--requiredhits', $level);
        if (!is_null($header)) {
            if (!is_string($header) || trim($header) === '') {
                $this->errMsg = _tr('Subject text is required with Mark Subject');
                return FALSE;
            }
            if (!paloEmail::valid('header_text', $header)) {
                $this->errMsg = _tr('Invalid subject text');
                return FALSE;
            }
            $args[] = '--headersubject';
            $args[] = $header;
        }
        $r = $this->_spamconfig($args);
        if (!$r && !$this->unavailable)
            $this->errMsg .= ' '._tr('The command failed when attempting to change the header');
        return $r;
    }

/********************************************************************************************************************/
    //funcion que devuelve todas las cuentas de correos
    function getEmailList($pDB)
    {
        $query = "SELECT username, password FROM accountuser";
        $result = $pDB->fetchTable($query, true);

        if (!is_array($result)) {
            $this->errMsg = $pDB->errMsg;
            return array();
        }
        return $result;
    }

    //funcion que crea la carpeta de Spam dado un email en el servidor IMAP mediante telnet, y la fecha desde donde no va a borrar los mensajes
    function deleteSpamMessages($email, $dateSince)
    {
        // Ambos valores van al flujo de comandos IMAP: rechazar todo lo que
        // no sea un nombre de cuenta simple o una fecha IMAP (01-Jan-2024).
        if (!paloEmail::validAccountName((string)$email) || strpos((string)$email, '@') === FALSE)
            return "Invalid email account<br>";
        if (!is_string($dateSince) || !preg_match('/^\d{1,2}-[A-Za-z]{3}-\d{4}$/D', $dateSince))
            return "Invalid date<br>";
        if (!paloEmail::loadCyradm()) return "IMAP login error<br>";

        $cyr_conn = new cyradm;
        $error_msg = "";
        $error = $cyr_conn->imap_login();
        $dataEmail = explode("@", $email);
        if ($error === FALSE) {
            $error_msg = "IMAP login error<br>";
        } else {
            $seperator  = '/';
            $bValido = $cyr_conn->command(". select \"user" . $seperator . $dataEmail[0] . $seperator . "Spam@" . $dataEmail[1] ."\"");
            if (!$bValido)
                $error_msg = "Error selected Spam folder:".$cyr_conn->getMessage()."<br>";
            else {
                $bValido = $cyr_conn->command(". SEARCH NOT SINCE $dateSince"); // busca los email que no empiecen desde la fecha dada
                if (!$bValido)
                    $error_msg = "error cannot be added flags Deleted to the messages of Spam folder for $email:".$cyr_conn->getMessage()."<br>";
                else {
                    $sal  = explode("SEARCH", $bValido[0]);
                    $uids = isset($sal[1]) ? trim($sal[1]) : ''; //ids de mensajes
                    if ($uids != "" && preg_match('/^[\d ]+$/D', $uids)) {
                        $uids = str_replace(" ", ",", $uids);
                        if (strlen($uids) > 100) {
                            $arrID = explode(",", "$uids");
                            $size = count($arrID);
                            $limitID = $arrID[0].":".$arrID[$size-1];
                            $bValido = $cyr_conn->command(". store $limitID +flags \\Deleted");
                        } else
                            $bValido = $cyr_conn->command(". store $uids +flags \\Deleted"); // mensajes $uids = 1 2 4 5 7 8
                        if (!$bValido)
                            $error_msg = "error cannot be deleted the messages of Spam folder for $email:".$cyr_conn->getMessage()."<br>";
                        else {
                            $bValido = $cyr_conn->command(". expunge");
                            if (!$bValido)
                                $error_msg = "error cannot be deleted the messages of Spam folder for $email:".$cyr_conn->getMessage()."<br>";
                        }
                    }
                }
            }
            $cyr_conn->imap_logout();
        }
        return $error_msg;
    }

    function getTimeDeleteSpam()
    {
        $output = NULL;
        $ret = paloEmail::runHelper(array('spamconfig', '--getdeleteperiod'), NULL, $output);
        if ($ret != 0 || count($output) < 1) return '';
        switch (trim($output[0])) {
        case '7':   return 'one_week';
        case '14':  return 'two_week';
        case '30':  return 'one_month';
        default:    return '';
        }
    }

}
?>
