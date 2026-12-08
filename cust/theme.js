(function () {
    const themes = ['ocean', 'sunset', 'forest', 'violet', 'rose', 'amber', 'cyan', 'indigo'];
    let previousTheme = null;
    try {
        previousTheme = sessionStorage.getItem('buddydukaan-theme');
    } catch (error) {
        // Continue with a random theme if session storage is unavailable.
    }

    const availableThemes = themes.filter(function (theme) {
        return theme !== previousTheme;
    });
    const theme = availableThemes[Math.floor(Math.random() * availableThemes.length)];

    document.documentElement.setAttribute('data-theme', theme);
    try {
        sessionStorage.setItem('buddydukaan-theme', theme);
    } catch (error) {
        // The current page still uses the selected random theme.
    }
})();
