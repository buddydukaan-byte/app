# BuddyDukaan Maps tracking

The Maps module provides a custom-styled Google map for customer delivery tracking and the delivery-person portal. It uses Google Maps JavaScript API for the map and traffic layer, and Directions API for driving routes and traffic-aware ETA.

## Setup

1. Set `GOOGLE_MAPS_API_KEY` in `.env`.
2. Enable Maps JavaScript API and Routes API for the key. Use a server-appropriate Routes API key restriction; restrict the browser Maps JavaScript key to the BuddyDukaan website's HTTP referrers.
3. Ensure the `shops`, `customers`, `cust_address`, and `delivery_persons` tables exist, then run `database/delivery_tracking.sql`.
   - `shops` is created by the existing application schema.
   - `customers` and `cust_address` are initialized by `CustomerAuth`.
   - `delivery_persons` is created by `database/delivery_portal.sql`.

## Integration point

There is no order/payment workflow in the application yet. When a paid order is created and a delivery person is assigned, the order flow can create its tracking record:

Pass the unique stores in the order's intended pickup sequence:

```php
$trackingId = (new TrackingService())->createTrackingForOrder(
    $orderReference,
    $customerId,
    $deliveryPersonId,
    $shopIds,
    $deliveryAddressId
);
```

Then link the customer to `/Maps/customer.php?id=<trackingId>`. The page requires the owning customer to be signed in. It supports multiple store pickups before the final customer destination. Delivery partners open `/Delivery/tracking.php`; location sharing starts only after they explicitly enable it and grant browser permission.

Driver location uses browser geolocation and therefore requires HTTPS outside localhost. Browser background execution can pause location updates, so the tracking page should remain open during an active delivery.
