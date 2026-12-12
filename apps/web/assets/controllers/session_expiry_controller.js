import { Controller } from '@hotwired/stimulus';

const MARKER = 'Login-Required';

/**
 * Turns the 401 with the header Login-Required, the answer to a Turbo Frame, a Turbo Stream request or a Live
 * Component without a login, into a login of the whole page, which returns to the page and not to the URL of the
 * request. Sits on <html>, which Turbo Drive keeps, so it sees every request of the page.
 *
 * @value loginUrl The login route, which takes the path to return to as `target`.
 */
export default class extends Controller {
    static values = { loginUrl: String };

    connect() {
        this.hooked = new WeakSet();
        this.inspectTurboResponse = this.inspectTurboResponse.bind(this);
        this.hookLiveComponent = this.hookLiveComponent.bind(this);
        document.addEventListener('turbo:before-fetch-response', this.inspectTurboResponse);
        document.addEventListener('live:connect', this.hookLiveComponent);
    }

    disconnect() {
        document.removeEventListener('turbo:before-fetch-response', this.inspectTurboResponse);
        document.removeEventListener('live:connect', this.hookLiveComponent);
    }

    inspectTurboResponse(event) {
        // A prefetch or preload of a link, which Turbo dispatches on the link; a click on it dispatches on its frame.
        if (event.target instanceof HTMLAnchorElement) {
            return;
        }
        if (loginRequired(event.detail.fetchResponse.response)) {
            event.preventDefault();
            this.signIn();
        }
    }

    hookLiveComponent(event) {
        const { component } = event.detail;
        if (this.hooked.has(component)) {
            return;
        }
        this.hooked.add(component);
        component.on('response:error', (backendResponse, controls) => {
            if (loginRequired(backendResponse.response)) {
                controls.displayError = false;
                this.signIn();
            }
        });
    }

    signIn() {
        const url = new URL(this.loginUrlValue, window.location.origin);
        url.searchParams.set('target', window.location.pathname + window.location.search);
        window.location.assign(url);
    }
}

function loginRequired(response) {
    return response.status === 401 && response.headers.has(MARKER);
}
