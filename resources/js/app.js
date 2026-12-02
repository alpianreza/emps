import './bootstrap';
import Chart from 'chart.js/auto';

window.Chart = Chart;

window.mountEpmsChart = function (canvas, config) {
    if (!canvas || !window.Chart) {
        return null;
    }

    const existing = window.Chart.getChart(canvas);
    if (existing) {
        existing.destroy();
    }

    return new window.Chart(canvas, config);
};
