/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Dispatches `dropdown-menu:select` with the value of the entry.
 */
export default class extends Controller {
    static targets = ['trigger', 'menu', 'item'];

    static values = {
        align: { type: String, default: 'start' },
    };

    connect() {
        this.triggerTarget.popoverTargetElement = this.menuTarget;
    }

    openFromKeys(event) {
        event.preventDefault();
        this.menuTarget.showPopover();
    }

    toggled(event) {
        const open = event.newState === 'open';
        this.triggerTarget.setAttribute('aria-expanded', String(open));
        if (!open) {
            return;
        }

        const anchor = this.triggerTarget.getBoundingClientRect();
        const menu = this.menuTarget;
        const below = anchor.bottom + 6 + menu.offsetHeight <= innerHeight;
        const x = this.alignValue === 'end' ? anchor.right - menu.offsetWidth : anchor.left;
        menu.style.left = `${Math.max(8, Math.min(x, innerWidth - menu.offsetWidth - 8))}px`;
        menu.style.top = `${below ? anchor.bottom + 6 : Math.max(8, anchor.top - 6 - menu.offsetHeight)}px`;
        this.itemTargets.find((item) => !item.disabled)?.focus();
    }

    navigate(event) {
        const items = this.itemTargets.filter((item) => !item.disabled);
        const index = items.indexOf(document.activeElement);
        let next = null;

        if (event.key === 'ArrowDown') {
            next = items[(index + 1) % items.length];
        } else if (event.key === 'ArrowUp') {
            next = items[(index - 1 + items.length) % items.length];
        } else if (event.key === 'Home') {
            next = items[0];
        } else if (event.key === 'End') {
            next = items.at(-1);
        } else if (event.key.length === 1 && event.key !== ' ') {
            next = items.find((item) => item.textContent.trim().toLowerCase().startsWith(event.key.toLowerCase()));
        }

        if (next) {
            event.preventDefault();
            next.focus();
        }
    }

    /** Ticks or unticks an entry: the menu stays open. */
    toggleCheckbox({ currentTarget }) {
        const checked = currentTarget.getAttribute('aria-checked') !== 'true';
        currentTarget.setAttribute('aria-checked', String(checked));
        currentTarget.querySelector('[data-checkbox-indicator]')?.toggleAttribute('hidden', !checked);
    }

    select({ params: { value } }) {
        this.menuTarget.hidePopover();
        this.dispatch('select', { detail: { value } });
    }
}
