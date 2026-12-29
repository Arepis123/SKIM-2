/**
 * An email template's form (livewire/renewals/notify-email, Template tab). A variable clicked in the list goes where
 * the cursor last was, in the subject or the message. In the message, each variable stands out in bold: one SKIM knows
 * in the accent colour, one it doesn't (a typo) in red.
 *
 * A textarea shows plain text only, so the bold is drawn on a layer over it holding the same text, lined up with it:
 * the same font, padding, border and wrapping, copied from the textarea, and the same size and scroll. Only the
 * variables show on the layer. Their letters are thickened with a stroke rather than set in a bold font, which is wider
 * and would push the rest of the line out of step with the cursor.
 */
const COPIED = [
    'fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'lineHeight', 'letterSpacing', 'wordSpacing', 'tabSize', 'textIndent',
    'whiteSpace', 'overflowWrap', 'wordBreak', 'boxSizing',
    'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
    'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth',
];

document.addEventListener('alpine:init', () => {
    window.Alpine.data('templateEditor', (variables = []) => ({
        /** The subject or the message, whichever had the cursor last. */
        field: null,

        init() {
            this.textarea = this.$refs.templateBody;
            this.layer = this.$refs.highlights;

            this.textarea.addEventListener('input', () => this.paint());
            this.textarea.addEventListener('scroll', () => this.layer.scrollTop = this.textarea.scrollTop);
            this.resizing = new ResizeObserver(() => this.place());
            this.resizing.observe(this.textarea);
            // Restore SKIM's template, or the other template chosen, changes the message from the server
            this.$wire.$watch('templateBody', () => this.$nextTick(() => this.paint()));

            this.place();
            // The message is filled in after this
            this.$nextTick(() => this.paint());
        },

        destroy() {
            this.resizing?.disconnect();
        },

        track(event) {
            if (event.target.matches('input, textarea')) {
                this.field = event.target;
            }
        },

        insert(variable) {
            const field = this.field ?? this.textarea;
            field.setRangeText(variable, field.selectionStart ?? field.value.length, field.selectionEnd ?? field.value.length, 'end');
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.focus();
        },

        /** The layer over the textarea: its box, and a scrollbar's width kept clear on the right. */
        place() {
            const style = getComputedStyle(this.textarea);
            for (const property of COPIED) {
                this.layer.style[property] = style[property];
            }

            const scrollbar = this.textarea.offsetWidth - this.textarea.clientWidth - parseFloat(style.borderLeftWidth) - parseFloat(style.borderRightWidth);
            const box = this.textarea.getBoundingClientRect();
            const frame = this.layer.parentElement.getBoundingClientRect();
            Object.assign(this.layer.style, {
                top: `${box.top - frame.top}px`,
                left: `${box.left - frame.left}px`,
                width: `${box.width}px`,
                height: `${box.height}px`,
                paddingRight: `${parseFloat(style.paddingRight) + Math.max(scrollbar, 0)}px`,
            });
            this.layer.scrollTop = this.textarea.scrollTop;
        },

        /** The message's text on the layer, each {variable} in a mark: known, or not. */
        paint() {
            const pieces = this.textarea.value.split(/(\{[^{}\s]*\})/);
            this.layer.replaceChildren(...pieces.map((piece, i) => {
                if (i % 2 === 0) {
                    return document.createTextNode(piece);
                }
                const mark = document.createElement('mark');
                mark.textContent = piece;
                mark.className = variables.includes(piece) ? 'is-known' : 'is-unknown';

                return mark;
            }), document.createTextNode('\n'));
            this.layer.scrollTop = this.textarea.scrollTop;
        },
    }));
});
