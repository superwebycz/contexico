// Appearance preview in Settings (milestone 17). Choosing a theme only switches <html data-theme> in this browser
// tab; the saved theme is written by the server on every page load, so leaving the page without saving drops the
// preview. Only the themes offered by the cards on the page (data-theme-option) are accepted.
window.dmsAppearance = {
    preview(theme) {
        const offered = [...document.querySelectorAll('[data-theme-option]')].map((card) => card.dataset.themeOption);
        if (offered.includes(theme)) document.documentElement.dataset.theme = theme;
    },
};
