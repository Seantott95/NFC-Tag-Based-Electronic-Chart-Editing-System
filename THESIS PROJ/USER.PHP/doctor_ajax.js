/**
 * Handles adding a new prescription via AJAX.
 *
 * @param {Event} event The form submission event.
 * @param {number} patientId The ID of the patient.
 */
function addPrescriptionAjax(event, patientId) {
    event.preventDefault(); // Prevent default form submission (page reload)

    const form = event.target; // Get the form element
    const feedbackDiv = document.getElementById('ajax-message-doctor'); // Use a specific ID for doctor feedback
    feedbackDiv.style.display = 'none';
    feedbackDiv.className = 'message';

    const formData = new FormData(form);
    formData.append('add_prescription_ajax', '1'); // Flag for backend

    // --- IMPORTANT: Define the backend endpoint ---
    // You need to create a PHP file (e.g., 'add_prescription_ajax.php')
    // to handle this POST request securely.
    const backendUrl = 'add_prescription_ajax.php'; // <--- CREATE THIS FILE

    fetch(backendUrl, {
        method: 'POST',
        body: formData
    })
    .then(response => {
        if (!response.ok) {
            return response.json().then(errData => {
                 throw new Error(errData.message || `HTTP error! Status: ${response.status}`);
             }).catch(() => {
                  throw new Error(`HTTP error! Status: ${response.status}`);
             });
        }
        return response.json(); // Expect { success: true/false, message: '...', newPrescriptionHtml: '...' }
    })
    .then(data => {
        if (data.success) {
            feedbackDiv.textContent = data.message || 'Prescription added successfully.';
            feedbackDiv.classList.add('success');
            form.reset(); // Clear the form fields

            // --- Update the Prescription List Visually ---
            const prescriptionListDiv = document.getElementById('prescription-list');
            const noPrescMsg = document.getElementById('no-presc-msg');
            const tableWrapper = prescriptionListDiv.querySelector('.table-wrapper');
            const tableBody = prescriptionListDiv.querySelector('tbody');

            if (data.newPrescriptionHtml && tableBody) {
                 if (noPrescMsg) noPrescMsg.style.display = 'none'; // Hide "no prescriptions" message
                 if (tableWrapper) tableWrapper.style.display = 'block'; // Ensure table is visible
                // Insert the new row at the top of the table body
                tableBody.insertAdjacentHTML('afterbegin', data.newPrescriptionHtml);
            } else if (data.newPrescriptionHtml && !tableBody) {
                 // If the table didn't exist initially, replace the "no prescriptions" message
                 prescriptionListDiv.innerHTML = '<div class="table-wrapper"><table><thead><tr><th>Date</th><th>Medication</th><th>Dose/Route/Freq</th><th>Instructions</th><th>Status</th><th>Prescriber</th></tr></thead><tbody>' + data.newPrescriptionHtml + '</tbody></table></div>';
            } else {
                // Fallback: Reload the page to show the new prescription if HTML wasn't sent back
                // window.location.reload(); // Less ideal UX
                console.warn("AJAX success, but no newPrescriptionHtml received. Consider reloading or enhancing backend response.");
            }

        } else {
            feedbackDiv.textContent = data.message || 'Failed to add prescription.';
            feedbackDiv.classList.add('error');
        }
        feedbackDiv.style.display = 'block';
        window.scrollTo(0, feedbackDiv.offsetTop - 20);
    })
    .catch(error => {
        console.error('Error adding prescription via AJAX:', error);
        feedbackDiv.textContent = `Network or server error: ${error.message}. Please try again.`;
        feedbackDiv.classList.add('error');
        feedbackDiv.style.display = 'block';
        window.scrollTo(0, feedbackDiv.offsetTop - 20);
    });
}

