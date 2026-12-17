(function () {
    'use strict';

    const locationLabel = document.querySelector('[data-customer-location]');
    if (!locationLabel) return;

    const cacheKey = 'buddydukaan-shop-location';
    const cacheTtl = 30 * 60 * 1000;
    let defaultAddressSelectionVersion = 0;

    function showLocation(label) {
        locationLabel.textContent = label;
        const locationButton = locationLabel.closest('[data-location-link]');
        if (locationButton) {
            locationButton.title = label;
            const destination = new URL('/index.php', window.location.origin);
            destination.searchParams.set('openLocation', '1');
            destination.searchParams.set(
                'returnTo',
                window.location.pathname + window.location.search + window.location.hash
            );
            locationButton.href = destination.pathname + destination.search;
        }
    }

    document.addEventListener('customer-default-address-changed', event => {
        const label = event.detail && event.detail.label;
        if (typeof label !== 'string' || label === '') return;
        defaultAddressSelectionVersion++;
        showLocation(label);
    });

    function readCache() {
        try {
            const cached = JSON.parse(sessionStorage.getItem(cacheKey) || 'null');
            if (!cached) return null;
            const location = cached.location;
            const validLocation = location === null || (
                Number.isFinite(location.latitude)
                && Number.isFinite(location.longitude)
                && typeof location.label === 'string'
            );
            if (!Number.isFinite(cached.expiresAt) || cached.expiresAt <= Date.now() || !validLocation) {
                sessionStorage.removeItem(cacheKey);
                return null;
            }
            return cached;
        } catch (error) {
            console.error('Could not read the cached customer location:', error);
            return null;
        }
    }

    function writeCache(location) {
        try {
            sessionStorage.setItem(cacheKey, JSON.stringify({
                location: location,
                expiresAt: Date.now() + cacheTtl
            }));
        } catch (error) {
            console.error('Could not cache the customer location:', error);
        }
    }

    function detectLocation() {
        showLocation('Getting your location…');
        if (!navigator.geolocation) {
            showLocation('Location unavailable');
            writeCache(null);
            return;
        }

        navigator.geolocation.getCurrentPosition(position => {
            const location = {
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
                label: 'Current location'
            };
            writeCache(location);
            showLocation(location.label);
        }, error => {
            console.warn('Could not detect the customer location:', error.message);
            showLocation('Location unavailable');
            writeCache(null);
        }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
    }

    async function initializeLocation() {
        const cached = readCache();
        if (cached) {
            showLocation(cached.location ? cached.location.label : 'Location unavailable');
        }

        const requestVersion = defaultAddressSelectionVersion;
        try {
            const response = await fetch('/dukaan/api/customer-address.php', {
                headers: { 'Accept': 'application/json' }
            });
            if (requestVersion !== defaultAddressSelectionVersion) return;
            if (response.status !== 401) {
                const result = await response.json();
                if (requestVersion !== defaultAddressSelectionVersion) return;
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Could not load your saved delivery address.');
                }
                if (typeof result.address_label === 'string' && result.address_label !== '') {
                    showLocation(result.address_label);
                    if (result.location) writeCache(result.location);
                    return;
                }
            }
        } catch (error) {
            if (requestVersion !== defaultAddressSelectionVersion) return;
            console.error('Could not load the customer delivery address:', error);
        }

        if (requestVersion !== defaultAddressSelectionVersion) return;
        if (cached) return;
        detectLocation();
    }

    showLocation(locationLabel.textContent);
    initializeLocation();
})();
