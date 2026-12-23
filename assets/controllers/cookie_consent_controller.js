/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Dispatches `cookie-consent:change` with `{analytics: bool, …}`. Load trackers only after it.
 */
export default class extends Controller {
    static targets = ['banner', 'preferences', 'category', 'save', 'reopen'];

    static values = {
        key: { type: String, default: 'cookie-consent' },
    };

    connect() {
        const stored = localStorage.getItem(this.keyValue);
        if (!stored) {
            this.bannerTarget.hidden = false;
            return;
        }

        const choice = JSON.parse(stored);
        this.categoryTargets.forEach((input) => (input.checked = input.disabled || choice[input.value] === true));
        this.reopenTarget.hidden = false;
        this.dispatch('change', { detail: choice });
    }

    customize() {
        this.preferencesTarget.hidden = !this.preferencesTarget.hidden;
        this.saveTarget.hidden = this.preferencesTarget.hidden;
    }

    acceptAll() {
        this.categoryTargets.forEach((input) => (input.checked = true));
        this.save();
    }

    rejectAll() {
        this.categoryTargets.forEach((input) => (input.checked = input.disabled));
        this.save();
    }

    save() {
        const choice = Object.fromEntries(this.categoryTargets.map((input) => [input.value, input.checked]));
        localStorage.setItem(this.keyValue, JSON.stringify(choice));
        this.bannerTarget.hidden = true;
        this.reopenTarget.hidden = false;
        this.dispatch('change', { detail: choice });
    }

    reopen() {
        this.bannerTarget.hidden = false;
        this.reopenTarget.hidden = true;
    }
}
