<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-19.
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
  $Id: paloSantoEmaillist.class.php, Thu 20 May 2021 08:20:21 AM EDT, nicolas@issabel.com
*/
/*
 * Acceso de solo lectura a las listas de correo almacenadas en email.db. Mailman no está
 * empaquetado para EL10, por lo que ya no se pueden crear, cambiar ni
 * eliminar listas; los datos existentes se conservan y se muestran.
 */
class paloSantoEmailList {
    private $_DB;
    private $errMsg;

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

    function getError()
    {
        return $this->errMsg;
    }

    function getNumEmailList($id_domain)
    {
        $arrParam = array();
        $where = "";
        if ($id_domain != "all") {
            $where = "WHERE id_domain=?";
            $arrParam[] = $id_domain;
        }
        $result = $this->_DB->getFirstRowQuery("SELECT COUNT(*) FROM email_list $where", false, $arrParam);
        if (!is_array($result) || !isset($result[0])) {
            $this->errMsg = $this->_DB->errMsg;
            return 0;
        }
        return (int)$result[0];
    }

    function getEmailList($id_domain, $limit, $offset)
    {
        $arrParam = array();
        $where = "";
        if ($id_domain != "all") {
            $where = "WHERE id_domain=?";
            $arrParam[] = $id_domain;
        }
        $arrParam[] = $limit;
        $arrParam[] = $offset;
        $result = $this->_DB->fetchTable("SELECT * FROM email_list $where LIMIT ? OFFSET ?", true, $arrParam);
        if (!is_array($result)) {
            $this->errMsg = $this->_DB->errMsg;
            return array();
        }
        return $result;
    }

    function getTotalMembers($id)
    {
        $result = $this->_DB->getFirstRowQuery("SELECT COUNT(*) FROM member_list WHERE id_emaillist=?", false, array($id));
        if (!is_array($result) || !isset($result[0])) {
            $this->errMsg = $this->_DB->errMsg;
            return 0;
        }
        return (int)$result[0];
    }

    function getDomainName($id)
    {
        $result = $this->_DB->getFirstRowQuery("SELECT domain_name FROM domain WHERE id=?", true, array($id));
        if (!is_array($result) || !isset($result['domain_name'])) {
            $this->errMsg = $this->_DB->errMsg;
            return null;
        }
        return $result['domain_name'];
    }

    function listExistsbyId($id)
    {
        $result = $this->_DB->getFirstRowQuery("SELECT COUNT(*) FROM email_list WHERE id=?", false, array($id));
        if (!is_array($result) || !isset($result[0])) {
            $this->errMsg = $this->_DB->errMsg;
            return false;
        }
        return ($result[0] > 0);
    }

    function getListName($idList)
    {
        $result = $this->_DB->getFirstRowQuery("SELECT * FROM email_list WHERE id=?", true, array($idList));
        if (!is_array($result)) {
            $this->errMsg = $this->_DB->errMsg;
            return null;
        }
        return isset($result['listname']) ? $result['listname'] : null;
    }

    function getMembers($limit, $offset, $id_list, $field_type, $field_pattern)
    {
        $query = "SELECT * FROM member_list WHERE id_emaillist=? ";
        $arrParam = array($id_list);
        if (strlen((string)$field_pattern) != 0) {
            $query .= ($field_type == "name") ? "AND namemember LIKE ? " : "AND mailmember LIKE ? ";
            $arrParam[] = "%$field_pattern%";
        }
        $query .= "LIMIT ? OFFSET ?";
        $arrParam[] = $limit;
        $arrParam[] = $offset;
        $result = $this->_DB->fetchTable($query, true, $arrParam);
        if (!is_array($result)) {
            $this->errMsg = $this->_DB->errMsg;
            return array();
        }
        return $result;
    }
}
?>
