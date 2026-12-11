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
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
  /* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.6-6                                               |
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
  $Id: index.php,v 1.1 2010-07-21 01:08:56 Bruno Macias bmacias@palosanto.com Exp $ */
//incluir el framework de tlania
include_once "libs/paloSantoGrid.class.php";
include_once "libs/paloSantoForm.class.php";
include_once "libs/paloSantoConfig.class.php";

function _moduleContent(&$smarty, $module_name)
{

    //incluir archivos del módulo
    include_once "modules/$module_name/configs/default.conf.php";
    include_once "modules/$module_name/libs/paloSantoEmailRelay.class.php";

    $base_dir=dirname($_SERVER['SCRIPT_FILENAME']);

    load_language_module($module_name);

    //global variables
    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);

    //ruta de las plantillas personalizadas
    $templates_dir=(isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir="$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];

    //conexion resource
    $pDB = new paloDB($arrConf['dsn_conn_database']);

    //actions
    $action = getAction();
    $content = "";

    switch($action){
        case "save_config":
            $content = saveNewEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
            break;
        default: // view_form
            $content = viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
            break;
    }
    return $content;
}

/**
 * Muestra el formulario. Sin $posted se muestra la configuración guardada; tras un error
 * $posted (remoteSmtpPostedData) vuelve a mostrar lo que el administrador escribió, estado
 * incluido, nunca valores de una configuración anterior (SR-03).
 */
function viewFormEmailRelay($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf, $posted = NULL)
{
    $pEmailRelay = new paloSantoEmailRelay($pDB);

    $_DATA = is_array($posted) ? $posted : $pEmailRelay->getMainConfigByAll();
    foreach (array('relayhost' => '', 'port' => '25', 'user' => '', 'autentification' => 'off') as $k => $v) {
        if (!isset($_DATA[$k]) || !is_string($_DATA[$k])) $_DATA[$k] = $v;
    }
    // Ninguna contraseña (guardada o escrita) se devuelve al navegador
    $_DATA['password'] = '';

    $activated = is_array($posted) ? $posted['status'] : $pEmailRelay->getStatus();
    if($activated==="on"){
        $_DATA['status'] = "on";
        if (!isset($_DATA['SMTP_Server']) || !is_string($_DATA['SMTP_Server'])) $_DATA['SMTP_Server'] = 'custom';
    }
    else{
        $_DATA['status'] = "off";
        $_DATA['SMTP_Server'] = "custom";
    }

    $smarty->assign("CONFIGURATION_UPDATE",_tr('Save'));
    $smarty->assign("ENABLED", _tr("Enabled"));
    $smarty->assign("DISABLED", _tr("Disabled"));
    $smarty->assign("ENABLE", _tr("Enable"));
    $smarty->assign("DISABLE", _tr("Disable"));
    $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
    $smarty->assign("STATUS",_tr('Status'));
    $smarty->assign("MSG_REMOTE_SMTP",_tr('Message Remote SMTP Server'));
    $smarty->assign("MSG_REMOTE_AUT",_tr('Message Remote Autentification'));
    $smarty->assign("icon", "images/list.png");
    $smarty->assign("Example",_tr("Ex"));
    $smarty->assign("lbldomain", htmlspecialchars(_tr("Domain"), ENT_QUOTES, 'UTF-8'));

    $arrFormEmailRelay = createFieldForm();
    $oForm = new paloForm($smarty,$arrFormEmailRelay);
    // etiquetas del interruptor de encendido y apagado (las lee el JavaScript del módulo)
    $smarty->assign("LBL_SWITCH_ON", htmlspecialchars(_tr("Switch on"), ENT_QUOTES, 'UTF-8'));
    $smarty->assign("LBL_SWITCH_OFF", htmlspecialchars(_tr("Switch off"), ENT_QUOTES, 'UTF-8'));
    $htmlForm = $oForm->fetchForm("$local_templates_dir/form.tpl",_tr("Remote SMTP Delivery"), $_DATA);
    $token = htmlspecialchars(remoteSmtpCsrfToken(), ENT_QUOTES, 'UTF-8');
    $action = htmlspecialchars("?menu=$module_name", ENT_QUOTES, 'UTF-8');
    return "<form method='POST' style='margin-bottom:0;' action='$action'>".
        "<input type='hidden' name='remote_smtp_csrf' value='$token' />".$htmlForm."</form>";
}

function remoteSmtpError($smarty, $title, $message)
{
    $smarty->assign("mb_title", $title);
    $smarty->assign("mb_message", $message);
}

function saveNewEmailRelay($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf)
{
    // lo que el administrador escribió, para volver a mostrarlo ante cualquier error (SR-03)
    $posted = remoteSmtpPostedData();
    if (!remoteSmtpCsrfValid(isset($_POST['remote_smtp_csrf']) ? $_POST['remote_smtp_csrf'] : NULL)) {
        remoteSmtpError($smarty, _tr("Error"), _tr("The form has expired, please try again"));
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
    }

    $arrFormEmailRelay = createFieldForm();
    // con el estado en No el Dominio es opcional: el relay queda desactivado
    if (getParameter('status') != 'on') $arrFormEmailRelay['relayhost']['REQUIRED'] = 'no';
    $oForm = new paloForm($smarty,$arrFormEmailRelay);

    if(!$oForm->validateForm($_POST)){
        $arrErrores = $oForm->arrErroresValidacion;
        $strErrorMsg = "<b>"._tr('The following fields contain errors').":</b><br/>";
        if(is_array($arrErrores) && count($arrErrores) > 0){
            $strErrorMsg .= htmlspecialchars(implode(', ', array_keys($arrErrores)), ENT_QUOTES, 'UTF-8');
        }
        remoteSmtpError($smarty, _tr("Validation Error"), $strErrorMsg);
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
    }

    $pEmailRelay = new paloSantoEmailRelay($pDB);

    $arrData = array();
    foreach (array('relayhost', 'port', 'user', 'password', 'status', 'autentification') as $k) {
        $v = getParameter($k);
        $arrData[$k] = is_string($v) ? $v : '';
    }
    $arrData['relayhost'] = trim($arrData['relayhost']);
    $arrData['port'] = trim($arrData['port']);
    $arrData['user'] = trim($arrData['user']);
    if ($arrData['status'] != 'on') $arrData['status'] = 'off';
    if ($arrData['autentification'] != 'on') $arrData['autentification'] = 'off';

    // Una contraseña vacía conserva la guardada para el mismo usuario: permanece en
    // el mapa de Postfix accesible solo por root, el helper la reutiliza (--keep-password)
    $arrData['keep_password'] = FALSE;
    if ($arrData['user'] !== '' && $arrData['password'] === '') {
        $stored = $pEmailRelay->getMainConfigByAll();
        if (isset($stored['user']) && $stored['user'] === $arrData['user'])
            $arrData['keep_password'] = TRUE;
    }

    $SMTP_Server = getParameter('SMTP_Server');
    if (is_string($SMTP_Server) && $SMTP_Server != "custom"
            && ($arrData['user'] == "" || ($arrData['password'] == "" && !$arrData['keep_password']))) {
        $varErrors = array();
        if ($arrData['user'] == "") $varErrors[] = _tr("Username");
        if ($arrData['password'] == "" && !$arrData['keep_password']) $varErrors[] = _tr("Password");
        remoteSmtpError($smarty, _tr("Validation Error"), "<b>"._tr('The following fields contain errors').":</b><br/> ".
            htmlspecialchars(implode(', ', $varErrors), ENT_QUOTES, 'UTF-8'));
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
    }

    // Mismas reglas que el helper remotesmtp (sin saltos de línea, listas de permitidos ancladas)
    $bad = paloSantoEmailRelay::validateConfig($arrData);
    if (count($bad) > 0) {
        $labels = array('relayhost' => _tr("Domain"), 'port' => _tr("Port"), 'user' => _tr("Username"), 'password' => _tr("Password"));
        $names = array();
        foreach ($bad as $k) $names[] = $labels[$k];
        remoteSmtpError($smarty, _tr("Validation Error"), "<b>"._tr('The following fields contain errors').":</b><br/> ".
            htmlspecialchars(implode(', ', $names), ENT_QUOTES, 'UTF-8'));
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
    }

    $tls_enabled  = ($arrData['autentification'] == "on");
    // SR-01: el 465 (SMTPS) solo admite TLS implícito; sin TLS el relay nunca respondería
    if ($arrData['status'] == 'on' && !$tls_enabled && paloSantoEmailRelay::implicitTLS($arrData['port'])) {
        remoteSmtpError($smarty, _tr("ERROR"), htmlspecialchars(
            _tr("Port 465 uses implicit TLS (SMTPS): turn on TLS Enable or use port 587 or 25"), ENT_QUOTES, 'UTF-8'));
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
    }
    $auth_enabled = ($arrData['user'] != "" && $arrData['password'] != "");
    // Con la contraseña guardada conservada la GUI no la tiene: sin prueba de login
    // (se probó cuando se ingresó). En el puerto 465 la prueba usa TLS implícito.
    $isOK = ($arrData['status'] == 'on' && !$arrData['keep_password'])
        ? $pEmailRelay->checkSMTP(
            $arrData['relayhost'],
            $arrData['port'],
            $arrData['user'],
            $arrData['password'],
            $auth_enabled,
            $tls_enabled)
        : true;

    if (is_array($isOK)) { //hay errores al tratar de verificar datos
        // motivo concreto (DNS, rechazo, sin respuesta, TLS, certificado) con host y puerto; el
        // detalle de stream_socket_client es texto técnico de PHP en inglés: no se muestra
        $msg = paloSantoEmailRelay::errorMessage($isOK, $arrData['relayhost'], $arrData['port']);
        remoteSmtpError($smarty, _tr("ERROR"), htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'));
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
    }

    if ($pEmailRelay->processUpdateConfiguration($arrData)) {
        remoteSmtpError($smarty, _tr("Result transaction"), _tr("Configured successful"));
        return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
    }
    remoteSmtpError($smarty, _tr("ERROR"), htmlspecialchars($pEmailRelay->errMsg, ENT_QUOTES, 'UTF-8'));
    return viewFormEmailRelay($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $posted);
}

/** Valores enviados que el formulario vuelve a mostrar tras un error; nunca la contraseña. */
function remoteSmtpPostedData()
{
    $d = array();
    foreach (array('relayhost', 'port', 'user', 'SMTP_Server') as $k) {
        $v = getParameter($k);
        $d[$k] = is_string($v) ? trim($v) : '';
    }
    if ($d['SMTP_Server'] === '') $d['SMTP_Server'] = 'custom';
    $d['status'] = (getParameter('status') === 'on') ? 'on' : 'off';
    $d['autentification'] = (getParameter('autentification') === 'on') ? 'on' : 'off';
    return $d;
}

// Token por sesión que el formulario de guardado debe devolver (protección CSRF)
function remoteSmtpCsrfToken()
{
    if (!isset($_SESSION['remote_smtp_csrf']) || !is_string($_SESSION['remote_smtp_csrf']) || strlen($_SESSION['remote_smtp_csrf']) < 32) {
        $_SESSION['remote_smtp_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['remote_smtp_csrf'];
}

function remoteSmtpCsrfValid($token)
{
    return is_string($token) && $token !== ''
        && isset($_SESSION['remote_smtp_csrf']) && is_string($_SESSION['remote_smtp_csrf']) && $_SESSION['remote_smtp_csrf'] !== ''
        && hash_equals($_SESSION['remote_smtp_csrf'], $token);
}

function createFieldForm()
{

    $arrServers = array(
        "custom"=>_tr("OTHER"),
        "smtp.gmail.com"=>"GMAIL",
        "smtp.live.com"=>"HOTMAIL",
        "smtp.mail.yahoo.com" => "YAHOO");

    $arrFields = array(
            "status"   => array(      "LABEL"                  => _tr("Status"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "CHECKBOX",
                                            "INPUT_EXTRA_PARAM"      => array("id"=>"status"),
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "SMTP_Server"    => array(      "LABEL"                  => _tr("SMTP Server"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "SELECT",
                                            "INPUT_EXTRA_PARAM"      => $arrServers,
                                            "VALIDATION_TYPE"        => "",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "relayhost"    => array(        "LABEL"                  => _tr("Domain"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "TEXT",
                                            "INPUT_EXTRA_PARAM"      => "",
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "port"         => array(        "LABEL"                  => _tr("Port"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "TEXT",
                                            "INPUT_EXTRA_PARAM"      => "",
                                            "VALIDATION_TYPE"        => "numeric",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "user"         => array(        "LABEL"                  => _tr("Username"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "TEXT",
                                            "INPUT_EXTRA_PARAM"      => "",
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "password"     => array(        "LABEL"                  => _tr("Password"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "PASSWORD",
                                            // nunca se vuelve a mostrar: vacía conserva la guardada
                                            "INPUT_EXTRA_PARAM"      => array("placeholder" => _tr("Leave empty to keep the stored password")),
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "autentification"   => array(   "LABEL"                  => _tr("TLS Enable"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "CHECKBOX",
                                            "INPUT_EXTRA_PARAM"      => "",
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            );
    return $arrFields;
}

function getAction()
{
    if(getParameter("save"))
        return "save_config";
    else
        return "report"; //cancel
}
?>
