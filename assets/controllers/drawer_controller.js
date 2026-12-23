/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['panel'];

    open() {
        this.panelTarget.showModal();
    }

    close() {
        this.panelTarget.close();
    }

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
