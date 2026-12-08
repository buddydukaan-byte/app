<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/CustomerCatalogSettings.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.customer_catalog.view');
$canManageSettings = $adminAuth->hasPermission('admin.customer_catalog.manage');
$pdo = Database::getConnection();

$errorMessage = '';
$successMessage = '';
$radiusKm = null;
$citySettings = [];
$cityForm = [
    'city_name' => '',
    'state_name' => '',
    'country_name' => '',
    'latitude' => '',
    'longitude' => '',
    'store_radius_km' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$canManageSettings) {
    http_response_code(403);
    exit('You do not have permission to change customer catalog settings.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$adminAuth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This form expired. Reload the page and try again.';
    } else {
        try {
            $formAction = $_POST['form_action'] ?? '';
            if ($formAction === 'save_default_radius') {
                $radiusKm = CustomerCatalogSettings::saveStoreRadiusKm(
                    $pdo,
                    $_POST['store_radius_km'] ?? null
                );
                $successMessage = 'Fallback radius saved.';
            } elseif ($formAction === 'save_city_radius') {
                $cityForm = [
                    'city_name' => (string)($_POST['city_name'] ?? ''),
                    'state_name' => (string)($_POST['state_name'] ?? ''),
                    'country_name' => (string)($_POST['country_name'] ?? ''),
                    'latitude' => (string)($_POST['latitude'] ?? ''),
                    'longitude' => (string)($_POST['longitude'] ?? ''),
                    'store_radius_km' => (string)($_POST['city_radius_km'] ?? ''),
                ];
                $savedCity = CustomerCatalogSettings::saveCityRadiusKm(
                    $pdo,
                    $cityForm['city_name'],
                    $cityForm['state_name'],
                    $cityForm['country_name'],
                    $cityForm['latitude'],
                    $cityForm['longitude'],
                    $cityForm['store_radius_km']
                );
                $cityForm = [
                    'city_name' => $savedCity['city_name'],
                    'state_name' => $savedCity['state_name'],
                    'country_name' => $savedCity['country_name'],
                    'latitude' => (string)$savedCity['latitude'],
                    'longitude' => (string)$savedCity['longitude'],
                    'store_radius_km' => (string)$savedCity['store_radius_km'],
                ];
                $successMessage = 'City radius saved.';
            } else {
                throw new InvalidArgumentException('Choose a valid settings action.');
            }
        } catch (InvalidArgumentException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Customer catalog settings could not be saved: ' . $exception->getMessage());
            $errorMessage = 'Could not save customer catalog settings. Check the application error log.';
        }
    }
}

try {
    if ($radiusKm === null) {
        $radiusKm = CustomerCatalogSettings::getStoreRadiusKm($pdo);
    }
} catch (Throwable $exception) {
    error_log('Customer catalog settings could not be loaded: ' . $exception->getMessage());
    $errorMessage = $errorMessage !== ''
        ? $errorMessage
        : 'Customer catalog settings are unavailable. Apply database/customer_catalog_radius.sql and try again.';
}

try {
    $citySettings = CustomerCatalogSettings::getCitySettings($pdo);
} catch (Throwable $exception) {
    error_log('Customer city catalog settings could not be loaded: ' . $exception->getMessage());
    $errorMessage = $errorMessage !== ''
        ? $errorMessage
        : 'City settings are unavailable. Apply database/customer_catalog_city_radius.sql and try again.';
}

adminLayoutStart($adminAuth, 'Customer catalog settings');
?>
<style>
    .city-suggestions { max-height: 220px; overflow-y: auto; margin-top: 8px; border: 1px solid #e1e9e2; border-radius: 9px; }
    .city-suggestions[hidden] { display: none; }
    .city-suggestion { width: 100%; padding: 11px; border: 0; border-radius: 0; background: #fff; color: #17211b; text-align: left; cursor: pointer; }
    .city-suggestion + .city-suggestion { border-top: 1px solid #e8eee9; }
    .city-suggestion:hover, .city-suggestion:focus { background: var(--primary-light); }
    .city-table-actions { white-space: nowrap; }
</style>
<section class="card">
    <h1>Customer product availability</h1>
    <p>Onboard each city with Google Maps, then set the maximum straight-line distance from the customer's saved delivery address. Category results use that city's radius; cities not yet onboarded continue to use the fallback radius. Only online stores with coordinates and in-stock products are included.</p>

    <?php if ($errorMessage !== ''): ?>
        <div class="notice error" role="alert"><?= AdminAuth::escape($errorMessage) ?></div>
    <?php elseif ($successMessage !== ''): ?>
        <div class="notice" role="status"><?= AdminAuth::escape($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($radiusKm !== null): ?>
        <?php if ($canManageSettings): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($adminAuth->csrfToken()) ?>">
                <input type="hidden" name="form_action" value="save_default_radius">
                <div class="fields">
                    <label for="store_radius_km">Fallback radius for cities not onboarded (km)
                        <input
                            id="store_radius_km"
                            name="store_radius_km"
                            type="number"
                            min="<?= CustomerCatalogSettings::MIN_STORE_RADIUS_KM ?>"
                            max="<?= CustomerCatalogSettings::MAX_STORE_RADIUS_KM ?>"
                            step="0.1"
                            required
                            value="<?= number_format($radiusKm, 2, '.', '') ?>"
                        >
                    </label>
                </div>
                <p class="muted">Allowed range: <?= CustomerCatalogSettings::MIN_STORE_RADIUS_KM ?>-<?= CustomerCatalogSettings::MAX_STORE_RADIUS_KM ?> km. Existing default: 3 km.</p>
                <button type="submit">Save fallback radius</button>
            </form>
        <?php else: ?>
            <div class="notice">Fallback radius for cities not onboarded: <?= number_format($radiusKm, 2) ?> km. You have read-only access.</div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="card">
    <h2>City onboarding</h2>
    <p>Search Google Maps for a city and set its customer product availability radius. Saving an already onboarded city updates its existing radius.</p>
    <?php if ($canManageSettings): ?>
        <form method="post" id="cityRadiusForm">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($adminAuth->csrfToken()) ?>">
            <input type="hidden" name="form_action" value="save_city_radius">
            <div class="fields">
                <label for="citySearch">City (Google Maps)
                    <input
                        id="citySearch"
                        type="search"
                        autocomplete="off"
                        maxlength="160"
                        placeholder="Search for a city"
                        value="<?= $cityForm['city_name'] !== '' ? AdminAuth::escape($cityForm['city_name'] . ', ' . $cityForm['state_name'] . ', ' . $cityForm['country_name']) : '' ?>"
                        required
                    >
                </label>
                <label for="city_radius_km">Customer product availability radius (km)
                    <input
                        id="city_radius_km"
                        name="city_radius_km"
                        type="number"
                        min="<?= CustomerCatalogSettings::MIN_STORE_RADIUS_KM ?>"
                        max="<?= CustomerCatalogSettings::MAX_STORE_RADIUS_KM ?>"
                        step="0.1"
                        value="<?= AdminAuth::escape($cityForm['store_radius_km']) ?>"
                        required
                    >
                </label>
            </div>
            <div class="city-suggestions" id="citySuggestions" role="listbox" aria-label="Google Maps city suggestions" hidden></div>
            <p class="muted" id="citySelection" role="status" aria-live="polite">
                <?php if ($cityForm['city_name'] !== ''): ?>
                    Selected: <?= AdminAuth::escape($cityForm['city_name'] . ', ' . $cityForm['state_name'] . ', ' . $cityForm['country_name']) ?>
                <?php else: ?>
                    Select a Google Maps suggestion before saving.
                <?php endif; ?>
            </p>
            <p class="notice error" id="citySearchError" role="alert" hidden></p>
            <input type="hidden" name="city_name" id="cityName" value="<?= AdminAuth::escape($cityForm['city_name']) ?>">
            <input type="hidden" name="state_name" id="stateName" value="<?= AdminAuth::escape($cityForm['state_name']) ?>">
            <input type="hidden" name="country_name" id="countryName" value="<?= AdminAuth::escape($cityForm['country_name']) ?>">
            <input type="hidden" name="latitude" id="cityLatitude" value="<?= AdminAuth::escape($cityForm['latitude']) ?>">
            <input type="hidden" name="longitude" id="cityLongitude" value="<?= AdminAuth::escape($cityForm['longitude']) ?>">
            <button type="submit">Save city radius</button>
        </form>
    <?php endif; ?>

    <h2>Onboarded cities</h2>
    <?php if ($citySettings === []): ?>
        <p class="muted">No cities have been onboarded yet.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>City</th><th>Radius</th><?php if ($canManageSettings): ?><th>Action</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($citySettings as $city): ?>
                    <tr>
                        <td><?= AdminAuth::escape($city['city_name'] . ', ' . $city['state_name'] . ', ' . $city['country_name']) ?></td>
                        <td><?= number_format((float)$city['store_radius_km'], 2) ?> km</td>
                        <?php if ($canManageSettings): ?>
                            <td class="city-table-actions">
                                <button
                                    type="button"
                                    class="secondary edit-city-radius"
                                    data-city="<?= AdminAuth::escape($city['city_name']) ?>"
                                    data-state="<?= AdminAuth::escape($city['state_name']) ?>"
                                    data-country="<?= AdminAuth::escape($city['country_name']) ?>"
                                    data-latitude="<?= AdminAuth::escape($city['latitude']) ?>"
                                    data-longitude="<?= AdminAuth::escape($city['longitude']) ?>"
                                    data-radius="<?= AdminAuth::escape($city['store_radius_km']) ?>"
                                >Edit radius</button>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php if ($canManageSettings): ?>
<script>
    const googleMapsApiKey = <?= json_encode(
        $_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '',
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    ) ?>;
    const citySearch = document.getElementById('citySearch');
    const citySuggestions = document.getElementById('citySuggestions');
    const citySelection = document.getElementById('citySelection');
    const citySearchError = document.getElementById('citySearchError');
    let mapsLoader = null;
    let placesLibrary = null;
    let autocompleteSessionToken = null;
    let citySearchTimer = null;
    let citySearchRequestId = 0;

    function loadGoogleMaps() {
        if (window.google && window.google.maps) return Promise.resolve(window.google.maps);
        if (!googleMapsApiKey) return Promise.reject(new Error('Google Maps is not configured.'));
        if (!mapsLoader) {
            mapsLoader = new Promise((resolve, reject) => {
                const callbackName = 'buddyDukaanAdminCityMapsReady';
                window[callbackName] = () => {
                    delete window[callbackName];
                    if (window.google && window.google.maps) resolve(window.google.maps);
                    else reject(new Error('Google Maps could not be initialized.'));
                };
                const script = document.createElement('script');
                script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(googleMapsApiKey)}&callback=${callbackName}&loading=async`;
                script.async = true;
                script.onerror = () => {
                    delete window[callbackName];
                    reject(new Error('Google Maps could not be loaded.'));
                };
                document.head.appendChild(script);
            }).catch(error => {
                mapsLoader = null;
                throw error;
            });
        }
        return mapsLoader;
    }

    async function getPlacesLibrary() {
        if (!placesLibrary) {
            placesLibrary = loadGoogleMaps().then(maps => maps.importLibrary('places')).catch(error => {
                placesLibrary = null;
                throw error;
            });
        }
        return placesLibrary;
    }

    function getAddressComponent(components, type) {
        const component = components.find(item => item.types.includes(type));
        return component ? (component.longText || component.long_name || '') : '';
    }

    function getCityComponent(components) {
        const cityTypes = ['locality', 'postal_town', 'administrative_area_level_2'];
        const component = components.find(item => cityTypes.some(type => item.types.includes(type)));
        return component ? (component.longText || component.long_name || '') : '';
    }

    function clearSelectedCity() {
        ['cityName', 'stateName', 'countryName', 'cityLatitude', 'cityLongitude'].forEach(id => {
            document.getElementById(id).value = '';
        });
        citySelection.textContent = 'Select a Google Maps suggestion before saving.';
    }

    function showCitySearchError(message) {
        citySearchError.textContent = message;
        citySearchError.hidden = !message;
    }

    function selectCity(city, state, country, latitude, longitude, label) {
        document.getElementById('cityName').value = city;
        document.getElementById('stateName').value = state;
        document.getElementById('countryName').value = country;
        document.getElementById('cityLatitude').value = String(latitude);
        document.getElementById('cityLongitude').value = String(longitude);
        citySearch.value = label;
        citySelection.textContent = `Selected: ${city}, ${state}, ${country}`;
        autocompleteSessionToken = null;
    }

    async function fetchGeocodedCitySuggestions(query, requestId) {
        try {
            const response = await fetch(
                `/dukaan/api/customer-catalog.php?action=locations&q=${encodeURIComponent(query)}`,
                { headers: { 'Accept': 'application/json' } }
            );
            const result = await response.json();
            if (requestId !== citySearchRequestId || query !== citySearch.value.trim()) return;
            if (!response.ok || !result.success || !Array.isArray(result.locations)) {
                throw new Error(result.message || 'Google Maps location search is unavailable.');
            }

            const locations = result.locations.filter(location =>
                typeof location.city === 'string' && location.city.trim() !== ''
                && typeof location.state === 'string' && location.state.trim() !== ''
                && typeof location.country === 'string' && location.country.trim() !== ''
                && Number.isFinite(Number(location.latitude))
                && Number.isFinite(Number(location.longitude))
            );
            const fragment = document.createDocumentFragment();
            for (const location of locations) {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'city-suggestion';
                option.setAttribute('role', 'option');
                option.textContent = location.address_label;
                option.addEventListener('click', () => {
                    selectCity(
                        location.city,
                        location.state,
                        location.country,
                        location.latitude,
                        location.longitude,
                        location.address_label
                    );
                    citySuggestions.hidden = true;
                    showCitySearchError('');
                });
                fragment.appendChild(option);
            }
            citySuggestions.replaceChildren(fragment);
            citySuggestions.hidden = fragment.childElementCount === 0;
            showCitySearchError(fragment.childElementCount === 0
                ? 'Google returned no city matches. Try a city name with its state.'
                : '');
        } catch (error) {
            if (requestId === citySearchRequestId) {
                citySuggestions.hidden = true;
                showCitySearchError(error.message || 'Google Maps city search is unavailable.');
                console.error('Could not fetch Google city suggestions:', error);
            }
        }
    }

    async function fetchCitySuggestions(query, requestId) {
        try {
            const places = await getPlacesLibrary();
            if (requestId !== citySearchRequestId || query !== citySearch.value.trim()) return;
            if (!autocompleteSessionToken) {
                autocompleteSessionToken = new places.AutocompleteSessionToken();
            }
            const response = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                input: query,
                language: 'en-IN',
                region: 'in',
                sessionToken: autocompleteSessionToken
            });
            if (requestId !== citySearchRequestId || query !== citySearch.value.trim()) return;

            const fragment = document.createDocumentFragment();
            for (const suggestion of response.suggestions) {
                const prediction = suggestion.placePrediction;
                if (!prediction) continue;
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'city-suggestion';
                option.setAttribute('role', 'option');
                option.textContent = prediction.text.toString();
                option.addEventListener('click', async () => {
                    citySuggestions.hidden = true;
                    showCitySearchError('');
                    try {
                        const place = prediction.toPlace();
                        await place.fetchFields({ fields: ['location', 'addressComponents', 'displayName'] });
                        const components = place.addressComponents || [];
                        const city = getCityComponent(components);
                        const state = getAddressComponent(components, 'administrative_area_level_1');
                        const country = getAddressComponent(components, 'country');
                        if (!place.location || !city || !state || !country) {
                            throw new Error('Google Maps did not return a complete city, state, and country. Select another result.');
                        }
                        selectCity(
                            city,
                            state,
                            country,
                            place.location.lat(),
                            place.location.lng(),
                            place.displayName?.text || prediction.text.toString()
                        );
                    } catch (error) {
                        showCitySearchError(error.message || 'Could not load this Google Maps city.');
                    }
                });
                fragment.appendChild(option);
            }
            if (fragment.childElementCount === 0) {
                await fetchGeocodedCitySuggestions(query, requestId);
                return;
            }
            citySuggestions.replaceChildren(fragment);
            citySuggestions.hidden = false;
            showCitySearchError('');
        } catch (error) {
            if (requestId === citySearchRequestId) {
                console.error('Google Places city autocomplete failed:', error);
                await fetchGeocodedCitySuggestions(query, requestId);
            }
        }
    }

    citySearch.addEventListener('input', () => {
        clearTimeout(citySearchTimer);
        const query = citySearch.value.trim();
        const requestId = ++citySearchRequestId;
        citySuggestions.replaceChildren();
        citySuggestions.hidden = true;
        showCitySearchError('');
        clearSelectedCity();
        if (query.length < 2) {
            autocompleteSessionToken = null;
            return;
        }
        citySearchTimer = setTimeout(() => fetchCitySuggestions(query, requestId), 250);
    });

    document.querySelectorAll('.edit-city-radius').forEach(button => {
        button.addEventListener('click', () => {
            const values = {
                cityName: button.dataset.city,
                stateName: button.dataset.state,
                countryName: button.dataset.country,
                cityLatitude: button.dataset.latitude,
                cityLongitude: button.dataset.longitude
            };
            Object.entries(values).forEach(([id, value]) => {
                document.getElementById(id).value = value || '';
            });
            citySearch.value = `${button.dataset.city}, ${button.dataset.state}, ${button.dataset.country}`;
            document.getElementById('city_radius_km').value = button.dataset.radius;
            citySelection.textContent = `Selected: ${button.dataset.city}, ${button.dataset.state}, ${button.dataset.country}`;
            showCitySearchError('');
            document.getElementById('cityRadiusForm').scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    });
</script>
<?php endif; ?>
<?php adminLayoutEnd(); ?>
