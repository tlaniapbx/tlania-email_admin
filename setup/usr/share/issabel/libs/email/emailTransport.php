<?php
/*
 * Line transport shared by the root IMAP (cyradm.php) and ManageSieve
 * (sieve-php.lib.php) clients. The TCP implementation is the default; the
 * test suite injects a scripted object with the same methods.
 *
 * Installed root-owned 0644 as /usr/share/issabel/libs/email/emailTransport.php.
 */

interface email_transport
{
    /** Connect; FALSE on failure (reason in lastError()). */
    public function open($host, $port, $timeout);
    /** Write all of $data; FALSE on failure. */
    public function write($data);
    /** One line including its "\n", or FALSE on EOF/error. */
    public function readLine();
    /** Up to $n bytes, or FALSE on EOF/error. */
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

    /** Underlying stream (legacy callers that write to $sieve->fp). */
    public function stream()
    {
        return $this->fp;
    }
}
