/**
 * A callout stack (components/callout-stack): callouts shown together tucked behind the first.
 * Resting the mouse on it for a moment (not just passing over), focusing or tapping it opens it for good, until the
 * page is loaded again. The stacking itself is CSS
 * (app.css); this opens it, and keeps the "+2 more" count right as Livewire adds or takes away callouts, or one is
 * closed (x-show).
 *
 * Opening slides rather than jumps: the stack grows to its full height, so the page below glides down, while each
 * callout behind slides out from under the first, from where its edge peeked, growing to full size as its text
 * fades in (measured before and after, then played back). Not for those who ask for less motion.
 */
const OPENING = { duration: 320, easing: 'cubic-bezier(0.32, 0.72, 0, 1)' };

/** How long the mouse rests on the stack before it opens, in milliseconds. */
const HOVER_DELAY = 100;

document.addEventListener('alpine:init', () => {
    window.Alpine.data('calloutStack', () => ({
        expanded: false,
        more: 0,

        init() {
            this.count();
            this.observer = new MutationObserver(() => this.count());
            this.observer.observe(this.$el, { childList: true, subtree: true, attributes: true, attributeFilter: ['style'] });
        },

        destroy() {
            this.observer?.disconnect();
            clearTimeout(this.hovering);
        },

        hoverStart() {
            clearTimeout(this.hovering);
            this.hovering = setTimeout(() => this.expand(), HOVER_DELAY);
        },

        hoverEnd() {
            clearTimeout(this.hovering);
        },

        /** The callouts showing, in the order the stack shows them: those to act on, then status only (.is-info). */
        showing() {
            const showing = [...this.$el.children].filter((el) => el.classList.contains('approval-callout') && el.style.display !== 'none');

            return showing.sort((a, b) => a.classList.contains('is-info') - b.classList.contains('is-info'));
        },

        count() {
            this.more = Math.max(this.showing().length - 1, 0);
        },

        expand() {
            clearTimeout(this.hovering);
            if (this.expanded) {
                return;
            }

            const stack = this.$el;
            const callouts = this.showing();
            const animate = callouts.length > 1 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const before = animate ? callouts.map((el) => el.getBoundingClientRect()) : [];
            const fromHeight = stack.getBoundingClientRect().height;

            this.expanded = true;
            stack.classList.add('is-open');

            if (!animate) {
                return;
            }

            stack.animate([{ height: `${fromHeight}px` }, { height: `${stack.getBoundingClientRect().height}px` }], OPENING);

            // Until they have slid into place: the first over the rest, and the nearer of those over the further
            const [front, ...behind] = callouts;
            front.style.zIndex = String(callouts.length + 1);
            const sliding = behind.map((el, i) => {
                // A fourth or later wasn't showing: it comes from behind the last edge
                const was = before[i + 1].width ? before[i + 1] : before[Math.min(2, callouts.length - 1)];
                const now = el.getBoundingClientRect();

                el.style.position = 'relative';
                el.style.zIndex = String(callouts.length - i);

                el.querySelectorAll(':scope > [data-flux-callout] > *').forEach((part) => {
                    part.animate([{ opacity: 0 }, { opacity: 1 }], { ...OPENING, delay: 60, fill: 'backwards' });
                });

                return el.animate([
                    { transform: `translateY(${was.bottom - now.bottom}px) scale(${was.width / now.width})`, transformOrigin: 'center bottom' },
                    { transform: 'none', transformOrigin: 'center bottom' },
                ], OPENING).finished;
            });

            Promise.allSettled(sliding).then(() => {
                callouts.forEach((el) => {
                    el.style.position = '';
                    el.style.zIndex = '';
                });
            });
        },
    }));
});
