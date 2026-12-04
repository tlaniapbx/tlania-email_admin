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
 * La ayuda integrada (botón «?» de cada pantalla) carga modules/<id>/help/<idioma>.hlp. Con la
 * interfaz en español se muestra es.hlp, que conservaba texto en inglés, anglicismos («click»),
 * menciones a la marca anterior y capturas de otra versión del producto (falla SIS-009).
 * Esta prueba exige que cada módulo con ayuda tenga es.hlp, sin frases en inglés fuera de las
 * etiquetas y los marcadores Smarty, sin la marca anterior y con capturas es_hlp_* que existan.
 * Además, cada captura es_hlp_* debe ser una captura propia de Tlania (tomada del manual), no una
 * captura heredada: REUSE.toml debe atribuirla solo al titular de Tlania.
 *
 * Uso: php tests/help_spanish_test.php   (HELP_REPO=<copia> para probar otro árbol)
 * Termina con 1 cuando alguna verificación falla.
 */
error_reporting(E_ALL);
$repo = getenv('HELP_REPO') ? getenv('HELP_REPO') : dirname(__DIR__);
$fails = 0;
function check($cond, $msg) {
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $msg\n";
    if (!$cond) $fails++;
}

// Frases típicas de la ayuda heredada en inglés; ninguna debe quedar en el texto visible.
$englishPatterns = array(
    '/\bclick\b/i', '/\bthe\b/i', '/\bthis module\b/i', '/\byou\b/i', '/\byour\b/i',
    '/\bplease\b/i', '/\bbutton\b/i', '/\bwill\b/i', '/\bwith\b/i', '/\band\b/i',
    '/\bfollowing\b/i', '/\bshows?\b/i', '/\bfield\b/i', '/\bfrom\b/i',
    '/\bwhich\b/i', '/\bhave\b/i', '/\bthat\b/i', '/\ballow\b/i', '/\bremove\b/i',
);

// Titulares que REUSE.toml declara para una ruta exacta (uno por cada anotación que la incluye).
function reuseHolders($repo, $path) {
    static $blocks = NULL;
    if ($blocks === NULL) {
        $toml = is_file("$repo/REUSE.toml") ? file_get_contents("$repo/REUSE.toml") : '';
        $blocks = preg_split('/^\[\[annotations\]\]\s*$/m', $toml);
        array_shift($blocks);
    }
    $holders = array();
    foreach ($blocks as $block) {
        if (strpos($block, '"'.$path.'"') === FALSE) continue;
        $holders[] = preg_match('/^SPDX-FileCopyrightText\s*=\s*(.+)$/m', $block, $m) ? $m[1] : '';
    }
    return $holders;
}

$helpDirs = glob("$repo/modules/*/help", GLOB_ONLYDIR);
check(count($helpDirs) > 0, 'hay módulos con ayuda en modules/*/help');
foreach ($helpDirs as $dir) {
    $module = basename(dirname($dir));
    $es = "$dir/es.hlp";
    check(is_file($es), "$module: existe help/es.hlp");
    if (!is_file($es)) continue;
    $html = file_get_contents($es);

    check(strpos($html, '{$node_name}') !== FALSE, "$module: es.hlp conserva el marcador {\$node_name}");
    check(stripos($html, 'is' . 'sabel') === FALSE, "$module: es.hlp no menciona la marca anterior");
    check(stripos($html, 'elastix') === FALSE, "$module: es.hlp no menciona Elastix");

    // Texto visible: sin etiquetas, sin marcadores Smarty y sin entidades.
    $text = preg_replace('/\{[^}]*\}/', ' ', $html);
    $text = preg_replace('/<[^>]*>/', ' ', $text);
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    $found = array();
    foreach ($englishPatterns as $re) {
        if (preg_match_all($re, $text, $m)) $found = array_merge($found, $m[0]);
    }
    check(count($found) == 0, "$module: es.hlp sin frases en inglés".
        (count($found) ? ' (encontradas: '.implode(', ', array_unique($found)).')' : ''));

    // Las capturas deben ser las de la versión en español (es_*) y existir en images/.
    preg_match_all('/src="\.\.\/modules\/\{\$node_id\}\/images\/([^"]+)"/', $html, $m);
    foreach ($m[1] as $img) {
        check(is_file(dirname($dir)."/images/$img"), "$module: existe la imagen images/$img");
        check(strpos($img, 'hlp_') === FALSE || strpos($img, 'es_hlp_') === 0,
            "$module: la captura $img es la versión en español (es_hlp_*)");
        if (strpos($img, 'es_hlp_') === 0) {
            $holders = reuseHolders($repo, "modules/$module/images/$img");
            check(count($holders) == 1 && strpos($holders[0], 'tlaniapbx@gmail.com') !== FALSE
                && !preg_match('/Palosanto|Foundation/i', $holders[0]),
                "$module: la captura $img es una captura de Tlania según REUSE.toml".
                (count($holders) ? ' (titulares: '.implode(' | ', $holders).')' : ' (sin anotación)'));
        }
    }
}

echo $fails ? "\n$fails verificaciones fallaron\n" : "\nTodas las verificaciones pasaron\n";
exit($fails ? 1 : 0);
