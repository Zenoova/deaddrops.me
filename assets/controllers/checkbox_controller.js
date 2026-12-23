/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

// "indeterminate" only exists as a property, so it cannot be written in the HTML.
export default class extends Controller {
    connect() {
        this.element.indeterminate = this.element.hasAttribute('data-indeterminate');
    }
}
