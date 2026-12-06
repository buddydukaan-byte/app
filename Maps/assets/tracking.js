(() => {
    const app = document.getElementById('tracking-app');
    const initialElement = document.getElementById('tracking-initial');
    if (!app || !initialElement) return;

    const mode = app.dataset.mode;
    const apiUrl = app.dataset.api || '';
    const apiKey = app.dataset.googleKey || '';
    const csrf = app.dataset.csrf || '';
    const messageElement = document.getElementById('map-message');
    const locationState = document.getElementById('location-state');
    const markerDetails = document.getElementById('marker-details');
    const trafficButton = document.getElementById('traffic-toggle');
    const assignmentsSelect = document.getElementById('assignment-select');
    const assignmentCard = document.getElementById('assignment-card');
    const emptyCard = document.getElementById('no-assignment');
    const etaValue = document.getElementById('eta-value');
    const distanceValue = document.getElementById('distance-value');
    const statusChip = document.getElementById('status-chip');
    const orderReference = document.getElementById('order-reference');
    const driverName = document.getElementById('driver-name');
    const lastUpdated = document.getElementById('last-updated');
    const shareLocationButton = document.getElementById('share-location');
    const advanceStatusButton = document.getElementById('advance-status');

    let data;
    try {
        data = JSON.parse(initialElement.textContent || '{}');
    } catch (error) {
        showMessage('Delivery tracking data could not be read. Reload the page and try again.');
        return;
    }

    let map;
    let trafficLayer;
    let directionsService;
    let directionsRenderer;
    let currentTracking = null;
    let assignments = Array.isArray(data.assignments) ? data.assignments : [];
    let trafficVisible = true;
    let locationWatchId = null;
    let lastLocationSentAt = 0;
    let routeSignature = '';
    let routeRequestId = 0;
    let routeTimer = null;
    let refreshTimer = null;
    const markers = {};
    const infoWindow = { instance: null };
    const markerCopy = {
        driver: { title: 'Delivery person', color: '#187a45', glyph: 'D' },
        store: { title: 'Pickup store', color: '#e58136', glyph: 'S' },
        destination: { title: 'Delivery address', color: '#4b6fca', glyph: 'A' },
    };

    function showMessage(message) {
        if (!messageElement) return;
        messageElement.textContent = message;
        messageElement.hidden = false;
    }

    function hideMessage() {
        if (messageElement) messageElement.hidden = true;
    }

    function setText(id, value) {
        const element = document.getElementById(id);
        if (element) element.textContent = value == null || value === '' ? 'Not available' : String(value);
    }

    function statusLabel(status) {
        return String(status || 'assigned').replace(/_/g, ' ');
    }

    function position(latitude, longitude) {
        if (latitude === null || latitude === '' || longitude === null || longitude === ''
            || !Number.isFinite(Number(latitude)) || !Number.isFinite(Number(longitude))) {
            return null;
        }
        return { lat: Number(latitude), lng: Number(longitude) };
    }

    function driverPosition(tracking) {
        return position(tracking.driver_latitude, tracking.driver_longitude);
    }

    function destinationPosition(tracking) {
        return position(tracking.destination_latitude, tracking.destination_longitude);
    }

    function markerInfo(kind, tracking) {
        if (kind.startsWith('pickup-')) {
            const stop = (tracking.stops || []).find((candidate) => `pickup-${candidate.id}` === kind);
            return stop
                ? {
                    title: stop.store_name,
                    color: stop.status === 'completed' ? '#7b8b7e' : markerCopy.store.color,
                    glyph: String(stop.stop_order),
                    stop,
                }
                : null;
        }
        return markerCopy[kind] || null;
    }

    function createMarker(kind, markerPosition, tracking) {
        const copy = markerInfo(kind, tracking);
        if (!copy) return;
        const marker = new google.maps.Marker({
            map,
            position: markerPosition,
            title: copy.title,
            clickable: true,
            icon: {
                path: google.maps.SymbolPath.CIRCLE,
                fillColor: copy.color,
                fillOpacity: 1,
                strokeColor: '#ffffff',
                strokeWeight: 3,
                scale: kind === 'driver' ? 10 : 9,
            },
            label: { text: copy.glyph, color: '#ffffff', fontSize: '10px', fontWeight: '700' },
            zIndex: kind === 'driver' ? 10 : 5,
        });
        marker.addListener('click', () => showMarkerDetails(kind, currentTracking || tracking));
        markers[kind] = marker;
    }

    function showMarkerDetails(kind, tracking) {
        const marker = markerInfo(kind, tracking);
        if (!marker) return;
        const copy = marker.stop
            ? { title: `Pickup ${marker.stop.stop_order} · ${marker.stop.store_name}` }
            : marker;
        const address = marker.stop
            ? marker.stop.store_address
            : kind === 'destination'
                ? tracking.delivery_address
                : tracking.delivery_person_name || 'Your delivery person';
        const detail = kind === 'driver'
            ? tracking.location_updated_at
                ? `Last location update: ${formatTimestamp(tracking.location_updated_at)}`
                : 'Waiting for the first location update.'
            : address;

        if (markerDetails) {
            markerDetails.replaceChildren();
            const dot = document.createElement('span');
            dot.className = 'details-dot';
            const text = document.createElement('span');
            text.textContent = `${copy.title}: ${detail || 'Address unavailable.'}`;
            markerDetails.append(dot, text);
        }
        if (infoWindow.instance && markers[kind]) {
            const content = document.createElement('div');
            content.textContent = `${copy.title}: ${detail || 'Address unavailable.'}`;
            infoWindow.instance.setContent(content);
            infoWindow.instance.open({ map, anchor: markers[kind] });
        }
    }

    function updateMarker(kind, markerPosition, tracking) {
        if (!markerPosition) {
            if (markers[kind]) markers[kind].setMap(null);
            return;
        }
        if (!markers[kind]) {
            createMarker(kind, markerPosition, tracking);
            return;
        }
        const copy = markerInfo(kind, tracking);
        if (!copy) return;
        markers[kind].setMap(map);
        markers[kind].setPosition(markerPosition);
        markers[kind].setTitle(copy.title);
        markers[kind].setLabel({
            text: copy.glyph,
            color: '#ffffff',
            fontSize: '10px',
            fontWeight: '700',
        });
    }

    function updateMarkerButtons() {
        const stopList = document.getElementById('stop-list');
        stopList?.addEventListener('click', (event) => {
            const button = event.target.closest('button[data-marker]');
            if (!button) return;
            const marker = markers[button.dataset.marker];
            if (!marker || !marker.getPosition()) return;
            map.panTo(marker.getPosition());
            google.maps.event.trigger(marker, 'click');
        });
    }

    function updateTrip(tracking, forceRoute) {
        if (!tracking) {
            currentTracking = null;
            if (assignmentCard) assignmentCard.hidden = true;
            if (emptyCard) emptyCard.hidden = false;
            Object.values(markers).forEach((marker) => marker.setMap(null));
            if (mode === 'driver') stopLocationSharing('No active delivery assignment.');
            return;
        }

        const previousStatus = currentTracking ? currentTracking.status : null;
        currentTracking = tracking;
        if (assignmentCard) assignmentCard.hidden = false;
        if (emptyCard) emptyCard.hidden = true;
        setText('status-chip', statusLabel(tracking.status));
        if (statusChip) statusChip.dataset.status = tracking.status;
        setText('order-reference', `Order ${tracking.order_reference}`);
        renderStops(tracking);
        if (driverName) {
            driverName.textContent = tracking.delivery_person_name || 'Waiting for assignment';
        }
        if (lastUpdated) {
            lastUpdated.textContent = tracking.location_updated_at
                ? `Updated ${formatTimestamp(tracking.location_updated_at)}`
                : 'Waiting for location';
        }
        if (locationState && mode === 'customer') {
            if (!tracking.location_updated_at) {
                locationState.textContent = 'Waiting for the delivery person to share a location.';
            } else {
                const updatedAt = new Date(tracking.location_updated_at).getTime();
                const isStale = Number.isFinite(updatedAt) && Date.now() - updatedAt > 60000;
                const hasAccuracy = tracking.driver_accuracy_meters !== null
                    && tracking.driver_accuracy_meters !== ''
                    && Number.isFinite(Number(tracking.driver_accuracy_meters));
                const accuracy = hasAccuracy
                    ? ` · accuracy ±${Math.round(Number(tracking.driver_accuracy_meters))} m`
                    : '';
                locationState.textContent = `Latest driver location: ${formatTimestamp(tracking.location_updated_at)}${accuracy}${isStale ? ' · signal may be stale' : ''}`;
            }
        }

        updateStatusAction(tracking);

        if (!map) return;
        const destination = destinationPosition(tracking);
        const driver = driverPosition(tracking);
        const activePickupMarkers = new Set();
        (tracking.stops || []).forEach((stop) => {
            const markerKey = `pickup-${stop.id}`;
            activePickupMarkers.add(markerKey);
            updateMarker(markerKey, position(stop.latitude, stop.longitude), tracking);
        });
        Object.keys(markers).forEach((markerKey) => {
            if (markerKey.startsWith('pickup-') && !activePickupMarkers.has(markerKey)) {
                markers[markerKey].setMap(null);
            }
        });
        updateMarker('destination', destination, tracking);
        updateMarker('driver', driver, tracking);
        if (tracking.status === 'delivered' || tracking.status === 'cancelled') {
            if (directionsRenderer) directionsRenderer.setMap(null);
            if (etaValue) etaValue.textContent = tracking.status === 'delivered' ? 'Delivered' : 'Cancelled';
            if (distanceValue) distanceValue.textContent = '';
            if (locationState && mode === 'customer') {
                locationState.textContent = tracking.status === 'delivered'
                    ? 'Delivery completed. Live location sharing has stopped.'
                    : 'This delivery is no longer active.';
            }
            fitMap();
            return;
        }
        if (directionsRenderer) directionsRenderer.setMap(map);
        const routeRequest = currentRouteRequest(tracking);
        const newSignature = JSON.stringify({
            status: tracking.status,
            origin: routeRequest.origin,
            destination: routeRequest.destination,
            waypoints: routeRequest.waypoints,
        });
        const shouldFit = forceRoute || previousStatus !== tracking.status || routeSignature === '';
        if (forceRoute || previousStatus !== tracking.status || routeSignature !== newSignature) {
            routeSignature = newSignature;
            drawRoute(routeRequest);
            if (shouldFit) fitMap();
        }
    }

    function renderStops(tracking) {
        const stopList = document.getElementById('stop-list');
        if (!stopList) return;
        stopList.replaceChildren();

        (tracking.stops || []).forEach((stop, index) => {
            const row = document.createElement('button');
            row.className = 'stop-row';
            row.type = 'button';
            row.dataset.marker = `pickup-${stop.id}`;
            const icon = document.createElement('span');
            icon.className = 'stop-icon store-icon';
            if (stop.status === 'completed') icon.classList.add('stop-completed');
            icon.textContent = String(stop.stop_order);
            const details = document.createElement('span');
            const title = document.createElement('strong');
            title.textContent = `Pickup ${stop.stop_order} · ${stop.store_name}`;
            const address = document.createElement('small');
            address.textContent = stop.status === 'completed'
                ? `${stop.store_address} · Picked up`
                : stop.store_address;
            details.append(title, address);
            const chevron = document.createElement('span');
            chevron.className = 'stop-chevron';
            chevron.textContent = '›';
            row.append(icon, details, chevron);
            stopList.append(row);

            if (index < (tracking.stops || []).length) {
                const connector = document.createElement('div');
                connector.className = 'stop-connector';
                stopList.append(connector);
            }
        });

        const destinationRow = document.createElement('button');
        destinationRow.className = 'stop-row';
        destinationRow.type = 'button';
        destinationRow.dataset.marker = 'destination';
        const destinationIcon = document.createElement('span');
        destinationIcon.className = 'stop-icon destination-icon';
        destinationIcon.textContent = 'D';
        const destinationDetails = document.createElement('span');
        const destinationTitle = document.createElement('strong');
        destinationTitle.textContent = 'Delivery address';
        const destinationText = document.createElement('small');
        destinationText.textContent = tracking.delivery_address || 'Address unavailable';
        destinationDetails.append(destinationTitle, destinationText);
        const destinationChevron = document.createElement('span');
        destinationChevron.className = 'stop-chevron';
        destinationChevron.textContent = '›';
        destinationRow.append(destinationIcon, destinationDetails, destinationChevron);
        stopList.append(destinationRow);
    }

    function currentRouteRequest(tracking) {
        const destination = destinationPosition(tracking);
        const driver = driverPosition(tracking);
        const pendingStops = (tracking.stops || []).filter((stop) => stop.status === 'pending');
        if (tracking.status === 'assigned' && pendingStops.length > 0) {
            const origin = driver
                ? driver
                : position(pendingStops[0].latitude, pendingStops[0].longitude);
            const waypoints = driver ? pendingStops : pendingStops.slice(1);
            return {
                origin,
                destination,
                waypoints: waypoints.map((stop) => ({
                    location: position(stop.latitude, stop.longitude),
                    stopover: true,
                })),
            };
        }

        const lastPickup = (tracking.stops || []).slice(-1)[0];
        const origin = driver || (lastPickup
            ? position(lastPickup.latitude, lastPickup.longitude)
            : destination);
        return { origin, destination, waypoints: [] };
    }

    function updateStatusAction(tracking) {
        if (!advanceStatusButton) return;
        const actions = {
            picked_up: ['status', 'in_transit', 'Start delivery'],
            in_transit: ['status', 'delivered', 'Mark delivered'],
        };
        const nextPickup = tracking.status === 'assigned'
            ? (tracking.stops || []).find((stop) => stop.status === 'pending')
            : null;
        const action = nextPickup
            ? ['pickup', '', `Complete pickup · ${nextPickup.store_name}`]
            : actions[tracking.status];
        advanceStatusButton.hidden = mode !== 'driver' || !action;
        if (action) {
            advanceStatusButton.dataset.action = action[0];
            advanceStatusButton.dataset.nextStatus = action[1];
            advanceStatusButton.textContent = action[2];
        }
    }

    function formatTimestamp(value) {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return 'just now';
        return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    function formatArrival(seconds) {
        const date = new Date(Date.now() + seconds * 1000);
        return `Arrives ${date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
    }

    function routeStatusMessage(status) {
        const messages = {
            ZERO_RESULTS: 'No driving route is available for these locations.',
            NOT_FOUND: 'A pickup or delivery location could not be found.',
            REQUEST_DENIED: 'Google routing was denied. Check the Maps API key and enable Directions API.',
            OVER_QUERY_LIMIT: 'Route requests are temporarily limited. Try again shortly.',
            MAX_ROUTE_LENGTH_EXCEEDED: 'The route is too long to calculate.',
        };
        return messages[status] || `Could not calculate route (${status}).`;
    }

    function drawRoute(routeRequest) {
        if (!routeRequest.origin || !routeRequest.destination || !directionsService || !directionsRenderer) {
            if (etaValue) etaValue.textContent = 'Route unavailable';
            if (distanceValue) distanceValue.textContent = '';
            return;
        }

        const requestId = ++routeRequestId;
        directionsService.route({
            origin: routeRequest.origin,
            destination: routeRequest.destination,
            waypoints: routeRequest.waypoints,
            optimizeWaypoints: false,
            travelMode: google.maps.TravelMode.DRIVING,
            drivingOptions: {
                departureTime: new Date(),
                trafficModel: google.maps.TrafficModel.BEST_GUESS,
            },
        }, (result, status) => {
            if (requestId !== routeRequestId) return;
            if (status !== 'OK' || !result || !result.routes || !result.routes[0]) {
                if (etaValue) etaValue.textContent = 'Route unavailable';
                if (distanceValue) distanceValue.textContent = '';
                if (locationState) locationState.textContent = routeStatusMessage(status);
                return;
            }

            const route = result.routes[0];
            const legs = route.legs || [];
            if (legs.length === 0) {
                if (locationState) locationState.textContent = 'Google returned a route without trip details.';
                return;
            }

            const standardDuration = legs.reduce(
                (total, leg) => total + Number(leg.duration && leg.duration.value || 0),
                0
            );
            const trafficDuration = legs.reduce(
                (total, leg) => total + Number(
                    leg.duration_in_traffic && leg.duration_in_traffic.value
                    || leg.duration && leg.duration.value
                    || 0
                ),
                0
            );
            const distanceMeters = legs.reduce(
                (total, leg) => total + Number(leg.distance && leg.distance.value || 0),
                0
            );
            const delayRatio = standardDuration > 0 ? trafficDuration / standardDuration : 1;
            const routeColor = delayRatio >= 1.4 ? '#c7473c' : delayRatio >= 1.15 ? '#e58136' : '#187a45';
            directionsRenderer.setOptions({
                polylineOptions: {
                    strokeColor: routeColor,
                    strokeOpacity: .88,
                    strokeWeight: 6,
                },
            });
            directionsRenderer.setDirections(result);
            const awaitingDriver = currentTracking
                && currentTracking.status === 'assigned'
                && !currentTracking.location_updated_at;
            if (etaValue) etaValue.textContent = awaitingDriver
                ? 'Awaiting driver location'
                : trafficDuration > 0 ? formatArrival(trafficDuration) : 'ETA unavailable';
            if (distanceValue) {
                const kilometers = distanceMeters / 1000;
                distanceValue.textContent = kilometers > 0 ? `${kilometers.toFixed(1)} km` : '';
            }
            if (mode === 'driver' && locationState && locationWatchId === null) {
                locationState.textContent = 'Route ready. Start location sharing when you are ready.';
            } else if (mode === 'customer' && locationState && !currentTracking.location_updated_at) {
                locationState.textContent = 'Waiting for the delivery person to share a location.';
            }
        });
    }

    function fitMap() {
        if (!map || !currentTracking) return;
        const bounds = new google.maps.LatLngBounds();
        let count = 0;
        Object.values(markers).forEach((marker) => {
            const point = marker.getPosition();
            if (point && marker.getMap()) {
                bounds.extend(point);
                count += 1;
            }
        });
        if (count > 1) {
            map.fitBounds(bounds, 64);
        } else if (count === 1) {
            map.setCenter(bounds.getCenter());
            map.setZoom(15);
        }
    }

    function initializeMap() {
        const trackingMap = document.getElementById('tracking-map');
        if (!trackingMap || !window.google || !google.maps) {
            showMessage('Google Maps could not be initialized. Check the API key and Maps JavaScript API settings.');
            return;
        }

        map = new google.maps.Map(trackingMap, {
            center: { lat: 20.5937, lng: 78.9629 },
            zoom: 5,
            disableDefaultUI: true,
            clickableIcons: false,
            gestureHandling: 'greedy',
            backgroundColor: '#edf2ed',
            styles: [
                { featureType: 'poi', stylers: [{ visibility: 'off' }] },
                { featureType: 'transit', stylers: [{ visibility: 'off' }] },
                { featureType: 'landscape', elementType: 'geometry', stylers: [{ color: '#eef3ed' }] },
                { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#dcebe8' }] },
                { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#ffffff' }] },
                { featureType: 'road', elementType: 'geometry.stroke', stylers: [{ color: '#dbe4dc' }] },
            ],
        });
        trafficLayer = new google.maps.TrafficLayer();
        if (trafficVisible) trafficLayer.setMap(map);
        directionsService = new google.maps.DirectionsService();
        directionsRenderer = new google.maps.DirectionsRenderer({
            map,
            suppressMarkers: true,
            suppressInfoWindows: true,
            preserveViewport: true,
            polylineOptions: { strokeColor: '#187a45', strokeOpacity: .88, strokeWeight: 6 },
        });
        infoWindow.instance = new google.maps.InfoWindow();
        hideMessage();

        document.getElementById('zoom-in')?.addEventListener('click', () => map.setZoom(map.getZoom() + 1));
        document.getElementById('zoom-out')?.addEventListener('click', () => map.setZoom(map.getZoom() - 1));
        document.getElementById('recenter-map')?.addEventListener('click', fitMap);
        trafficButton?.addEventListener('click', () => {
            trafficVisible = !trafficVisible;
            trafficLayer.setMap(trafficVisible ? map : null);
            trafficButton.setAttribute('aria-pressed', String(trafficVisible));
            trafficButton.innerHTML = trafficVisible ? '<span>◉</span> Traffic on' : '<span>◉</span> Traffic off';
        });
        updateMarkerButtons();

        if (mode === 'customer') {
            updateTrip(data.tracking, true);
            refreshTimer = window.setInterval(refreshCustomerTracking, 10000);
        } else {
            populateAssignments(assignments);
            refreshTimer = window.setInterval(refreshDriverAssignments, 15000);
        }
        routeTimer = window.setInterval(() => {
            if (!directionsService || !currentTracking
                || ['delivered', 'cancelled'].includes(currentTracking.status)) return;
            drawRoute(currentRouteRequest(currentTracking));
        }, 60000);
    }

    async function requestJson(url, options) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options,
            headers: { Accept: 'application/json', ...(options && options.headers || {}) },
        });
        let result;
        try {
            result = await response.json();
        } catch (error) {
            throw new Error('The tracking service returned an unreadable response.');
        }
        if (!response.ok) throw new Error(result.error || 'The tracking request failed.');
        return result;
    }

    async function refreshCustomerTracking() {
        try {
            const result = await requestJson(apiUrl);
            updateTrip(result.tracking, false);
        } catch (error) {
            if (locationState) locationState.textContent = error.message;
        }
    }

    function populateAssignments(nextAssignments) {
        assignments = Array.isArray(nextAssignments) ? nextAssignments : [];
        if (!assignmentsSelect) return;
        const selectedId = currentTracking ? String(currentTracking.id) : assignmentsSelect.value;
        assignmentsSelect.replaceChildren();
        assignments.forEach((tracking) => {
            const option = document.createElement('option');
            option.value = String(tracking.id);
            option.textContent = `${tracking.order_reference} · ${statusLabel(tracking.status)}`;
            assignmentsSelect.append(option);
        });

        if (assignments.length === 0) {
            updateTrip(null, false);
            return;
        }
        const selected = assignments.find((tracking) => String(tracking.id) === selectedId) || assignments[0];
        assignmentsSelect.value = String(selected.id);
        updateTrip(selected, false);
    }

    async function refreshDriverAssignments() {
        try {
            const result = await requestJson(`${apiUrl}?action=assignments`);
            populateAssignments(result.assignments);
        } catch (error) {
            if (locationState) locationState.textContent = error.message;
        }
    }

    async function postDriverAction(payload) {
        const result = await requestJson(apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...payload, csrf }),
        });
        return result;
    }

    function stopLocationSharing(message) {
        if (locationWatchId !== null && navigator.geolocation) {
            navigator.geolocation.clearWatch(locationWatchId);
        }
        locationWatchId = null;
        if (shareLocationButton) {
            shareLocationButton.textContent = 'Start location sharing';
            shareLocationButton.classList.remove('secondary-button');
            shareLocationButton.classList.add('primary-button');
        }
        if (locationState && message) locationState.textContent = message;
    }

    function beginLocationSharing() {
        if (!navigator.geolocation) {
            if (locationState) locationState.textContent = 'This browser does not support location sharing.';
            return;
        }
        if (!currentTracking) {
            if (locationState) locationState.textContent = 'There is no active assignment to share.';
            return;
        }
        if (!window.isSecureContext) {
            if (locationState) locationState.textContent = 'Location sharing requires HTTPS.';
            return;
        }

        if (shareLocationButton) {
            shareLocationButton.textContent = 'Stop location sharing';
            shareLocationButton.classList.remove('primary-button');
            shareLocationButton.classList.add('secondary-button');
        }
        if (locationState) locationState.textContent = 'Waiting for GPS permission and a location fix…';
        locationWatchId = navigator.geolocation.watchPosition(async (positionResult) => {
            const now = Date.now();
            if (now - lastLocationSentAt < 7000) return;
            lastLocationSentAt = now;
            const coordinates = positionResult.coords;
            const activeAssignments = assignments.filter((assignment) =>
                ['assigned', 'picked_up', 'in_transit'].includes(assignment.status)
            );
            if (activeAssignments.length === 0) {
                stopLocationSharing('No active delivery assignment.');
                return;
            }
            try {
                await Promise.all(activeAssignments.map((assignment) => postDriverAction({
                    action: 'location',
                    tracking_id: assignment.id,
                    latitude: coordinates.latitude,
                    longitude: coordinates.longitude,
                    accuracy: Number.isFinite(coordinates.accuracy) ? coordinates.accuracy : null,
                    heading: Number.isFinite(coordinates.heading) ? coordinates.heading : null,
                    speed: Number.isFinite(coordinates.speed) ? coordinates.speed : null,
                })));
                const updatedAt = new Date().toISOString();
                activeAssignments.forEach((assignment) => {
                    assignment.driver_latitude = coordinates.latitude;
                    assignment.driver_longitude = coordinates.longitude;
                    assignment.driver_accuracy_meters = coordinates.accuracy;
                    assignment.driver_heading_degrees = coordinates.heading;
                    assignment.driver_speed_mps = coordinates.speed;
                    assignment.location_updated_at = updatedAt;
                });
                currentTracking = activeAssignments.find((assignment) =>
                    String(assignment.id) === String(currentTracking.id)
                ) || currentTracking;
                if (locationState) locationState.textContent = `Sharing live location · accuracy ±${Math.round(coordinates.accuracy)} m`;
                updateTrip(currentTracking, false);
            } catch (error) {
                if (locationState) locationState.textContent = error.message;
            }
        }, (error) => {
            const messages = {
                1: 'Location permission was denied. Allow location access in your browser settings to share your position.',
                2: 'Your current location is unavailable. Check GPS and try again.',
                3: 'Finding your location timed out. Try again in an open area.',
            };
            stopLocationSharing(messages[error.code] || 'Could not get the current location.');
        }, {
            enableHighAccuracy: true,
            maximumAge: 5000,
            timeout: 20000,
        });
    }

    function bindDriverControls() {
        shareLocationButton?.addEventListener('click', () => {
            if (locationWatchId !== null) {
                stopLocationSharing('Location sharing is off.');
            } else {
                beginLocationSharing();
            }
        });
        assignmentsSelect?.addEventListener('change', () => {
            const selected = assignments.find((tracking) => String(tracking.id) === assignmentsSelect.value);
            if (selected) {
                lastLocationSentAt = 0;
                updateTrip(selected, true);
            }
        });
        advanceStatusButton?.addEventListener('click', async () => {
            const action = advanceStatusButton.dataset.action;
            if (!currentTracking || !action) return;
            advanceStatusButton.disabled = true;
            try {
                const payload = {
                    action,
                    tracking_id: currentTracking.id,
                };
                if (action === 'status') payload.status = advanceStatusButton.dataset.nextStatus;
                await postDriverAction(payload);
                await refreshDriverAssignments();
            } catch (error) {
                if (locationState) locationState.textContent = error.message;
            } finally {
                advanceStatusButton.disabled = false;
            }
        });
    }

    function loadGoogleMaps() {
        if (!apiKey) {
            if (etaValue) etaValue.textContent = 'Configure Maps API key';
            showMessage('Add GOOGLE_MAPS_API_KEY to the server environment and enable Maps JavaScript API and Directions API. Restrict the key by website referrer.');
            return;
        }
        if (window.google && window.google.maps) {
            initializeMap();
            return;
        }

        const callbackName = 'buddyDukaanMapsReady';
        window[callbackName] = initializeMap;
        const script = document.createElement('script');
        script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&callback=${callbackName}&loading=async`;
        script.async = true;
        script.onerror = () => showMessage('Google Maps could not be loaded. Check the network and Google Maps API key configuration.');
        document.head.append(script);
    }

    if (mode === 'driver') {
        bindDriverControls();
        populateAssignments(assignments);
    } else {
        updateTrip(data.tracking, false);
    }
    loadGoogleMaps();
})();
