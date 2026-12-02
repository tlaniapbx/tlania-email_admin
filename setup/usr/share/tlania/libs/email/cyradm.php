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
 * cyradm.php - cliente de administración IMAP para el servidor Cyrus local.
 *
 * Originalmente "cyradm-php.lib" 2.0.0 de Gernot Stocker
 * <muecketb@sbox.tu-graz.ac.at> (2000), con cambios de Luc de Louw; GPL.
 * Reescrito para Tlania en EL10 / PHP 8.5: los comandos se construyen a partir de
 * argumentos entrecomillados según RFC 3501 (cadena entre comillas, o un literal
 * de sincronización para datos de 8 bits), un valor con un carácter de control (CR, LF, NUL...) se
 * rechaza antes de enviar nada, las respuestas etiquetadas se comparan exactamente,
 * los errores son texto plano devuelto mediante getMessage() (nunca fatales, sin
 * HTML), y no hay contraseña de admin integrada.
 *
 * Instalado con dueño root 0644 como /usr/share/tlania/libs/email/cyradm.php;
 * los helpers root, los crons root y los módulos web lo cargan por esa ruta.
 *
 * Configuración: new cyradm($config) con array('HOST', 'PORT', 'ADMIN',
 * 'PASS'), o sin argumentos desde $GLOBALS['CYRUS'] (los módulos web lo definen
 * en configs/email.conf.php). El código root lee la contraseña de admin con
 * cyradm_load_config() desde /etc/tlania.conf.
 */

require_once __DIR__.'/emailTransport.php';

class cyradm
{
    public $host = 'localhost';
    public $port = 143;
    public $admin = 'cyrus';
    public $pass = NULL;
    /* Identidad de autorización: cuando se define, inicia sesión como $admin actuando en nombre de este
     * usuario (authzid de SASL PLAIN, permitido a los admins de Cyrus), de modo que no se necesita
     * la contraseña del usuario. */
    public $authz = NULL;
    public $error_msg = '';
    public $timeout = 30;

    private $transport;
    private $connected = FALSE;
    private $tagSeq = 0;
    private $greeting = '';

    /**
     * @param array|null $config    HOST, PORT, ADMIN, PASS (las claves ausentes conservan
     *                              los valores por defecto; PASS no tiene valor por defecto)
     * @param object|null $transport objeto tipo email_transport (pruebas)
     */
    public function __construct($config = NULL, $transport = NULL)
    {
        if (!is_array($config))
            $config = (isset($GLOBALS['CYRUS']) && is_array($GLOBALS['CYRUS'])) ? $GLOBALS['CYRUS'] : array();
        foreach (array('host', 'port', 'admin', 'pass', 'authz') as $k) {
            $K = strtoupper($k);
            if (isset($config[$K])) $this->$k = $config[$K];
        }
        $this->transport = is_null($transport) ? new email_socket_transport() : $transport;
    }

    public function getMessage()
    {
        return $this->error_msg;
    }

    /** Conecta y hace LOGIN como $this->admin. FALSE ante cualquier fallo. */
    public function imap_login()
    {
        $this->error_msg = '';
        if (!is_string($this->pass) || $this->pass === '') {
            $this->error_msg = 'IMAP admin password is not configured';
            return FALSE;
        }
        if (!is_string($this->admin) || $this->admin === '') {
            $this->error_msg = 'IMAP admin user is not configured';
            return FALSE;
        }
        // Rechazar credenciales inseguras antes de abrir cualquier conexión
        if ($this->astring($this->admin) === FALSE || $this->astring($this->pass) === FALSE
                || (!is_null($this->authz) && (!is_string($this->authz) || $this->authz === ''
                    || $this->astring($this->authz) === FALSE))) {
            $this->error_msg = 'IMAP credentials contain control characters';
            return FALSE;
        }
        if ($this->connected) $this->imap_logout();
        if (!$this->transport->open($this->host, $this->port, $this->timeout)) {
            $this->error_msg = 'IMAP connection failed: '.$this->transport->lastError();
            return FALSE;
        }
        $this->connected = TRUE;
        $g = $this->transport->readLine();
        if ($g === FALSE || !preg_match('/^\* (OK|PREAUTH)\b/i', $g)) {
            $this->error_msg = 'IMAP server did not greet: '.$this->clean($g === FALSE ? '' : $g);
            $this->disconnect();
            return FALSE;
        }
        $this->greeting = rtrim($g, "\r\n");
        $ok = is_null($this->authz)
            ? $this->run('LOGIN', array($this->admin, $this->pass))
            : $this->run('AUTHENTICATE', array(array('raw' => 'PLAIN'),
                array('raw' => base64_encode($this->authz."\0".$this->admin."\0".$this->pass))));
        if ($ok === FALSE) {
            $this->disconnect();
            return FALSE;
        }
        return TRUE;
    }

    public function imap_logout()
    {
        if (!$this->connected) return;
        $this->run('LOGOUT', array());
        $this->disconnect();
    }

    private function disconnect()
    {
        $this->transport->close();
        $this->connected = FALSE;
    }

    /** Cadena de versión del saludo del servidor ("IMAP4 vX.Y.Z"), o ''. */
    public function getversion()
    {
        return preg_match('/IMAP4 v([0-9][0-9.]*)/', $this->greeting, $m) ? $m[1] : '';
    }

    /**
     * Entrecomilla un argumento como astring IMAP: cadena entre comillas para texto de 7 bits,
     * array('literal' => bytes) para texto de 8 bits, FALSE cuando contiene un
     * control character (CR, LF, NUL, TAB, DEL...).
     */
    private function astring($s)
    {
        if (is_int($s)) $s = (string)$s;
        if (!is_string($s) || preg_match('/[\x00-\x1f\x7f]/', $s)) return FALSE;
        if (preg_match('/[\x80-\xff]/', $s)) return array('literal' => $s);
        return '"'.addcslashes($s, '"\\').'"';
    }

    /**
     * Envía TAG VERB ARGS y lee la respuesta. Las cadenas simples de $args se
     * entrecomillan; array('raw' => token) pasa un token construido por esta clase.
     * Devuelve las líneas de respuesta sin etiqueta si es OK, FALSE en otro caso.
     */
    private function run($verb, array $args)
    {
        if (!$this->connected) {
            $this->error_msg = 'not connected to the IMAP server';
            return FALSE;
        }
        $segments = array();    // trozos de texto; un literal termina el trozo anterior
        $line = '';
        foreach ($args as $a) {
            if (is_array($a) && isset($a['raw'])) {
                if (!is_string($a['raw']) || preg_match('/[^\x20-\x7e]/', $a['raw'])) {
                    $this->error_msg = "invalid $verb argument";
                    return FALSE;
                }
                $line .= ' '.$a['raw'];
                continue;
            }
            $q = $this->astring($a);
            if ($q === FALSE) {
                $this->error_msg = "refused $verb: argument contains control characters";
                return FALSE;
            }
            if (is_array($q)) {
                $segments[] = array($line.' {'.strlen($q['literal']).'}', $q['literal']);
                $line = '';
            } else {
                $line .= ' '.$q;
            }
        }
        $tag = sprintf('A%04d', ++$this->tagSeq);
        $first = $tag.' '.$verb;
        foreach ($segments as $seg) {
            if (!$this->transport->write($first.$seg[0]."\r\n")) return $this->io_error();
            $cont = $this->transport->readLine();
            if ($cont === FALSE) return $this->io_error();
            if (strpos($cont, '+') !== 0) {
                $this->error_msg = 'IMAP server refused '.$verb.': '.$this->clean($cont);
                return FALSE;
            }
            if (!$this->transport->write($seg[1])) return $this->io_error();
            $first = '';
        }
        if (!$this->transport->write($first.$line."\r\n")) return $this->io_error();
        return $this->read_response($tag, $verb);
    }

    private function read_response($tag, $verb)
    {
        $untagged = array();
        for (;;) {
            $l = $this->transport->readLine();
            if ($l === FALSE) return $this->io_error();
            // Una línea que termina en {n} continúa con n bytes y más líneas
            while (preg_match('/\{(\d+)\}\r?\n$/', $l, $m)) {
                $data = ($m[1] > 0) ? $this->transport->read((int)$m[1]) : '';
                if ($data === FALSE) return $this->io_error();
                $more = $this->transport->readLine();
                if ($more === FALSE) return $this->io_error();
                $l .= $data.$more;
            }
            $l = rtrim($l, "\r\n");
            if (strpos($l, $tag.' ') === 0) {
                $status = strtoupper(strtok(substr($l, strlen($tag) + 1), ' '));
                if ($status === 'OK') return $untagged;
                $this->error_msg = "IMAP $verb failed: ".$this->clean(substr($l, strlen($tag) + 1));
                return FALSE;
            }
            if (strpos($l, '* ') === 0) $untagged[] = $l;
        }
    }

    private function io_error()
    {
        $this->error_msg = 'IMAP connection lost: '.$this->transport->lastError();
        $this->disconnect();
        return FALSE;
    }

    private function clean($s)
    {
        return trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$s));
    }

    private function valid_mailbox($mb)
    {
        if (!is_string($mb) || $mb === '') {
            $this->error_msg = 'invalid mailbox name';
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Comando crudo heredado ("TAG verb args", la etiqueta se reemplaza). Preferir los
     * métodos específicos; una línea con caracteres de control se rechaza.
     */
    public function command($line)
    {
        if (!is_string($line) || preg_match('/[\x00-\x1f\x7f]/', $line)) {
            $this->error_msg = 'refused command with control characters';
            return FALSE;
        }
        if (!preg_match('/^\S+ +([A-Za-z]+)(?: (.*))?$/', $line, $m)) {
            $this->error_msg = 'malformed command';
            return FALSE;
        }
        $args = isset($m[2]) && $m[2] !== '' ? array(array('raw' => $m[2])) : array();
        return $this->run($m[1], $args);
    }

    /* ---------------------------------------------------------- quota */

    /** array('used' => KiB, 'qmax' => KiB), ambos 'NOT-SET' sin cuota. */
    public function getquota($mb_name)
    {
        $ret = array('used' => 'NOT-SET', 'qmax' => 'NOT-SET');
        if (!$this->valid_mailbox($mb_name)) return $ret;
        $out = $this->run('GETQUOTA', array($mb_name));
        if (is_array($out)) foreach ($out as $l) {
            if (preg_match('/^\* QUOTA .*\(.*\bSTORAGE (\d+) (\d+)/i', $l, $m)) {
                $ret['used'] = $m[1];
                $ret['qmax'] = $m[2];
            }
        }
        return $ret;
    }

    public function setmbquota($mb_name, $quota)
    {
        if (!$this->valid_mailbox($mb_name)) return FALSE;
        $quota = (string)$quota;
        if (!preg_match('/^(0|[1-9][0-9]{0,18})$/D', $quota)) {
            $this->error_msg = 'invalid quota';
            return FALSE;
        }
        return $this->run('SETQUOTA', array($mb_name, array('raw' => "(STORAGE $quota)"))) !== FALSE;
    }

    /* ---------------------------------------------------------- mailboxes */

    public function createmb($mb_name)
    {
        if (!$this->valid_mailbox($mb_name)) return FALSE;
        return $this->run('CREATE', array($mb_name)) !== FALSE;
    }

    /** Otorga al admin todos los derechos sobre el buzón y luego lo elimina con DELETE. */
    public function deletemb($mb_name)
    {
        if (!$this->valid_mailbox($mb_name)) return FALSE;
        if (!$this->setacl($mb_name, $this->admin, 'lrswipcda')) return FALSE;
        return $this->run('DELETE', array($mb_name)) !== FALSE;
    }

    public function renamemb($mb_name, $newmbname)
    {
        if (!$this->valid_mailbox($mb_name) || !$this->valid_mailbox($newmbname)) return FALSE;
        if (!$this->setacl($mb_name, $this->admin, 'lrswipcda')) return FALSE;
        $r = $this->run('RENAME', array($mb_name, $newmbname)) !== FALSE;
        if ($r) $this->deleteacl($newmbname, $this->admin);
        return $r;
    }

    public function select($mb_name)
    {
        if (!$this->valid_mailbox($mb_name)) return FALSE;
        return $this->run('SELECT', array($mb_name)) !== FALSE;
    }

    public function subscribe($mb_name)
    {
        if (!$this->valid_mailbox($mb_name)) return FALSE;
        return $this->run('SUBSCRIBE', array($mb_name)) !== FALSE;
    }

    /** Nombres de buzón que coinciden con LIST $reference $pattern, tal como los envía el servidor. */
    public function listmb($reference, $pattern)
    {
        $out = $this->run('LIST', array($reference, $pattern));
        if ($out === FALSE) return FALSE;
        $names = array();
        foreach ($out as $l) {
            if (!preg_match('/^\* LIST \([^)]*\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (.*)$/is', $l, $m)) continue;
            $n = $m[1];
            if (preg_match('/^\{\d+\}\r?\n(.*)$/s', $n, $mm)) $n = $mm[1];
            elseif (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"$/s', $n, $mm)) $n = stripcslashes($mm[1]);
            $names[] = $n;
        }
        return $names;
    }

    /** Heredado: nombres que coinciden con $pattern con "." mostrado como "/". */
    public function GetFolders($pattern)
    {
        $l = $this->listmb('', $pattern);
        if ($l === FALSE) return array();
        return array_map(function ($n) { return str_replace('.', '/', $n); }, $l);
    }

    /* ---------------------------------------------------------- ACL */

    public function setacl($mb_name, $user, $acl)
    {
        if (!$this->valid_mailbox($mb_name)) return FALSE;
        if (!is_string($acl) || !preg_match('/^[a-z0-9]{1,32}$/D', $acl)) {
            $this->error_msg = 'invalid ACL rights';
            return FALSE;
        }
        if (!is_string($user) || $user === '') {
            $this->error_msg = 'invalid ACL identifier';
            return FALSE;
        }
        return $this->run('SETACL', array($mb_name, $user, $acl)) !== FALSE;
    }

    public function deleteacl($mb_name, $user)
    {
        if (!$this->valid_mailbox($mb_name) || !is_string($user) || $user === '') return FALSE;
        return $this->run('DELETEACL', array($mb_name, $user)) !== FALSE;
    }

    /** array(identificador => derechos) del buzón. */
    public function getacl($mb_name)
    {
        $ret = array();
        if (!$this->valid_mailbox($mb_name)) return $ret;
        $out = $this->run('GETACL', array($mb_name));
        if (!is_array($out)) return $ret;
        foreach ($out as $l) {
            if (strpos($l, '* ACL ') !== 0) continue;
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/', substr($l, 6), $mm, PREG_SET_ORDER);
            $tok = array();
            foreach ($mm as $t) $tok[] = (isset($t[2]) && $t[2] !== '') ? $t[2] : stripcslashes($t[1]);
            for ($i = 1; $i + 1 < count($tok); $i += 2) $ret[$tok[$i]] = $tok[$i + 1];
        }
        return $ret;
    }

    /* ---------------------------------------------------------- messages */

    /** UIDs del buzón seleccionado con fecha interna anterior a $date (dd-Mon-yyyy). */
    public function search_before($date)
    {
        if (!is_string($date) ||
            !preg_match('/^[0-9]{1,2}-(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)-[0-9]{4}$/D', $date)) {
            $this->error_msg = 'invalid search date';
            return FALSE;
        }
        $out = $this->run('UID', array(array('raw' => "SEARCH BEFORE $date")));
        if ($out === FALSE) return FALSE;
        $uids = array();
        foreach ($out as $l) {
            if (preg_match('/^\* SEARCH((?: \d+)*)\s*$/i', $l, $m))
                foreach (preg_split('/ +/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $u) $uids[] = (int)$u;
        }
        return $uids;
    }

    /** Marca exactamente estos UIDs como \Deleted en el buzón seleccionado. */
    public function store_deleted(array $uids)
    {
        foreach ($uids as $u) {
            if (!(is_int($u) && $u > 0) && !(is_string($u) && preg_match('/^[1-9][0-9]{0,9}$/D', $u))) {
                $this->error_msg = 'invalid message UID';
                return FALSE;
            }
        }
        foreach (array_chunk($uids, 500) as $chunk) {
            if ($this->run('UID', array(array('raw' => 'STORE '.implode(',', $chunk).' +FLAGS.SILENT (\\Deleted)'))) === FALSE)
                return FALSE;
        }
        return TRUE;
    }

    public function expunge()
    {
        return $this->run('EXPUNGE', array()) !== FALSE;
    }
}

/**
 * Ajustes de conexión de admin para el servidor Cyrus local, contraseña tomada de
 * cyrususerpwd en /etc/tlania.conf (legible por root). NULL cuando falta el archivo o
 * la clave: no hay contraseña por defecto.
 */
function cyradm_load_config($path = '/etc/tlania.conf')
{
    $lines = is_file($path) ? @file($path) : FALSE;
    if (!is_array($lines)) return NULL;
    foreach ($lines as $s) {
        if (preg_match('/^cyrususerpwd\s*=\s*(.+)$/', trim($s), $m)) {
            return array('HOST' => 'localhost', 'PORT' => 143, 'ADMIN' => 'cyrus', 'PASS' => $m[1]);
        }
    }
    return NULL;
}
