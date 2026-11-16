<?php
/*
 * Shared helpers for the e2_* tests (root email libraries, the
 * email_account/spamconfig/vacationconfig helpers and the root crons).
 * Plain PHP CLI: no root, network, docker or real mail stack needed.
 *
 * Helpers and scripts run in a child PHP process through a runner that sets
 * $GLOBALS['ISSABEL_PRIV_PATHS'] (files under a scratch root, stubbed
 * programs, 'email_lib_dir' = the repository copy of the root libraries),
 * includes the file (its main is guarded) and calls its main function. Stubbed programs log argv and stdin (JSON, one call per line)
 * and answer from a fixture map keyed by "basename arg1 arg2 ...".
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = getenv('E2_TEST_ROOT') ? rtrim(getenv('E2_TEST_ROOT'), '/') : dirname(__DIR__);
$PRIV = "$ROOT/setup/usr/share/issabel/privileged";
$LIBDIR = "$ROOT/setup/usr/share/issabel/libs/email";
$SCRIPTS = "$ROOT/setup/usr/share/issabel/email";
$failures = 0;
$passes = 0;

function check($cond, $name)
{
    global $failures, $passes;
    if ($cond) { $passes++; echo "PASS: $name\n"; }
    else { $failures++; echo "FAIL: $name\n"; }
}

function finish()
{
    global $failures, $passes, $tmp;
    if (isset($tmp)) e2_rrmdir($tmp);
    echo "\n$passes passed, $failures failed\n";
    exit($failures > 0 ? 1 : 0);
}

function e2_rrmdir($d)
{
    if (!is_dir($d) || is_link($d)) return;
    foreach (scandir($d) as $f) {
        if ($f == '.' || $f == '..') continue;
        $p = "$d/$f";
        (is_dir($p) && !is_link($p)) ? e2_rrmdir($p) : unlink($p);
    }
    rmdir($d);
}

/** Create the scratch directory (outside the repository) with stubs. */
function e2_setup(array $stubs)
{
    global $tmp;
    $tmp = rtrim(sys_get_temp_dir(), '/').'/issabel-email-e2-'.getmypid().'-'.bin2hex(random_bytes(3));
    mkdir("$tmp/bin", 0700, TRUE);
    $stub = <<<'STUB'
<?php
$args = array_slice($argv, 1);
$args[0] = basename($args[0]);
$in = stream_get_contents(STDIN);
file_put_contents(getenv('STUB_LOG'), json_encode(array('argv' => $args, 'stdin' => $in))."\n", FILE_APPEND);
$fx = json_decode((string)@file_get_contents(getenv('STUB_FIXTURES')), TRUE);
$key = implode(' ', $args);
if (is_array($fx) && isset($fx[$key])) {
    $r = $fx[$key];
    if (is_string($r)) $r = array('out' => $r);
    if (isset($r['out'])) echo $r['out'];
    if (isset($r['err'])) fwrite(STDERR, $r['err']);
    exit(isset($r['rc']) ? (int)$r['rc'] : 0);
}
exit(0);
STUB;
    file_put_contents("$tmp/stub.php", $stub);
    foreach ($stubs as $c) {
        file_put_contents("$tmp/bin/$c", "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' '.
            escapeshellarg("$tmp/stub.php")." \"\$0\" \"\$@\"\n");
        chmod("$tmp/bin/$c", 0755);
    }
    putenv("STUB_LOG=$tmp/calls.log");
    putenv("STUB_FIXTURES=$tmp/fixtures.json");
    putenv("E2_NET_LOG=$tmp/net.log");
    putenv("E2_NET_FIXTURES=$tmp/net.json");

    $runner = <<<'RUNNER'
<?php
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return FALSE;
    fwrite(STDERR, "PHPWARN: $str at $file:$line\n");
    return FALSE;
});
$spec = json_decode(getenv('RUN_SPEC'), TRUE);
$GLOBALS['ISSABEL_PRIV_PATHS'] = array_merge(array('email_lib_dir' => $spec['libdir']), $spec['paths']);
$argv = $spec['argv'];
$_SERVER['argv'] = $argv;
$argc = count($argv);
if (!empty($spec['preload'])) require $spec['preload'];
ob_start();
require $spec['helper'];
ob_end_clean();
if (!function_exists($spec['main'])) {
    fwrite(STDERR, "no {$spec['main']}() entry point\n");
    exit(99);
}
$f = $spec['main'];
exit($f($argv));
RUNNER;
    file_put_contents("$tmp/runner.php", $runner);
    return $tmp;
}

function fixtures(array $fx)
{
    global $tmp;
    file_put_contents("$tmp/fixtures.json", json_encode($fx));
    @unlink("$tmp/calls.log");
}

function calls()
{
    global $tmp;
    $r = array();
    if (!file_exists("$tmp/calls.log")) return $r;
    foreach (file("$tmp/calls.log") as $l) $r[] = json_decode($l, TRUE);
    return $r;
}

function call_argvs()
{
    return array_map(function ($c) { return implode(' ', $c['argv']); }, calls());
}

/**
 * Run $file (helper or script) calling $main($argv). Returns
 * array(rc, stdout, stderr).
 */
function run_file($file, $main, array $argv, array $paths, $stdin = '', array $extra = array())
{
    global $tmp, $LIBDIR;
    $spec = array_merge(array(
        'helper' => $file, 'main' => $main, 'libdir' => $LIBDIR,
        'argv' => array_merge(array(basename($file)), $argv), 'paths' => $paths,
    ), $extra);
    $env = getenv();
    $env['RUN_SPEC'] = json_encode($spec);
    $pipes = NULL;
    $p = proc_open(array(PHP_BINARY, "$tmp/runner.php"), array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $pipes, NULL, $env);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($p);
    return array($rc, $out, $err);
}

/** Scripted IMAP/ManageSieve transport for the libraries (no socket). */
class e2_fake_transport
{
    public $written = '';
    public $responses;
    public $openOk;
    public $opened = FALSE;
    private $buffer = '';

    /**
     * $responses: list of server chunks; each chunk is released to the
     * reader after the client wrote one more line (the first is the
     * greeting). A chunk may contain "{TAG}", replaced by the tag of the
     * last command written.
     */
    function __construct(array $responses, $openOk = TRUE)
    {
        $this->responses = $responses;
        $this->openOk = $openOk;
    }
    function open($host, $port, $timeout)
    {
        if (!$this->openOk) return FALSE;
        $this->opened = TRUE;
        $this->release();
        return TRUE;
    }
    function lastError() { return 'connection refused (fake)'; }
    private function release()
    {
        if (count($this->responses) > 0) {
            $chunk = array_shift($this->responses);
            $tag = '';
            if (preg_match_all('/(?:^|\n)(A\d+) /', $this->written, $m)) $tag = end($m[1]);
            $this->buffer .= str_replace('{TAG}', $tag, $chunk);
        }
    }
    function write($data)
    {
        $this->written .= $data;
        if (substr($data, -2) == "\r\n") $this->release();
        return TRUE;
    }
    function readLine()
    {
        if ($this->buffer === '') return FALSE;
        $p = strpos($this->buffer, "\n");
        if ($p === FALSE) { $l = $this->buffer; $this->buffer = ''; return $l; }
        $l = substr($this->buffer, 0, $p + 1);
        $this->buffer = substr($this->buffer, $p + 1);
        return $l;
    }
    function read($n)
    {
        if ($this->buffer === '') return FALSE;
        $l = substr($this->buffer, 0, $n);
        $this->buffer = substr($this->buffer, strlen($l));
        return $l;
    }
    function close() { $this->opened = FALSE; }
}

/**
 * Auto-answering IMAP/ManageSieve fake for helpers run in a child process
 * (factory named by the 'imap_transport_factory' / 'sieve_transport_factory'
 * path keys). Every line the client writes is appended to $E2_NET_LOG; a
 * tagged IMAP command gets "TAG OK", a synchronizing literal "+ go", and
 * the ManageSieve commands "OK"; literals are kept inline in the logged
 * command. E2_NET_FIXTURES (JSON
 * {"regex": "untagged lines"}) adds untagged lines before the OK, or
 * "NO:" to answer NO.
 */
class e2_auto_transport
{
    private $buffer = '';
    private $in = '';
    private $cmd = '';
    private $literal = -1;
    private $sieve;
    function __construct($sieve) { $this->sieve = $sieve; }
    function open($host, $port, $timeout)
    {
        $this->log("OPEN $host:$port");
        $this->buffer = $this->sieve
            ? "\"IMPLEMENTATION\" \"fake\"\r\n\"SASL\" \"PLAIN\"\r\n\"SIEVE\" \"fileinto vacation\"\r\nOK\r\n"
            : "* OK fake IMAP\r\n";
        return TRUE;
    }
    function lastError() { return 'fake'; }
    private function log($l)
    {
        file_put_contents(getenv('E2_NET_LOG'), json_encode($l)."\n", FILE_APPEND);
    }
    function write($data)
    {
        $this->in .= $data;
        for (;;) {
            if ($this->literal >= 0) {
                if (strlen($this->in) < $this->literal) return TRUE;
                $this->cmd .= substr($this->in, 0, $this->literal);
                $this->in = substr($this->in, $this->literal);
                $this->literal = -1;
                continue;
            }
            $p = strpos($this->in, "\r\n");
            if ($p === FALSE) return TRUE;
            $line = substr($this->in, 0, $p);
            $this->in = substr($this->in, $p + 2);
            $this->cmd .= $line;
            if (preg_match('/\{(\d+)(\+?)\}$/', $line, $m)) {
                $this->cmd .= "\r\n";
                $this->literal = (int)$m[1];
                if ($m[2] == '' && !$this->sieve) $this->buffer .= "+ go\r\n";
                continue;
            }
            $this->answer($this->cmd);
            $this->cmd = '';
        }
    }
    private function answer($cmd)
    {
        $this->log($cmd);
        $fx = json_decode((string)@file_get_contents(getenv('E2_NET_FIXTURES')), TRUE);
        $extra = '';
        $no = FALSE;
        if (is_array($fx)) foreach ($fx as $re => $resp) {
            if (preg_match($re, $cmd)) {
                if (strpos($resp, 'NO:') === 0) $no = substr($resp, 3);
                else $extra .= $resp;
            }
        }
        if ($this->sieve) {
            $this->buffer .= $extra.($no !== FALSE ? "NO \"$no\"\r\n" : "OK\r\n");
            return;
        }
        $tag = strtok($cmd, ' ');
        $this->buffer .= $extra."$tag ".($no !== FALSE ? "NO $no" : 'OK done')."\r\n";
    }
    function readLine()
    {
        if ($this->buffer === '') return FALSE;
        $p = strpos($this->buffer, "\n");
        $l = ($p === FALSE) ? $this->buffer : substr($this->buffer, 0, $p + 1);
        $this->buffer = substr($this->buffer, strlen($l));
        return $l;
    }
    function read($n)
    {
        $l = substr($this->buffer, 0, $n);
        $this->buffer = substr($this->buffer, strlen($l));
        return ($l === '') ? FALSE : $l;
    }
    function close() { $this->log('CLOSE'); }
}
function e2_imap_factory() { return new e2_auto_transport(FALSE); }
function e2_sieve_factory() { return new e2_auto_transport(TRUE); }

/** Commands the fake server received, one string per command. */
function net_cmds()
{
    global $tmp;
    if (!file_exists("$tmp/net.log")) return array();
    return array_map(function ($l) { return json_decode($l, TRUE); }, file("$tmp/net.log"));
}
function net_log()
{
    return implode("\n", net_cmds());
}
function net_fixtures(array $fx)
{
    global $tmp;
    file_put_contents("$tmp/net.json", json_encode($fx));
    @unlink("$tmp/net.log");
}
