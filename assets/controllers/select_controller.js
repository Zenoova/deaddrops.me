/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Listbox in a native popover. Arrows, Home, End and typing move; Enter chooses.
 * Dispatches `select:change` and fires `change` on the hidden input.
 */
export default class extends Controller {
    static targets = ['input', 'trigger', 'label', 'list', 'option'];

    toggle() {
        this.listTarget.matches(':popover-open') ? this.listTarget.hidePopover() : this.#open();
    }

    openWithKeys(event) {
        if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            this.#open();
        }
    }

    toggled(event) {
        this.triggerTarget.setAttribute('aria-expanded', String(event.newState === 'open'));
    }

    choose({ currentTarget }) {
        this.optionTargets.forEach((o) => o.setAttribute('aria-selected', String(o === currentTarget)));
        this.labelTarget.textContent = currentTarget.textContent.trim();
        this.labelTarget.classList.remove('text-muted-foreground');
        this.labelTarget.animate([{ opacity: 0, translate: '0 6px' }, { opacity: 1, translate: '0 0' }], 200);

        if (this.hasInputTarget) {
            this.inputTarget.value = currentTarget.dataset.value;
            this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }

        this.listTarget.hidePopover();
        this.triggerTarget.focus();
        this.dispatch('change', { detail: { value: currentTarget.dataset.value } });
    }

    navigate(event) {
        const options = this.optionTargets.filter((o) => !o.disabled);
        const index = options.indexOf(document.activeElement);
        let next = null;

        if (event.key === 'ArrowDown') {
            next = options[(index + 1) % options.length];
        } else if (event.key === 'ArrowUp') {
            next = options[(index - 1 + options.length) % options.length];
        } else if (event.key === 'Home') {
            next = options[0];
        } else if (event.key === 'End') {
            next = options.at(-1);
        } else if (event.key.length === 1) {
            next = options.find((o) => o.textContent.trim().toLowerCase().startsWith(event.key.toLowerCase()));
        }

        if (next) {
            event.preventDefault();
            next.focus();
        }
    }

    #open() {
        const anchor = this.triggerTarget.getBoundingClientRect();
        const list = this.listTarget;

        list.style.width = `${anchor.width}px`;
        list.showPopover();
        const below = anchor.bottom + 8 + list.offsetHeight <= innerHeight;
        list.style.left = `${anchor.left}px`;
        list.style.top = `${below ? anchor.bottom + 8 : Math.max(8, anchor.top - 8 - list.offsetHeight)}px`;
        (this.optionTargets.find((o) => o.getAttribute('aria-selected') === 'true') ?? this.optionTargets[0])?.focus();
    }
}
