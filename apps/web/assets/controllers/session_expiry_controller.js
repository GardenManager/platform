import { Controller } from '@hotwired/stimulus';

const MARKER = 'Login-Required';

/**
 * Turns the 401 with the header Login-Required, the answer to a Turbo Frame, a Turbo Stream request or a Live
 * Component without a login, into a login of the whole page, which returns to the page and not to the URL of the
 * request. Sits on <html>, which Turbo Drive keeps, so it sees every request of the page.
 *
 * Starts the login once, then holds every request of Turbo and turns a visit of Turbo into a full visit; a page that the
 * back-forward cache restores loads again.
 *
 * @value loginUrl The login route, which takes the path to return to as `target`.
 */
export default class extends Controller {
    static values = { loginUrl: String };

    connect() {
        this.hooked = new WeakSet();
        this.leaving = false;
        this.visitFully = this.visitFully.bind(this);
        this.holdTurboRequest = this.holdTurboRequest.bind(this);
        this.inspectTurboResponse = this.inspectTurboResponse.bind(this);
        this.hookLiveComponent = this.hookLiveComponent.bind(this);
        this.reloadRestoredPage = this.reloadRestoredPage.bind(this);
        document.addEventListener('turbo:before-visit', this.visitFully);
        document.addEventListener('turbo:before-fetch-request', this.holdTurboRequest);
        document.addEventListener('turbo:before-fetch-response', this.inspectTurboResponse);
        document.addEventListener('live:connect', this.hookLiveComponent);
        window.addEventListener('pageshow', this.reloadRestoredPage);
    }

    disconnect() {
        document.removeEventListener('turbo:before-visit', this.visitFully);
        document.removeEventListener('turbo:before-fetch-request', this.holdTurboRequest);
        document.removeEventListener('turbo:before-fetch-response', this.inspectTurboResponse);
        document.removeEventListener('live:connect', this.hookLiveComponent);
        window.removeEventListener('pageshow', this.reloadRestoredPage);
    }

    visitFully(event) {
        if (this.leaving) {
            event.preventDefault();
            window.location.assign(event.detail.url);
        }
    }

    holdTurboRequest(event) {
        if (this.leaving) {
            event.preventDefault();
        }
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

    reloadRestoredPage(event) {
        if (event.persisted && this.leaving) {
            window.location.reload();
        }
    }

    signIn() {
        if (this.leaving) {
            return;
        }
        this.leaving = true;
        const url = new URL(this.loginUrlValue, window.location.origin);
        url.searchParams.set('target', window.location.pathname + window.location.search);
        window.location.assign(url);
    }
}

function loginRequired(response) {
    return response.status === 401 && response.headers.has(MARKER);
}
