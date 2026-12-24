import { Controller } from '@hotwired/stimulus';
import { keepForms, restoreForms } from '../kept_forms.js';

/**
 * Keeps the entered values of the forms of the page while the page signs in again, and puts them back on the page of the
 * same user after the login, with a toast that says so. Nothing is submitted.
 *
 * @value user      The principal id of the signed-in user.
 * @value errorPage Whether an error stands in place of the page.
 * @target restored   The <template> of the toast when every value is back.
 * @target incomplete The <template> of the toast when a value is missing.
 * @action keep Before the page leaves for the login.
 */
export default class extends Controller {
    static targets = ['restored', 'incomplete'];
    static values = { user: String, errorPage: Boolean };

    connect() {
        // Turbo shows the page from its cache first and replaces it with the answer.
        if (document.documentElement.hasAttribute('data-turbo-preview')) {
            return;
        }
        const outcome = restoreForms(this.userValue, this.errorPageValue);
        if (null !== outcome) {
            const template = 'restored' === outcome ? this.restoredTarget : this.incompleteTarget;
            document.body.append(document.importNode(template.content, true));
        }
    }

    keep() {
        keepForms(this.userValue);
    }
}
