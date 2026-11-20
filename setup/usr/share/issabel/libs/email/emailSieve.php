<?php
/*
 * Scripts Sieve gestionados por Issabel (antispam "scriptTest.sieve" y
 * vacaciones "vacations.sieve") y las operaciones por cuenta sobre ellos,
 * compartidos por spamconfig y el cron disable_vacations.
 *
 * Instalado con dueño root 0644 como /usr/share/issabel/libs/email/emailSieve.php.
 * El texto del usuario (asunto y cuerpo de vacaciones) se escapa como cadenas entre comillas de sieve,
 * de modo que nunca puede cerrar la cadena y agregar comandos sieve.
 */

require_once __DIR__.'/emailHelper.php';

define('EMAIL_SIEVE_ANTISPAM', 'scriptTest.sieve');
define('EMAIL_SIEVE_VACATION', 'vacations.sieve');

/** Cuerpo de cadena entre comillas de sieve: barra invertida y comillas dobles escapadas. */
function email_sieve_escape($s)
{
    return str_replace(array('\\', '"'), array('\\\\', '\\"'), (string)$s);
}

function email_sieve_antispam_script()
{
    return <<<SCRIPT
require "fileinto";
if exists "X-Spam-Flag" {
    if header :is "X-Spam-Flag" "YES" {
        fileinto "Spam";
        stop;
    }
}
if exists "X-Spam-Status" {
    if header :contains "X-Spam-Status" "Yes," {
        fileinto "Spam";
        stop;
    }
}
SCRIPT;
}

/**
 * Script de vacaciones; con $bAntispam las reglas antispam van primero. El
 * asunto es una línea (CR/LF pasan a espacios), el cuerpo conserva sus líneas.
 */
function email_sieve_vacation_script($subject, $body, $bAntispam)
{
    $head = $bAntispam
        ? str_replace('require "fileinto";', 'require ["fileinto","vacation"];', email_sieve_antispam_script())
        : 'require ["fileinto","vacation"];';
    $subject = email_sieve_escape(preg_replace('/[\r\n]+/', ' ', (string)$subject));
    $body = email_sieve_escape(str_replace("\r\n", "\n", (string)$body));
    return $head."\n".<<<SCRIPT

 vacation
        # Reply at most once a day to a same sender
        :days 1
        :subject "$subject"
        # Use 'mime' parameter to compose utf-8 message, you can use
        # Non-English characters in mail body.
        :mime
"MIME-Version: 1.0
Content-Type: text/plain; charset=utf-8
Content-Transfer-Encoding: 8bit

$body
";

SCRIPT;
}

/** Reemplaza {END_DATE} en el texto de vacaciones. */
function email_sieve_expand($text, $endDate)
{
    return str_replace('{END_DATE}', (string)$endDate, (string)$text);
}

/**
 * Scripts de la cuenta de la sesión: array('active' => nombre|NULL,
 * 'names' => lista). Una cuenta sin scripts da una lista vacía.
 */
function email_sieve_scripts($sieve)
{
    $r = array('active' => NULL, 'names' => array());
    if (!$sieve->sieve_listscripts()) return $r;
    foreach ($sieve->response as $k => $v) {
        if ($k === 'ACTIVE') $r['active'] = $v;
        $r['names'][] = $v;
    }
    return $r;
}

/** Sube y activa $name. */
function email_sieve_put_active($sieve, $name, $script, $email)
{
    if (!$sieve->sieve_sendscript($name, $script)) {
        fwrite(STDERR, "WARN: failed to upload $name for $email: {$sieve->error_raw}\n");
        return FALSE;
    }
    if (!$sieve->sieve_setactivescript($name)) {
        fwrite(STDERR, "WARN: failed to activate $name for $email: {$sieve->error_raw}\n");
        return FALSE;
    }
    return TRUE;
}
