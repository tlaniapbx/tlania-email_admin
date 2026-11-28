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
  $Id: index.php,v 1.1.1.1 2007/07/06 21:31:56 gcarrillo Exp $ */

function _moduleContent(&$smarty, $module_name)
{
    //incluir archivos del módulo
    include_once "modules/$module_name/configs/default.conf.php";
    include_once "modules/$module_name/libs/paloSantoEmailRelayNetworks.class.php";

    $base_dir=dirname($_SERVER['SCRIPT_FILENAME']);

    load_language_module($module_name);

    //global variables
    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);

    //ruta de las plantillas personalizadas
    $templates_dir=(isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir="$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];

    $contenido = NULL;
    if (isset($_POST['update_relay'])) {
        $contenido = saveRelayNetworks($smarty);
    }

    if (is_null($contenido)) {
        $contenido = paloSantoEmailRelayNetworks::read();
        if (is_null($contenido)) {
            $smarty->assign("mb_title",_tr("Error"));
            $smarty->assign("mb_message", _tr("Could not read the relay configuration."));
            $contenido = '';
        }
    }

    $smarty->assign("APPLY_CHANGES", htmlspecialchars(_tr("Apply changes"), ENT_QUOTES, 'UTF-8'));
    $smarty->assign("EMAIL_RELAY_MSG", _tr("message about email relay"));
    $smarty->assign("RELAY_CONTENT", htmlspecialchars($contenido, ENT_QUOTES, 'UTF-8'));
    $smarty->assign("CSRF_TOKEN", htmlspecialchars(emailRelayCsrfToken(), ENT_QUOTES, 'UTF-8'));
    $smarty->assign("title",_tr("Networks which can RELAY"));
    return $smarty->fetch("file:$local_templates_dir/form_relay.tpl");
}

/**
 * Valida y guarda las redes enviadas. Devuelve NULL cuando se
 * guardaron (el formulario vuelve a mostrar la tabla), o el texto enviado para mostrarlo
 * de nuevo tras un error.
 */
function saveRelayNetworks($smarty)
{
    $posted = isset($_POST['redes_relay']) && is_string($_POST['redes_relay']) ? $_POST['redes_relay'] : '';

    if (!emailRelayCsrfValid(isset($_POST['email_relay_csrf']) ? $_POST['email_relay_csrf'] : NULL)) {
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", _tr("The form has expired, please try again"));
        return $posted;
    }

    list($arrRedesRelay, $invalid) = paloSantoEmailRelayNetworks::parse($posted);
    if (count($invalid) > 0) {
        $msgErrorVal = '';
        foreach ($invalid as $red) {
            $msgErrorVal .= "<b>".htmlspecialchars(_tr('Network')." $red", ENT_QUOTES, 'UTF-8')."</b>: ".
                htmlspecialchars(_tr('Invalid network or mask'), ENT_QUOTES, 'UTF-8')."<br>";
        }
        $smarty->assign("mb_title",_tr("Message"));
        $smarty->assign("mb_message", _tr("Validation Error")."<br><br>$msgErrorVal");
        return $posted;
    }
    if (count($arrRedesRelay) == 0) {
        $smarty->assign("mb_title",_tr("Error"));
        $smarty->assign("mb_message", _tr("No network entered, you must keep at least the net 127.0.0.1/32"));
        return $posted;
    }

    $output = NULL;
    if (paloSantoEmailRelayNetworks::save($arrRedesRelay, $output) != 0) {
        $smarty->assign(array(
            'mb_title'      =>  _tr('Error'),
            'mb_message'    =>  _tr('Write error when writing the new configuration.').
                ': '.implode('<br/>', array_map(function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }, $output)),
        ));
        return $posted;
    }
    $smarty->assign(array(
        'mb_title'      =>  _tr('Message'),
        'mb_message'    =>  _tr('Configuration updated successfully'),
    ));
    return NULL;
}

// Token por sesión que el formulario de guardado debe devolver (protección CSRF)
function emailRelayCsrfToken()
{
    if (!isset($_SESSION['email_relay_csrf']) || !is_string($_SESSION['email_relay_csrf']) || strlen($_SESSION['email_relay_csrf']) < 32) {
        $_SESSION['email_relay_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['email_relay_csrf'];
}

function emailRelayCsrfValid($token)
{
    return is_string($token) && $token !== ''
        && isset($_SESSION['email_relay_csrf']) && is_string($_SESSION['email_relay_csrf']) && $_SESSION['email_relay_csrf'] !== ''
        && hash_equals($_SESSION['email_relay_csrf'], $token);
}
?>
