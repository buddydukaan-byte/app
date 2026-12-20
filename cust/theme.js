(function () {
    const themes = ['ocean', 'sunset', 'forest', 'violet', 'rose', 'amber', 'cyan', 'indigo'];
    const storageKey = 'buddydukaan-theme';
    let activeTheme = 'forest';

    try {
        const savedTheme = localStorage.getItem(storageKey);
        if (themes.includes(savedTheme)) {
            activeTheme = savedTheme;
        }
    } catch (error) {
        activeTheme = 'forest';
    }

    function applyTheme(theme, save) {
        if (!themes.includes(theme)) {
            return;
        }
        activeTheme = theme;
        document.documentElement.setAttribute('data-theme', activeTheme);
        const themeColor = document.querySelector('meta[name="theme-color"]');
        if (themeColor) {
            themeColor.content = getComputedStyle(document.documentElement)
                .getPropertyValue('--green')
                .trim();
        }
        const picker = document.querySelector('[data-theme-picker]');
        if (picker) {
            picker.value = activeTheme;
        }
        if (save) {
            try {
                localStorage.setItem(storageKey, activeTheme);
            } catch (error) {
                // The selected theme remains active until navigation.
            }
        }
    }

    applyTheme(activeTheme, false);
    const picker = document.querySelector('[data-theme-picker]');
    if (picker) {
        picker.addEventListener('change', function () {
            applyTheme(picker.value, true);
        });
    }
})();
