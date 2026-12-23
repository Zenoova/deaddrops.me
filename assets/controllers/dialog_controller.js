/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['panel'];

    open() {
        this.panelTarget.showModal();
        this.dispatch('opened');
    }

    close() {
        this.panelTarget.close();
    }

    // The dialog element itself is only hit when the click is on the backdrop.
    backdrop(event) {
        if (event.target === this.panelTarget) {
            this.close();
        }
    }

    disconnect() {
        if (this.hasPanelTarget && this.panelTarget.open) {
            this.close();
        }
    }
}
