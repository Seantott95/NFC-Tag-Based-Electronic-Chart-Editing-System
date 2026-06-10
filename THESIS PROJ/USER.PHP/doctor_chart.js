/**
 * Initializes and renders a Chart.js line chart for vital signs on the Doctor Dashboard.
 * Assumes Chart.js library is already included in the HTML.
 *
 * @param {Array} vitalSignsData Array of vital sign record objects fetched from PHP.
 */
function setupVitalsChartDoctor(vitalSignsData) {
    const ctx = document.getElementById('vitalsChartDoctor'); // Use unique ID for doctor chart
    if (!ctx) {
        console.error("Canvas element with ID 'vitalsChartDoctor' not found.");
        return;
    }
     if (!Array.isArray(vitalSignsData)) {
         console.error("Invalid vitalSignsData provided to doctor chart setup.");
         return;
    }

    // Prepare data (reverse for time order)
    const labels = vitalSignsData.slice().reverse().map(vital =>
        new Date(vital.recorded_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
    );
    const heartRates = vitalSignsData.slice().reverse().map(vital => vital.heart_rate || null);
    const temperatures = vitalSignsData.slice().reverse().map(vital => vital.temperature || null);
    const respiratoryRates = vitalSignsData.slice().reverse().map(vital => vital.respiratory_rate || null); // Example: Add RR

    // Destroy previous chart instance if exists
    let existingChart = Chart.getChart(ctx);
    if (existingChart) {
        existingChart.destroy();
    }

    // Create the chart
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Heart Rate (bpm)',
                    data: heartRates,
                    borderColor: 'rgb(255, 99, 132)', // Red
                    yAxisID: 'y',
                    tension: 0.1, spanGaps: true
                },
                 {
                    label: 'Temperature (°C)',
                    data: temperatures,
                    borderColor: 'rgb(54, 162, 235)', // Blue
                    yAxisID: 'y1',
                    tension: 0.1, spanGaps: true
                },
                 {
                    label: 'Resp Rate (br/min)',
                    data: respiratoryRates,
                    borderColor: 'rgb(75, 192, 192)', // Teal
                    yAxisID: 'y', // Can share Y axis with HR if scale is similar enough, or add y2
                    tension: 0.1, spanGaps: true, hidden: true // Optionally hide by default
                }
            ]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
             interaction: { mode: 'index', intersect: false, },
            plugins: { title: { display: true, text: 'Recent Vital Signs Trend' }, tooltip: { mode: 'index', intersect: false } },
            scales: {
                x: { display: true, title: { display: true, text: 'Time Recorded' } },
                y: { type: 'linear', display: true, position: 'left', title: { display: true, text: 'HR / Resp Rate' } },
                y1: { type: 'linear', display: true, position: 'right', title: { display: true, text: 'Temperature (°C)' }, grid: { drawOnChartArea: false, }, }
                // Add more axes (y2, y3...) if needed for different scales (e.g., SpO2 %)
            }
        }
    });
}
