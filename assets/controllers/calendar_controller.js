/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const iso = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
const parse = (text) => (text ? new Date(`${text}T00:00:00`) : null);

/**
 * Renders six weeks, so the height never changes. Dispatches `calendar:select` with `YYYY-MM-DD`.
 */
export default class extends Controller {
    static targets = ['input', 'title', 'weekdays', 'grid'];

    static values = {
        value: String,
        min: String,
        max: String,
        locale: { type: String, default: 'en-US' },
    };

    connect() {
        this.focused = parse(this.valueValue) ?? new Date();
        const weekday = new Intl.DateTimeFormat(this.localeValue, { weekday: 'narrow' });
        this.weekdaysTarget.replaceChildren(...[...Array(7)].map((_, i) => Object.assign(document.createElement('span'), { textContent: weekday.format(new Date(2026, 5, 1 + i)) })));
        this.#render();
    }

    previous() {
        this.#shift(-1);
    }

    next() {
        this.#shift(1);
    }

    today() {
        this.#select(new Date());
    }

    keys(event) {
        const days = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
        if (event.key in days) {
            this.focused = new Date(this.focused.getFullYear(), this.focused.getMonth(), this.focused.getDate() + days[event.key]);
        } else if (event.key === 'PageUp' || event.key === 'PageDown') {
            this.#shift(event.key === 'PageUp' ? -1 : 1);
        } else {
            return;
        }

        event.preventDefault();
        this.#render();
        this.gridTarget.querySelector('[tabindex="0"]')?.focus();
    }

    pick({ params: { date } }) {
        this.#select(parse(date));
    }

    #select(date) {
        const value = iso(date);
        if (!this.#allowed(value)) {
            return;
        }

        this.focused = date;
        this.valueValue = value;
        if (this.hasInputTarget) {
            this.inputTarget.value = value;
            this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }
        this.#render();
        this.dispatch('select', { detail: { value } });
    }

    #shift(months) {
        // 31 January plus one month is the last day of February.
        const day = this.focused.getDate();
        const target = new Date(this.focused.getFullYear(), this.focused.getMonth() + months, 1);
        const last = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();
        this.focused = new Date(target.getFullYear(), target.getMonth(), Math.min(day, last));
        this.#render();
        this.gridTarget.animate([{ opacity: 0, translate: `${months * 12}px 0` }, { opacity: 1, translate: '0 0' }], 220);
    }

    #allowed(value) {
        return (!this.minValue || value >= this.minValue) && (!this.maxValue || value <= this.maxValue);
    }

    #render() {
        const year = this.focused.getFullYear();
        const month = this.focused.getMonth();
        const offset = (new Date(year, month, 1).getDay() + 6) % 7;
        const now = iso(new Date());

        this.titleTarget.textContent = new Intl.DateTimeFormat(this.localeValue, { month: 'long', year: 'numeric' }).format(this.focused);
        this.gridTarget.replaceChildren(
            ...[...Array(42)].map((_, i) => {
                const date = new Date(year, month, 1 - offset + i);
                const value = iso(date);
                const button = document.createElement('button');

                button.type = 'button';
                button.textContent = date.getDate();
                button.disabled = !this.#allowed(value);
                button.tabIndex = value === iso(this.focused) ? 0 : -1;
                button.setAttribute('aria-pressed', String(value === this.valueValue));
                button.setAttribute('aria-label', new Intl.DateTimeFormat(this.localeValue, { dateStyle: 'full' }).format(date));
                button.dataset.action = 'calendar#pick';
                button.dataset.calendarDateParam = value;
                button.className = `mx-auto grid size-10 place-items-center rounded-full text-sm tabular-nums hover:bg-muted aria-pressed:bg-foreground aria-pressed:text-background disabled:cursor-not-allowed disabled:opacity-30 disabled:hover:bg-transparent ${date.getMonth() === month ? '' : 'text-muted-foreground/50'} ${value === now ? 'font-semibold underline underline-offset-4' : ''}`;
                return button;
            }),
        );
    }
}
