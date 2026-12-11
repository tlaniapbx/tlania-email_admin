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
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
  /* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.2-2                                               |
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
  $Id: default.conf.php,v 1.1 2008-09-01 05:09:56 Bruno Macias <bmacias@palosanto.com> Exp $ */

function _moduleContent(&$smarty, $module_name)
{
    // la configuración del módulo de abajo rellena estos globales
    global $arrConf, $arrConfModule;
    //incluir el framework de tlania
    include_once "libs/paloSantoGrid.class.php";
    include_once "libs/paloSantoForm.class.php";
    include_once "libs/paloSantoConfig.class.php";
    include_once "configs/email.conf.php";
    include_once "modules/email_accounts/libs/paloSantoEmail.class.php";
    //incluir archivos del módulo
    include_once "modules/$module_name/configs/default.conf.php";
    include_once "modules/$module_name/libs/paloSantoAntispam.class.php";

    load_language_module($module_name);

    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);

    //ruta de las plantillas personalizadas
    $base_dir=dirname($_SERVER['SCRIPT_FILENAME']);
    $templates_dir=(isset($arrConfModule['templates_dir']))?$arrConfModule['templates_dir']:'themes';
    $local_templates_dir="$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];
    $accion = getAction();
    $smarty->assign("EMAIL_CSRF", paloEmail::csrfToken());
    if ($accion == "update" && !paloEmail::csrfRequestValid()) {
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", _tr("Invalid or expired form token, please try again"));
        $accion = "report";
    }

    $content = "";
    switch($accion)
    {

        case "update":
            $content = updateAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule);
            break;

        default:
            $content = formAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule);
            break;
    }

    return $content;
}

function updateAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule)
{
    $status    = (string)getParameter("status");
    $level     = (string)getParameter("levelnum");
    $header    = (string)getParameter("header");
    $time_spam = (string)getParameter("time_spam");
    $politica  = (string)getParameter("politica");

    $objAntispam = new paloSantoAntispam(
        $arrConfModule['path_postfix'],
        $arrConfModule['path_spamassassin'],
        $arrConfModule['file_master_cf'],
        $arrConfModule['file_local_cf']);

    if (!$objAntispam->isSpamAssassinAvailable()) {
        $smarty->assign("mb_title", _tr("Alert"));
        $smarty->assign("mb_message", _tr("SpamAssassin is not installed on this system"));
        return formAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule);
    }
    if (!in_array($politica, array('marcar_asusto', 'capturar_spam'), TRUE)) $politica = 'marcar_asusto';
    if (!in_array($time_spam, array('one_week', 'two_week', 'one_month'), TRUE)) $time_spam = 'one_month';

    // «Texto del asunto» solo aplica con «Marcar Asunto»; con «Capturar Spam» el campo está oculto y no se usa.
    // Con el filtro apagado el texto no se aplica: vacío, se guarda solo el nivel y el texto guardado queda igual.
    $subject = ($politica == 'marcar_asusto') ? $header : NULL;
    if ($status != 'on' && !is_null($subject) && trim($subject) === '') $subject = NULL;
    $isOk = $objAntispam->changeFileLocal($level, $subject);
    if($isOk === false){
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", htmlspecialchars($objAntispam->errMsg, ENT_QUOTES, 'UTF-8'));
        return formAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule);
    }

    if($status == "on"){
        $isOk = $objAntispam->activateSpamFilter(($politica == 'capturar_spam') ? $time_spam : NULL);

        if($isOk === false){
            $smarty->assign("mb_title", _tr("Error"));
            $smarty->assign("mb_message", htmlspecialchars($objAntispam->errMsg, ENT_QUOTES, 'UTF-8'));
        }else{
            $smarty->assign("mb_title", _tr("Message"));
            $smarty->assign("mb_message", _tr("Successfully Activated Service Antispam"));
        }
    }else if($status == "off"){
        $isOk = $objAntispam->disactivateSpamFilter();

        if($isOk === false){
            $smarty->assign("mb_title", _tr("Error"));
            $smarty->assign("mb_message", htmlspecialchars($objAntispam->errMsg, ENT_QUOTES, 'UTF-8'));
        }else{
            $smarty->assign("mb_title", _tr("Message"));
            $smarty->assign("mb_message", _tr("Successfully Desactivated Service Antispam"));
        }
    }

    return formAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule);
}

function formAntispam($smarty, $module_name, $local_templates_dir, $arrConf, $arrConfModule)
{
    $arrFormConference = createFieldForm();
    $oForm = new paloForm($smarty,$arrFormConference);

    $smarty->assign("LEGEND", _tr("Legend"));
    $smarty->assign("UPDATE", _tr("Save"));
    $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
    $smarty->assign("icon", "modules/$module_name/images/email_antispam.png");


    $arrData = array();
    $objAntispam = new paloSantoAntispam($arrConfModule['path_postfix'], $arrConfModule['path_spamassassin'],$arrConfModule['file_master_cf'], $arrConfModule['file_local_cf']);
    if (!$objAntispam->isSpamAssassinAvailable()) {
        $smarty->assign("mb_title", _tr("Alert"));
        $smarty->assign("mb_message", _tr("SpamAssassin is not installed on this system"));
    }
    $activated = $objAntispam->isActiveSpamFilter();
    if($activated){
        $arrData['status'] = "on";
		$smarty->assign("statusSpam", "active");
    }else{
        $arrData['status'] = "off";
		$smarty->assign("statusSpam", "desactive");
	}

    $val = $objAntispam->getTimeDeleteSpam();
    if($val != '') $arrData['time_spam'] = $val;
    $statusSieve = ($activated && $val != '') ? 'on' : 'off';
    $arrData['politica'] = ($statusSieve == 'on') ? 'capturar_spam' : 'marcar_asusto';

    $smarty->assign("statusSieve", $statusSieve);
    $valueRequiredHits = $objAntispam->getValueRequiredHits();
    $arrData['levelNUM'] = $valueRequiredHits['level'];
    $arrData['header'] = $valueRequiredHits['header'];
    $smarty->assign("levelNUM", $arrData['levelNUM']);
    $smarty->assign("level", _tr('Level'));
    // etiquetas del interruptor de encendido y apagado (las lee el JavaScript del módulo)
    $smarty->assign("LBL_SWITCH_ON", htmlspecialchars(_tr("Switch on"), ENT_QUOTES, 'UTF-8'));
    $smarty->assign("LBL_SWITCH_OFF", htmlspecialchars(_tr("Switch off"), ENT_QUOTES, 'UTF-8'));
    $htmlForm = $oForm->fetchForm("$local_templates_dir/form.tpl", _tr("Antispam"), $arrData);
    $contenidoModulo = "<form  method='POST' style='margin-bottom:0;' action='?menu=$module_name'>".
        paloEmail::csrfField().$htmlForm."</form>";

    return $contenidoModulo;
}

function createFieldForm()
{

    $arrPolitics    = array('marcar_asusto' => _tr('Mark Subject')."...", 'capturar_spam' => _tr('Spam Capture'));
    $arrSpamFolders = array("one_week"=>_tr("Delete Spam for more than one week"), "two_week"=>_tr("Delete Spam for more than two week"), "one_month"=>_tr("Delete Spam for more than one month"));

    $arrFields = array(
            "status"            => array(   "LABEL"                  => _tr("Status"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "CHECKBOX",
                                            "INPUT_EXTRA_PARAM"      => "",
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => "",
                                ),
            "header"            => array(   "LABEL"                  => _tr("Rewrite Header"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "TEXT",
                                            "INPUT_EXTRA_PARAM"      => array('placeholder' => _tr('Subject text'),
                                                                              'aria-label'  => _tr('Subject text')),
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => "",
                                ),
            "politica"          => array(   "LABEL"                  => _tr("Politics"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "SELECT",
                                            "INPUT_EXTRA_PARAM"      => $arrPolitics,
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                ),
            "time_spam"          => array(   "LABEL"                  => _tr("Empty Spam Folders"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "SELECT",
                                            "INPUT_EXTRA_PARAM"      => $arrSpamFolders,
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                ),
            );
    return $arrFields;
}

function getAction()
{
    if(getParameter("show")) //Obtener parámetro por POST (envío)
        return "show";
    if(getParameter("update"))
        return "update";
    else if(getParameter("new"))
        return "new";
    else if(getParameter("action")=="show") //Obtener parámetro por GET (patrón de comandos, enlaces)
        return "show";
    else
        return "report";
}?>
