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
/* Gráficas de correo entrante (Chart.js 4, libs/js/chart.js). La página define
 * emailStatsCharts = [{id, title, label, color, labels, values, has_data, empty_text}]
 * (por hora, día y mes) y emailStatsNothing, el texto que se muestra en lugar de
 * una gráfica con menos de dos muestras. */
function emailStatsDrawCharts(charts, nothingText) {
    if (typeof Chart === 'undefined' || !charts || typeof charts.length === 'undefined') return [];
    var drawn = [];
    for (var i = 0; i < charts.length; i++) {
        var c = charts[i];
        var canvas = document.getElementById('email_stats_chart_' + c.id);
        if (!canvas) continue;
        if (!c.has_data) {
            var box = canvas.parentNode;
            box.style.height = 'auto';
            box.innerHTML = '';
            var title = document.createElement('p');
            title.style.textAlign = 'center';
            title.style.fontWeight = 'bold';
            title.textContent = c.title;
            var msg = document.createElement('p');
            msg.style.textAlign = 'center';
            msg.textContent = c.empty_text || nothingText;
            box.appendChild(title);
            box.appendChild(msg);
            continue;
        }
        drawn.push(new Chart(canvas, {
            type: 'line',
            data: {
                labels: c.labels,
                datasets: [{
                    label: c.label,
                    data: c.values,
                    borderColor: c.color,
                    backgroundColor: c.color,
                    borderWidth: 1,
                    pointRadius: 0,
                    stepped: true,
                    fill: false
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                plugins: {
                    title: { display: true, text: c.title },
                    legend: { position: 'right' }
                },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } }
                }
            }
        }));
    }
    return drawn;
}

if (typeof $ !== 'undefined') {
    $(document).ready(function () {
        if (typeof emailStatsCharts !== 'undefined')
            emailStatsDrawCharts(emailStatsCharts, emailStatsNothing);
    });
}
