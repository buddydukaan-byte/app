(() => {
    const panel = document.querySelector('[data-delivery-instructions]');
    if (!panel) return;

    const apiUrl = panel.dataset.api || '';
    const csrf = panel.dataset.csrf || '';
    const forms = Array.from(panel.querySelectorAll('[data-instruction-form]'));
    if (!apiUrl || forms.length === 0) return;

    function setStatus(form, message, isError = false) {
        const status = form.querySelector('[data-instruction-status]');
        if (!status) return;
        status.textContent = message;
        status.style.color = isError ? '#9c3932' : '#647168';
    }

    function applyInstructions(instructions) {
        const partner = instructions.delivery_partner;
        forms.forEach((form) => {
            const input = form.querySelector('[data-instruction-input]');
            if (!input) return;
            const recipient = form.dataset.recipient;
            if (recipient === 'delivery_partner') {
                input.value = partner?.instruction || '';
                return;
            }
            const shopId = Number(form.dataset.shopId);
            input.value = instructions.shopkeeper?.[shopId]?.instruction || '';
        });
    }

    async function request(payload) {
        const response = await fetch(apiUrl, {
            method: payload ? 'POST' : 'GET',
            headers: {
                Accept: 'application/json',
                ...(payload ? { 'Content-Type': 'application/json' } : {}),
            },
            body: payload ? JSON.stringify(payload) : undefined,
            cache: 'no-store',
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'The instruction request failed.');
        return result;
    }

    async function loadInstructions() {
        try {
            const result = await request(null);
            applyInstructions(result.instructions || {});
        } catch (error) {
            forms.forEach((form) => setStatus(form, error.message, true));
        }
    }

    forms.forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const input = form.querySelector('[data-instruction-input]');
            const button = form.querySelector('button[type="submit"]');
            if (!input || !button) return;

            const instruction = input.value.trim();
            if (!instruction) {
                setStatus(form, 'Enter delivery instructions.', true);
                return;
            }

            button.disabled = true;
            setStatus(form, 'Sending…');
            try {
                const result = await request({
                    action: 'save',
                    csrf,
                    recipient_type: form.dataset.recipient,
                    shop_id: form.dataset.shopId ? Number(form.dataset.shopId) : undefined,
                    instruction,
                });
                applyInstructions(result.instructions || {});
                setStatus(form, 'Instructions sent.');
            } catch (error) {
                setStatus(form, error.message, true);
            } finally {
                button.disabled = false;
            }
        });
    });

    loadInstructions();
})();
