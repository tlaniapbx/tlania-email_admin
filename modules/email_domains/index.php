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
  $Id: index.php,v 1.2 2007/08/10 01:32:53 gcarrillo Exp $
  $Id: index.php,v 1.3 2011/06/21 17:30:33 Eduardo Cueva ecueva@palosanto.com Exp $ */


function _moduleContent(&$smarty, $module_name)
{
    // la configuración del módulo de abajo rellena estos globales
    global $arrConf, $arrConfModule;
    include_once "libs/paloSantoGrid.class.php";
    include_once "modules/email_accounts/libs/paloSantoEmail.class.php";
    include_once "libs/paloSantoConfig.class.php";
    include_once "libs/paloSantoForm.class.php";
    include_once "configs/email.conf.php";
    //incluir archivos del módulo
    include_once "modules/$module_name/configs/default.conf.php";

    $base_dir=dirname($_SERVER['SCRIPT_FILENAME']);

    load_language_module($module_name);

    //global variables
    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);

    //ruta de las plantillas personalizadas
    $templates_dir=(isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir="$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];

    $pDB = new paloDB($arrConf['dsn_conn_database']);

    if(!empty($pDB->errMsg)) {
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", htmlspecialchars($pDB->errMsg, ENT_QUOTES, 'UTF-8'));
    }

    $virtual_postfix = FALSE; // indica si se debe escribir el archivo /etc/postfix/virtual

    $content = "";
    $accion = getAction();
    $smarty->assign("EMAIL_CSRF", paloEmail::csrfToken());
    if (!emailDomainsCsrfGuard($smarty, $accion)) $accion = "report";
    switch($accion)
    {

        case "submit_create_domain":
            $content = newDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
            break;
	case "save":
	    $content = saveDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
	    break;
	case "delete":
	    $content = deleteDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf, $virtual_postfix);
	    break;
	case "edit":
	    $content = newDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
	    break;
	case "view":
	    $content = newDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
	    break;
        default:
            $content = viewFormDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
            break;
    }

    return $content;

}


/* Las acciones de escritura necesitan el token CSRF de sesión; FALSE (con un mensaje) cuando falta. */
function emailDomainsCsrfGuard($smarty, $accion)
{
    if (!in_array($accion, array('save', 'delete'), TRUE)) return TRUE;
    if (paloEmail::csrfRequestValid()) return TRUE;
    $smarty->assign("mb_title", _tr("Error"));
    $smarty->assign("mb_message", _tr("Invalid or expired form token, please try again"));
    return FALSE;
}

function viewFormDomain($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf)
{
    $pEmail = new paloEmail($pDB);
    $oGrid  = new paloSantoGrid($smarty);
    $arrDomains = $pEmail->getDomains();
    $end = is_array($arrDomains) ? count($arrDomains) : 0;

    $arrData = array();
    $oGrid->pagingShow(true);
    $url = array("menu" => $module_name);
    $oGrid->setURL($url);
    $oGrid->setTitle(_tr("Domain List"));
    $oGrid->setIcon("modules/$module_name/images/email_domains.png");
    $arrColumns = array(_tr("Domain"),_tr("Number of Accounts"),);
    $oGrid->setColumns($arrColumns);
    $total = 0;
    $limit  = 20;
    $limitInferior = "";
    $limitSuperior = "";
    $oGrid->setLimit($limit);
    $oGrid->addNew("submit_create_domain",_tr('Create Domain'));
    if(is_array($arrDomains) && $end>0){
	$oGrid->setTotal($end);
	$offset = $oGrid->calculateOffset();
	$cont = 0;
        $limitInferior = $offset;
	$limitSuperior = $offset + $limit -1;
	foreach($arrDomains as $domain) {
	    $arrTmp = array();
	    if($cont > $limitSuperior)
		break;
	    if($cont >= $limitInferior & $cont <= $limitSuperior){
		$arrTmp[0] = "&nbsp;<a href='?menu=email_domains&amp;action=view&amp;id=".(int)$domain[0]."'>".
		    htmlspecialchars((string)$domain[1], ENT_QUOTES, 'UTF-8')."</a>";
		//obtener el numero de cuentas que posee ese email
		$arrTmp[1] = $pEmail->getNumberOfAccounts($domain[0]);
		$arrData[] = $arrTmp;
	    }
	    $cont++;
	}
    }else{
	$oGrid->setTotal($total);
	$offset = $oGrid->calculateOffset();
    }

    $oGrid->setData($arrData);
    $content = $oGrid->fetchGrid();
    return $content;
}


function newDomain($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf)
{
    $pEmail = new paloEmail($pDB);
    $arrFormElements = createFieldForm();
    $oForm = new paloForm($smarty, $arrFormElements);

    $_DATA  = $_POST;
    $action = getParameter("action");
    $id     = getParameter("id");

    if($action=="view" && !getParameter("submit_create_domain"))
        $oForm->setViewMode();
    else
	$action = "new";
    //else if($action=="view_edit" || getParameter("save_edit"))
        //$oForm->setEditMode();

    $formValues['domain_name']='';

    if($action=="view" || $action=="view_edit"){ // la acción es view o view_edit.
        $arrDomain = ctype_digit((string)$id) ? $pEmail->getDomains($id) : FALSE;
        if (!is_array($arrDomain) || count($arrDomain) == 0) {
            $smarty->assign('mb_title', _tr('Error'));
            $smarty->assign('mb_message', _tr('Domain not found by ID'));
            return viewFormDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
        }
        // Conversion de formato
        $arrTmp['domain_name']  = $arrDomain[0][1];
        $arrTmp['id_domain']    = $arrDomain[0][0];
        $smarty->assign('id_domain', $arrDomain[0][0]);
        $formValues = $arrTmp;
    }

    $smarty->assign("SAVE", _tr("Save"));
    $smarty->assign("CANCEL", _tr("Cancel"));
    $smarty->assign("DELETE", _tr("Delete"));
    $smarty->assign("CONFIRM_CONTINUE", _tr("Are you sure you wish to continue?"));
    $smarty->assign("REQUIRED_FIELD", _tr("Required field"));

    $content = $oForm->fetchForm("$local_templates_dir/form_domain.tpl", _tr("New Domain"),$formValues);
    return $content;
}


function deleteDomain($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf, $virtual_postfix)
{
    $pEmail = new paloEmail($pDB);
    $id     = (int)getParameter("id");
    $arrDomain = $pEmail->getDomains($id);

    if (!is_array($arrDomain) || count($arrDomain) <= 0) {
    	$smarty->assign('mb_title', _tr('Error'));
        $smarty->assign('mb_message', _tr('Domain not found by ID'));
    } else {
        $sNombreDominio  = $arrDomain[0][1];

        /*** preguntar si el domino que se desea eliminar tiene cuentas o listas de correos creadas ***/
        $arrList = $pEmail->getListByDomain($id);
        $arrAccounts = $pEmail->getAccountsByDomain($id);

        if (is_array($arrList) && count($arrList) > 0) {
            /*** 1) Existen listas creadas asignadas a ese dominio **/
            $smarty->assign("mb_title",_tr("Error"));
            $smarty->assign("mb_message", _tr("Please before to delete a domain delete all email lists asociated to ").
                htmlspecialchars($sNombreDominio, ENT_QUOTES, 'UTF-8'));
        } elseif(is_array($arrAccounts) && count($arrAccounts) > 0) {
            /*** 2) Existen creada cuentas de correos que corresponden a ese dominio ***/
            $smarty->assign("mb_title",_tr("Error"));
            $smarty->assign("mb_message", _tr("Please before to delete a domain delete all email accounts asociated to ").
                htmlspecialchars($sNombreDominio, ENT_QUOTES, 'UTF-8'));
        } else {
            $bExito = $pEmail->deleteDomain($sNombreDominio);
            if (!$bExito) {
        	   $smarty->assign("mb_title",_tr("Error"));
        	   $smarty->assign("mb_message", htmlspecialchars($pEmail->errMsg, ENT_QUOTES, 'UTF-8'));
            } else {
        	   $smarty->assign("mb_message", _tr("Domain has been deleted"));
            }
        }
    }
    return viewFormDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
}

function saveDomain($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf)
{
    $pEmail = new paloEmail($pDB);
    $arrFormElements = createFieldForm();
    $oForm = new paloForm($smarty,$arrFormElements);

    $smarty->assign("SAVE", _tr("Save"));
    $smarty->assign("CANCEL", _tr("Cancel"));
    $smarty->assign("REQUIRED_FIELD", _tr("Required field"));

    if(!$oForm->validateForm($_POST)){
        // Validación básica: no vacío y VALIDATION_TYPE
        $smarty->assign("mb_title", _tr("Validation Error"));
        $arrErrores = $oForm->arrErroresValidacion;
        $strErrorMsg = "<b>"._tr("The following fields contain errors").":</b><br/>";
        if(is_array($arrErrores) && count($arrErrores) > 0){
            foreach($arrErrores as $k=>$v)
                $strErrorMsg .= htmlspecialchars($k, ENT_QUOTES, 'UTF-8').", ";
        }
        $smarty->assign("mb_message", $strErrorMsg);
        $content = $oForm->fetchForm("$local_templates_dir/form_domain.tpl", _tr("New Domain"), $_POST);
    }
    else{
	$error = '';
	$pDB->beginTransaction();
	$bExito=create_email_domain($pDB,$error);
	if (!$bExito){
	    $pDB->rollBack();
	    $smarty->assign("mb_title",_tr("Error"));
	    $smarty->assign("mb_message", htmlspecialchars($error, ENT_QUOTES, 'UTF-8'));
	    $content = $oForm->fetchForm("$local_templates_dir/form_domain.tpl", _tr("New Domain"), $_POST);
	}
	else{
	    $pDB->commit();
	    $smarty->assign("mb_message", _tr("Domain has been created"));
	    $content = viewFormDomain($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
	}
    }
    return $content;
}


function createFieldForm()
{
    $arrFields = array(
                             "domain_name"       => array("LABEL"                   => _tr("Domain name"),
                                                    "REQUIRED"               => "yes",
                                                    "INPUT_TYPE"             => "TEXT",
                                                    "INPUT_EXTRA_PARAM"      => "",
                                                    "VALIDATION_TYPE"        => "domain",
                                                    "VALIDATION_EXTRA_PARAM" => ""),
                      );
    return $arrFields;
}



//funciones separadas

function create_email_domain($pDB,&$errMsg)
{
    $bReturn=FALSE;
    $pEmail = new paloEmail($pDB);

    $domain = isset($_POST['domain_name']) ? strtolower(trim((string)$_POST['domain_name'])) : '';
    $bExito = $pEmail->createDomain($domain);
    if (!$bExito) $errMsg = _tr($pEmail->errMsg);
    return $bExito;
}

function getAction()
{
    if(getParameter("submit_create_domain")) //Obtener parámetro por POST (envío)
        return "submit_create_domain";
    if(getParameter("save"))
        return "save";
    else if(getParameter("delete"))
        return "delete";
    else if(getParameter("cancel"))
        return "report";
    else if(getParameter("apply_changes"))
        return "apply_changes";
    else if(getParameter("action")=="view") //Obtener parámetro por GET (patrón de comandos, enlaces)
        return "view";
    else
        return "report";
}


?>
