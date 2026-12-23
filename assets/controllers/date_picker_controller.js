/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['trigger', 'label', 'panel'];

    static values = {
        locale: { type: String, default: 'en-US' },
    };

    connect() {
        this.triggerTarget.popoverTargetElement = this.panelTarget;
        if (/^\d{4}-\d{2}-\d{2}$/.test(this.labelTarget.textContent.trim())) {
            this.#show(this.labelTarget.textContent.trim());
        }
    }

    toggled(event) {
        const open = event.newState === 'open';
        this.triggerTarget.setAttribute('aria-expanded', String(open));
        if (!open) {
            return;
        }

        const anchor = this.triggerTarget.getBoundingClientRect();
        const panel = this.panelTarget;
        const below = anchor.bottom + 8 + panel.offsetHeight <= innerHeight;
        panel.style.left = `${Math.max(8, Math.min(anchor.left, innerWidth - panel.offsetWidth - 8))}px`;
        panel.style.top = `${below ? anchor.bottom + 8 : Math.max(8, anchor.top - 8 - panel.offsetHeight)}px`;
    }

    select({ detail: { value } }) {
        this.#show(value);
        this.panelTarget.hidePopover();
    }

    #show(value) {
        this.labelTarget.textContent = new Intl.DateTimeFormat(this.localeValue, { month: 'short', day: 'numeric', year: 'numeric' }).format(new Date(`${value}T00:00:00`));
        this.labelTarget.classList.remove('text-muted-foreground');
    }
}
