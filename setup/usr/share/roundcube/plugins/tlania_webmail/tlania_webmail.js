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
 * Dentro de la consola de Tlania (Correo Electrónico > Webmail) el Webmail sigue el tema de la consola:
 * lee data-tlania-theme de la página que lo incrusta y pone o quita la clase dark-mode del tema Elastic,
 * también cuando el usuario cambia de tema. Fuera de la consola (/mail/ abierto directamente) no cambia nada.
 */
(function () {
    'use strict';
    function consoleRoot() {
        try {
            return (window.top !== window) ? window.top.document.documentElement : null;
        } catch (e) {
            return null;    // otra procedencia: sin acceso a la consola
        }
    }
    function apply() {
        var root = consoleRoot();
        var theme = root ? root.getAttribute('data-tlania-theme') : null;
        if (theme === 'dark' || theme === 'light')
            document.documentElement.classList.toggle('dark-mode', theme === 'dark');
    }
    apply();
    document.addEventListener('DOMContentLoaded', apply);
    window.addEventListener('load', apply);
    var root = consoleRoot();
    if (root && window.MutationObserver)
        new MutationObserver(apply).observe(root, {attributes: true, attributeFilter: ['data-tlania-theme']});
})();
