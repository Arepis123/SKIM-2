/**
 * The Report page (livewire/reports/index): picking a module to list its reports and searching every report (in the
 * browser, so the report open below stays), hiding the list while a report is looked at (back on the next page load,
 * as the user asked), and showing the report full screen. texts: what the search looks in, by report key.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('reportViewer', function (module = null, texts = {}) {
        return {
            module,
            texts,
            search: '',
            listHidden: false,
            fullscreen: false,

            init() {
                this.onFullscreenChange = () => {
                    this.fullscreen = document.fullscreenElement === this.$refs.frame;
                };
                document.addEventListener('fullscreenchange', this.onFullscreenChange);
            },

            destroy() {
                document.removeEventListener('fullscreenchange', this.onFullscreenChange);
            },

            /** Lists a module's reports, the search cleared. */
            pick(module) {
                this.module = module;
                this.search = '';
            },

            /** Something typed in the search: what it found shows in place of the module's reports. */
            get searching() {
                return this.search.trim() !== '';
            },

            /** Whether a report's code, name, description and module have what was typed in the search. */
            matches(text) {
                return text.toLowerCase().includes(this.search.trim().toLowerCase());
            },

            /** How many reports the search found, and in words. */
            get found() {
                return Object.values(this.texts).filter((text) => this.matches(text)).length;
            },

            get foundInWords() {
                return `${this.found} ${this.found === 1 ? 'report' : 'reports'}`;
            },

            /** A report's link, opening it on the tab shown now (Visualisation stays Visualisation). */
            onSameTab(url) {
                return this.$wire.tab === 'charts' ? `${url}?tab=charts` : url;
            },

            toggleFullscreen() {
                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else {
                    this.$refs.frame.requestFullscreen?.();
                }
            },
        };
    });
});
