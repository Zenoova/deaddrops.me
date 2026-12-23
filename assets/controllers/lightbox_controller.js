import { Controller } from '@hotwired/stimulus';

/*
 * Shows an image over the page. The document listens for clicks on the links with data-lightbox, so the links that
 * the page adds later open too. A click with a modifier key keeps its usual meaning, such as a new tab.
 */
export default class extends Controller {
    static targets = ['stage', 'figure', 'image', 'caption', 'counter', 'previous', 'next', 'original'];

    connect() {
        this.links = [];
        this.index = 0;
    }

    open(event) {
        const link = event.target instanceof Element ? event.target.closest('a[data-lightbox]') : null;
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        const group = link.closest('[data-lightbox-group]');
        this.links = group ? [...group.querySelectorAll('a[data-lightbox]')] : [link];
        this.#show(this.links.indexOf(link));
        if (!this.element.open) {
            this.element.showModal();
        }
    }

    previous() {
        this.#show(this.index - 1);
    }

    next() {
        this.#show(this.index + 1);
    }

    close() {
        this.element.close();
    }

    // A click beside the image, on the backdrop or on the empty space around it, closes the viewer.
    backdrop(event) {
        if ([this.element, this.stageTarget, this.figureTarget].includes(event.target)) {
            this.close();
        }
    }

    keys(event) {
        if (event.key === 'ArrowLeft') {
            this.previous();
        } else if (event.key === 'ArrowRight') {
            this.next();
        }
    }

    // Swipes move through the images on a touch screen.
    touchStart(event) {
        this.start = event.pointerType === 'mouse' ? null : event.clientX;
    }

    touchEnd(event) {
        const distance = event.clientX - (this.start ?? event.clientX);
        this.start = null;
        if (Math.abs(distance) > 50) {
            distance > 0 ? this.previous() : this.next();
        }
    }

    reset() {
        this.imageTarget.removeAttribute('src');
        this.links = [];
    }

    #show(index) {
        if (index < 0 || index >= this.links.length) {
            return;
        }
        this.index = index;
        const link = this.links[index];
        const thumbnail = link.querySelector('img');
        this.imageTarget.src = link.href;
        this.imageTarget.alt = thumbnail?.alt ?? '';
        this.captionTarget.textContent = link.dataset.lightbox || thumbnail?.alt || '';
        this.originalTarget.href = link.href;
        const many = this.links.length > 1;
        this.previousTarget.hidden = !many;
        this.nextTarget.hidden = !many;
        this.previousTarget.disabled = index === 0;
        this.nextTarget.disabled = index === this.links.length - 1;
        this.counterTarget.textContent = many ? `${index + 1} / ${this.links.length}` : '';
    }
}
