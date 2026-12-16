<?php

$confirmation = file_get_contents(__DIR__ . '/../cust/order-confirmation.php');
$cart = file_get_contents(__DIR__ . '/../cust/cart.php');
$trackingService = file_get_contents(__DIR__ . '/../Maps/TrackingService.php');
$trackingScript = file_get_contents(__DIR__ . '/../Maps/assets/tracking.js');
$feedbackScript = file_get_contents(__DIR__ . '/../Maps/assets/order-feedback.js');
$feedbackCss = file_get_contents(__DIR__ . '/../Maps/assets/order-feedback.css');
$routeService = file_get_contents(__DIR__ . '/../Maps/RouteService.php');
$trackingCss = file_get_contents(__DIR__ . '/../Maps/assets/tracking.css');
$customerMap = file_get_contents(__DIR__ . '/../Maps/customer.php');
$driverMap = file_get_contents(__DIR__ . '/../Maps/driver.php');
$customerPushScript = file_get_contents(__DIR__ . '/../cust/customer-push-notifications.js');
$customerPushSender = file_get_contents(__DIR__ . '/../src/CustomerPushNotifications.php');
$customerPushApi = file_get_contents(__DIR__ . '/../cust/api/customer-push-subscription.php');
$trackingSchema = file_get_contents(__DIR__ . '/../database/delivery_tracking.sql');
$trackingMigration = file_get_contents(__DIR__ . '/../database/delivery_tracking_status_phases.sql');
$pushSchema = file_get_contents(__DIR__ . '/../database/customer_push_subscriptions.sql');
$mapsCommon = file_get_contents(__DIR__ . '/../Maps/_common.php');
$profileImageMigration = file_get_contents(__DIR__ . '/../database/delivery_partner_profile_image.sql');

if ($confirmation === false || $cart === false || $trackingService === false
    || $trackingScript === false || $feedbackScript === false || $feedbackCss === false
    || $routeService === false || $trackingCss === false || $customerMap === false
    || $driverMap === false
    || $customerPushScript === false
    || $customerPushSender === false || $customerPushApi === false
    || $trackingSchema === false || $trackingMigration === false || $pushSchema === false
    || $mapsCommon === false || $profileImageMigration === false) {
    throw new RuntimeException('Customer tracking sources could not be read.');
}

foreach (['ADD COLUMN IF NOT EXISTS profile_image_url TEXT', 'profile_image_url_length_check'] as $fragment) {
    if (!str_contains($profileImageMigration, $fragment)) {
        throw new RuntimeException('Delivery partner profile image migration is incomplete.');
    }
}

if (!str_contains($mapsCommon, "header('X-Frame-Options: SAMEORIGIN');")
    || str_contains($mapsCommon, "header('X-Frame-Options: DENY');")) {
    throw new RuntimeException('Customer tracking must allow same-origin iframe embedding.');
}

foreach ([
    'json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR)',
    'if (!is_array($payload))',
] as $fragment) {
    if (!str_contains($mapsCommon, $fragment)) {
        throw new RuntimeException('Maps JSON parser fragment is missing: ' . $fragment);
    }
}

foreach ([
    'Finding a delivery partner',
    'pending_partner_acceptance',
    'Identity verified',
    'Call partner',
    'class="tracking-frame"',
    'embed=1',
    'tracking-status-title',
    'partner-card',
    'partner-photo',
    'delivery-partner-avatar.svg',
    'Call partner',
    'profile_image_url',
    'Live pickup and delivery route',
    'data-customer-push',
] as $fragment) {
    if (!str_contains($confirmation, $fragment)) {
        throw new RuntimeException('Order confirmation tracking fragment is missing: ' . $fragment);
    }

    if (str_contains($confirmation, '<h2>Delivery address</h2>')) {
        throw new RuntimeException('The bottom delivery address panel must be removed.');
    }

    foreach (['class="items"', 'order[\'subtotal\']', 'order[\'total\']'] as $fragment) {
        if (str_contains($confirmation, $fragment)) {
            throw new RuntimeException('Order summary must not be rendered on the tracking page: ' . $fragment);
        }
    }
}

foreach ([
    'enableDeliveryNotifications',
    'requestPermissionAndSubscribe',
    'await pushRequest',
] as $fragment) {
    if (!str_contains($cart, $fragment)) {
        throw new RuntimeException('Cart notification fragment is missing: ' . $fragment);
    }
}

foreach ([
    'pending_partner_acceptance',
    'WHERE t.id = \' . $trackingId . \' AND t.customer_id = \' . $customerId',
    'WHERE tracking_session_id IN (" . implode(\', \', $sessionIds) . ")',
    'going_to_shop',
    'arrived_at_shop',
    'collecting',
    'delivery_person_phone',
    'CustomerPushNotifications::sendTrackingUpdate',
] as $fragment) {
    if (!str_contains($trackingService, $fragment)) {
        throw new RuntimeException('Tracking service fragment is missing: ' . $fragment);
    }
}

foreach ([
    "url: '/images/delivery-scooter.png'",
    'const cartMapStyle = app.dataset.mapStyle ===',
    "color: cartMapStyle ? '#111111'",
    "color: cartMapStyle ? '#4b6fca'",
    "kind === 'destination' ? 12 : 9",
    "kind === 'destination'",
    '? 20',
    'disableDefaultUI: cartMapStyle ? false : true',
    'fullscreenControl: cartMapStyle',
    'zoom: cartMapStyle ? 11 : 5',
    'const routeColor = app.dataset.routeColor ||',
    'currentTracking.optimized_route.polyline',
    'optimized_route',
    'savedPath.length > 1',
    'currentTracking.optimized_route.points',
    'optimized_route',
    'publishCustomerEta',
    "type: 'buddydukaan:eta-update'",
    'const routeApiUrl = app.dataset.routeApi || apiUrl',
    'requestJson(routeApiUrl',
    'decodePolyline',
    'strokeColor: routeColor',
    'strokeOpacity: .9',
    'strokeWeight: 5',
    'geodesic: true',
    "strokeWeight: kind.startsWith('pickup-') ? 4 : 3",
    'pending_partner_acceptance',
    'Accept delivery request',
    'driverCall',
    'formatArrival',
    'speedEstimate',
    'Heavy traffic is affecting the route',
] as $fragment) {
    if (!str_contains($trackingScript, $fragment)) {
        throw new RuntimeException('Tracking map fragment is missing: ' . $fragment);
    }

    foreach ([
        'routes.googleapis.com/directions/v2:computeRoutes',
        'X-Goog-Api-Key',
        'GOOGLE_MAPS_API_KEY',
        'public static function compute',
        "gmdate('Y-m-d\\TH:i:s\\Z', time() + 60)",
    ] as $fragment) {
        if (!str_contains($routeService, $fragment)) {
            throw new RuntimeException('Server route service fragment is missing: ' . $fragment);
        }
    }

    if (str_contains($driverMap, 'data-map-style="cart"')) {
        throw new RuntimeException('Delivery partner map must use its own live tracking style.');
    }
    if (!str_contains($trackingScript, "url: '/images/delivery-scooter.png'")
        || !str_contains($trackingScript, 'scaledSize: new google.maps.Size(58, 58)')) {
        throw new RuntimeException('Delivery partner map must use the pasted scooter marker.');
    }

    foreach ([
        'function scooterHeading(heading)',
        'context.rotate((direction - 90) * Math.PI / 180)',
        'context.drawImage(image, -29, -29, 58, 58)',
        'updateDriverMarkerIcon(markers[kind], tracking.driver_heading_degrees)',
    ] as $fragment) {
        if (!str_contains($trackingScript, $fragment)) {
            throw new RuntimeException('Scooter heading fragment is missing: ' . $fragment);
        }
    }
}

if (str_contains($trackingScript, 'DirectionsService')
    || str_contains($trackingScript, 'DirectionsRenderer')) {
    throw new RuntimeException('Legacy Google Directions API usage must not remain.');
}

if (!str_contains($customerMap, 'id="driver-card" class="driver-card"')
    || !str_contains($trackingScript, "driverCard.hidden = tracking.status === 'delivered';")
    || !str_contains($trackingCss, '.driver-card[hidden] { display: none; }')
    || !str_contains($confirmation, 'in_array($order[\'tracking_status\'], [\'pending_partner_acceptance\', \'delivered\'], true)')
    || !str_contains($confirmation, "partnerCard.hidden = pending || status === 'delivered';")) {
    throw new RuntimeException('Delivery-person details must be hidden after delivery.');
}

if (!str_contains($customerMap, 'class="tracking-back-link" href="/cust/history.php"')
    || !str_contains($customerMap, 'aria-label="Back to order history"')) {
    throw new RuntimeException('Customer tracking must link back to order history.');
}

foreach ([$confirmation, $customerMap] as $feedbackPage) {
    if (!str_contains($feedbackPage, '/Maps/assets/order-feedback.css?v=1')
        || !str_contains($feedbackPage, '<fieldset class="feedback-rating">')
        || !str_contains($feedbackPage, 'data-rating-value')) {
        throw new RuntimeException('Modern accessible feedback controls are missing from a customer page.');
    }
}
if (!str_contains($feedbackCss, '.star-rating input:focus-visible + label')
    || !str_contains($feedbackCss, '.feedback-recipient button[type="submit"]')
    || !str_contains($feedbackScript, 'ratingValue.textContent = rating > 0 ? `${rating} out of 5` : \'Select a star\';')) {
    throw new RuntimeException('Accessible feedback styling or rating confirmation is missing.');
}

foreach (['$isEmbed', 'tracking-app<?= $isEmbed', "'embed'", 'data-route-color="#111111"', 'data-map-style="cart"'] as $fragment) {
    if (!str_contains($customerMap, $fragment)) {
        throw new RuntimeException('Map embed fragment is missing: ' . $fragment);
    }

    foreach (['embed-eta-card', 'embed-eta-value', 'embed-distance-value'] as $fragment) {
        if (str_contains($customerMap, $fragment)) {
            throw new RuntimeException('ETA must not appear inside the customer map: ' . $fragment);
        }
    }

    foreach (['estimated-arrival', 'buddydukaan:eta-update'] as $fragment) {
        if (!str_contains($confirmation, $fragment)) {
            throw new RuntimeException('Customer ETA fragment is missing: ' . $fragment);
        }

        foreach (['embed-eta-card', 'embed-eta-value', 'embed-distance-value'] as $fragment) {
            if (str_contains($customerMap, $fragment)) {
                throw new RuntimeException('ETA must not appear inside the customer map: ' . $fragment);
            }
        }

        foreach (['estimated-arrival', 'estimated-distance'] as $fragment) {
            if (str_contains($confirmation, 'id="' . $fragment . '"')) {
                throw new RuntimeException('Duplicate ETA display must not remain: ' . $fragment);
            }
        }

        foreach (['header-estimated-arrival', 'Estimated arrival', 'headerEstimatedArrival.textContent = eta'] as $fragment) {
            if (!str_contains($confirmation, $fragment)) {
                throw new RuntimeException('Header ETA fragment is missing: ' . $fragment);
            }

            foreach (['order-recenter-map', 'buddydukaan:recenter-map', 'aria-label="Recenter map"'] as $fragment) {
                if (!str_contains($confirmation, $fragment)) {
                    throw new RuntimeException('Order confirmation recenter fragment is missing: ' . $fragment);
                }
            }

            if (!str_contains($trackingScript, "event.data.type !== 'buddydukaan:recenter-map'")
                || !str_contains($trackingScript, 'fitMap();')) {
                throw new RuntimeException('Embedded recenter message handling is incomplete.');
            }

            foreach (['continue-link', 'Continue shopping'] as $fragment) {
                if (!str_contains($confirmation, $fragment)) {
                    throw new RuntimeException('Responsive header action fragment is missing: ' . $fragment);
                }

                if (!str_contains($confirmation, 'header-actions')
                    || !str_contains($confirmation, '<a class="continue-link" href="/category.php">Continue shopping</a>')) {
                    throw new RuntimeException('Continue Shopping must be arranged in the header.');
                }

                if (str_contains($confirmation, 'Follow the pickup route and delivery partner in real time.')) {
                    throw new RuntimeException('The header subtitle must be removed.');
                }

                foreach (['linear-gradient(135deg, var(--green), var(--green-dark))', 'transition: transform .18s ease', 'content: "→"'] as $fragment) {
                    if (!str_contains($confirmation, $fragment)) {
                        throw new RuntimeException('Modern Continue Shopping style fragment is missing: ' . $fragment);
                    }
                }
            }

            foreach (['id="recenter-map"', 'aria-label="Recenter map"'] as $fragment) {
                if (!str_contains($customerMap, $fragment)) {
                    throw new RuntimeException('Customer recenter control fragment is missing: ' . $fragment);
                }

                foreach (['<circle cx="12" cy="12" r="4"></circle>', 'M12 2v4M12 18v4M2 12h4M18 12h4'] as $fragment) {
                    if (!str_contains($customerMap, $fragment)) {
                        throw new RuntimeException('Standard recenter icon fragment is missing: ' . $fragment);
                    }
                }

                if (!str_contains($trackingScript, "document.getElementById('recenter-map')?.addEventListener('click', fitMap)")) {
                    throw new RuntimeException('Recenter control must be wired to fitMap.');
                }
            }

            if (!str_contains($confirmation, '<span class="header-eta-label"><i class="heartbeat" aria-hidden="true"></i>Estimated arrival</span>')) {
                throw new RuntimeException('Heartbeat dot must appear before the Estimated arrival label.');
            }
        }
    }

    foreach (['legend-driver'] as $fragment) {
        if (!str_contains($customerMap, $fragment)) {
            throw new RuntimeException('Customer map legend fragment is missing: ' . $fragment);
        }

        if (!str_contains($customerMap, '<img class="legend-driver" src="/images/delivery-scooter.png"')
            || !str_contains($trackingCss, '.map-legend img.legend-driver')
            || !str_contains($trackingCss, 'width: 20px')
            || !str_contains($trackingCss, 'background: transparent')) {
            throw new RuntimeException('Customer legend must use the delivery scooter image.');
        }

        if (!str_contains($trackingCss, '.legend-store { background: #111111; }')) {
            throw new RuntimeException('Customer store legend must be black.');
        }
    }
}

if (!str_contains($trackingCss, '.tracking-app-embed .tracking-layout')
    || !str_contains($trackingCss, '.tracking-app-embed .map-stage')) {
    throw new RuntimeException('Map embed styles are incomplete.');
}

foreach ([
    'requestPermissionAndSubscribe',
    'customer-push-subscription.php',
    'applicationServerKey',
] as $fragment) {
    if (!str_contains($customerPushScript, $fragment)) {
        throw new RuntimeException('Customer push script fragment is missing: ' . $fragment);
    }
}

foreach (['customer_push_subscriptions', 'sendTrackingUpdate', 'tracking_status'] as $fragment) {
    if (!str_contains($customerPushSender, $fragment)) {
        throw new RuntimeException('Customer push sender fragment is missing: ' . $fragment);
    }
}
foreach (['customer_push_subscriptions', 'customer_push_csrf'] as $fragment) {
    if (!str_contains($customerPushApi, $fragment)) {
        throw new RuntimeException('Customer push API fragment is missing: ' . $fragment);
    }
}

foreach ([
    'pending_partner_acceptance',
    'going_to_shop',
    'arrived_at_shop',
    'collecting',
] as $fragment) {
    if (!str_contains($trackingSchema, $fragment)
        || !str_contains($trackingMigration, $fragment)) {
        throw new RuntimeException('Tracking status migration fragment is missing: ' . $fragment);
    }
}

if (!str_contains($pushSchema, 'customer_push_subscriptions')
    || !str_contains($pushSchema, 'UNIQUE (customer_id, endpoint)')) {
    throw new RuntimeException('Customer push subscription schema is incomplete.');
}

$scripts = [
    'tracking-script' => $trackingScript,
    'customer-push-script' => $customerPushScript,
];
foreach ($scripts as $name => $source) {
    $scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'customer-tracking-' . uniqid('', true) . '.js';
    try {
        if (file_put_contents($scriptPath, $source) === false) {
            throw new RuntimeException('The ' . $name . ' script could not be written.');
        }
        $output = [];
        $exitCode = 0;
        exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
        if ($exitCode !== 0) {
            throw new RuntimeException(implode("\n", $output));
        }
    } finally {
        if (is_file($scriptPath) && !unlink($scriptPath)) {
            throw new RuntimeException('Temporary ' . $name . ' script could not be removed.');
        }
    }
}

echo "Customer tracking test passed.\n";
