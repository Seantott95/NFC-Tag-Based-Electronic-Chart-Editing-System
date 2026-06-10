// inactivity_timeout.js

(function() {
    // Set timeout period to 20 minutes (in milliseconds)
    const timeoutDuration = 1 * 60 * 1000; // 20 mins * 60 secs * 1000 ms
    let logoutTimer; // Variable to hold the timer

    // Function to redirect to logout page
    function idleLogout() {
        console.log("Inactivity detected. Logging out.");
        // Redirect to the logout script
        window.location.href = 'logout.php?reason=inactive'; // Add reason for logging
    }

    // Function to reset the inactivity timer
    function resetTimer() {
        // Clear the previous timer if it exists
        clearTimeout(logoutTimer);
        // Set a new timer
        logoutTimer = setTimeout(idleLogout, timeoutDuration);
        // console.log("Timer reset."); // Optional: for debugging
    }

    // --- Event Listeners for User Activity ---
    // List of events that indicate user activity
    const activityEvents = [
        'mousemove', 'mousedown', 'keypress',
        'scroll', 'touchstart', 'touchmove'
    ];

    // Add event listeners to reset the timer on any activity
    activityEvents.forEach(function(eventName) {
        window.addEventListener(eventName, resetTimer, true); // Use capture phase
    });

    // Initialize the timer when the script loads
    resetTimer();

})(); // Immediately Invoked Function Expression (IIFE) to keep scope clean