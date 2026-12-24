import { Controller } from '@hotwired/stimulus';

const CHANNEL = 'gm-signed-out';

/**
 * Leads every tab of the browser to the signed-out page: that page announces its URL, and a page of a signed-in user,
 * which has this controller in the app shell, goes there. It replaces the page, so that Back does not return to it.
 *
 * @value announce Whether this is the signed-out page, which announces and does not listen.
 */
export default class extends Controller {
    static values = { announce: Boolean };

    connect() {
        this.channel = new BroadcastChannel(CHANNEL);
        if (this.announceValue) {
            this.channel.postMessage(window.location.pathname + window.location.search);
        } else {
            this.channel.addEventListener('message', (event) => window.location.replace(event.data));
        }
    }

    disconnect() {
        this.channel.close();
    }
}
