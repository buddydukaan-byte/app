(function () {
    'use strict';

    const intentKey = 'buddydukaan.pending-cart-action';
    const endpoint = '/dukaan/api/customer-catalog.php';
    const allowedActions = new Set(['add_to_cart', 'update_cart', 'remove_from_cart']);

    function currentPath() {
        return window.location.pathname + window.location.search + window.location.hash;
    }

    function begin(action, productId, quantity) {
        const id = Number(productId);
        const count = Number(quantity);
        if (!allowedActions.has(action) || !Number.isInteger(id) || id < 1
            || (action !== 'remove_from_cart' && (!Number.isInteger(count) || count < 1))) {
            console.error('The pending cart action has invalid details.');
            return false;
        }

        const returnPath = currentPath();
        const intent = {
            action: action,
            product_id: id,
            quantity: action === 'remove_from_cart' ? 0 : count,
            return_path: returnPath
        };

        try {
            sessionStorage.setItem(intentKey, JSON.stringify(intent));
        } catch (error) {
            console.error('Could not save the pending cart action:', error);
            return false;
        }

        window.location.assign('/cust/sign_in.php?return=' + encodeURIComponent(returnPath));
        return true;
    }

    async function resume() {
        let intent;
        try {
            const rawIntent = sessionStorage.getItem(intentKey);
            if (!rawIntent) return false;
            intent = JSON.parse(rawIntent);
        } catch (error) {
            sessionStorage.removeItem(intentKey);
            console.error('Could not read the pending cart action:', error);
            return false;
        }

        const validIntent = intent && allowedActions.has(intent.action)
            && Number.isInteger(Number(intent.product_id)) && Number(intent.product_id) > 0
            && (intent.action === 'remove_from_cart'
                || (Number.isInteger(Number(intent.quantity)) && Number(intent.quantity) > 0))
            && intent.return_path === currentPath();
        if (!validIntent) {
            sessionStorage.removeItem(intentKey);
            console.error('The pending cart action was invalid or its return page changed.');
            return false;
        }

        sessionStorage.removeItem(intentKey);
        const body = { product_id: Number(intent.product_id) };
        if (intent.action !== 'remove_from_cart') {
            body.quantity = Number(intent.quantity);
        }

        try {
            const response = await fetch(endpoint + '?action=' + encodeURIComponent(intent.action), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(body)
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Could not complete the pending cart action.');
            }

            window.location.reload();
            return true;
        } catch (error) {
            console.error('Could not complete the pending cart action:', error);
            window.alert(error.message || 'Could not complete the pending cart action. Please try again.');
            return false;
        }
    }

    window.CustomerPendingCart = { begin: begin, resume: resume };
})();
