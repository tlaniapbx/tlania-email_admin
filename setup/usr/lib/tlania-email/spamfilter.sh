#!/bin/bash
# Filtro de contenido de Postfix (servicio pipe "spamfilter" de master.cf escrito por el
# helper spamconfig, se ejecuta como el usuario spamfilter): pasa el mensaje por
# spamc y lo reinyecta con sendmail. spamassassin es opcional (Recommends):
# sin spamc el mensaje se entrega sin cambios en lugar de perderse.
if [ -x /usr/bin/spamc ]; then
    /usr/bin/spamc | /usr/sbin/sendmail -i "$@"
    exit $?
fi
exec /usr/sbin/sendmail -i "$@"
