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
 * Código común para los helpers y crons root de email (email_account,
 * spamconfig, vacationconfig, /usr/share/tlania/email/*): sobrescrituras de rutas,
 * análisis de opciones sin PEAR, ejecución de comandos solo con argv, reemplazo
 * atómico de archivos, contraseña desde stdin, conexiones a Cyrus.
 *
 * Instalado con dueño root 0644 como /usr/share/tlania/libs/email/emailHelper.php.
 * Nunca carga nada del árbol web.
 */

require_once __DIR__.'/emailValidate.php';
require_once __DIR__.'/cyradm.php';
require_once __DIR__.'/sieve-php.lib.php';

/**
 * Ruta o ajuste $key, $default salvo que el código que incluye (la suite de pruebas)
 * defina $GLOBALS['TLANIA_PRIV_PATHS'][$key]. Nunca desde la línea de comandos.
 */
function email_path($key, $default)
{
    if (isset($GLOBALS['TLANIA_PRIV_PATHS']) && is_array($GLOBALS['TLANIA_PRIV_PATHS']) &&
        array_key_exists($key, $GLOBALS['TLANIA_PRIV_PATHS']))
        return $GLOBALS['TLANIA_PRIV_PATHS'][$key];
    return $default;
}

/**
 * Valor de plataforma $pkey (nombres de servicios, rutas, usuarios que difieren entre plataformas),
 * leído mediante la capa de plataforma propiedad de root /usr/share/tlania/libs/TlaniaPlatform.class.php
 * (tlania-config-helpers); nunca se carga desde el árbol web. Las pruebas precargan la clase e inyectan
 * $GLOBALS['TLANIA_PLATFORM']. Una clave ausente o ilegible termina el programa con exit 1 y
 * el motivo en stderr.
 */
function email_platform($pkey)
{
    if (!class_exists('TlaniaPlatform', FALSE))
        require_once '/usr/share/tlania/libs/TlaniaPlatform.class.php';
    try {
        return TlaniaPlatform::get($pkey);
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'ERR: '.$e->getMessage()."\n");
        exit(1);
    }
}

/**
 * Como email_path(): primero $GLOBALS['TLANIA_PRIV_PATHS'][$key]; el valor predeterminado es el valor
 * de plataforma $pkey (solo se lee cuando no hay una sustitución).
 */
function email_platform_path($key, $pkey)
{
    if (isset($GLOBALS['TLANIA_PRIV_PATHS']) && is_array($GLOBALS['TLANIA_PRIV_PATHS']) &&
        array_key_exists($key, $GLOBALS['TLANIA_PRIV_PATHS']))
        return $GLOBALS['TLANIA_PRIV_PATHS'][$key];
    return email_platform($pkey);
}

/** unidad de systemd de un servicio lógico de la capa de plataforma ("imap" -> cyrus-imapd.service). */
function email_unit($name)
{
    return email_platform("unit.$name").'.service';
}

/** Hora actual (sobrescribible por las pruebas). */
function email_now()
{
    return (int)email_path('now', time());
}

/**
 * Analiza opciones largas: "--name value" o "--name=value" para nombres en
 * $withValue, "--name" para nombres en $flags. Devuelve una lista de
 * array(name, value|TRUE) en el orden de la línea de comandos, o una cadena de error.
 */
function email_getopt(array $argv, array $withValue, array $flags)
{
    $r = array();
    $n = count($argv);
    for ($i = 1; $i < $n; $i++) {
        $a = $argv[$i];
        if (!is_string($a) || strncmp($a, '--', 2) != 0) return "unexpected argument ".json_encode($a);
        $eq = strpos($a, '=');
        $name = substr($a, 2, ($eq === FALSE) ? NULL : $eq - 2);
        if (in_array($name, $withValue, TRUE)) {
            if ($eq !== FALSE) {
                $r[] = array($name, (string)substr($a, $eq + 1));
            } elseif ($i + 1 < $n) {
                $r[] = array($name, (string)$argv[++$i]);
            } else {
                return "option --$name requires a value";
            }
        } elseif (in_array($name, $flags, TRUE) && $eq === FALSE) {
            $r[] = array($name, TRUE);
        } else {
            return "unrecognized option --$name";
        }
    }
    return $r;
}

/** Último valor de la opción $name en un resultado de email_getopt(), o NULL. */
function email_opt(array $opts, $name)
{
    $v = NULL;
    foreach ($opts as $o) if ($o[0] === $name) $v = $o[1];
    return $v;
}

/**
 * Ejecuta $argv (sin shell). $stdin se escribe en el stdin del hijo; stdout y
 * stderr se capturan. Devuelve el código de salida (127 si no puede iniciarse).
 */
function email_run(array $argv, $stdin = '', &$stdout = NULL, &$stderr = NULL)
{
    $stdout = $stderr = '';
    $pipes = NULL;
    $proc = @proc_open($argv, array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $pipes);
    if (!is_resource($proc)) return 127;
    if ((string)$stdin !== '') fwrite($pipes[0], (string)$stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc);
}

/** systemctl $verb $unit (argv). */
function email_systemctl($verb, $unit)
{
    $args = array(email_path('systemctl', '/usr/bin/systemctl'));
    foreach (explode(' ', $verb) as $v) $args[] = $v;
    $args[] = $unit;
    return email_run($args);
}

/**
 * Reemplaza $path de forma atómica: archivo temporal exclusivo en el mismo directorio
 * creado con el modo final, lchown/lchgrp, rename (un enlace simbólico en $path se
 * reemplaza, nunca se sigue).
 */
function email_replace_file($path, $content, $mode, $uid = NULL, $gid = NULL)
{
    $tmp = NULL;
    $fh = FALSE;
    $oldmask = umask(0777 & ~$mode);
    for ($i = 0; $i < 10 && is_null($tmp); $i++) {
        $cand = dirname($path).'/.'.basename($path).'.tmp'.bin2hex(random_bytes(6));
        $fh = @fopen($cand, 'x');
        if ($fh !== FALSE) $tmp = $cand;
    }
    umask($oldmask);
    if (is_null($tmp)) {
        fwrite(STDERR, "ERR: cannot create a temporary file for $path\n");
        return FALSE;
    }
    $ok = (fwrite($fh, $content) === strlen($content)) && fflush($fh);
    fclose($fh);
    if ($ok) $ok = @chmod($tmp, $mode);
    if ($ok && !is_null($uid) && $uid !== fileowner($tmp)) $ok = @lchown($tmp, $uid);
    if ($ok && !is_null($gid) && $gid !== filegroup($tmp)) $ok = @lchgrp($tmp, $gid);
    if ($ok) $ok = @rename($tmp, $path);
    if (!$ok) {
        @unlink($tmp);
        fwrite(STDERR, "ERR: failed to write $path\n");
        return FALSE;
    }
    return TRUE;
}

/**
 * Archivo con dueño root 0644 con contenido fijo (archivos cron): uid/gid 0 cuando
 * se ejecuta como root, el usuario actual en otro caso (pruebas).
 */
function email_write_root_file($path, $content)
{
    $root = function_exists('posix_geteuid') ? (posix_geteuid() == 0) : FALSE;
    return email_replace_file($path, $content, 0644, $root ? 0 : NULL, $root ? 0 : NULL);
}

/**
 * Secreto leído de $stream (una línea; un único "\n" o "\r\n" final se
 * descarta). FALSE cuando está vacío, supera los 1024 bytes o contiene NUL,
 * CR o LF.
 */
function email_read_stdin_secret($stream = NULL)
{
    if (is_null($stream)) $stream = STDIN;
    $s = stream_get_contents($stream, 1026);
    if (!is_string($s)) return FALSE;
    if (substr($s, -2) === "\r\n") $s = substr($s, 0, -2);
    elseif (substr($s, -1) === "\n") $s = substr($s, 0, -1);
    if ($s === '' || strlen($s) > 1024 || preg_match('/[\x00\r\n]/', $s)) return FALSE;
    return $s;
}

/** ¿Está Cyrus configurado con dominios virtuales (cuentas user@domain)? */
function email_virtdomains()
{
    $lines = @file(email_path('imapd_conf', '/etc/imapd.conf'));
    foreach (is_array($lines) ? $lines : array() as $s) {
        if (preg_match('/^virtdomains\s*:\s*(yes|on|true|1|userid)\s*$/i', trim($s))) return TRUE;
    }
    return FALSE;
}

/** Ajustes de admin de Cyrus, NULL cuando no hay contraseña de admin configurada. */
function email_cyrus_config()
{
    return cyradm_load_config(email_path('tlania_conf', '/etc/tlania.conf'));
}

/** Transporte para una clave de ruta de fábrica (pruebas), NULL para el TCP por defecto. */
function email_transport_for($key)
{
    $f = email_path($key, NULL);
    return (is_string($f) && function_exists($f)) ? $f() : NULL;
}

/** cyradm con sesión iniciada, o FALSE con el motivo en stderr. */
function email_imap_admin_login()
{
    $cfg = email_cyrus_config();
    if (is_null($cfg)) {
        fwrite(STDERR, "ERR: Cyrus admin password (cyrususerpwd) is not configured in /etc/tlania.conf\n");
        return FALSE;
    }
    $c = new cyradm($cfg, email_transport_for('imap_transport_factory'));
    if (!$c->imap_login()) {
        fwrite(STDERR, "ERR: failed to login to IMAP: ".$c->getMessage()."\n");
        return FALSE;
    }
    return $c;
}

/** Sesión IMAP como una cuenta (user@domain): el admin de Cyrus actuando por ella
 * (authzid de SASL PLAIN), de modo que no se necesita la contraseña de la cuenta. */
function email_imap_as_user($cyrusCfg, $email)
{
    $cfg = array('HOST' => 'localhost', 'PORT' => 143, 'ADMIN' => $cyrusCfg['ADMIN'],
        'PASS' => $cyrusCfg['PASS'], 'AUTHZ' => $email);
    $c = new cyradm($cfg, email_transport_for('imap_transport_factory'));
    return $c->imap_login() ? $c : FALSE;
}

/** Sesión ManageSieve como admin de Cyrus actuando por $email, o FALSE. */
function email_sieve_login($cyrusCfg, $email)
{
    $s = new sieve('localhost', 4190, $cyrusCfg['ADMIN'], $cyrusCfg['PASS'], $email, 'PLAIN',
        email_transport_for('sieve_transport_factory'));
    return $s->sieve_login() ? $s : FALSE;
}

/**
 * PDO sobre una base SQLite existente y no vacía, con excepciones habilitadas; nunca la
 * crea: abrir una base ausente crea un archivo vacío, y un trabajo root que lo
 * hiciera antes de que tlania-dbprocess cree email.db dejaría en /var/www/db (de asterisk)
 * un archivo de 0 bytes de root. Se abre sin SQLITE_OPEN_CREATE, de modo que tampoco se
 * crea si el archivo desaparece entre la comprobación y la apertura.
 * PDOException con la ruta cuando falta o está vacía.
 */
function email_sqlite_open($path)
{
    clearstatcache(TRUE, $path);
    if (!is_file($path) || filesize($path) == 0)
        throw new PDOException("$path is missing or empty (tlania-dbprocess creates it); not creating it");
    $conn = new PDO('sqlite:'.$path, NULL, NULL, email_sqlite_rw_flags());
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $conn;
}

/**
 * Opciones de PDO para abrir SQLite en lectura/escritura sin crear: Pdo\Sqlite::* (PHP >= 8.4;
 * las constantes PDO::SQLITE_* están obsoletas desde 8.5), PDO::SQLITE_* en versiones anteriores.
 */
function email_sqlite_rw_flags()
{
    if (defined('Pdo\Sqlite::ATTR_OPEN_FLAGS'))
        return array(constant('Pdo\Sqlite::ATTR_OPEN_FLAGS') => constant('Pdo\Sqlite::OPEN_READWRITE'));
    return array(constant('PDO::SQLITE_ATTR_OPEN_FLAGS') => constant('PDO::SQLITE_OPEN_READWRITE'));
}

/** PDO sobre la base de datos de email (email_sqlite_open(): nunca la crea). */
function email_db()
{
    $dsn = email_path('sqlite_dsn', 'sqlite:/var/www/db/email.db');
    return email_sqlite_open(substr($dsn, strlen('sqlite:')));
}

/**
 * Nombre completo de cuenta como se guarda en accountuser.username: "user@domain" con
 * dominios virtuales, "user.domain" en otro caso. Validado con las reglas de emailValidate.
 */
function email_valid_account($s, $bVirtDomains)
{
    if (!is_string($s)) return FALSE;
    if (!$bVirtDomains) return email_valid_user($s);
    $p = strrpos($s, '@');
    if ($p === FALSE) return FALSE;
    return email_valid_user(substr($s, 0, $p)) && email_valid_domain(substr($s, $p + 1));
}

/** Carpeta Spam de una cuenta ("user/NAME/Spam@DOMAIN" con dominios virtuales). */
function email_spam_folder($account)
{
    $p = strrpos($account, '@');
    if ($p === FALSE) return "user/$account/Spam";
    return 'user/'.substr($account, 0, $p).'/Spam@'.substr($account, $p + 1);
}
