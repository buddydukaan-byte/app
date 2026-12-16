(() => {
    document.querySelectorAll('[data-map-drawer]').forEach((drawer) => {
        const content = drawer.hasAttribute('data-map-drawer-content')
            ? drawer
            : drawer.querySelector('[data-map-drawer-content]');
        const toggle = drawer.querySelector('[data-map-drawer-toggle]');
        if (!content || !toggle) return;

        const originalHeight = content.style.height;
        const originalMinHeight = content.style.minHeight;
        let isCollapsed = false;

        function setCollapsed(collapsed) {
            content.style.height = originalHeight;
            content.style.minHeight = originalMinHeight;

            if (collapsed) {
                const collapsedHeight = Math.round(content.getBoundingClientRect().height * 0.5);
                content.style.height = `${collapsedHeight}px`;
                content.style.minHeight = `${collapsedHeight}px`;
            }

            isCollapsed = collapsed;
            drawer.classList.toggle('is-collapsed', collapsed);
            drawer.classList.toggle('is-expanded', !collapsed);
            toggle.setAttribute('aria-expanded', String(!collapsed));
            toggle.setAttribute('aria-label', collapsed ? 'Expand map' : 'Collapse map');
            const label = toggle.querySelector('[data-map-drawer-label]');
            if (label) label.textContent = collapsed ? 'Show map' : 'Hide map';
        }

        toggle.addEventListener('click', () => setCollapsed(!isCollapsed));
        window.addEventListener('resize', () => {
            if (isCollapsed) setCollapsed(true);
        });
        setCollapsed(true);
    });
})();
