<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * QA-022: el Webmail (Roundcube) se veía como una tarjeta blanca dentro de la consola oscura, su botón
 * «Iniciar sesión» medía 2.1:1 y pedía iniciar sesión sin explicar con qué cuenta. El complemento de Roundcube
 * tlania_webmail (de este paquete, sin tocar archivos de Roundcube):
 *  - muestra sobre el formulario de acceso «Inicie sesión con su cuenta de correo…» (es_ES, es_419; en_US en inglés);
 *  - aplica los colores de Tlania a botones principales, enlaces y la página de acceso, en claro y oscuro,
 *    con contraste de al menos 4.5:1;
 *  - el pie «Tlania Webmail» bajo el botón también llega a 4.5:1 en claro y oscuro (QA beta1, NEW-03);
 *  - sigue el tema de la consola (data-tlania-theme de la página que lo incrusta) con la clase dark-mode de Elastic.
 * tlania-webmail-config lo habilita cuando está instalado y el paquete lo instala en el directorio de complementos.
 * Uso: php tests/webmail_tlania_plugin_test.php
 */
$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL'), ": $name", ($ok || $detail === '' ? '' : " ($detail)"), "\n";
    if (!$ok) $failures++;
}
$root = dirname(__DIR__);
$dir = "$root/setup/usr/share/roundcube/plugins/tlania_webmail";

/* rcube_plugin mínimo: registra lo que el complemento pide a Roundcube */
class rcube_plugin
{
    public $hooks = array(), $styles = array(), $scripts = array(), $texts = array(), $lang = 'es_ES';
    function add_hook($name, $cb) { $this->hooks[$name] = $cb; }
    function include_stylesheet($f) { $this->styles[] = $f; }
    function include_script($f) { $this->scripts[] = $f; }
    function add_texts($d, $client = FALSE)
    {
        $labels = array();
        include $GLOBALS['dir'].'/'.$d.$this->lang.'.inc';
        $this->texts = $labels;
    }
    function gettext($k) { return isset($this->texts[$k]) ? $this->texts[$k] : "[$k]"; }
}

check('plugin file exists', is_file("$dir/tlania_webmail.php"));
if (!is_file("$dir/tlania_webmail.php")) { echo "$failures FAILED\n"; exit(1); }
require "$dir/tlania_webmail.php";
$p = new tlania_webmail();
check('plugin runs on every task (login page included)', !isset($p->task) || $p->task === NULL || $p->task === '');
$p->init();
check('plugin adds its stylesheet and script', $p->styles === array('tlania_webmail.css') && $p->scripts === array('tlania_webmail.js'));
check('plugin hooks the login form', isset($p->hooks['template_object_loginform']));
$out = call_user_func($p->hooks['template_object_loginform'], array('content' => '<form id="login-form"></form>'));
$notice = 'Inicie sesión con su cuenta de correo (por ejemplo, usuario@dominio). No es el usuario de la consola de Tlania.';
check('es_ES: Spanish notice before the login form',
    $out['content'] === '<p class="tlania-login-notice">'.htmlspecialchars($notice, ENT_QUOTES, 'UTF-8').'</p><form id="login-form"></form>',
    $out['content']);
foreach (array('es_419' => $notice, 'en_US' => 'Sign in with your email account (for example, user@domain). It is not the Tlania console user.') as $l => $t) {
    $labels = array();
    include "$dir/localization/$l.inc";
    check("$l: notice text", ($labels['login_notice'] ?? '') === $t);
}

/* Contraste de los colores del CSS (texto sobre fondo) en el tema claro y en el oscuro */
function lum($hex)
{
    $hex = ltrim($hex, '#'); $l = array();
    foreach (str_split($hex, 2) as $c) { $c = hexdec($c) / 255; $l[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4); }
    return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
}
function ratio($a, $b) { $x = lum($a); $y = lum($b); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); }
$css = preg_replace('#/\*.*?\*/#s', '', (string)@file_get_contents("$dir/tlania_webmail.css"));
/* declaraciones del bloque cuyo selector empieza con $sel (primera coincidencia) */
function decl($css, $sel, $prop)
{
    if (!preg_match('/(^|\})\s*'.preg_quote($sel, '/').'[^{]*\{([^}]*)\}/', $css, $m)) return '';
    return preg_match('/(?:^|;)\s*'.$prop.'\s*:\s*(#[0-9a-f]{6})/i', $m[2], $v) ? strtolower($v[1]) : '';
}
foreach (array('' => 'light', 'html.dark-mode ' => 'dark') as $pre => $mode) {
    $fg = decl($css, $pre.'.btn-primary', 'color');
    $bg = decl($css, $pre.'.btn-primary', 'background-color');
    check("$mode: primary button text $fg on $bg >= 4.5:1", $fg && $bg && ratio($fg, $bg) >= 4.5, $fg && $bg ? sprintf('%.1f', ratio($fg, $bg)) : 'missing');
    $page = decl($css, $pre.'body.task-login', 'background-color');
    $text = decl($css, $pre.'body.task-login', 'color');
    check("$mode: login page text $text on $page >= 4.5:1", $page && $text && ratio($text, $page) >= 4.5);
    $link = decl($css, $pre.'a', 'color');
    check("$mode: links $link on the login page >= 4.5:1", $link && $page && ratio($link, $page) >= 4.5);
    $nt = decl($css, $pre.'.tlania-login-notice', 'color');
    $nb = decl($css, $pre.'.tlania-login-notice', 'background-color');
    check("$mode: notice $nt on $nb >= 4.5:1", $nt && $nb && ratio($nt, $nb) >= 4.5);
    /* NEW-03 (QA beta1): «Tlania Webmail» bajo el botón medía 4.13:1 en claro (#737677 de Elastic) */
    $ft = decl($css, $pre.'body.task-login #login-footer', 'color');
    check("$mode: login footer $ft on $page >= 4.5:1", $ft && $page && ratio($ft, $page) >= 4.5,
        $ft && $page ? sprintf('%.2f', ratio($ft, $page)) : 'missing');
}
check('primary button covers the login button (.button.mainaction)', strpos($css, '.button.mainaction') !== FALSE);

$js = (string)@file_get_contents("$dir/tlania_webmail.js");
check('script follows the console theme (data-tlania-theme of the top page) with dark-mode',
    strpos($js, "getAttribute('data-tlania-theme')") !== FALSE && strpos($js, "classList.toggle('dark-mode'") !== FALSE
    && strpos($js, 'MutationObserver') !== FALSE);

$cfg = (string)file_get_contents("$root/setup/usr/lib/tlania-email/tlania-webmail-config");
check('tlania-webmail-config wants the plugin (enabled only when installed)', preg_match("/^WANTED_PLUGINS='archive zipdownload tlania_webmail'$/m", $cfg) === 1);
$inst = (string)file_get_contents("$root/debian/tlania-email-admin.install");
check('package installs the plugin in the Roundcube plugin directory',
    preg_match('#^setup/usr/share/roundcube/plugins/tlania_webmail usr/share/roundcube/plugins$#m', $inst) === 1);

// Roundcube de Debian carga los complementos desde /var/lib/roundcube/plugins (enlaces a /usr/share)
$links = is_file("$root/debian/tlania-email-admin.links") ? (string)file_get_contents("$root/debian/tlania-email-admin.links") : '';
check('package links the plugin where Debian Roundcube loads plugins from',
    preg_match('#^usr/share/roundcube/plugins/tlania_webmail var/lib/roundcube/plugins/tlania_webmail$#m', $links) === 1);

echo $failures ? "$failures FAILED\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
