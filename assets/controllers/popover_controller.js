/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A native popover: the browser closes it on Escape and on an outside click.
 * This controller places it next to its trigger and moves the focus.
 */
export default class extends Controller {
    static targets = ['trigger', 'content'];

    triggerTargetConnected() {
        this.#link();
    }

    contentTargetConnected() {
        this.#link();
    }

    disconnect() {
        this.#unlisten();
    }

    open() {
        this.contentTarget.showPopover();
    }

    close() {
        if (this.contentTarget.matches(':popover-open')) {
            this.contentTarget.hidePopover();
        }
    }

    beforeToggle(event) {
        if (event.newState === 'open') {
            // The size is known once the popover is displayed, before it is painted.
            requestAnimationFrame(() => this.#place());
        }
    }

    toggled(event) {
        const open = event.newState === 'open';
        this.triggerTarget.setAttribute('aria-expanded', String(open));

        if (!open) {
            this.#unlisten();
            return;
        }

        this.#place();
        this.reposition = () => this.#place();
        addEventListener('scroll', this.reposition, { capture: true, passive: true });
        addEventListener('resize', this.reposition);
        this.contentTarget.querySelector('[autofocus], input, button, a[href]')?.focus();
        this.dispatch('opened');
    }

    #link() {
        if (this.hasTriggerTarget && this.hasContentTarget) {
            this.triggerTarget.popoverTargetElement = this.contentTarget;
        }
    }

    #unlisten() {
        if (this.reposition) {
            removeEventListener('scroll', this.reposition, { capture: true });
            removeEventListener('resize', this.reposition);
            this.reposition = null;
        }
    }

    #place() {
        const gap = 6;
        const margin = 10;
        const content = this.contentTarget;
        const anchor = this.triggerTarget.getBoundingClientRect();
        const { offsetWidth: width, offsetHeight: height } = content;
        const { side, align } = content.dataset;

        const fitsBelow = anchor.bottom + gap + height <= innerHeight - margin;
        const fitsAbove = anchor.top - gap - height >= margin;
        const above = side === 'top' ? fitsAbove || !fitsBelow : !fitsBelow && fitsAbove;

        let x = align === 'end' ? anchor.right - width : align === 'center' ? anchor.left + (anchor.width - width) / 2 : anchor.left;
        x = Math.max(margin, Math.min(x, innerWidth - width - margin));

        Object.assign(content.style, { left: `${x}px`, top: `${above ? anchor.top - gap - height : anchor.bottom + gap}px` });
    }
}
