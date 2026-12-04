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
 * tlania_webmail: complemento de Roundcube de Tlania para el Webmail (Correo Electrónico > Webmail).
 * - Sobre el formulario de acceso explica que se entra con la cuenta de correo, no con el usuario de la
 *   consola (QA-022).
 * - Carga tlania_webmail.css (colores de Tlania sobre el tema Elastic, claro y oscuro) y tlania_webmail.js
 *   (sigue el tema claro u oscuro de la consola que incrusta el Webmail).
 * No modifica archivos de Roundcube; tlania-webmail-config lo habilita cuando está instalado.
 */
class tlania_webmail extends rcube_plugin
{
    function init()
    {
        $this->add_texts('localization/');
        $this->include_stylesheet('tlania_webmail.css');
        $this->include_script('tlania_webmail.js');
        $this->add_hook('template_object_loginform', array($this, 'login_notice'));
    }

    /* Aviso antes del formulario de acceso */
    function login_notice($args)
    {
        $args['content'] = '<p class="tlania-login-notice">'
            .htmlspecialchars($this->gettext('login_notice'), ENT_QUOTES, 'UTF-8').'</p>'.$args['content'];
        return $args;
    }
}
