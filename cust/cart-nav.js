(() => {
    const badges = document.querySelectorAll('[data-customer-cart-count]');
    if (badges.length === 0) return;

    fetch('/dukaan/api/customer-catalog.php?action=cart_count', {
        headers: { Accept: 'application/json' }
    })
        .then(async (response) => {
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Could not load the cart count.');
            }
            return result;
        })
        .then((result) => {
            const count = String(Number(result.count) || 0);
            badges.forEach((badge) => {
                badge.textContent = count;
                badge.hidden = false;
            });
        })
        .catch((error) => {
            console.error('Customer navigation cart count failed:', error);
        });
})();
