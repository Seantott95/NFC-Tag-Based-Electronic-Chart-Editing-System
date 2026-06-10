document.addEventListener('DOMContentLoaded', (event) => {
    // Ensure the elements exist before adding listeners
    const usernameInput = document.getElementById('username');
    const passwordInput = document.getElementById('password');

    if (usernameInput) {
        usernameInput.addEventListener('keydown', function(event) {
            // Check if Enter (key code 13) or Space (key code 32) was pressed
            if (event.keyCode === 13 || event.keyCode === 32) {
                event.preventDefault(); // Prevent default action (form submission or typing space)
                if (passwordInput) {
                    passwordInput.focus(); // Move focus to the password field
                }
            }
        });
    }

    if (passwordInput) {
         // Optional: Allow Enter key on password field to submit the form
         passwordInput.addEventListener('keydown', function(event) {
            if (event.keyCode === 13) {
                 // The default behavior for Enter in a form field is often to submit,
                 // so preventDefault() might not be needed unless you want custom handling.
                 // For example, to explicitly click the submit button:
                 // event.preventDefault();
                 // const submitButton = document.querySelector('form button[type="submit"]');
                 // if (submitButton) {
                 //     submitButton.click();
                 // }
            }
        });
    }
});
