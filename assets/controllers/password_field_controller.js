/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input'];

    toggle({ currentTarget }) {
        const show = this.inputTarget.type === 'password';

        this.inputTarget.type = show ? 'text' : 'password';
        currentTarget.setAttribute('aria-pressed', String(show));
        currentTarget.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        this.inputTarget.animate([{ opacity: 0.35, filter: 'blur(2px)' }, { opacity: 1, filter: 'blur(0)' }], 200);
    }
}
