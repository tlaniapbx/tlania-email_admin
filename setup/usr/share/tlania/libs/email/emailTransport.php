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
 * Transporte de líneas compartido por los clientes IMAP root (cyradm.php) y ManageSieve
 * (sieve-php.lib.php). La implementación TCP es la predeterminada; la
 * suite de pruebas inyecta un objeto guionado con los mismos métodos.
 *
 * Instalado con dueño root 0644 como /usr/share/tlania/libs/email/emailTransport.php.
 */

interface email_transport
{
    /** Conecta; FALSE si falla (motivo en lastError()). */
    public function open($host, $port, $timeout);
    /** Escribe todo $data; FALSE si falla. */
    public function write($data);
    /** Una línea incluyendo su "\n", o FALSE ante EOF/error. */
    public function readLine();
    /** Hasta $n bytes, o FALSE ante EOF/error. */
    public function read($n);
    public function close();
    public function lastError();
}

class email_socket_transport implements email_transport
{
    private $fp = NULL;
    private $error = '';

    public function open($host, $port, $timeout)
    {
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, (int)$port, $errno, $errstr, $timeout);
        if ($fp === FALSE) {
            $this->error = "cannot connect to $host:$port ($errno: $errstr)";
            return FALSE;
        }
        stream_set_timeout($fp, (int)$timeout);
        $this->fp = $fp;
        return TRUE;
    }

    public function write($data)
    {
        if (!is_resource($this->fp)) return FALSE;
        $len = strlen($data);
        $done = 0;
        while ($done < $len) {
            $r = @fwrite($this->fp, substr($data, $done));
            if ($r === FALSE || $r === 0) {
                $this->error = 'write to server failed';
                return FALSE;
            }
            $done += $r;
        }
        return TRUE;
    }

    public function readLine()
    {
        if (!is_resource($this->fp)) return FALSE;
        $l = @fgets($this->fp);
        if ($l === FALSE) $this->error = 'no answer from server';
        return $l;
    }

    public function read($n)
    {
        if (!is_resource($this->fp) || $n <= 0) return FALSE;
        $buf = '';
        while (strlen($buf) < $n) {
            $r = @fread($this->fp, $n - strlen($buf));
            if ($r === FALSE || $r === '') {
                $this->error = 'short read from server';
                return ($buf === '') ? FALSE : $buf;
            }
            $buf .= $r;
        }
        return $buf;
    }

    public function close()
    {
        if (is_resource($this->fp)) @fclose($this->fp);
        $this->fp = NULL;
    }

    public function lastError()
    {
        return $this->error;
    }

    /** Stream subyacente (llamadores heredados que escriben en $sieve->fp). */
    public function stream()
    {
        return $this->fp;
    }
}
