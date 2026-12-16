(() => {
    const panel = document.querySelector('[data-order-feedback]');
    if (!panel) return;

    const apiUrl = panel.dataset.api || '';
    const csrf = panel.dataset.csrf || '';
    const forms = Array.from(panel.querySelectorAll('[data-feedback-form]'));
    if (!apiUrl || forms.length === 0) return;

    function setStatus(form, message, isError = false) {
        const status = form.querySelector('[data-feedback-status]');
        if (!status) return;
        status.textContent = message;
        status.style.color = isError ? '#9c3932' : '#647168';
        status.dataset.error = isError ? 'true' : 'false';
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
        if (!response.ok) throw new Error(result.error || 'The feedback request failed.');
        return result;
    }

    function updateStars(form, rating) {
        const labels = Array.from(form.querySelectorAll('[data-star]'));
        labels.forEach((label) => {
            label.classList.toggle('is-selected', Number(label.dataset.star) <= rating);
        });
        const ratingValue = form.querySelector('[data-rating-value]');
        if (ratingValue) ratingValue.textContent = rating > 0 ? `${rating} out of 5` : 'Select a star';
    }

    function updateConcern(form, rating) {
        const concern = form.querySelector('[data-feedback-concern]');
        const textarea = concern?.querySelector('textarea');
        const showConcern = rating > 0 && rating < 3;
        concern?.classList.toggle('is-visible', showConcern);
        if (textarea) textarea.required = showConcern;
    }

    function applyFeedback(form, feedback) {
        const rating = Number(feedback?.rating || 0);
        if (rating > 0) {
            const input = form.querySelector(`[name="rating"][value="${rating}"]`);
            if (input) input.checked = true;
        }
        updateStars(form, rating);
        updateConcern(form, rating);
        const comment = form.querySelector('[name="comment"]');
        if (comment) comment.value = feedback?.comment || '';
        const button = form.querySelector('button[type="submit"]');
        if (button) button.textContent = feedback ? 'Update feedback' : button.dataset.defaultLabel;
    }

    async function loadFeedback() {
        if (panel.hidden) return;
        try {
            const result = await request(null);
            if (!result.available) {
                panel.hidden = true;
                return;
            }
            const allFeedback = result.feedback || {};
            forms.forEach((form) => {
                if (form.dataset.feedbackDirty === 'true') return;
                const recipientType = form.dataset.recipient;
                const shopId = Number(form.dataset.shopId || 0);
                const feedback = recipientType === 'delivery_partner'
                    ? allFeedback.delivery_partner
                    : allFeedback.shopkeeper?.[shopId];
                applyFeedback(form, feedback);
            });
        } catch (error) {
            forms.forEach((form) => setStatus(form, error.message, true));
        }
    }

    forms.forEach((form) => {
        const button = form.querySelector('button[type="submit"]');
        if (button) button.dataset.defaultLabel = button.textContent;
        form.querySelectorAll('[name="rating"]').forEach((input) => {
            input.addEventListener('change', () => {
                form.dataset.feedbackDirty = 'true';
                const rating = Number(input.value);
                updateStars(form, rating);
                updateConcern(form, rating);
            });
        });
        form.querySelector('[name="comment"]')?.addEventListener('input', () => {
            form.dataset.feedbackDirty = 'true';
        });

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const rating = form.querySelector('[name="rating"]:checked');
            const comment = form.querySelector('[name="comment"]');
            const submitButton = form.querySelector('button[type="submit"]');
            if (!rating) {
                setStatus(form, 'Choose a rating from 1 to 5.', true);
                return;
            }
            if (!comment || !submitButton) return;
            if (Number(rating.value) < 3 && comment.value.trim() === '') {
                setStatus(form, 'Add a concern for this rating.', true);
                comment.focus();
                return;
            }

            submitButton.disabled = true;
            setStatus(form, 'Sending feedback…');
            try {
                const result = await request({
                    action: 'save',
                    csrf,
                    recipient_type: form.dataset.recipient,
                    shop_id: form.dataset.shopId ? Number(form.dataset.shopId) : undefined,
                    rating: Number(rating.value),
                    comment: comment.value,
                });
                applyFeedback(form, result.feedback);
                submitButton.textContent = 'Update feedback';
                setStatus(form, 'Feedback sent.');
            } catch (error) {
                setStatus(form, error.message, true);
            } finally {
                submitButton.disabled = false;
            }
        });
    });

    window.addEventListener('buddydukaan:feedback-available', loadFeedback);
    loadFeedback();
})();
