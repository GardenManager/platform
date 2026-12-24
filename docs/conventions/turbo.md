# Turbo

How a screen of `web` updates the page: which of Turbo Drive, Turbo Frames, Turbo Streams and Live Components it
uses, how frames and the targets of streams are named, how a form behaves in each, and what a request of a part of the
page does once the session expired. `/_components/turbo`, in the dev and test environments only and without login,
has one working example of each, and a frame and a Live table behind the login, `/_components/turbo/table`.

## Which mechanism

| What changes | Mechanism | Example |
|---|---|---|
| The whole page: a link to another page, a form that leads to one | Turbo Drive, for every link and form, without code | `/_components/form` |
| One region on its own: a dialog, a tab, an inline edit, a part that loads later | a Turbo Frame | the plant of `/_components/turbo` |
| Several regions after one action | a Turbo Stream as the answer to the action | the watering of `/_components/turbo` |
| A region that keeps its state between interactions, rendered on the server: a table that sorts and pages, dependent form fields | a Live Component | the table of `/_components/turbo`, `DesignSystem:DataTable` |

- Start with Drive. Take a frame only when a region changes without the rest of the page, a stream only when one
  action changes more than one region, and a Live Component only when the region has state of its own.
- What a user links to or reloads is in the URL of the page: a Drive visit changes it, and so do the URL props of a
  Live Component, such as the order and the cursor of a table. A frame and a stream leave it.
- A link into the OIDC flow, `/oidc/start` or `/login`, carries `data-turbo="false"`.

## Names

- A frame id and the id of an element a stream changes are kebab-case: `<module>-<name>[-<ulid>][-<part>]`, the module
  being the name of its directory in `src/` in kebab-case: `design-system-turbo-plant`,
  `garden-plant-01jfx2v8k3q4r5s6t7u8v9w0xy-edit`. The ids of the app shell start with `shell-`, such as
  `shell-toaster`.
- An id is unique on the page; the region of a record carries the ULID of the record.
- A stream changes one element by its id. The Turbo Stream components of Symfony UX take a CSS selector, so the target
  is written `#<id>`: `<twig:Turbo:Stream:Update target="#design-system-turbo-watered">`. The toaster of the shell is
  the only target that is not an id; `shell/_toast.stream.html.twig` names it.

## Turbo Frames

- The URL that a frame loads answers with the `<turbo-frame>` of the same id. A URL that only a frame loads answers
  with the frame alone.
- A link or a form inside a frame stays in the frame. One that leads to another page carries
  `data-turbo-frame="_top"`. A frame whose links mostly leave it sets `target="_top"`, and a link that stays carries
  `data-turbo-frame` with the id of the frame.
- How a failure shows inside a frame: [Errors](errors.md#where-it-shows).

## Forms

- A form follows [Forms and tables](forms-and-tables.md#the-controller): it redirects with 303 after success and shows
  a refused form again with 422, which Turbo renders in place, in the page or in its frame.
- A form inside a frame that leads to another page after success carries `data-turbo-frame="_top"`. An inline edit,
  which changes the frame in place, redirects to the URL of the frame, which shows the record again.
- The answer to a frame shows the flash messages as toasts: its template includes `shell/_flashes.stream.html.twig`
  inside the `<turbo-frame>`, since Turbo keeps only the frame of the answer. The success toast after the redirect and
  the error toast of `FormSubmission` then show as they do on a page.
- An action whose success changes several regions answers with a Turbo Stream when the request takes one
  (`TurboRequest::takesStream()` of `Shell/Application/Query`), and otherwise redirects with 303 to the page, so that it
  works without Turbo.

## Turbo Streams

- The answer is `text/vnd.turbo-stream.html`, one `<turbo-stream>` per region: `update` or `replace` a region by its
  id, `append` or `prepend` to a list, and a toast through `shell/_toast.stream.html.twig`.
- A stream answers a request of the page; no stream reaches a page over a connection of its own yet.

## Live Components

- `DesignSystem:DataTable` is the pattern: [Forms and tables](forms-and-tables.md#tables). A Live Component answers its
  re-renders and actions on `/_live/<component>/<action>`, behind the login like every page.
- How a failure shows in a Live Component: [Errors](errors.md#where-it-shows).

## An expired session

A request of a part of the page cannot follow the login: the redirect to the provider leads to another origin, which
the `fetch` of Turbo and of Live Components does not follow, and the part of the page breaks. `web` answers such a
request with a marker instead, and the page signs in again as a whole.

- `TurboRequest::isPartial()` tells such a request: a `Turbo-Frame` header, `text/vnd.turbo-stream.html` in `Accept`,
  as for a form that Turbo submits, or a request of a Live Component.
- Without a login, `LoginEntryPoint`, the entry point of the firewall, answers it with `401`, the header
  `Login-Required: 1`, `Cache-Control: no-store`, no body and no `Location`, and the firewall keeps no URL to return
  to. Every other request, a visit of Turbo Drive included, still redirects to the provider and returns to its URL
  after the login; Turbo Drive loads such a URL as a full page itself.
- The Stimulus controller `session-expiry` on the `<html>` of `base.html.twig`, which Turbo Drive keeps, sees the 401
  with the marker of a Turbo request (`turbo:before-fetch-response`) and of a Live Component (`response:error`), and
  sends the whole page to `/login?target=<path and query of the page>`. It leaves alone the answer to a prefetch or a
  preload of a link, which Turbo sends when the pointer rests on a link, since the user did not ask for it yet; a click
  on the link takes the same answer and signs in.
- The page signs in once and from then on holds every request of Turbo (`turbo:before-fetch-request`), such as the
  prefetch of the link under the pointer, which Turbo sends when a Live Component shows its content again after the
  401. The page stays until the last redirect of the login, which is quick while the provider still knows the user, and
  a request of it carries the session that `/login` started for the login: once the callback has replaced that session,
  the answer deletes the session cookie, also after the callback has set the new one. A visit of Turbo Drive becomes a
  full visit of its URL (`turbo:before-visit`), so a page whose login the user stops still opens its links. A page that
  the browser shows again from its back-forward cache (`pageshow` with `persisted`) loads again. The requests of Live
  Components are not held.
- `/login` (`authentication_login`) keeps `target` as the page to return to when it is a path of `web`: one slash
  first, no backslash, control character or fragment. Then it starts the login at the provider. A signed-in user goes
  to the target at once.
- When an API refuses the access token of the session, `RestartLoginOnRefusedToken` ends the session and redirects to
  the same URL, or to the landing page after another method than GET; inside a frame or a Live Component that redirect
  ends in the 401 with the marker, and the page signs in again the same way.
- `web` refreshes the access token before it expires, for one request of the session at a time, so an expired access
  token alone ends no session. When the provider refuses the refresh, or 12 hours after the login, the same listener
  starts a new login; while the provider cannot be reached, the request fails with a 503 and the session stays.
