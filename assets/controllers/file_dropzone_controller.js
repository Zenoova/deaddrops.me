/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Keeps the files in the file input, so a normal form submission sends them.
 */
export default class extends Controller {
    static targets = ['zone', 'input', 'list', 'row', 'error'];

    static values = {
        maxFiles: { type: Number, default: 5 },
        maxSize: Number,
    };

    connect() {
        this.files = [];
    }

    over(event) {
        event.preventDefault();
        this.zoneTarget.dataset.over = '';
    }

    leave() {
        delete this.zoneTarget.dataset.over;
    }

    drop(event) {
        event.preventDefault();
        this.leave();
        this.#add([...event.dataTransfer.files]);
    }

    picked() {
        this.#add([...this.inputTarget.files]);
    }

    remove({ currentTarget }) {
        const index = [...this.listTarget.children].indexOf(currentTarget.closest('li'));
        this.files.splice(index, 1);
        this.#render();
    }

    #add(incoming) {
        const errors = [];
        for (const file of incoming) {
            if (this.hasMaxSizeValue && file.size > this.maxSizeValue) {
                errors.push(`${file.name} is larger than ${this.#size(this.maxSizeValue)}.`);
            } else if (this.files.length >= (this.inputTarget.multiple ? this.maxFilesValue : 1)) {
                if (this.inputTarget.multiple) {
                    errors.push(`Only ${this.maxFilesValue} files can be added.`);
                    break;
                }
                this.files = [file];
            } else {
                this.files.push(file);
            }
        }

        this.errorTarget.textContent = errors.join(' ');
        this.#render();
    }

    #render() {
        const transfer = new DataTransfer();
        this.files.forEach((file) => transfer.items.add(file));
        this.inputTarget.files = transfer.files;

        this.listTarget.replaceChildren(
            ...this.files.map((file) => {
                const row = this.rowTarget.content.firstElementChild.cloneNode(true);
                row.querySelector('[data-file-name]').textContent = file.name;
                row.querySelector('[data-file-size]').textContent = this.#size(file.size);
                return row;
            }),
        );
        this.dispatch('change', { detail: { files: this.files } });
    }

    #size(bytes) {
        return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
    }
}
