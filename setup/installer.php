<?php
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
 * issabel-email_admin module installer. The RPM %post runs it as the asterisk
 * user (setsid -w runuser -u asterisk -- /usr/bin/php installer.php), after
 * issabel-dbprocess created or updated /var/www/db/email.db. It runs no shell
 * commands; SQLite is accessed through PDO. Every step is idempotent, so
 * install and upgrade run the same steps:
 *
 *  - email.db: the tables and columns of setup/db (install schema plus the
 *    version_sql updates) exist, also on a database carried over from an
 *    older release whose update history issabel-dbprocess does not know.
 *    Existing rows are never changed.
 *
 * Root-owned configuration (main.cf, imapd.conf, cyrus.conf, maps, sasldb2)
 * is handled by issabel-email-config in the same %post, never here.
 *
 * Exit status: 0 when every step succeeded, 1 otherwise.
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
    $db = new PDO('sqlite:'.$path);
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
    // $table comes from the fixed list below, never from input
    foreach ($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        if ($col['name'] === $column) return TRUE;
    }
    return FALSE;
}

/* Tables (CREATE statements of setup/db) and the columns added later by the
 * version_sql updates. */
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
        throw new RuntimeException("$path not found (issabel-dbprocess did not create it)");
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
    // Mailbox passwords used to be copied in clear into email.db (readable by
    // the web user); Cyrus authenticates against sasldb2, so drop the copies.
    $db->exec("UPDATE accountuser SET password = '' WHERE password IS NOT NULL AND password <> ''");
    // The remote SMTP password is kept only in /etc/postfix/sasl/passwd (root)
    if (emailTableExists($db, 'email_relay'))
        $db->exec("UPDATE email_relay SET value = '' WHERE name = 'password' AND value IS NOT NULL AND value <> ''");
}
