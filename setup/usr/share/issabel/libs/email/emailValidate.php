<?php
/*
 * Shared input validators for the Issabel email helpers and modules (D8).
 * Installed root-owned 0644 as /usr/share/issabel/libs/email/emailValidate.php
 * and loaded by that absolute path from the root helpers, the root crons and
 * the web modules.
 *
 * Every function takes the raw value, returns TRUE only for a string that
 * matches the whole allowlist (anchored with /D, so a trailing newline never
 * passes) and FALSE for anything else, including non-strings. None of them
 * normalizes or trims: the caller passes exactly what will be written.
 */

/** DNS domain for a mail domain: lowercase LDH labels, at least two. */
function email_valid_domain($s)
{
    if (!is_string($s) || strlen($s) > 253) return FALSE;
    return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?+(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?+)++$/D', $s) === 1;
}

/**
 * Local part of a mailbox (without "@domain"): lowercase letters, digits,
 * single ".", "_" or "-" between them, optionally one trailing "_" or "-";
 * 1 to 64 characters.
 */
function email_valid_user($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 64) return FALSE;
    return preg_match('/^[a-z0-9]++(?:[._-][a-z0-9]++)*+[_-]?$/D', $s) === 1;
}

/** Quota in KiB: decimal integer without sign or leading zeros, 0..4294967295. */
function email_valid_quota($s)
{
    if (!is_string($s) || preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $s) !== 1) return FALSE;
    return (int)$s <= 4294967295;
}

/**
 * One Postfix mynetworks entry: IPv4 address or IPv4/prefix; IPv6 address
 * with an optional /prefix, bare or in brackets ("[::1]/128", the form
 * Postfix documents for mynetworks).
 */
function email_valid_network($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 64) return FALSE;
    if (preg_match('/^(\[)?([0-9A-Fa-f:.]+)(\])?(?:\/(0|[1-9][0-9]{0,2}))?$/D', $s, $m) !== 1) return FALSE;
    $bracket = ($m[1] === '[');
    if ($bracket !== (isset($m[3]) && $m[3] === ']')) return FALSE;
    $prefix = isset($m[4]) ? $m[4] : NULL;
    if (filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== FALSE) {
        if ($bracket) return FALSE;
        return is_null($prefix) || (int)$prefix <= 32;
    }
    if (filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== FALSE) {
        return is_null($prefix) || (int)$prefix <= 128;
    }
    return FALSE;
}

/**
 * Canonical Postfix form of a network accepted by email_valid_network():
 * IPv6 always in brackets ("[addr]" or "[addr]/prefix"), because Postfix
 * reads an unbracketed pattern containing ':' as a type:table lookup.
 * Returns NULL for an invalid network.
 */
function email_postfix_network($s)
{
    if (!email_valid_network($s)) return NULL;
    if (preg_match('/^\[?([0-9A-Fa-f:.]+)\]?(\/[0-9]+)?$/D', $s, $m) !== 1) return NULL;
    if (strpos($m[1], ':') === FALSE) return $s;
    return '['.strtolower($m[1]).']'.(isset($m[2]) ? $m[2] : '');
}

/**
 * Postfix relayhost: host or [host] with an optional :port (1-65535). The
 * host is a DNS name (case-insensitive, one label allowed), an IPv4 address,
 * or inside brackets "ipv6:ADDRESS".
 */
function email_valid_relayhost($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 270) return FALSE;
    if (preg_match('/^(?:\[([^\[\]]+)\]|([^\[\]:]+))(?::([1-9][0-9]{0,4}))?$/D', $s, $m) !== 1) return FALSE;
    if (isset($m[3]) && $m[3] !== '' && (int)$m[3] > 65535) return FALSE;
    $host = ($m[1] !== '') ? $m[1] : $m[2];
    if ($m[1] !== '' && stripos($host, 'ipv6:') === 0)
        return filter_var(substr($host, 5), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== FALSE;
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== FALSE) return TRUE;
    if (strlen($host) > 253) return FALSE;
    return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?+(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?+)*+$/D', $host) === 1;
}

/** Mailing list name: lowercase letters, digits, ".", "_", "-"; 1-64, starts alphanumeric. */
function email_valid_listname($s)
{
    if (!is_string($s)) return FALSE;
    return preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $s) === 1;
}

/**
 * One-line free text written into a configuration value (e.g. the
 * SpamAssassin rewrite_header Subject tag): valid UTF-8, 1-128 bytes, no
 * control characters (no CR, LF, TAB, NUL, DEL), not only spaces.
 */
function email_valid_header_text($s)
{
    if (!is_string($s) || $s === '' || strlen($s) > 128) return FALSE;
    if (preg_match('//u', $s) !== 1) return FALSE;
    if (preg_match('/[\x00-\x1f\x7f]/', $s)) return FALSE;
    return trim($s, ' ') !== '';
}
