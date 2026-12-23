/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['card', 'ring'];

    connect() {
        this.observer = new ResizeObserver(() => this.#place(false));
        this.observer.observe(this.element);
    }

    disconnect() {
        this.observer.disconnect();
    }

    move() {
        this.#place(true);
    }

    #place(animate) {
        const card = this.cardTargets.find((c) => c.querySelector('input').checked);
        const ring = this.ringTarget;

        ring.classList.toggle('hidden', !card);
        if (!card) {
            return;
        }

        ring.style.transition = animate ? '' : 'none';
        ring.style.translate = `${card.offsetLeft}px ${card.offsetTop}px`;
        ring.style.width = `${card.offsetWidth}px`;
        ring.style.height = `${card.offsetHeight}px`;
    }
}
