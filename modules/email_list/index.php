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
  | Issabel version 4.0.4-28                                               |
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
  $Id: index.php,v 1.1 2011-07-27 05:07:46 Alberto Santos asantos@palosanto.com Exp $ */
//incluir el framework de tlania
include_once "libs/paloSantoGrid.class.php";
include_once "libs/paloSantoForm.class.php";
include_once "modules/email_accounts/libs/paloSantoEmail.class.php";

// Mailman no está empaquetado para EL10: el módulo solo muestra las listas y
// los miembros ya almacenados, con un aviso; nada llama al helper de mailman.
function _moduleContent(&$smarty, $module_name)
{
    //incluir archivos del módulo
    include_once "modules/$module_name/configs/default.conf.php";
    include_once "modules/$module_name/libs/paloSantoEmaillist.class.php";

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

    switch (getAction()) {
    case "view_memberlist":
        return viewMemberList($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
    case "export":
        return exportMembers($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
    default:
        return reportEmailList($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
    }
}

function emailListH($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function emailListNotice($smarty)
{
    $smarty->assign("mb_title", _tr("Message"));
    $smarty->assign("mb_message", emailListH(_tr("Mailing lists are not available on this system (Mailman is not packaged for EL10)")));
}

function reportEmailList($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf)
{
    $pEmailList = new paloSantoEmailList($pDB);
    $pEmail = new paloEmail($pDB);
    $arrDomains = $pEmail->getDomains();
    if (!is_array($arrDomains)) $arrDomains = array();
    if (count($arrDomains) > 0) $smarty->assign("VirtualDomains", 1);
    emailListNotice($smarty);

    $arrDominios = array("all" => _tr("All"));
    foreach ($arrDomains as $domain) {
        $arrDominios[$domain[0]] = $domain[1];
    }
    $oFilterForm = new paloForm($smarty, createFieldFilter($arrDominios));

    $id_domain = getParameter("domain");
    if (!is_string($id_domain) || !isset($arrDominios[$id_domain])) $id_domain = "all";
    $_POST["domain"] = $id_domain;

    $oGrid  = new paloSantoGrid($smarty);
    $total = $pEmailList->getNumEmailList($id_domain);
    $limit  = 20;
    $oGrid->setLimit($limit);
    $oGrid->setTotal($total);
    $oGrid->setTitle(_tr("Email List"));
    $oGrid->setIcon("/modules/$module_name/images/email.png");
    $oGrid->pagingShow(true);
    $offset = $oGrid->calculateOffset();
    $url = array('menu' => $module_name, 'domain' => $id_domain);
    $oGrid->setURL($url);
    $oGrid->setColumns(array(_tr("List name"), _tr("Membership"), _tr("Action")));

    $arrData = array();
    foreach ($pEmailList->getEmailList($id_domain, $limit, $offset) as $value) {
        $id = (int)$value['id'];
        $domainName = $pEmailList->getDomainName($value['id_domain']);
        $link = emailListH("?menu=$module_name&action=view_memberlist&id=$id");
        $arrData[] = array(
            "<a href='$link'>".emailListH($value['listname'].'@'.$domainName)."</a>",
            $pEmailList->getTotalMembers($id),
            "<a href='$link'>[ ".emailListH(_tr("View members"))." ]</a>",
        );
    }
    $oGrid->setData($arrData);

    $oGrid->addFilterControl(_tr("Filter applied ")._tr("Domain")." = ".$arrDominios[$id_domain], $_POST, array("domain" => "all"), true);
    $htmlFilter = $oFilterForm->fetchForm("$local_templates_dir/filter.tpl", "", $_POST);
    $oGrid->showFilter(trim($htmlFilter));
    $content = $oGrid->fetchGrid();
    if (strpos($content, '<form') === FALSE)
        $content = "<form method='POST' style='margin-bottom:0;' action='".emailListH(construirURL($url))."'>$content</form>";
    return $content;
}

function viewMemberList($smarty, $module_name, $local_templates_dir, &$pDB, $arrConf)
{
    $pEmailList = new paloSantoEmailList($pDB);
    $id_list = getParameter("id");
    if (!is_string($id_list) || !ctype_digit($id_list) || !$pEmailList->listExistsbyId($id_list)) {
        $smarty->assign("mb_title", _tr("Validation Error"));
        $smarty->assign("mb_message", _tr("The List entered does not exist"));
        return reportEmailList($smarty, $module_name, $local_templates_dir, $pDB, $arrConf);
    }
    emailListNotice($smarty);

    $arrType = array("name" => _tr("Name"), "email" => _tr("Email"));
    $field_type = getParameter("filter_type");
    if (!is_string($field_type) || !isset($arrType[$field_type])) $field_type = "name";
    $field_pattern = getParameter("filter_txt");
    if (!is_string($field_pattern)) $field_pattern = "";

    $smarty->assign("IDEMAILLIST", $id_list);
    $smarty->assign("SHOW", _tr("Show"));
    $smarty->assign("RETURN", _tr("Return"));
    $smarty->assign("LINK", "?menu=$module_name&action=export&id=$id_list&rawmode=yes");
    $smarty->assign("EXPORT", _tr("Export Members"));

    $totalMembers = $pEmailList->getTotalMembers($id_list);

    $oGrid  = new paloSantoGrid($smarty);
    $limit  = 20;
    $oGrid->setLimit($limit);
    $oGrid->setTotal($totalMembers);
    $oGrid->setTitle(_tr("List Members of")." ".emailListH($pEmailList->getListName($id_list)));
    $oGrid->setIcon("/modules/$module_name/images/email.png");
    $oGrid->pagingShow(true);
    $offset = $oGrid->calculateOffset();
    $url = array(
        'menu'          =>  $module_name,
        'action'        =>  'view_memberlist',
        'id'            =>  $id_list,
        'filter_type'   =>  $field_type,
        'filter_txt'    =>  $field_pattern
    );
    $oGrid->setURL($url);
    $oGrid->setColumns(array(_tr("Member name"), _tr("Member email")));

    $arrData = array();
    foreach ($pEmailList->getMembers($limit, $offset, $id_list, $field_type, $field_pattern) as $value) {
        $arrData[] = array(emailListH($value["namemember"]), emailListH($value["mailmember"]));
    }
    $oGrid->setData($arrData);

    $oFilterForm = new paloForm($smarty, createFieldFilterViewMembers());
    $oGrid->customAction("return", _tr("Return"));
    $oGrid->customAction("?menu=$module_name&action=export&id=$id_list&rawmode=yes", _tr("Export Members"), null, true);
    $oGrid->addFilterControl(_tr("Filter applied: ").$arrType[$field_type]." = ".emailListH($field_pattern), $_POST,
        array("filter_type" => "name", "filter_txt" => ""));
    $htmlFilter = $oFilterForm->fetchForm("$local_templates_dir/view_members.tpl", "", $_POST);
    $oGrid->showFilter(trim($htmlFilter));
    $content = $oGrid->fetchGrid();
    if (strpos($content, '<form') === FALSE)
        $content = "<form method='POST' style='margin-bottom:0;' action='".emailListH(construirURL($url))."'>$content</form>";
    return $content;
}

function exportMembers($smarty, $module_name, $local_templates_dir, $pDB, $arrConf)
{
    $pEmailList = new paloSantoEmailList($pDB);
    $id_list = getParameter("id");
    $listName = (is_string($id_list) && ctype_digit($id_list)) ? $pEmailList->getListName($id_list) : null;
    $text = "";
    if (!is_null($listName)) {
        $totalMembers = $pEmailList->getTotalMembers($id_list);
        $lines = array();
        foreach ($pEmailList->getMembers($totalMembers, 0, $id_list, null, "") as $value) {
            $lines[] = (isset($value["namemember"]) && $value["namemember"] != "")
                ? $value["namemember"]." <".$value["mailmember"].">"
                : $value["mailmember"];
        }
        $text = implode("\n", $lines);
    } else {
        $listName = "";
    }
    // El nombre de la lista va en un encabezado: conservar solo caracteres seguros de nombre de archivo
    $fileName = preg_replace('/[^A-Za-z0-9._-]/', '_', $listName)."_members.txt";

    header("Pragma: public");
    header("Expires: 0");
    header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
    header("Cache-Control: public");
    header("Content-Description: txt file");
    header("Content-Type: application/download");
    header("Content-Disposition: attachment; filename=$fileName");
    header("Content-Transfer-Encoding: binary");
    header("Content-length: ".strlen($text));
    return $text;
}

function createFieldFilter($arrDominios)
{
    return array(
        "domain"   => array(    "LABEL"                  => _tr("Domain"),
                                "REQUIRED"               => "yes",
                                "INPUT_TYPE"             => "SELECT",
                                "INPUT_EXTRA_PARAM"      => $arrDominios,
                                "VALIDATION_TYPE"        => "text",
                                "VALIDATION_EXTRA_PARAM" => "",
                                "ONCHANGE"               => "javascript:submit();"),
    );
}

function createFieldFilterViewMembers()
{
    $arrType = array("name" => _tr("Name"), "email" => _tr("Email"));

    return array(
        "filter_type"  => array(   "LABEL"                  => _tr("Search"),
                                   "REQUIRED"               => "no",
                                   "INPUT_TYPE"             => "SELECT",
                                   "INPUT_EXTRA_PARAM"      => $arrType,
                                   "VALIDATION_TYPE"        => "text",
                                   "VALIDATION_EXTRA_PARAM" => ""),
        "filter_txt"   => array(   "LABEL"                  => "",
                                   "REQUIRED"               => "no",
                                   "INPUT_TYPE"             => "TEXT",
                                   "INPUT_EXTRA_PARAM"      => "",
                                   "VALIDATION_TYPE"        => "text",
                                   "VALIDATION_EXTRA_PARAM" => ""),
    );
}

function getAction()
{
    if (getParameter("return"))
        return "report";
    if (getParameter("action") == "view_memberlist" || getParameter("show"))
        return "view_memberlist";
    if (getParameter("action") == "export")
        return "export";
    return "report";
}
?>
