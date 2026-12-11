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
  $Id: paloSantoPostfixStats.class.php, Thu 20 May 2021 08:22:24 AM EDT, nicolas@issabel.com
*/

global $arrConf;
require_once $arrConf['basePath']."/libs/misc.lib.php";

require_once $arrConf['basePath']."/libs/paloSantoDB.class.php";

class paloSantoPostfixStats{
    var $_DB;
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
                // debo llenar alguna variable de error
            } else {
                // debo llenar alguna variable de error
            }
        }
    }

    /*HERE YOUR FUNCTIONS*/

    /**
     * Datos de un gráfico de correo entrante, dibujado en el navegador con Chart.js.
     *
     * @param int $id 0 = por hora (últimas 28 horas), 1 = por día (últimos 7 días),
     *                2 = por mes (últimos 366 días); otros valores equivalen a 0.
     *
     * @return array título, label (nombre de la serie), color, labels (texto del
     *               eje x), timestamps, values, has_data (FALSE cuando hay
     *               menos de dos muestras) y empty_text (cuándo tendrá datos la
     *               gráfica; el servicio tlania-postfix-stats cuenta cada hora las
     *               conexiones SMTP del registro de Postfix, con dos horas de retraso).
     */
    function chartData($id)
    {
        $endtime = time();
        $id = (int)$id;
        if ($id < 0 || $id > 2) $id = 0;
        switch ($id) {
        case 1:
            $starttime = $endtime - 7*24*60*60;
            $title = _tr("Incoming Email by Day");
            $empty = _tr("Not enough data yet: this chart is updated every 6 hours and needs two updates (about 13 hours).");
            break;
        case 2:
            $starttime = $endtime - 366*24*60*60;
            $title = _tr("Incoming Email by Month");
            $empty = _tr("Not enough data yet: this chart is updated on the 1st and 16th of each month and needs two updates.");
            break;
        default:
            $starttime = $endtime - 28*60*60;
            $title = _tr("Incoming Email by Hour");
            $empty = _tr("Not enough data yet: each hour is counted two hours after it ends, and this chart needs two counted hours (about 3 hours).");
            break;
        }
        $data = $this->getStats($starttime, $id);

        $samples = array();
        foreach ($data as $value) {
            if (isset($value['unix_time'], $value['total']))
                $samples[(int)$value['unix_time']] = (int)$value['total'];
        }
        ksort($samples);

        $labels = array();
        foreach (array_keys($samples) as $ts) $labels[] = $this->functionCallback($ts);

        return array(
            'id'            =>  $id,
            'title'         =>  $title,
            'label'         =>  _tr("Number of Emails"),
            'color'         =>  '#0000cc',
            'labels'        =>  $labels,
            'timestamps'    =>  array_keys($samples),
            'values'        =>  array_values($samples),
            'has_data'      =>  (count($samples) > 1),
            'empty_text'    =>  $empty,
        );
    }

    function getStats($timestamp,$type)
    {
	$query = "select * from statistics where unix_time>=? and type=? order by unix_time";
	$result = $this->_DB->fetchTable($query,true,array((int)$timestamp,(int)$type));
	if(!is_array($result))
        {
            $this->errMsg = $this->_DB->errMsg;
            return array();
        }
	return $result;
    }

    /* Texto de la etiqueta del eje x para la muestra tomada en $value. Con un idioma
       que traduce los meses, el día y el mes salen en ese idioma («vie 12:00», «01 dic»);
       en inglés quedan como antes («Fri 12:00», «Dec 01»). */
    function functionCallback($value)
    {
	$value = (int)$value;
	$date = date('d/H',$value);
	$date = explode("/",$date);
	$names = self::_dateNames();
	if(($date[0] == "01" || $date[0] == "15") && $date[1] == "00")
	    return is_null($names) ? date('M d', $value) : date('d', $value).' '.$names['months'][date('n', $value) - 1];
	if($date[1] == "00" || $date[1] == "06" || $date[1] == "12" || $date[1] == "18")
	    return is_null($names) ? date('D H:i',$value) : $names['days'][date('w', $value)].' '.date('H:i', $value);
	return date('H:i',$value);
    }

    /**
     * Abreviaturas de los meses («ene» … «dic») y de los días («dom» … «sáb») del
     * idioma activo, tomadas de paloForm del framework: las mismas que muestran el
     * campo de fecha y su calendario. NULL si el idioma no traduce los meses (inglés)
     * o si el framework instalado no las ofrece.
     */
    private static function _dateNames()
    {
        if (!class_exists('paloForm')) @include_once 'libs/paloSantoForm.class.php';
        if (!class_exists('paloForm') || !method_exists('paloForm', '_dateFieldShownMonths')
            || !method_exists('paloForm', '_datepickerTextOptions')) return NULL;
        $smarty = NULL;
        $form = new class($smarty, array()) extends paloForm {
            function dateNames()
            {
                $months = $this->_dateFieldShownMonths();
                if (is_null($months)) return NULL;
                $text = $this->_datepickerTextOptions();
                $days = array();
                foreach ($text['dayNamesShort'] as $d) $days[] = mb_strtolower($d, 'UTF-8');
                return array('months' => $months, 'days' => $days);
            }
        };
        return $form->dateNames();
    }
}
?>
