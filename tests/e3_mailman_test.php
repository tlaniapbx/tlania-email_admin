<?php
/*
 * mailman_config helper (D4): Mailman is not packaged for EL10, so every
 * verb refuses with exit code 2 and a clear message, writes nothing and
 * runs no program. Unknown verbs keep exit code 1.
 * Run: php tests/e3_mailman_test.php   (exit 1 on any failure)
 */
require __DIR__.'/e3_lib.inc.php';

$src = file_get_contents("$PRIV/mailman_config");
foreach (array('/etc/aliases', '/etc/postfix/virtual', '/tmp/', 'exec(', 'system(', 'file_put_contents', 'fopen', 'newaliases', 'postmap') as $s)
    check(strpos($src, $s) === FALSE, "helper source has no $s");

$verbs = array(
    'list_lists'         => array(),
    'newlist'            => array('sales', 'admin@example.com', 'secret', 'example.com'),
    'virtual_aliases'    => array('sales', 'example.com'),
    'add_members'        => array("a@example.com\nb@example.com", 'sales'),
    'remove_list'        => array('sales', 'example.com'),
    'remove_members'     => array('a@example.com', 'sales'),
    'check_postfix_file' => array(),
);
$before = e3_tree($E3_TMP);
foreach ($verbs as $verb => $args) {
    e3_reset_calls();
    list($rc, $out, $err) = run_helper('mailman_config', 'mm_main', array_merge(array($verb), $args), array());
    check($rc === 2, "$verb exits 2 (rc=$rc)");
    check(strpos($err, 'mailing lists are not available on this system') !== FALSE, "$verb explains that mailing lists are not available");
    check(strpos($err, 'PHPWARN') === FALSE, "$verb raises no PHP warning");
}
check(e3_tree($E3_TMP) === $before, 'no file written by any verb');
list($rc, $out, $err) = run_helper('mailman_config', 'mm_main', array('bogus'), array());
check($rc === 1 && strpos($err, 'usage') !== FALSE, 'unknown verb exits 1 with usage');
list($rc) = run_helper('mailman_config', 'mm_main', array(), array());
check($rc === 1, 'missing verb exits 1');

finish();
