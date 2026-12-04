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
  | Issabel version 4.0.4-23                                             |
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
  $Id: index.php,v 1.1 2011-06-07 12:06:28 Eduardo Cueva ecueva@palosanto.com Exp $ */
//incluir el framework de tlania
require_once "libs/paloSantoForm.class.php";
require_once "libs/paloSantoACL.class.php";

function _moduleContent(&$smarty, $module_name)
{
    // la configuración del módulo de abajo rellena estos globales
    global $arrConf, $arrConfModule;
    //incluir archivos del módulo
    include_once "modules/$module_name/configs/default.conf.php";
    include_once "modules/email_accounts/libs/paloSantoEmail.class.php";
    include_once "modules/$module_name/libs/paloSantoVacations.class.php";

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
    $pDB    = new paloDB($arrConf['dsn_conn_database']);
    $pDBACL = new paloDB($arrConf['tlania_dsn']['acl']);

    //actions
    $action = getAction();
    $content = "";

    $pACL = new paloACL($pDBACL);
    $email_curr = getEmailCurrentUser($pACL);
    $setany = $pACL->hasModulePrivilege($_SESSION['tlania_user'], $module_name, 'setanyemail');
    $smarty->assign("EMAIL_CSRF", paloEmail::csrfToken());
    if (($action == 'activate' || $action == 'disactivate') && !paloEmail::csrfRequestValid()) {
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", _tr("Invalid or expired form token, please try again"));
        $action = 'report';
    }

    switch($action){
    case "showAllEmails":
        $html = showAllEmails($smarty, $module_name, $local_templates_dir,
            $pDB, $setany);
        $smarty->assign("CONTENT",$html);
        $content = $smarty->display("$local_templates_dir/emailsGrid.tpl");
        break;
    case "activate":
    case "disactivate":
        updateEmailVacations($smarty, $module_name, $local_templates_dir,
            $pDB, $setany, $email_curr, (($action == 'activate') ? 'yes' : 'no') );
        // cae al siguiente caso
    default: // view_form
        $content = viewFormVacations($smarty, $module_name, $local_templates_dir,
            $pDB, $setany, $email_curr);
        break;
    }
    return $content;
}

// Cargar correo del usuario actual logoneado
function getEmailCurrentUser($pACL)
{
    $id_user = $pACL->getIdUser($_SESSION['tlania_user']);
    $listaPropiedades = $pACL->getUserProfile($id_user, 'webmail');
    $email = '';
    if (is_array($listaPropiedades)) {
        if (isset($listaPropiedades['login']))
            $email = $listaPropiedades['login'];
        if (isset($listaPropiedades['domain']))
            $email .= '@'.$listaPropiedades['domain'];
    }
    return $email;
}

function viewFormVacations($smarty, $module_name, $local_templates_dir, &$pDB,
    $setany, $email_curr)
{
    $pVacations  = new paloSantoVacations($pDB);
    $arrFormVacations = createFieldForm();
    $oForm = new paloForm($smarty,$arrFormVacations);

    //inicio, persistencia de los datos del formulario ante errores y otros eventos.
    $_DATA   = $_POST;
    $action  = getParameter("action");
    $id      = getParameter("id");
    $email   = (isset($_POST['email']) && is_string($_POST['email']))?$_POST['email']:"";
    $link_emails = "";

    //$_DATA['ini_date'] = isset($_POST['ini_date'])?$_POST['ini_date']:date("d M Y");
    //$_DATA['end_date'] = isset($_POST['end_date'])?$_POST['end_date']:date("d M Y");

    $userAccount = isset($_SESSION['tlania_user'])?$_SESSION['tlania_user']:"";

    if($setany){
        $link_emails = "<a href='javascript: popup_get_emails(\"?menu=$module_name&action=showAllEmails&rawmode=yes\");' name='getEmails' id='getEmails' style='cursor: pointer; display: inline-block; padding: 4px 2px; line-height: 1.5; white-space: nowrap; vertical-align: middle;'>"._tr("Choose other email account")."</a>";
        if(!isset($email) || $email == "")
            $email = $email_curr;
    }else{
        $email = $email_curr;
    }

    if(isset($email) && $email!="" && emailVacationsValidEmail($email)){
        $_DATA['email'] = $email;
        $rowsVacations = $pVacations->getMessageVacationByUser($email);
        if(is_array($rowsVacations)){
            $_DATA['subject']  = isset($_POST['subject'])?$_POST['subject']:$rowsVacations['subject'];
            $_DATA['body']     = isset($_POST['body'])?$_POST['body']:$rowsVacations['body'];
            $_DATA['ini_date'] = isset($_POST['ini_date'])?$_POST['ini_date']:$rowsVacations['ini_date'];
            $_DATA['end_date'] = isset($_POST['end_date'])?$_POST['end_date']:$rowsVacations['end_date'];
            $id = $rowsVacations['id'];
        }else{
            $_DATA['subject'] = isset($_POST['subject'])?$_POST['subject']:_tr("Auto-Reply: Out of the office");
            $_DATA['body']    = isset($_POST['body'])?$_POST['body']:_tr("I will be out of the office until {END_DATE}.\n\n----\nBest Regards.");
            $_DATA['ini_date'] = isset($_POST['ini_date'])?$_POST['ini_date']:date("d M Y");
            $_DATA['end_date'] = isset($_POST['end_date'])?$_POST['end_date']:date("d M Y");
        }
    }else{
        if(!$setany){
            $smarty->assign("mb_title", _tr("Alert"));
            $smarty->assign("mb_message", _tr('Please contact your administrator if your user does not have an email account otherwise add it to System->User management->Users'));
        }
        $_DATA['ini_date'] = isset($_POST['ini_date'])?$_POST['ini_date']:date("d M Y");
        $_DATA['end_date'] = isset($_POST['end_date'])?$_POST['end_date']:date("d M Y");
        $_DATA['subject'] = isset($_POST['subject'])?$_POST['subject']:_tr("Auto-Reply: Out of the office");
        $_DATA['body']    = isset($_POST['body'])?$_POST['body']:_tr("I will be out of the office until {END_DATE}.\n\n----\nBest Regards.");
    }
    $smarty->assign("ID", $id); //id de persistencia con input oculto en la plantilla

    $activate = "disabled";
    $statusSieve = $pVacations->verifySieveStatus();
    if(!$statusSieve['response']){
        $smarty->assign("mb_title", _tr("Alert"));
        $smarty->assign("mb_message",$statusSieve['message']);
    } elseif ($email != '') {
        $scripts = $pVacations->existScriptSieve($email, paloSantoVacations::SCRIPT_SPAM);
        if (is_array($scripts)) {
            if ($scripts['actived'] === paloSantoVacations::SCRIPT_VACATION)
                $activate = "enabled";
        } elseif ($pVacations->sieveUnavailable) {
            // Degradar: mostrar el formulario con un aviso en lugar de fallar
            $smarty->assign("mb_title", _tr("Alert"));
            $smarty->assign("mb_message", htmlspecialchars($pVacations->errMsg, ENT_QUOTES, 'UTF-8'));
        }
    }

    $timestamp1 = mktime(0,0,0,date("m",strtotime($_DATA['ini_date'])),date("d",strtotime($_DATA['ini_date'])),date("Y",strtotime($_DATA['ini_date'])));
    $timestamp2 = mktime(0,0,0,date("m",strtotime($_DATA['end_date'])),date("d",strtotime($_DATA['end_date'])),date("Y",strtotime($_DATA['end_date'])));
    //resto a una fecha la otra
    $seconds = $timestamp2 - $timestamp1;
    $dias = $seconds / (60 * 60 * 24);
    $dias = floor($dias);

    $smarty->assign("num_days",$dias);
    $smarty->assign("SAVE", _tr("Save"));
    $smarty->assign("EDIT", _tr("Edit"));
    $smarty->assign("CANCEL", _tr("Cancel"));
    $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
    $smarty->assign("icon", "images/list.png");
    $smarty->assign("SAVE_MESSAGE", _tr("Save Message"));
    $smarty->assign("DISACTIVATE_MESSAGE", _tr("Disable Message Vacations"));
    $smarty->assign("ACTIVATE_MESSAGE", _tr("Enable Message Vacations"));
    $smarty->assign("activate", $activate);
    $smarty->assign("link_emails", $link_emails);
    $smarty->assign("title_popup", _tr("Choose other email account"));
    $smarty->assign("DATE", _tr("Period"));
    $smarty->assign("FROM", _tr("FROM"));
    $smarty->assign("TO", _tr("TO"));
    $smarty->assign("days", _tr("day(s)"));

    $htmlForm = $oForm->fetchForm("$local_templates_dir/form.tpl",_tr("Vacations"), $_DATA);
    $content = "<form  method='POST' style='margin-bottom:0;' action='?menu=$module_name'>".
        paloEmail::csrfField().$htmlForm."</form>";

    return $content;
}

/* Dirección completa de buzón user@domain, comprobada con los validadores compartidos. */
function emailVacationsValidEmail($email)
{
    return is_string($email) && strpos($email, '@') !== FALSE && paloEmail::validAccountName($email);
}

/*
 * Asunto y cuerpo van a un script Sieve: el asunto es una línea de a lo sumo
 * 255 caracteres, el cuerpo a lo sumo 8192 bytes, sin caracteres de control salvo
 * saltos de línea en el cuerpo. Devuelve un mensaje de error o NULL.
 */
function emailVacationsCheckMessage($subject, $body)
{
    if (!paloSantoVacations::validSubject($subject))
        return _tr('The subject must be one line of text of at most 255 characters');
    if (!paloSantoVacations::validBody($body))
        return _tr('The body must be text of at most 8192 bytes without control characters');
    return NULL;
}

function updateEmailVacations($smarty, $module_name, $local_templates_dir,
    &$pDB, $setany, $emails, $nstatus)
{
    $pVacations  = new paloSantoVacations($pDB);
    $arrFormVacations = createFieldForm();
    $oForm = new paloForm($smarty,$arrFormVacations);

    $email      = (string)getParameter("email");
    $subject    = (string)getParameter("subject");
    $body       = paloSantoVacations::normalizeBody((string)getParameter("body"));
    $ini_date   = (string)getParameter("ini_date");
    $end_date   = (string)getParameter("end_date");
    $result     = "";

    $userAccount = isset($_SESSION['tlania_user'])?$_SESSION['tlania_user']:"";

    if(!$oForm->validateForm($_POST)) {
        // Falla la validación básica del formulario
        $strErrorMsg = "<b>"._tr('The following fields contain errors').":</b><br/>";
        $arrErrores = $oForm->arrErroresValidacion;
        if(is_array($arrErrores) && count($arrErrores) > 0){
            foreach($arrErrores as $k=>$v) {
                $strErrorMsg .= htmlspecialchars("$k: [$v[mensaje]]", ENT_QUOTES, 'UTF-8')." <br /> ";
            }
        }
        $smarty->assign("mb_title", _tr("Validation Error"));
        $smarty->assign("mb_message", $strErrorMsg);
        return;
    }

    if(!emailVacationsValidEmail($email)){
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message",_tr('Email is empty or is not correct. Please write the email account.'));
        return;
    }

    if($email != $emails){
        if(!$setany){
            $smarty->assign("mb_title", _tr("Error"));
            $smarty->assign("mb_message",_tr('Email is not correct. Please write the email assigned to your tlania account.'));
            return;
        }
    }

    $msgError = emailVacationsCheckMessage($subject, $body);
    if (!is_null($msgError)) {
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", $msgError);
        return;
    }

    $timestamp1 = mktime(0,0,0,date("m",strtotime($ini_date)),date("d",strtotime($ini_date)),date("Y",strtotime($ini_date)));
    $timestamp2 = mktime(0,0,0,date("m",strtotime($end_date)),date("d",strtotime($end_date)),date("Y",strtotime($end_date)));

    //resto a una fecha la otra
    $seconds = $timestamp2 - $timestamp1;
    $dias = $seconds / (60 * 60 * 24);
    $dias = floor($dias);
    $smarty->assign("num_days",$dias);

    if($seconds < 0){
        $smarty->assign("mb_title", _tr("Alert"));
        $smarty->assign("mb_message",_tr("End date should be greater than the initial date"));
        return;
    }

    $statusSieve = $pVacations->verifySieveStatus();
    if(!$statusSieve['response']){
        $smarty->assign("mb_title", _tr("Alert"));
        $smarty->assign("mb_message",$statusSieve['message']);
        return;
    }

    $pDB->beginTransaction();

    $result = $pVacations->setMessageAccount($email, $subject, $body, $ini_date, $end_date, $nstatus);
    if ($result) $result = $pVacations->updateVacationMessageAccount($email);

    if($result){
        $pDB->commit();
        $smarty->assign("mb_message", ($nstatus == 'yes')
            ? _tr("Email's Vacations have been enabled")
            : _tr("Email's Vacations have been disabled"));
    }else{
        $msgError = $pVacations->errMsg;
        $pDB->rollBack();
        $smarty->assign("mb_title", _tr("Error"));
        $smarty->assign("mb_message", htmlspecialchars($msgError, ENT_QUOTES, 'UTF-8'));
    }
    return;
}

function showAllEmails($smarty, $module_name, $local_templates_dir, &$pDB,
    $setany)
{
    require_once "libs/paloSantoGrid.class.php";

    $pVacations    = new paloSantoVacations($pDB);
    $oGrid         = new paloSantoGrid($smarty);
    $filter_field  = getParameter("filter_field");
    $filter_value  = (string)getParameter("filter_value");
    if (!in_array($filter_field, array('username', 'vacation'), TRUE)) $filter_field = 'username';

    $userAccount = isset($_SESSION['tlania_user'])?$_SESSION['tlania_user']:"";

    $url = array(
        "menu"         =>  $module_name,
        "filter_field" =>  $filter_field,
        "filter_value" =>  $filter_value
    );

    if(!$setany){
          return _tr("User isn't allowed to view this content.");
    }else{
          $totalEmail = $pVacations->getNumVacations($filter_field, $filter_value);
          $url = array_merge($url, array('rawmode' => 'yes'));

          $oGrid->setURL($url);
          $oGrid->setTitle(_tr("Emails Account"));

          $limit  = 10;
          $total  = $totalEmail;
          $oGrid->setLimit($limit);
          $oGrid->setTotal($total);
          //$oGrid->enableExport(false);   // enable csv export.
          $oGrid->pagingShow(true); // mostrar la sección de paginación.

          $offset = $oGrid->calculateOffset();
          $arrData = array();

          $arrResult =$pVacations->getVacations($limit, $offset, $filter_field, $filter_value);
          $tmpIDs = 1;
          $infoHtml = "<div id='infoDataAccount'>";
          if(is_array($arrResult) && $total>0){
              foreach($arrResult as $key => $value){
                  $tmpAccountId = $tmpIDs."Id";
                  $arrTmp = array();
                  $jsCall = 'getAccount('.json_encode((string)$value['username'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).
                      ',"'.$tmpAccountId.'");';
                  $arrTmp[0] = "<a href='javascript:".htmlspecialchars($jsCall, ENT_QUOTES, 'UTF-8')."' class='getAccount' id='$tmpAccountId' >".
                      htmlspecialchars((string)$value['username'], ENT_QUOTES, 'UTF-8')."</a>";
                  $timestamp0 = mktime(0,0,0,date("m"),date("d"),date("Y"));
                  // Las cuentas sin fila de vacaciones (LEFT JOIN) tienen fechas NULL
                  $timestamp1 = mktime(0,0,0,date("m",strtotime((string)$value['ini_date'])),date("d",strtotime((string)$value['ini_date'])),date("Y",strtotime((string)$value['ini_date'])));
                  $timestamp2 = mktime(0,0,0,date("m",strtotime((string)$value['end_date'])),date("d",strtotime((string)$value['end_date'])),date("Y",strtotime((string)$value['end_date'])));

                  if($timestamp0>=$timestamp1 && $timestamp0<=$timestamp2){
                      if($value['vacation']=="yes")
                          $arrTmp[1] = _tr("yes");
                      else
                          $arrTmp[1] = _tr("no");
                  }else
                      $arrTmp[1] = _tr("no");

                  if($value['vacation']=="yes")
                      $arrTmp[2] = _tr("yes");
                  else
                      $arrTmp[2] = _tr("no");

                  if(!isset($value['subject']) || $value['subject'] == "")
                      $value['subject'] = _tr("Auto-Reply: Out of the office");

                  if(!isset($value['body']) || $value['body'] == "")
                      $value['body'] = _tr("I will be out of the office until {END_DATE}.\n\n----\nBest Regards.");

                  $value['ini_date'] = isset($value['ini_date'])?$value['ini_date']:date("d M Y");
                  $value['end_date'] = isset($value['end_date'])?$value['end_date']:date("d M Y");
                  $infoHtml .= "<div id='".$tmpIDs."Idinfo'>";
                  // getAccount() las lee con .text(): el HTML escapado hace el viaje de ida y vuelta
                  foreach (array('subject', 'body', 'vacation', 'ini_date', 'end_date') as $k) {
                      $infoHtml .= "<div style='display: none;'>".
                          htmlspecialchars((string)$value[$k], ENT_QUOTES, 'UTF-8')."</div>";
                  }
                  $infoHtml .= "</div>";
                  $arrData[] = $arrTmp;
                  $tmpIDs++;
              }
          }
          $infoHtml .= "</div>";
          $arrColumns = array(_tr("Account"), _tr("Vacations in progress"), _tr("Vacations Activated"));
          $oGrid->setColumns($arrColumns);

          $oGrid->setData($arrData);
          $size = count($arrData);

          //inicio de la sección de filtro
          $arrFormFilter = createFieldFilter();
          $oFilterForm = new paloForm($smarty, $arrFormFilter);
          $smarty->assign("SHOW", _tr("Show"));

                $arrFilter = array(
                "username" => _tr("Account"),
                "vacation" => _tr("Vacations Activated"),
                                );

          $nameField = isset($arrFilter[$filter_field]) ? $arrFilter[$filter_field] : "";

          $oGrid->addFilterControl(_tr("Filter applied: ").$nameField." = ".
              htmlspecialchars($filter_value, ENT_QUOTES, 'UTF-8'), $_POST, array("filter_field" => "username" ,"filter_value" => ""));
          $htmlFilter = $oFilterForm->fetchForm("$local_templates_dir/filterEmailGrid.tpl","",$_POST);
          //fin de la sección de filtro

          $oGrid->showFilter(trim($htmlFilter));

          $content = $oGrid->fetchGrid().$infoHtml;
          //fin de los parámetros del grid
    }
    return $content;
}


function createFieldForm()
{

    $arrFields = array(
            "email"   => array(      "LABEL"                  => _tr("Email Address"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "TEXT",
                                            "INPUT_EXTRA_PARAM"      => array("id"=>"email","readonly"=>"readonly","style"=>"width: 200px;"),
                                            "VALIDATION_TYPE"        => "email",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "subject"   => array(      "LABEL"                  => _tr("Subject"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "TEXT",
                                            "INPUT_EXTRA_PARAM"      => array("id"=>"subject", "style" => "width: 370px;"),
                                            "VALIDATION_TYPE"        => "text",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "body"   => array(      "LABEL"                  => _tr("Body"),
                                            "REQUIRED"               => "yes",
                                            "INPUT_TYPE"             => "TEXTAREA",
                                            "INPUT_EXTRA_PARAM"      => array("id"=>"body","style"=>"width: 368px;"),
                                            "VALIDATION_TYPE"        => "text",
                                            "EDITABLE"               => "si",
                                            "COLS"                   => "0",
                                            "ROWS"                   => "4",
                                            "VALIDATION_EXTRA_PARAM" => ""
                                            ),
            "ini_date"   => array(      "LABEL"                  => _tr("Initial Date"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "DATE",
                                            "INPUT_EXTRA_PARAM"      => array("FORMAT" => "%d %b %Y"),
                                            "VALIDATION_TYPE"        => "ereg",
                                            "EDITABLE"               => "no",
                                            "VALIDATION_EXTRA_PARAM" => "^[[:digit:]]{1,2}[[:space:]]+[[:alnum:]]{3}[[:space:]]+[[:digit:]]{4}$"
                                            ),
            "end_date"   => array(      "LABEL"                  => _tr("End Date"),
                                            "REQUIRED"               => "no",
                                            "INPUT_TYPE"             => "DATE",
                                            "INPUT_EXTRA_PARAM"      => array("FORMAT" => "%d %b %Y"),
                                            "VALIDATION_TYPE"        => "ereg",
                                            "EDITABLE"               => "si",
                                            "VALIDATION_EXTRA_PARAM" => "^[[:digit:]]{1,2}[[:space:]]+[[:alnum:]]{3}[[:space:]]+[[:digit:]]{4}$"
                                            ),
            );
    return $arrFields;
}

function createFieldFilter(){
    $arrFilter = array(
            "username" => _tr("Account"),
            "vacation" => _tr("Vacations Activated"),
                    );

    $arrFormElements = array(
            "filter_field" => array("LABEL"                  => _tr("Search"),
                                    "REQUIRED"               => "no",
                                    "INPUT_TYPE"             => "SELECT",
                                    "INPUT_EXTRA_PARAM"      => $arrFilter,
                                    "VALIDATION_TYPE"        => "text",
                                    "VALIDATION_EXTRA_PARAM" => ""),
            "filter_value" => array("LABEL"                  => "",
                                    "REQUIRED"               => "no",
                                    "INPUT_TYPE"             => "TEXT",
                                    "INPUT_EXTRA_PARAM"      => "",
                                    "VALIDATION_TYPE"        => "text",
                                    "VALIDATION_EXTRA_PARAM" => ""),
                    );
    return $arrFormElements;
}

function getAction()
{
    if(getParameter("save_new")) //Obtener parámetro por POST (envío)
        return "save_new";
    else if(getParameter("activate"))
        return "activate";
    else if(getParameter("disactivate"))      //Obtener parámetro por GET (patrón de comandos, enlaces)
        return "disactivate";
    else if(getParameter("action") == "showAllEmails")
        return "showAllEmails";
    else
        return "report"; //cancel
}
?>