import { Controller } from '@hotwired/stimulus';

/*
 * The modal over the current page (templates/layout/_modal.html.twig). The document title follows the page
 * in the modal ([data-modal-title]).
 *
 * Links with data-turbo-frame="modal" load a page in the <turbo-frame id="modal">: the modal opens and the URL
 * becomes the one of that page (/login, /register...). Closing it puts back the URL of the page underneath.
 * Leaving the modal for good (after logging in...) is done by a "redirect" Turbo Stream, see app.js.
 */
export default class extends Controller {
    static targets = ['dialog', 'frame'];

    static values = {
        open: Boolean,
        backgroundUrl: String,
    };

    backgroundTitle = document.title;

    connect() {
        this.onClose = () => this.closed();
        this.dialogTarget.addEventListener('close', this.onClose);

        if (this.openValue) {
            // Opened directly on a modal page: the page underneath is the map.
            this.backgroundTitle = document.title;
            this.prepareFrame();
            this.show();
        }
    }

    disconnect() {
        this.dialogTarget.removeEventListener('close', this.onClose);
    }

    loading(event) {
        if (event.target !== this.frameTarget || this.dialogTarget.open) {
            return;
        }
        // Remember the page underneath, to come back to it when the modal closes.
        this.backgroundUrlValue = window.location.pathname + window.location.search;
        this.backgroundTitle = document.title;
        this.show();
    }

    loaded(event) {
        if (event.target !== this.frameTarget) {
            return;
        }
        this.prepareFrame();
        this.show();
    }

    prepareFrame() {
        const title = this.frameTarget.querySelector('[data-modal-title]')?.dataset.modalTitle;
        if (title) {
            document.title = title;
        }
        // Once logged in or registered, the user goes back to the page they were on.
        this.frameTarget.querySelectorAll('[data-modal-target-path]').forEach((input) => {
            input.value = this.backgroundUrlValue;
        });
        this.frameTarget.querySelector('[autofocus]')?.focus();
    }

    show() {
        const dialog = this.dialogTarget;
        if (!dialog.open) {
            dialog.showModal();
        }
    }

    closed() {
        document.title = this.backgroundTitle;
        if (window.location.pathname + window.location.search !== this.backgroundUrlValue) {
            window.history.pushState({}, '', this.backgroundUrlValue);
        }
        // Next opening starts from a clean frame.
        this.frameTarget.removeAttribute('src');
        this.frameTarget.replaceChildren();
    }
}
