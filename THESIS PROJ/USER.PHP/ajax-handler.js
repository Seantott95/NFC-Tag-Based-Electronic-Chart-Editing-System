/**
 * =================================================================
 * Universal AJAX Form Handler (ajax-handler.js)
 *
 * This single script can handle all forms on your site that
 * have the class "ajax-form".
 *
 * It automatically:
 * 1. Prevents the default page reload.
 * 2. Grabs the form's 'action' and 'method'.
 * 3. Sends the form data in the background.
 * 4. Shows a success/error "toast" message.
 * 5. Resets the form on success.
 * 6. Re-enables the submit button.
 * =================================================================
 */

// --- 1. The "Toast" Message Function ---
// (This is the same as before, but now in a central file)

/**
 * Displays a pop-up "toast" message.
 * @param {string} message The message to display.
 * @param {string} type 'success' (green) or 'error' (red).
 */
function showToast(message, type = 'success') {
    let toastContainer = document.getElementById('toast-container');
    
    // Create the container if it doesn't exist
    if (!toastContainer) {
        toastContainer = document.createElement('div');
        toastContainer.id = 'toast-container';
        document.body.appendChild(toastContainer);
    }

    const toast = document.createElement('div');
    toast.className = `toast-message ${type}`; // e.g., 'toast-message success'
    
    const iconClass = type === 'success' ? 'fa-check-circle' : 'fa-times-circle';
    toast.innerHTML = `<i class="fas ${iconClass}"></i> ${message}`;
    
    toastContainer.appendChild(toast);

    // Trigger the "show" class to animate it in
    setTimeout(() => {
        toast.classList.add('show');
    }, 10); // small delay

    // --- Hide the toast after 3 seconds ---
    setTimeout(() => {
        toast.classList.remove('show');
        
        // Remove the toast from the DOM after it fades out
        toast.addEventListener('transitionend', () => {
            if (toast.parentNode) {
                toast.parentNode.removeChild(toast);
            }
        });
    }, 3000);
}


// --- 2. The Universal Form Handling Function ---

/**
 * Attaches an AJAX submit listener to a single form.
 * @param {HTMLFormElement} formElement The form to handle.
 */
function handleAjaxFormSubmit(formElement) {
    
    formElement.addEventListener('submit', function(event) {
        // This is the most important line!
        // It stops the form from refreshing the page.
        event.preventDefault();

        const submitButton = formElement.querySelector('button[type="submit"]');
        const originalButtonText = submitButton.innerHTML;

        // Disable the button to prevent double-clicks
        submitButton.disabled = true;
        submitButton.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';

        // Get the form's target URL and method from its HTML attributes
        const formAction = formElement.getAttribute('action');
        const formMethod = formElement.getAttribute('method') || 'POST';

        // Get all the data from the form
        const formData = new FormData(formElement);

        // --- 3. Send the Data to the Server (AJAX) ---
        fetch(formAction, {
            method: formMethod,
            body: formData,
            headers: {
                // This header tells the server it's an AJAX request
                'X-Requested-With': 'XMLHttpRequest' 
            }
        })
        .then(response => {
            if (!response.ok) {
                // Handle server errors (like 500, 404)
                throw new Error(`Server error: ${response.status} ${response.statusText}`);
            }
            return response.json(); // Convert the response to JSON
        })
        .then(data => {
            // --- 4. Handle the JSON Response ---
            if (data.success) {
                // IT WORKED!
                showToast(data.message, 'success');
                
                // Clear the form for the next entry
                formElement.reset(); 
            } else {
                // IT FAILED! (e.g., database error, validation error)
                showToast(data.message || 'An unknown error occurred.', 'error');
            }
        })
        .catch(error => {
            // Handle network errors (e.g., server is down)
            console.error('Fetch Error:', error);
            showToast('Could not connect to server. Please try again.', 'error');
        })
        .finally(() => {
            // Re-enable the button whether it succeeded or failed
            submitButton.disabled = false;
            submitButton.innerHTML = originalButtonText;
        });
    });
}

// --- 3. Apply the Handler to All Forms ---
// When the page loads, find ALL forms with the class "ajax-form"
// and attach our new handler function to them.
document.addEventListener('DOMContentLoaded', () => {
    const allAjaxForms = document.querySelectorAll('form.ajax-form');
    allAjaxForms.forEach(handleAjaxFormSubmit);
});
