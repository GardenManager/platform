# Translations

Every text a user reads or hears in `web`, or reads in an email of `notification`, comes from a translation: the text of
a page, a button, a label, a title, a placeholder, the accessible name of a control, a toast, a validation message.
Templates and PHP code name the text by a key; the English text lives in a catalogue. English is the only language for
now; adding one means adding catalogues.

`make lint-translations` checks this convention, and `make qa` and the CI jobs of `web` and `notification` run it. The
check is `packages/platform-translation`; the examples below are of `web`, and [Emails](emails.md) has those of the emails.

## Domains and catalogues

A key lives in a translation domain, and every domain has one catalogue in ICU MessageFormat:
`translations/<domain>+intl-icu.en.yaml` of the app. `notification` has one domain, `email`, that of its one module.

| Domain | Holds |
|---|---|
| `common` | Texts that several modules show with the same meaning: actions such as save and cancel, shared nouns such as the name of a plant, shared validation messages |
| `ui` | The texts of the kit components in `templates/components/ui`, and nothing else |
| One per module | The texts of the module: `authentication`, `design_system`, `home`, `identity`, `shell`, … the snake_case name of each directory in `src/` |

- A text belongs to its module, even when another module has the same words; it moves to `common` once a second module
  needs it with the same meaning.
- A module uses its own domain, `common` and the objects that other modules hand over (a `NavigationEntry` label, a
  flash message), never the keys of another module's domain.
- The Symfony default domain `messages` is not used: a key without a domain is an error.

The check knows the domains, but not which module or template uses which: keeping `ui` to the kit and a module to its
own domain is up to the review.

## Keys

The full name of a text is `<domain>.<object>.<element>[.<variant>]`, such as `common.plant.name` or
`identity.member.invite.submit`. The domain is the translation domain; the key inside it is
`<object>.<element>[.<variant>]`: `plant.name` in `common`, `member.invite.submit` in `identity`.

- Two or three segments, each one to three lowercase words joined by underscores: `landing.signed_in_as`,
  `zone.zone_2.label`.
- A key names what the text is for, never what it says: `landing.title`, not `welcome_to_garden_manager`.
- The object is the thing or the screen the text belongs to (`plant`, `member`, `landing`, `sidebar`); the element is
  the part of it; the variant tells apart the forms of one element.

| Text | Element and variant | Example |
|---|---|---|
| Title of a page, dialog, card or section | `title`, `heading` | `landing.title`, `member.invite.title` |
| Introduction or description | `intro`, `description` | `components.intro` |
| Label of a form field | `<field>.label` | `member.email.label` |
| Placeholder and help of a form field | `<field>.placeholder`, `<field>.help` | `member.email.placeholder` |
| Button or link of an action | `<action>.submit`, `<action>.cancel`, or the action alone | `member.invite.submit`, `action.save` |
| Accessible name of a control without text | `<control>.label` | `sidebar.toggle`, `toaster.label` |
| Toast after an action | `<action>.success`, `<action>.error` | `member.invite.success` |
| Validation message that `web` shows | `validation.<rule>` in `common`, or `<field>.<rule>` in the module | `common.validation.required`, `member.email.taken` |
| Empty state | `<list>.empty` | `member.list.empty` |

`web` has no Symfony Validator and no domain `validators`: the service APIs validate. The violation of a known
constraint of an API shows a key `validation.<rule>` of `common`, and any other violation the English message of the
API, the one text `web` shows without a key of its own. The errors that Symfony Form makes itself, a failed CSRF check
and a value it cannot read, are keys of `common` too. [Forms and tables](forms-and-tables.md) describes both.

## Messages

Messages are ICU MessageFormat. Variables, plurals and choices are written in the message, never by joining strings in
a template or in PHP:

```yaml
landing:
    signed_in_as: 'Signed in as {name}'
components:
    dialog:
        description: '{minutes, plural, =0 {The valve stays closed.} one {The valve opens for # minute.} other {The valve opens for # minutes.}}'
```

A message is never empty and never the placeholder `__<key>` that `translation:extract` writes.

## Using a key

A key is always a literal, written where the text is translated or wrapped in a translatable object. A key built at
runtime fails the check, because no tool can tell which keys it uses:

- in Twig, `|trans` takes a literal key, or a value that is not a string the template builds. The check follows what
  the template binds with `set`, a captured `set` and `for`, through lists, hashes, copies and lookups, and fails on a
  string built from literals: joined (`('flash.' ~ type)|trans`, `parts|join('.')|trans`), chosen
  (`(urgent ? 'flash.error' : 'flash.info')|trans`), or read from a name, list or hash the template filled with such
  strings (`{% set labels = {draft: 'status.draft'} %}{{ labels[status]|trans }}`). A translatable object passes:
  `t()`, a variable or attribute the template gets from outside, and `??`, `default` or a choice between them.
  `t()` takes a literal key;
- in PHP, `TranslatableMessage` and `t()` take a literal key, and `trans()` takes one unless its argument is the
  translator (`$translator`, `$this->translator`, `getTranslator()`), as in `TranslatableInterface::trans()`.

A string key that reaches a template from outside, as a prop, a variable of the controller or the argument of a macro,
is out of the check's sight; such a value is a translatable object instead. If it is a string after all, its key shows
as unused in the catalogue, and a missing one shows in the log of missing translations that the tests of the pages
read.

To choose between texts, choose between literal keys, or between translatable objects:

```twig
{{ (urgent ? 'flash.error' : 'flash.info')|trans }}  {# fails #}
{% if urgent %}{{ 'flash.error'|trans }}{% else %}{{ 'flash.info'|trans }}{% endif %}
```

Twig: the first line of a template that translates names its domain, which then holds in the whole template, inside
the tags of Twig components too. A key of another domain names its domain; `t()` always does.

```twig
{% trans_default_domain 'home' for _self %}
<h1>{{ 'landing.title'|trans }}</h1>
<p>{{ 'landing.signed_in_as'|trans({name: name}) }}</p>
<twig:ui:Button>{{ 'action.save'|trans(domain: 'common') }}</twig:ui:Button>
{% set breadcrumbs = [{label: t('navigation.landing', domain: 'home')}] %}
```

PHP: a `TranslatableMessage` or `t()` with a literal key and a literal domain. The code that renders it translates it,
so a navigation entry, a breadcrumb or a flash message carries the object, not a translated string.

```php
new NavigationEntry(new TranslatableMessage('navigation.landing', domain: 'home'), 'home_landing', 'lucide:house');
$flashes->add('success', new TranslatableMessage('member.invite.success', domain: 'identity'));
```

A template that receives a translatable object translates it with `|trans`: `{{ item.label|trans }}`.

## Hard-coded text

The check reads every template as the Twig environment of its app parses it and fails on:

- a text node with a letter in it, character references decoded (`&times;` and `42` pass, `&Eacute;` fails);
- a literal with a letter in a visible attribute: `title`, `alt`, `placeholder`, `label`, `tooltip`, the
  `aria-` attributes a screen reader announces, `data-turbo-confirm`, and the Stimulus params and values whose name
  ends in a word for a text (`data-toast-title-param`, `data-clipboard-success-message-value`); also the `value` of an
  `<input>`, unless its type is `hidden`, `checkbox`, `radio`, `color`, `range`, `file` or `image`;
- such a literal as an attribute or prop of a Twig component (`<twig:ui:Button title="Menu">`, `:label="'Close'"`), as
  a key of a hash (`attributes.defaults({'aria-label': 'More'})`), or printed into the text or a visible attribute
  (`{{ 'More' }}`, `{{ name|default('Anonymous') }}`);
- a literal with a letter as the default of a prop or of a macro argument, or the value of a variable, whose name says
  it holds a text (`label`, `closeLabel`, `title`, `description`, `placeholder`, `tooltip`, `message`, `text`,
  `heading`, `caption`);
- anywhere in Twig code, a literal that reads like a text: a word that starts with a capital letter followed by a small
  one, alone, with hyphens or in quotes or brackets, and with a punctuation mark after it (`'Tomatoes'`, `'Sign-up'`,
  `'(Optional)'`), such a word among others (`'Alex Gardener'`, `{% set greeting = 'Welcome' %}`), or words whose
  last one ends with a full stop, a question mark or an ellipsis (`'watering starts at dawn.'`). Not shown, and not
  checked this way: translation keys and domains, the names that `component()`, `block()`, `include()` and
  `source()` take, attribute names and hash keys, the operands of comparisons and tests (`role == 'Admin'`,
  `role is same as('Guest')`) and the arguments of a method (`headers.get('Accept')`). The lowercase identifiers,
  paths, CSS classes and date formats of templates do not read like text. A lowercase phrase without such an ending
  is found only in the places above.

The content of `<script>` and `<style>`, HTML comments, and the values of other attributes (`class`, `data-test`,
`href`) are not checked.

A deliberate exception, such as the symbol of a keyboard shortcut, carries a Twig comment with a reason on the line
before it:

```twig
{# i18n-ignore-next-line: the symbol of a keyboard shortcut #}
<kbd>⌘S</kbd>
```

The marker exempts the hard-coded text on the next line and nothing else. A marker without a reason, or one whose next
line has no hard-coded text, fails the check. A finding in a component tag that spans several lines names the line
where the tag starts, so the marker goes on the line before the tag. Text right after the `>` of such a tag is on a
line inside the tag; to exempt it, put it on a line of its own.

## The checks

`make lint-translations` runs two commands in the test environment of each app with translations:

- `lint:translations` of Symfony: every message of every catalogue is valid ICU MessageFormat.
- `lint:translation-conventions`: the catalogues are `<domain>+intl-icu.en.yaml` files of the domains above; every key
  follows the scheme; every key a template or the PHP code in `src/` uses is in the catalogue of its domain, and every
  key of a catalogue is used; keys and domains are literals; templates show no hard-coded text. It finds the keys with
  the extractors of `translation:extract`, and names the file and line of each finding.

In the test environment the translator logs a missing translation (`Translation not found.`), and the tests of the
pages check that a page logs none.

## Adding texts

Write the key in the template or the code and the message in the catalogue of its domain. `translation:extract` can
add the keys a template or the code uses to a catalogue, in the shell of the `web` container (`make sh service=web`):

```sh
php bin/console translation:extract en --force --format=yaml --as-tree=3 --domain=home
```

It writes the new keys with the placeholder `__<key>`, which the check rejects until the English message replaces it.
Always pass `--domain`: without it the command also writes the catalogues of the Symfony bundles, such as
`security.en.yaml`, into `translations/`.
