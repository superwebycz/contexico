// Side panel state (milestone 17, part C). Collapsing the panel to icons and opening or closing the Documents group are
// remembered in this browser only (localStorage, nothing on the server). Up to 1100 px the panel is collapsed
// automatically; the button then opens it until the window gets wider or narrower again.
window.dmsNav = {
    read(key, fallback) {
        try {
            const value = localStorage.getItem(key);
            return value === null ? fallback : value === '1';
        } catch (e) {
            return fallback;
        }
    },
    write(key, value) {
        try { localStorage.setItem(key, value ? '1' : '0'); } catch (e) { /* storage blocked: the choice lasts until reload */ }
    },
    text(key, fallback) {
        try {
            const value = localStorage.getItem(key);
            return value === null ? fallback : value;
        } catch (e) {
            return fallback;
        }
    },
    keep(key, value) {
        try { localStorage.setItem(key, value); } catch (e) {}
    },
    tabText(key, fallback) {
        try {
            const value = sessionStorage.getItem(key);
            return value === null ? fallback : value;
        } catch (e) {
            return fallback;
        }
    },
    tabKeep(key, value) {
        try { sessionStorage.setItem(key, value); } catch (e) {}
    },
    state() {
        const nav = this;
        return {
            preferCollapsed: nav.read('contexico.nav.collapsed', false),
            narrow: window.matchMedia('(max-width: 1100px)').matches,
            openNarrow: false,
            documentsOpen: nav.read('contexico.nav.documents', true),
            get collapsed() { return this.narrow ? !this.openNarrow : this.preferCollapsed; },
            toggle() {
                if (this.narrow) { this.openNarrow = !this.openNarrow; return; }
                this.preferCollapsed = !this.preferCollapsed;
                nav.write('contexico.nav.collapsed', this.preferCollapsed);
            },
            toggleDocuments() {
                this.documentsOpen = !this.documentsOpen;
                nav.write('contexico.nav.documents', this.documentsOpen);
            },
        };
    },
    // Called with Alpine's reactive copy of the state, so that a change of the window width re-renders the panel.
    listen(state) {
        window.matchMedia('(max-width: 1100px)').addEventListener('change', (event) => { state.narrow = event.matches; state.openNarrow = false; });
    },
};
