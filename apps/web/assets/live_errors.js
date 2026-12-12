import * as Turbo from '@hotwired/turbo';

// When a re-render or an action of a Live Component fails, web answers with a Turbo Stream, an error toast: Turbo
// renders it in place of the error dialog of Live Components, and the component keeps its state.
const hooked = new WeakSet();

document.addEventListener('live:connect', (event) => {
    const { component } = event.detail;
    if (hooked.has(component)) {
        return;
    }
    hooked.add(component);
    component.on('response:error', (backendResponse, controls) => {
        const contentType = backendResponse.response.headers.get('Content-Type') ?? '';
        if (!contentType.includes('text/vnd.turbo-stream.html')) {
            return;
        }
        controls.displayError = false;
        backendResponse.getBody().then((html) => Turbo.renderStreamMessage(html));
    });
});
