(function () {
    const controls = document.querySelector('[data-shop-push]');
    if (!controls) return;

    const shopId = controls.dataset.shopId;
    const csrfToken = controls.dataset.csrfToken;
    const publicKey = controls.dataset.vapidPublicKey;
    const configIssues = controls.dataset.pushConfigIssues;
    const status = controls.querySelector('[data-push-status]');
    const enableButton = controls.querySelector('[data-push-enable]');
    const disableButton = controls.querySelector('[data-push-disable]');
    let pushRegistration = null;

    function setStatus(message) {
        status.textContent = message;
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
        const response = await fetch('api/shop-push-subscription.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
                'Accept': 'application/json',
            },
            cache: 'no-store',
            body: JSON.stringify({
                action: action,
                shop_id: shopId,
                subscription: subscription,
                endpoint: subscription && subscription.endpoint,
            }),
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'The notification settings could not be saved.');
        }
    }

    function setEnabled(enabled) {
        enableButton.hidden = enabled;
        disableButton.hidden = !enabled;
    }

    async function registerWorker() {
        return navigator.serviceWorker.register('../service-worker.js', { scope: '../' });
    }

    function syncOrderAlertMode(registration, mode) {
        const worker = registration.active || registration.waiting || registration.installing;
        if (!worker) return;

        if (!mode) {
            try {
                mode = window.localStorage.getItem('buddydukaan-order-alert-mode-' + shopId)
                    || 'sound-vibrate';
            } catch (error) {
                console.warn('Order alert preference could not be read for push notifications:', error);
                mode = 'sound-vibrate';
            }
        }
        worker.postMessage({
            type: 'set-order-alert-mode',
            shopId: shopId,
            mode: mode,
        });
    }

    window.addEventListener('buddydukaan:order-alert-mode-change', function (event) {
        if (!event.detail || String(event.detail.shopId) !== String(shopId) || !pushRegistration) return;
        syncOrderAlertMode(pushRegistration, event.detail.mode);
    });

    async function initialize() {
        const isAppleMobile = /iPad|iPhone|iPod/.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        const isStandalone = navigator.standalone === true
            || window.matchMedia('(display-mode: standalone)').matches;
        if (isAppleMobile && !isStandalone) {
            setStatus('On iPhone or iPad, open this page in Safari, choose Share → Add to Home Screen, then launch BuddyDukaan from its Home Screen icon to enable push notifications.');
            enableButton.hidden = true;
            disableButton.hidden = true;
            return;
        }
        const iosVersion = navigator.userAgent.match(/OS (\d+)[._](\d+)/);
        const supportsIosWebPush = iosVersion !== null
            && (Number(iosVersion[1]) > 16
                || (Number(iosVersion[1]) === 16 && Number(iosVersion[2]) >= 4));
        if (isAppleMobile && !supportsIosWebPush) {
            setStatus('Web Push on iPhone or iPad requires iOS/iPadOS 16.4 or newer. Update iOS, then add BuddyDukaan to the Home Screen.');
            enableButton.hidden = true;
            disableButton.hidden = true;
            return;
        }
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            setStatus('Push notifications are unavailable in this browser context. Open the HTTPS site in an up-to-date supported browser; on iPhone/iPad, launch it from the Home Screen.');
            enableButton.hidden = true;
            disableButton.hidden = true;
            return;
        }
        if (!publicKey) {
            setStatus(configIssues
                ? 'Push notifications are not configured: ' + configIssues
                : 'Push notifications are not configured on this server. Check that the latest app code is deployed.');
            enableButton.hidden = true;
            disableButton.hidden = true;
            return;
        }
        if (Notification.permission === 'denied') {
            setStatus('Notifications are blocked for this site. Allow them in browser settings to receive order alerts.');
            enableButton.hidden = true;
            disableButton.hidden = true;
            return;
        }
        pushRegistration = await registerWorker();
        await navigator.serviceWorker.ready;
        syncOrderAlertMode(pushRegistration);
        if (Notification.permission !== 'granted') {
            setStatus('Enable notifications once to receive order alerts, including when this page is not open.');
            setEnabled(false);
            return;
        }

        const subscription = await pushRegistration.pushManager.getSubscription();
        if (!subscription) {
            setStatus('Notifications are allowed, but order alerts are not enabled on this device.');
            setEnabled(false);
            return;
        }
        await sendSubscription('subscribe', subscription.toJSON());
        setStatus('Order notifications are enabled on this device.');
        setEnabled(true);
    }

    enableButton.addEventListener('click', async function () {
        enableButton.disabled = true;
        try {
            const permission = await Notification.requestPermission();
            if (permission !== 'granted') {
                setStatus(permission === 'denied'
                    ? 'Notifications were blocked. Allow them in browser settings to receive order alerts.'
                    : 'Notification permission was not granted.');
                return;
            }

            let subscription = await pushRegistration.pushManager.getSubscription();
            if (!subscription) {
                subscription = await pushRegistration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: publicKeyBytes(publicKey),
                });
            }
            await sendSubscription('subscribe', subscription.toJSON());
            setStatus('Order notifications are enabled on this device.');
            setEnabled(true);
        } catch (error) {
            console.error('Could not enable shop push notifications:', error);
            setStatus(error.message || 'Could not enable notifications. Please try again.');
        } finally {
            enableButton.disabled = false;
        }
    });

    disableButton.addEventListener('click', async function () {
        disableButton.disabled = true;
        try {
            const subscription = await pushRegistration.pushManager.getSubscription();
            if (subscription) {
                await sendSubscription('unsubscribe', subscription.toJSON());
                await subscription.unsubscribe();
            }
            setStatus('Order notifications are disabled on this device.');
            setEnabled(false);
        } catch (error) {
            console.error('Could not disable shop push notifications:', error);
            setStatus(error.message || 'Could not disable notifications. Please try again.');
        } finally {
            disableButton.disabled = false;
        }
    });

    initialize().catch(function (error) {
        console.error('Could not initialize shop push notifications:', error);
        setStatus(error.message || 'Could not initialize notifications on this device.');
    });
}());
