/**
 * Web Component Used to Display Alerts
 */
class BCEmergencyAlert extends HTMLElement {

    constructor() {
        super();

        // Get the element using this template
        const templateEl = document.getElementById('bc-alert-template');

        // Validate it exists
        if ( ! templateEl) {
            console.warn('Template not found');
            return;
        }

        // Create node based on template
        const template = templateEl.content.cloneNode(true);
        this.appendChild(template);

        // Define template attributes
        this._currentAlertId    = null; // tracked to allow scroll to top on change
        this._container         = this.querySelector('#ravealertheader');
        this._emergencyAlertRow = this.querySelector('#ravealertemergencyrow');
        this._manualAlertRow    = this.querySelector('#ravealertmanualrow');
        this._icon              = this.querySelector('#ravealerticon');
        this._messageContainer  = this.querySelector('#ravealertmessage');
        this._messageHeading    = this.querySelector('#ravealertevent');
        this._messageText       = this.querySelector('#ravealertcontent');
    }

    // Public API for Showing and Updating the Alert
    show( options = {} ) {
        if ( ! this._container ) return;

        // Set up default options for the show method
        const {
            alertId         = null,
            alertClass      = '',
            messageHeading  = '',
            messageText     = '',
            messageInfoURL  = '',
            manualAlert     = false,
            iconOverride    = false
        } = options;

        // Check if this is a new or different alert
        const alertChanged = this._currentAlertId !== alertId;
        this._currentAlertId = alertId;

        // Sanitize and add classes to the container
        // Remove classes first if alert has changed
        if ( alertChanged ) {
            this._container.className = ''; 
        }
        // Add classes
        const safeClasses = this._sanitizeClasses( alertClass );
        if ( safeClasses.length ) {
            this._container.classList.add( ...safeClasses );
        }

        // Process Alert if there is an Alert ID
        if ( alertId ) {

            // Set icon when icon override is present (must be sanitized in PHP)
            if ( iconOverride ) {
                this._icon.innerHTML = iconOverride;
            }

            // Set Heading
            this._messageHeading.textContent = messageHeading;

            // Set Message Text
            this._messageText.textContent = messageText + ' ';

            // Build link safely and add to message text
            const safeInfoURL = this._sanitizeInfoURL( messageInfoURL );
            if (safeInfoURL) {
                const link = document.createElement('a');
                link.href = safeInfoURL;
                link.textContent = 'More Information';
                this._messageText.appendChild(link);
            }

            // Show the emergency alert and hide the manual alert
            this._emergencyAlertRow.removeAttribute('hidden');
            this._manualAlertRow.setAttribute('hidden', '');
        } else if ( manualAlert && ! alertId ) {
            this._manualAlertRow.innerHTML = manualAlert;

            // Show the manual alert and hide the emergency alert
            this._emergencyAlertRow.setAttribute('hidden', '');
            this._manualAlertRow.removeAttribute('hidden');
        }

        // Set Accessibility Attributes
        this._container.setAttribute('role', 'alert');
        this._container.setAttribute('aria-live', 'assertive');
        this._container.setAttribute('aria-atomic', 'true');

        // Show the alert
        this.removeAttribute('hidden');

        // Scroll into view after 100ms (delay prevents failure)
        if ( alertChanged ) {
            setTimeout(() => {
                this.scrollIntoView({ 
                    behavior: 'smooth', 
                    block: 'start' 
                });
            }, 100 );
        }
    }

    // Public API for hiding the alert
    hide() {
        if ( ! this._container ) return;
        if ( ! this.isVisible() ) return;

        // Reset Alert ID
        this._currentAlertId = null;

        // Hide the alert
        this.setAttribute('hidden', '');
    }

    // Check if the alert is visible
    isVisible() {
        return ! this.hasAttribute('hidden');
    }

    // Sanitize classes using regex
    _sanitizeClasses(classString) {
        const SAFE = /^[a-z0-9_-]+$/i;
        return String(classString)
            .split(/\s+/)
            .filter(Boolean)
            .filter(t => SAFE.test(t));
    }

    /**
     * Return the More Information URL only if it is an http(s) link on this site or on
     * the network site that serves the alert API. The URL is built from external feed data.
     *
     * @param {string} url Candidate link URL.
     * @returns {string|null} Absolute URL, or null when the link is not allowed.
     */
    _sanitizeInfoURL( url ) {
        if ( ! url ) return null;

        let parsedURL;
        try {
            parsedURL = new URL( url, window.location.href );
        } catch ( error ) {
            return null;
        }

        const isWebProtocol = 'http:' === parsedURL.protocol || 'https:' === parsedURL.protocol;
        if ( ! isWebProtocol ) return null;

        const allowedHosts = [ window.location.host ];
        const restURL = window.rave_alert_settings?.rest_url;
        if ( restURL ) {
            try {
                allowedHosts.push( new URL( restURL ).host );
            } catch ( error ) {
                // Ignore a malformed REST URL and allow only the current host.
            }
        }

        return allowedHosts.includes( parsedURL.host ) ? parsedURL.href : null;
    }
}

export default BCEmergencyAlert;