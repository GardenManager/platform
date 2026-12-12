import { Controller } from '@hotwired/stimulus';

/**
 * Moves the toasts of this <template> into the live region of the toaster once the page has loaded and a moment has
 * passed, in front of the toasts already there, and removes the template.
 *
 * @value region The selector of the live region.
 * @value delay  Milliseconds after the load; a screen reader announces only the changes of a region it already knows.
 */
export default class extends Controller {
    static values = {
        region: String,
        delay: { type: Number, default: 300 },
    };

    connect() {
        this.schedule = () => {
            this.timer = setTimeout(() => this.#move(), this.delayValue);
        };
        if ('complete' === document.readyState) {
            this.schedule();
        } else {
            window.addEventListener('load', this.schedule, { once: true });
        }
    }

    disconnect() {
        window.removeEventListener('load', this.schedule);
        clearTimeout(this.timer);
    }

    #move() {
        document.querySelector(this.regionValue)?.prepend(this.element.content.cloneNode(true));
        this.element.remove();
    }
}
