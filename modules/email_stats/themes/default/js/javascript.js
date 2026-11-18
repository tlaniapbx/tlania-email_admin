/* Incoming email charts (Chart.js 4, libs/js/chart.js). The page defines
 * emailStatsCharts = [{id, title, label, color, labels, values, has_data}]
 * (by hour, day and month) and emailStatsNothing, the text shown instead of
 * a chart with fewer than two samples. */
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
            msg.textContent = nothingText;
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
