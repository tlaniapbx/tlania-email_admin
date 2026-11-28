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
 * Validadores de entrada compartidos para los helpers y módulos de email de Tlania (D8).
 * Instalado con dueño root 0644 como /usr/share/tlania/libs/email/emailValidate.php
 * y cargado por esa ruta absoluta desde los helpers root, los crons root y
 * los módulos web.
 *
 * Cada función toma el valor crudo, devuelve TRUE solo para una cadena que
 * coincide con toda la lista de permitidos (anclada con /D, así que un salto de línea final nunca
 * pasa) y FALSE para cualquier otra cosa, incluidos los no-cadenas. Ninguna
 * normaliza ni recorta: el llamador pasa exactamente lo que se escribirá.
 */

/** Dominio DNS de un dominio de correo: etiquetas LDH en minúsculas, al menos dos. */
function email_valid_domain($s)
{
    if (!is_string($s) || strlen($s) > 253) return FALSE;
    return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?+(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?+)++$/D', $s) === 1;
}

/**
 * Parte local de un buzón (sin "@domain"): letras minúsculas, dígitos,
 * "." , "_" o "-" simples entre ellos, opcionalmente un "_" o "-" final;
 * de 1 a 64 caracteres.
 */
function email_valid_user($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 64) return FALSE;
    return preg_match('/^[a-z0-9]++(?:[._-][a-z0-9]++)*+[_-]?$/D', $s) === 1;
}

/** Cuota en KiB: entero decimal sin signo ni ceros a la izquierda, 0..4294967295. */
function email_valid_quota($s)
{
    if (!is_string($s) || preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $s) !== 1) return FALSE;
    return (int)$s <= 4294967295;
}

/**
 * Una entrada mynetworks de Postfix: dirección IPv4 o IPv4/prefijo; dirección IPv6
 * con /prefijo opcional, sola o entre corchetes ("[::1]/128", la forma
 * que Postfix documenta para mynetworks).
 */
function email_valid_network($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 64) return FALSE;
    if (preg_match('/^(\[)?([0-9A-Fa-f:.]+)(\])?(?:\/(0|[1-9][0-9]{0,2}))?$/D', $s, $m) !== 1) return FALSE;
    $bracket = ($m[1] === '[');
    if ($bracket !== (isset($m[3]) && $m[3] === ']')) return FALSE;
    $prefix = isset($m[4]) ? $m[4] : NULL;
    if (filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== FALSE) {
        if ($bracket) return FALSE;
        return is_null($prefix) || (int)$prefix <= 32;
    }
    if (filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== FALSE) {
        return is_null($prefix) || (int)$prefix <= 128;
    }
    return FALSE;
}

/**
 * Forma canónica de Postfix de una red aceptada por email_valid_network():
 * IPv6 siempre entre corchetes ("[addr]" o "[addr]/prefix"), porque Postfix
 * lee un patrón sin corchetes que contiene ':' como una búsqueda type:table.
 * Devuelve NULL para una red inválida.
 */
function email_postfix_network($s)
{
    if (!email_valid_network($s)) return NULL;
    if (preg_match('/^\[?([0-9A-Fa-f:.]+)\]?(\/[0-9]+)?$/D', $s, $m) !== 1) return NULL;
    if (strpos($m[1], ':') === FALSE) return $s;
    return '['.strtolower($m[1]).']'.(isset($m[2]) ? $m[2] : '');
}

/**
 * Relayhost de Postfix: host o [host] con :puerto opcional (1-65535). El
 * host es un nombre DNS (sin distinguir mayúsculas, se permite una sola etiqueta), una dirección IPv4,
 * o entre corchetes "ipv6:ADDRESS".
 */
function email_valid_relayhost($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 270) return FALSE;
    if (preg_match('/^(?:\[([^\[\]]+)\]|([^\[\]:]+))(?::([1-9][0-9]{0,4}))?$/D', $s, $m) !== 1) return FALSE;
    if (isset($m[3]) && $m[3] !== '' && (int)$m[3] > 65535) return FALSE;
    $host = ($m[1] !== '') ? $m[1] : $m[2];
    if ($m[1] !== '' && stripos($host, 'ipv6:') === 0)
        return filter_var(substr($host, 5), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== FALSE;
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== FALSE) return TRUE;
    if (strlen($host) > 253) return FALSE;
    return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?+(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?+)*+$/D', $host) === 1;
}

/** Nombre de lista de correo: letras minúsculas, dígitos, ".", "_", "-"; 1-64, empieza con alfanumérico. */
function email_valid_listname($s)
{
    if (!is_string($s)) return FALSE;
    return preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $s) === 1;
}

/**
 * Texto libre de una línea escrito en un valor de configuración (p. ej. la
 * etiqueta Subject de rewrite_header de SpamAssassin): UTF-8 válido, 1-128 bytes, sin
 * caracteres de control (sin CR, LF, TAB, NUL, DEL), no solo espacios.
 */
function email_valid_header_text($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 128) return FALSE;
    if (preg_match('//u', $s) !== 1) return FALSE;
    if (preg_match('/[\x00-\x1f\x7f]/', $s)) return FALSE;
    return trim($s, ' ') !== '';
}
