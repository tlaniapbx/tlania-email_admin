#!/bin/bash
# Postfix content filter (master.cf "spamfilter" pipe written by the
# spamconfig helper, runs as user spamfilter): pass the message through
# spamc and reinject it with sendmail. spamassassin is optional (Recommends):
# without spamc the message is delivered unchanged instead of being lost.
if [ -x /usr/bin/spamc ]; then
    /usr/bin/spamc | /usr/sbin/sendmail -i "$@"
    exit $?
fi
exec /usr/sbin/sendmail -i "$@"
