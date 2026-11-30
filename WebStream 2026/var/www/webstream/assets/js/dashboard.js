(function(){
    'use strict';

    if (typeof Chart === 'undefined'){
        return;
    }

    Chart.defaults.color = '#9a9fad';
    Chart.defaults.borderColor = 'rgba(255,255,255,.055)';
    Chart.defaults.font.family = 'Inter, Arial, sans-serif';
    Chart.defaults.font.size = 8;

    const metrics = window.WEBSTREAM_METRICS || {};
    const pastLabels = Array.isArray(metrics.past_labels) ? metrics.past_labels : [];
    const futureLabels = Array.isArray(metrics.future_labels) ? metrics.future_labels : [];

    function makeChart(id, datasets, labels){
        const canvas = document.getElementById(id);
        if (!canvas) return;

        new Chart(canvas, {
            type: 'line',
            data: {
                labels,
                datasets
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: {
                    intersect: false,
                    mode: 'index'
                },
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        backgroundColor: '#1a1d24',
                        borderColor: '#2b303a',
                        borderWidth: 1,
                        titleColor: '#fff',
                        bodyColor: '#ccd0d8',
                        displayColors: true
                    }
                },
                scales: {
                    x: {
                        grid: {
                            display: false
                        },
                        ticks: {
                            maxRotation: 0,
                            autoSkip: false,
                            color: '#8c9cb7',
                            font: {size: 8}
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: {
                            color: 'rgba(255,255,255,.055)',
                            borderDash: [4,4]
                        },
                        ticks: {
                            color: '#8c9cb7',
                            font: {size: 8}
                        }
                    }
                },
                elements: {
                    point: {
                        radius: 0,
                        hoverRadius: 3
                    },
                    line: {
                        borderWidth: 3,
                        tension: .38
                    }
                }
            }
        });
    }

    makeChart('newClientsChart', [
        {
            data: [],
            borderColor: '#0ea5f5',
            backgroundColor: 'rgba(14,165,245,.16)',
            fill: false
        },
        {
            data: [],
            borderColor: '#9da1ad',
            backgroundColor: 'rgba(157,161,173,.15)',
            fill: false
        }
    ], pastLabels);

    makeChart('newResellersChart', [
        {
            data: [],
            borderColor: '#0ea5f5',
            backgroundColor: 'rgba(14,165,245,.15)',
            fill: true
        },
        {
            data: [],
            borderColor: '#9da1ad',
            backgroundColor: 'rgba(157,161,173,.15)',
            fill: true
        }
    ], pastLabels);

    makeChart('revenueForecastChart', [
        {
            data: [],
            borderColor: '#55d8a1',
            backgroundColor: 'rgba(85,216,161,.12)',
            fill: false
        },
        {
            data: [],
            borderColor: '#9da1ad',
            backgroundColor: 'rgba(157,161,173,.10)',
            fill: false
        }
    ], pastLabels);

    makeChart('expiringChart', [
        {
            data: Array.isArray(metrics.expiry_chart) ? metrics.expiry_chart : [],
            borderColor: '#d3a600',
            backgroundColor: 'rgba(211,166,0,.30)',
            fill: true
        }
    ], futureLabels);

    makeChart('monthlyChart', [
        {
            data: Array.isArray(metrics.new_chart) ? metrics.new_chart : [],
            borderColor: '#52d899',
            backgroundColor: 'rgba(82,216,153,.25)',
            fill: true
        },
        {
            data: Array.isArray(metrics.inactive_chart) ? metrics.inactive_chart : [],
            borderColor: '#ff426f',
            backgroundColor: 'rgba(255,66,111,.10)',
            fill: false
        }
    ], pastLabels);

    makeChart('creditsChart', [
        {
            data: Array.isArray(metrics.credits_chart) ? metrics.credits_chart : [],
            borderColor: '#ff426f',
            backgroundColor: 'rgba(255,66,111,.16)',
            fill: true
        },
        {
            data: [],
            borderColor: '#9da1ad',
            backgroundColor: 'rgba(157,161,173,.10)',
            fill: false
        }
    ], pastLabels);

    makeChart('revenueZeroChart', [
        {
            data: [],
            borderColor: '#ff426f',
            backgroundColor: 'rgba(255,66,111,.10)',
            fill: false
        },
        {
            data: [],
            borderColor: '#9da1ad',
            backgroundColor: 'rgba(157,161,173,.10)',
            fill: false
        }
    ], pastLabels);
})();
