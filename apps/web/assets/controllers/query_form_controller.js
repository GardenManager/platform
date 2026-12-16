import { Controller } from '@hotwired/stimulus';

/**
 * Leaves the empty fields of a GET form out of the query it submits, so that the URL holds only the values given.
 */
export default class extends Controller {
    connect() {
        this.omitEmpty = (event) => {
            for (const [name, value] of [...event.formData.entries()]) {
                if ('' === value) {
                    event.formData.delete(name);
                }
            }
        };
        this.element.addEventListener('formdata', this.omitEmpty);
    }

    disconnect() {
        this.element.removeEventListener('formdata', this.omitEmpty);
    }
}
