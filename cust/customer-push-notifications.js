(function () {
    const controls = document.querySelector('[data-customer-push]');
    if (!controls) return;

    const csrfToken = controls.dataset.csrfToken;
    const publicKey = controls.dataset.vapidPublicKey;
    const configIssues = controls.dataset.pushConfigIssues;
    const status = controls.querySelector('[data-customer-push-status]');
    const enableButton = controls.querySelector('[data-customer-push-enable]');
    let registration = null;

    function appleMobileMessage() {
        const isAppleMobile = /iPad|iPhone|iPod/.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        const isStandalone = navigator.standalone === true
            || window.matchMedia('(display-mode: standalone)').matches;
        if (isAppleMobile && !isStandalone) {
            return 'On iPhone or iPad, add BuddyDukaan to your Home Screen and open it from there to enable delivery notifications.';
        }
        const iosVersion = navigator.userAgent.match(/OS (\d+)[._](\d+)/);
        const supportsIosWebPush = iosVersion !== null
            && (Number(iosVersion[1]) > 16
                || (Number(iosVersion[1]) === 16 && Number(iosVersion[2]) >= 4));
        if (isAppleMobile && !supportsIosWebPush) {
            return 'Delivery notifications on iPhone or iPad require iOS/iPadOS 16.4 or newer.';
        }
        return '';
    }

    function setStatus(message) {
        if (status) status.textContent = message;
    }

    function publicKeyBytes(value) {
        const padded = value + '='.repeat((4 - value.length % 4) % 4);
        const decoded = window.atob(padded.replace(/-/g, '+').replace(/_/g, '/'));
        const bytes = new Uint8Array(decoded.length);
        for (let index = 0; index < decoded.length; index += 1) {
            bytes[index] = decoded.charCodeAt(index);
        }
        return bytes;
    }

    async function sendSubscription(action, subscription) {
        const response = await fetch('/cust/api/customer-push-subscription.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
                'Accept': 'application/json',
            },
            cache: 'no-store',
            body: JSON.stringify({
                action,
                subscription: subscription && subscription.toJSON ? subscription.toJSON() : subscription,
                endpoint: subscription && subscription.endpoint,
            }),
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Delivery notifications could not be saved.');
        }
    }

    async function registerWorker() {
        return navigator.serviceWorker.register('../service-worker.js', { scope: '../' });
    }

    async function subscribe() {
        if (!registration) {
            registration = await registerWorker();
            await navigator.serviceWorker.ready;
        }
        let subscription = await registration.pushManager.getSubscription();
        if (!subscription) {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: publicKeyBytes(publicKey),
            });
        }
        await sendSubscription('subscribe', subscription);
        setStatus('Delivery notifications are enabled on this device.');
        if (enableButton) enableButton.hidden = true;
        return true;
    }

    async function requestPermissionAndSubscribe() {
        const appleMessage = appleMobileMessage();
        if (appleMessage) {
            setStatus(appleMessage);
            return false;
        }
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            setStatus('Delivery notifications are unavailable in this browser.');
            return false;
        }
        if (!publicKey) {
            setStatus(configIssues
                ? 'Delivery notifications are not configured: ' + configIssues
                : 'Delivery notifications are not configured on this server.');
            return false;
        }
        try {
            let permission = Notification.permission;
            if (permission !== 'granted') {
                permission = await Notification.requestPermission();
            }
            if (permission !== 'granted') {
                setStatus(permission === 'denied'
                    ? 'Notifications were blocked. Allow them in browser settings for delivery updates.'
                    : 'Notification permission was not granted.');
                return false;
            }
            await subscribe();
            return true;
        } catch (error) {
            console.error('Could not enable customer delivery notifications:', error);
            setStatus(error.message || 'Delivery notifications could not be enabled.');
            return false;
        }
    }

    async function initialize() {
        const appleMessage = appleMobileMessage();
        if (appleMessage) {
            setStatus(appleMessage);
            if (enableButton) enableButton.hidden = true;
            return;
        }
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            setStatus('Delivery notifications are unavailable in this browser.');
            if (enableButton) enableButton.hidden = true;
            return;
        }
        if (!publicKey) {
            setStatus(configIssues
                ? 'Delivery notifications are not configured: ' + configIssues
                : 'Delivery notifications are not configured on this server.');
            if (enableButton) enableButton.hidden = true;
            return;
        }
        registration = await registerWorker();
        await navigator.serviceWorker.ready;
        if (Notification.permission === 'granted') {
            await subscribe();
            return;
        }
        setStatus('Enable notifications to receive delivery updates.');
        if (enableButton) enableButton.hidden = false;
    }

    if (enableButton) {
        enableButton.addEventListener('click', function () {
            requestPermissionAndSubscribe();
        });
    }

    window.customerPushNotifications = {
        requestPermissionAndSubscribe,
    };

    initialize().catch(function (error) {
        console.error('Could not initialize customer delivery notifications:', error);
        setStatus(error.message || 'Delivery notifications could not be initialized.');
    });
}());
