/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Opens and closes a region. The CSS reads `data-state` to animate the height.
 */
export default class extends Controller {
    static targets = ['trigger', 'content'];

    static values = {
        open: { type: Boolean, default: false },
    };

    toggle() {
        this.openValue = !this.openValue;
    }

    open() {
        this.openValue = true;
    }

    close() {
        this.openValue = false;
    }

    openValueChanged() {
        const state = this.openValue ? 'open' : 'closed';

        this.element.dataset.state = state;
        for (const trigger of this.triggerTargets) {
            trigger.dataset.state = state;
            trigger.setAttribute('aria-expanded', String(this.openValue));
        }
        for (const content of this.contentTargets) {
            content.dataset.state = state;
        }
    }
}
