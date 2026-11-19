<?php
/* Checks for setup/installer.php (email.db upkeep through PDO, idempotent).
 * Usage: php tests/e1_installer_test.php   (exits 1 on any FAIL) */

$fails = 0;
function t($desc, $ok) { global $fails; echo ($ok ? 'PASS' : 'FAIL').": $desc\n"; if (!$ok) $fails++; }

$installer = dirname(__DIR__).'/setup/installer.php';
$src = file_get_contents($installer);
t('installer.php: no shell functions or backticks',
    !preg_match('/(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen|proc_open)\s*\(|`/', str_replace('->exec(', '->X(', $src)));
t('installer.php: no /tmp/new_module', strpos($src, '/tmp') === FALSE);
t('installer.php: no mv/chown', !preg_match('/\b(mv|chown)\s/', $src));
t('installer.php: refuses root', strpos($src, 'posix_geteuid() === 0') !== FALSE);

require_once $installer;
t('emailInstall() defined', function_exists('emailInstall'));
if (!function_exists('emailInstall')) { echo "\n$fails check(s) failed\n"; exit(1); }

$dir = sys_get_temp_dir().'/e1_installer_'.getmypid();
@mkdir($dir, 0700);
$schemaColumns = function ($db, $table) {
    return array_map(function ($c) { return $c['name']; },
        $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC));
};

// 1. Missing database: reported, exit status false
fwrite(STDERR, "(expected error follows)\n");
t('missing email.db returns FALSE', emailInstall($dir) === FALSE);

// 2. Old release database: only the install schema, rows kept
$db = new PDO("sqlite:$dir/email.db");
$db->exec(file_get_contents(dirname(__DIR__).'/setup/db/install/email/1_schema.sql'));
$db->exec("INSERT INTO domain (domain_name) VALUES ('example.com')");
$db->exec("INSERT INTO member_list (mailmember, id_emaillist) VALUES ('a@example.com', 1)");
$db->exec("INSERT INTO accountuser (username, password, id_domain, quota) VALUES ('john@example.com', 'Cl3arText', 1, 100)");
$db->exec("INSERT INTO email_relay (name, value) VALUES ('user', 'bob@example.com'), ('password', 'Rel4yPw')");
$db = NULL;
t('old database upgraded', emailInstall($dir) === TRUE);
$db = new PDO("sqlite:$dir/email.db");
t('member_list.namemember added', in_array('namemember', $schemaColumns($db, 'member_list')));
t('messages_vacations created with ini_date/end_date',
    count(array_intersect(array('account', 'ini_date', 'end_date'), $schemaColumns($db, 'messages_vacations'))) == 3);
t('statistics created', in_array('unix_time', $schemaColumns($db, 'statistics')));
t('domain row kept', $db->query("SELECT domain_name FROM domain")->fetchColumn() === 'example.com');
t('member_list row kept', $db->query("SELECT mailmember FROM member_list")->fetchColumn() === 'a@example.com');
t('plaintext mailbox password copies removed, account kept',
    $db->query("SELECT username || '|' || password FROM accountuser")->fetchColumn() === 'john@example.com|');
t('remote SMTP password copy removed, user kept',
    $db->query("SELECT group_concat(name || '=' || value, ',') FROM email_relay")->fetchColumn() === 'user=bob@example.com,password=');
$db = NULL;

// 3. Idempotent: a second run succeeds and changes nothing
$before = md5_file("$dir/email.db");
t('second run succeeds', emailInstall($dir) === TRUE);
t('second run leaves email.db unchanged', md5_file("$dir/email.db") === $before);

// 4. Current release database (install schema + every version_sql update)
unlink("$dir/email.db");
$db = new PDO("sqlite:$dir/email.db");
$db->exec(file_get_contents(dirname(__DIR__).'/setup/db/install/email/1_schema.sql'));
foreach (glob(dirname(__DIR__).'/setup/db/update/email/version_sql/*.sql') as $f) $db->exec(file_get_contents($f));
$db = NULL;
$before = md5_file("$dir/email.db");
t('current database: succeeds', emailInstall($dir) === TRUE);
t('current database: unchanged', md5_file("$dir/email.db") === $before);

unlink("$dir/email.db");
rmdir($dir);
echo "\n".($fails ? "$fails check(s) failed\n" : "all checks passed\n");
exit($fails ? 1 : 0);
