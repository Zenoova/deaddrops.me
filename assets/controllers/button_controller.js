/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Ignores presses while the button is busy. When the label changes, the button
 * grows or shrinks to the new width and the label fades in, instead of snapping.
 */
export default class extends Controller {
    static targets = ['label'];

    connect() {
        this.width = this.labelTarget.offsetWidth;
        this.observer = new MutationObserver(() => this.#morph());
        this.observer.observe(this.labelTarget, { childList: true, subtree: true, characterData: true });
    }

    disconnect() {
        this.observer.disconnect();
    }

    guard(event) {
        if (this.element.getAttribute('aria-disabled') === 'true') {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }

    #morph() {
        const previous = this.width;
        this.width = this.labelTarget.offsetWidth;

        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        const easing = 'cubic-bezier(0.22, 1, 0.36, 1)';
        this.labelTarget.animate([{ width: `${previous}px` }, { width: `${this.width}px` }], { duration: 420, easing });
        this.labelTarget.animate([{ opacity: 0, translate: '0 2px' }, { opacity: 1, translate: '0 0' }], { duration: 240, easing });
    }
}
