<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-27.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 5.0                                                  |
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
*/

/*
 * Instalador del módulo tlania-email_admin. El %post del RPM lo ejecuta como el usuario
 * asterisk (setsid -w runuser -u asterisk -- /usr/bin/php installer.php), después de que
 * tlania-dbprocess creó o actualizó /var/www/db/email.db. No ejecuta
 * comandos de shell; SQLite se accede mediante PDO. Cada paso es idempotente, de modo que
 * instalar y actualizar ejecutan los mismos pasos:
 *
 *  - email.db: las tablas y columnas de setup/db (esquema de instalación más las
 *    actualizaciones version_sql) existen, también en una base de datos heredada de una
 *    versión anterior cuyo historial de actualizaciones tlania-dbprocess no conoce.
 *    Las filas existentes nunca se modifican.
 *
 * La configuración propiedad de root (main.cf, imapd.conf, cyrus.conf, maps, sasldb2)
 * la gestiona tlania-email-config en el mismo %post, nunca aquí.
 *
 * Estado de salida: 0 cuando todos los pasos tuvieron éxito, 1 en caso contrario.
 */

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        fwrite(STDERR, "installer.php must not run as root; run it as the asterisk user\n");
        exit(1);
    }
    exit(emailInstall('/var/www/db') ? 0 : 1);
}

function emailInstall($dbDir)
{
    try {
        setupEmailDB("$dbDir/email.db");
        return TRUE;
    } catch (Throwable $e) {
        fwrite(STDERR, "ERR: email.db: ".$e->getMessage()."\n");
        return FALSE;
    }
}

function emailOpenSqlite($path)
{
    // sin SQLITE_OPEN_CREATE: email.db la crea tlania-dbprocess, nunca este instalador
    // Pdo\Sqlite::* desde PHP 8.4 (PDO::SQLITE_* obsoletas desde 8.5)
    $db = new PDO('sqlite:'.$path, NULL, NULL, (defined('Pdo\\Sqlite::ATTR_OPEN_FLAGS')
        ? array(constant('Pdo\\Sqlite::ATTR_OPEN_FLAGS') => constant('Pdo\\Sqlite::OPEN_READWRITE'))
        : array(constant('PDO::SQLITE_ATTR_OPEN_FLAGS') => constant('PDO::SQLITE_OPEN_READWRITE'))));
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

function emailTableExists(PDO $db, $table)
{
    $sth = $db->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    $sth->execute(array($table));
    return ((int)$sth->fetchColumn() > 0);
}

function emailColumnExists(PDO $db, $table, $column)
{
    // $table proviene de la lista fija de abajo, nunca de la entrada
    foreach ($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        if ($col['name'] === $column) return TRUE;
    }
    return FALSE;
}

/* Tablas (sentencias CREATE de setup/db) y las columnas agregadas después por las
 * actualizaciones version_sql. */
function emailSchema()
{
    return array(
        'accountuser'   => 'CREATE TABLE accountuser (username varchar(100), password varchar(30), id_domain integer, quota integer)',
        'domain'        => 'CREATE TABLE domain (id INTEGER PRIMARY KEY, domain_name varchar(50))',
        'email_list'    => 'CREATE TABLE email_list (id INTEGER PRIMARY KEY, id_domain INTEGER, listname varchar (50), password varchar (15), mailadmin varchar(25))',
        'email_relay'   => 'CREATE TABLE email_relay (id INTEGER PRIMARY KEY, name varchar (80), value varchar (100))',
        'member_list'   => 'CREATE TABLE member_list (id INTEGER PRIMARY KEY, mailmember varchar (50), id_emaillist INTEGER, namemember varchar(50), FOREIGN KEY(id_emaillist) REFERENCES email_list(id))',
        'virtual'       => 'CREATE TABLE virtual (id integer not null primary key, alias varchar(255) not null, username varchar(50) not null)',
        'statistics'    => 'CREATE TABLE statistics (id integer not null primary key, date datetime, unix_time integer, total integer, type integer)',
        'messages_vacations' => "CREATE TABLE messages_vacations (id INTEGER PRIMARY KEY, account varchar(50), subject varchar(50), body text, vacation varchar(5) default 'no', ini_date date, end_date date)",
    );
}

function emailColumns()
{
    return array(
        array('member_list', 'namemember', 'varchar(50)'),
        array('messages_vacations', 'ini_date', 'date'),
        array('messages_vacations', 'end_date', 'date'),
    );
}

function setupEmailDB($path)
{
    if (!is_file($path)) {
        throw new RuntimeException("$path not found (tlania-dbprocess did not create it)");
    }
    $db = emailOpenSqlite($path);
    foreach (emailSchema() as $table => $sql) {
        if (!emailTableExists($db, $table)) $db->exec($sql);
    }
    foreach (emailColumns() as $c) {
        list($table, $column, $type) = $c;
        if (!emailColumnExists($db, $table, $column)) {
            $db->exec("ALTER TABLE $table ADD COLUMN $column $type");
        }
    }
    // Las contraseñas de buzón solían copiarse en claro en email.db (legibles por
    // el usuario web); Cyrus autentica contra sasldb2, así que se eliminan las copias.
    $db->exec("UPDATE accountuser SET password = '' WHERE password IS NOT NULL AND password <> ''");
    // La contraseña del SMTP remoto se guarda solo en /etc/postfix/sasl/passwd (root)
    if (emailTableExists($db, 'email_relay'))
        $db->exec("UPDATE email_relay SET value = '' WHERE name = 'password' AND value IS NOT NULL AND value <> ''");
}
