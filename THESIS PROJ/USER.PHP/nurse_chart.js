/**
 * Initializes and renders a Chart.js line chart for vital signs.
 * Assumes Chart.js library is already included in the HTML.
 *
 * @param {Array} vitalSignsData Array of vital sign record objects fetched from PHP.
 * Each object should have at least 'recorded_at' and 'heart_rate'.
 */
function setupVitalsChart(vitalSignsData) {
    const ctx = document.getElementById('vitalsChart');
    if (!ctx) {
        console.error("Canvas element with ID 'vitalsChart' not found.");
        return;
    }
    if (!Array.isArray(vitalSignsData)) {
         console.error("Invalid vitalSignsData provided to chart setup.");
         return;
    }

    // Prepare data for the chart - reverse to show oldest first
    const labels = vitalSignsData.slice().reverse().map(vital =>
        new Date(vital.recorded_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) // Format time label
    );
    const heartRates = vitalSignsData.slice().reverse().map(vital => vital.heart_rate || null); // Use null for missing data
    const temperatures = vitalSignsData.slice().reverse().map(vital => vital.temperature || null);

    // Destroy previous chart instance if it exists to prevent conflicts on reload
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
                    backgroundColor: 'rgba(255, 99, 132, 0.5)',
                    yAxisID: 'y', // Assign to the left Y axis
                    tension: 0.1, // Slight curve
                    spanGaps: true // Connect points over nulls
                },
                 {
                    label: 'Temperature (°C)',
                    data: temperatures,
                    borderColor: 'rgb(54, 162, 235)', // Blue
                    backgroundColor: 'rgba(54, 162, 235, 0.5)',
                    yAxisID: 'y1', // Assign to the right Y axis
                    tension: 0.1,
                    spanGaps: true
                }
                // Add more datasets for other vitals (BP, RR, SpO2) if desired
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false, // Allow chart to fill container height
             interaction: {
                mode: 'index',
                intersect: false,
            },
            plugins: {
                 title: {
                    display: true,
                    text: 'Recent Vital Signs Trend'
                },
                tooltip: {
                    mode: 'index',
                    intersect: false
                }
            },
            scales: {
                x: {
                    display: true,
                    title: {
                        display: true,
                        text: 'Time Recorded'
                    }
                },
                y: { // Left Y Axis (Heart Rate)
                    type: 'linear',
                    display: true,
                    position: 'left',
                    title: {
                        display: true,
                        text: 'Heart Rate (bpm)'
                    },
                    // Suggested min/max can be added
                    // suggestedMin: 40,
                    // suggestedMax: 140
                },
                 y1: { // Right Y Axis (Temperature)
                    type: 'linear',
                    display: true,
                    position: 'right',
                    title: {
                        display: true,
                        text: 'Temperature (°C)'
                    },
                    // Suggested min/max can be added
                     // suggestedMin: 35,
                     // suggestedMax: 41,
                     grid: {
                         drawOnChartArea: false, // only want the grid lines for one axis to show up
                     },
                }
            }
        }
    });
}

