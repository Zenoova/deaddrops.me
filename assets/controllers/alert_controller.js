/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    dismiss() {
        this.dispatch('dismiss');
        this.element.animate([{ opacity: 1 }, { opacity: 0, scale: 0.98 }], { duration: 160, fill: 'forwards' }).finished.then(() => this.element.remove());
    }
}
