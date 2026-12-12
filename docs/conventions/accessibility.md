# Accessibility

`web` meets the Web Content Accessibility Guidelines (WCAG) 2.2 at level AA, in the light and the dark theme. The kit
components are copied into the repository and themed by us, so keeping them accessible is our work. This baseline names
what every screen of `web` meets, which check holds each rule, and what is checked by hand.

`/_components`, the component gallery, in the dev and test environments only and without login, shows every kit
component and every shared pattern in each state its markup has, in both themes: the place to check the keyboard, the
focus and the contrast, and the catalogue a screen picks its components from.

## The baseline

| Rule | WCAG | How `web` meets it | Checked by |
|---|---|---|---|
| Every interactive element works with the keyboard alone, and nothing but an open modal holds the focus | 2.1.1, 2.1.2 | Native links, buttons and form controls; the kit's menus move with the arrow keys and close with Escape | `GalleryTest` tabs through the gallery and reaches every control; by hand |
| The focus moves in the order of the page: skip link, navigation, header, content | 2.4.3 | The order of the shell's markup; no positive `tabindex` | `KeyboardTest` |
| A skip link leads past the navigation | 2.4.1 | The first focusable element of the shell, visible when focused; it moves the focus to the content, `#main-content` with `tabindex="-1"` | `KeyboardTest` |
| Every focusable element shows the focus | 2.4.7, 1.4.11 | The kit's `focus-visible` ring (`ring-3 ring-ring/50`) and border (`border-ring`), or a change of background in menus; an invalid control shows the ring over its red one; the ring meets 3:1 on every surface | `GalleryTest` compares each element with and without the focus; `ThemeContrastTest` |
| A dialog, a sheet and the mobile drawer hold the focus while open and return it when closed | 2.4.3, 2.1.2 | Each is a `<dialog>` opened with `showModal()`: the rest of the page is inert, Escape closes it, and closing it returns the focus to the element that opened it | `KeyboardTest` |
| Every form control has a name, and its help and errors belong to it | 1.3.1, 3.3.1, 3.3.2, 4.1.2 | A `<label>` through `DesignSystem:Field` or an `aria-label`; help and errors through `aria-describedby`, an invalid control has `aria-invalid` | axe-core; `FieldComponentsTest` and `FormThemeTest` |
| An icon has a name when it is the only content of a control, and is hidden otherwise | 1.1.1, 4.1.2 | `aria-label` on the control, `aria-hidden="true"` on the icon | axe-core |
| Text has 4.5:1 against its background, controls and the focus 3:1 | 1.4.3, 1.4.11 | The colours are tokens of the theme; each pair a component draws is listed and checked | `ThemeContrastTest` over the tokens; axe-core over the rendered text |
| A target is at least 24 by 24 px, or has room around it | 2.5.8 | The kit's sizes; `Sidebar:MenuAction` is 24 px | axe-core |
| A toast is announced | 4.1.3 | The live region of the toaster (`aria-live="polite"`) exists before a toast enters it and stays across the visits of Turbo Drive (`data-turbo-permanent`); the toasts of flash messages wait in a `<template>` and enter it after the load, as a toast of a Turbo Stream does; an error toast is an alert | `ToastsTest`; by hand with a screen reader |
| The page names its language | 3.1.1 | `<html lang>` | axe-core |

A rule a screen cannot meet with the patterns of `DesignSystem` and the kit is a change of the baseline: raise it with
the owner first.

## The gallery

`templates/design_system/components.html.twig` lists the entries in its table of contents; the entries of the kit are in
`_showcase.html.twig`, those of the shared patterns in `_patterns.html.twig`, each rendered once per theme. An entry
is a block with the id `<theme>-<entry>`, a heading, a line that names the states it shows, and
`data-gallery-components`, the components it shows, such as `ui:Toast ui:Toaster`.

- A state that the markup can show is in the entry: default, the variants and sizes, disabled, loading, invalid, empty.
- Hover and focus are live: point at the element, or reach it with Tab.
- A state that needs a whole page has a link: the app shell with its toasts and its drawer (`/_components/shell`), the
  error pages and the failures (`/_components/errors`).

A component added under `templates/components/ui`, `DesignSystem` or `Shell` fails `ComponentsControllerTest` until an
entry names it in both themes. The gallery answers 200 in development, which `GalleryTest` checks at the stack, and
404 in production, which `ComponentsControllerTest` checks with a production kernel.

## Automated checks

`make test-e2e` runs the browser checks of `tests/e2e/tests/Accessibility` and `tests/e2e/tests/Shell/ToastsTest.php`;
`make test-e2e grep=Accessibility` runs only the first.

- **axe-core** (4.14.1, in the runner image) with the rules tagged `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa` and
  `wcag22aa`; a test fails on any violation. `Accessibility::violations()` of the harness waits until the requests and
  the finite animations of the page end, then checks the whole page. It runs on the gallery, on its open dialog, sheet
  and dropdown menu and its toasts in both themes, on the app shell with its toasts and its drawer in both themes, on
  the demos of forms, Turbo and errors, on an error page without login, and on the landing page and three error pages
  inside the shell of a signed-in user. A new screen adds its page to `PagesTest`, or to a test of its own.
- **Keyboard**: `KeyboardTest` follows the focus through the shell, the skip link, the dialog and the sheet of the
  gallery in both themes, and the drawer at 375 px. `GalleryTest` tabs through each theme of the gallery and fails on
  a control Tab does not reach or that looks the same with and without the focus.
- **Contrast**: `ThemeContrastTest`, a unit test of `web` that `make qa` runs, reads the tokens of `:root` and `.dark`
  in `assets/styles/app.css`, converts them from OKLCH to sRGB, draws a translucent colour over the layers below it as
  the browser does, and checks each pair: 4.5:1 for text, 3:1 for the focus ring as the kit draws it, the border of an
  input and the other boundaries of controls. A component that draws a new pair of tokens adds it to the list. A
  `focus:` or `focus-visible:` ring, border or outline in `templates/components` or `templates/shell` whose colour no
  pair checks fails the test; a focus colour drawn another way, such as the sidebar's `ring-sidebar-ring`, needs its
  pair by hand. The colours of disabled controls, the decorative `border`, the chart colours and `overlay` are not
  checked.
- **Toasts**: `ToastsTest` records from the start of each document every toast that enters the live region: the toasts
  of four flash messages after a full page load and after a visit of Turbo Drive, and the toast of a Turbo Stream, all
  after the load, into the region that was empty at the load, and the same region before and after a visit.

## Checked by hand

Automated checks find only part of the problems: whether a screen reader says what a user needs, in the order they need
it, a person checks. Each release of a screen in `web`, and each change of a kit component, goes through this list in
the gallery and its demos, in both themes, with a screen reader:

1. `/_components/shell`: Tab once; the skip link shows and is read. Enter moves the focus to the content, and the next
   Tab reaches the first control of the content.
2. Tab through the shell: the navigation entries are read with their current page, the sidebar button, the breadcrumbs
   and the user menu with its name.
3. "Show the flash messages": the four toasts are read, the error first and at once, the others after it.
4. "Show a toast through a Turbo Stream": the toast is read.
5. At a width below 768 px, the sidebar button opens the drawer: its navigation is read, Tab stays inside, Escape closes
   it and the focus is back on the button.
6. `/_components`: the toast buttons of each type; each toast is read, the error toast as an alert.
7. The dialog and the sheet: opening reads the title and the description; Escape and the close button return the focus
   to the trigger, which is read again.
8. The dropdown menu: it opens with Enter, the arrow keys move through the items, which are read with their role, a
   checked item and a disabled item as such; Escape closes it.
9. `/_components/form`: submitting the empty form reads the errors, and each field reads its label, its help and its
   error.
10. The table of the gallery: a sortable header reads its order, the pages are reached with Tab, the empty table and the
    loading table are read.
11. `/_components/errors`: each error page reads its title and its text; a toast and the error inside a frame are read.
12. At 200 % zoom and at a width of 320 px, no text or control is cut off, and the page scrolls in one direction only.

### Screen readers

| Date | Screen reader | Browser | System | Checked by | Result |
|---|---|---|---|---|---|
| 2026-12-12 | Orca 50.3 | Chrome 158.0.8127.107 | Ubuntu 26.04 LTS, GNOME on Wayland | Project owner | Steps 1 to 12 pass; the fourth of four flash toasts shown at once is read too |
