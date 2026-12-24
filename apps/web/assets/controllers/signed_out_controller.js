import { Controller } from '@hotwired/stimulus';
import { forgetForms, forgetFormsOfEveryTab } from '../kept_forms.js';

const CHANNEL = 'gm-signed-out';

/**
 * Leads every tab of the browser to the signed-out page: that page announces its URL, and a page of a signed-in user,
 * which has this controller in the app shell, goes there. It replaces the page, so that Back does not return to it.
 * A logout also forgets the form values that a tab kept for its login.
 *
 * @value announce Whether this is the signed-out page, which announces and does not listen.
 * @action forget The user submits the form that signs out, which may end without the signed-out page.
 */
export default class extends Controller {
    static values = { announce: Boolean };

    connect() {
        this.channel = new BroadcastChannel(CHANNEL);
        if (this.announceValue) {
            forgetFormsOfEveryTab();
            this.channel.postMessage(window.location.pathname + window.location.search);
        } else {
            this.channel.addEventListener('message', (event) => {
                forgetForms();
                window.location.replace(event.data);
            });
        }
    }

    forget() {
        forgetFormsOfEveryTab();
    }

    disconnect() {
        this.channel.close();
    }
}
