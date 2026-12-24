# Forms and tables

`web` has no database: a form sends its data to a service API, which validates it, and a list reads its rows page by
page from a list API. The `DesignSystem` module of `web` holds the patterns for both, so that a screen of a module is
assembled from them. `/_components` shows every pattern in both themes, and `/_components/form` submits a form to an
in-memory demo API; both exist in the dev and test environments only and need no login.

## Forms

A form is a Symfony form type of the module, rendered by the form theme of `web`, `templates/form/theme.html.twig`,
and submitted through `FormSubmission` of `DesignSystem/Application/Query`.

### The form type

- The fields are named as the properties of the API: the property path of a violation of the API names the field that
  shows it. A field whose name differs sets `property_path`.
- The data of the form is an array or an object without constructor arguments, which the controller sends to the API.
- Every text is a `TranslatableMessage`: `label`, `help`, the `placeholder` and `title` attributes and the
  `placeholder` of a choice. A field without a label sets `label` to `false`. A field with another label, or with a
  string where a text belongs, fails to render; so does the entry of a collection, unless its `entry_options` give it
  a label or `false`. A choice label is a `TranslatableMessage` when it is a text of `web`,
  and a string when it is data of the API, such as the name of a zone, which is shown as it is; so is the label of an
  option of an expanded choice.
- The form validates nothing itself: `web` has no Symfony Validator, and the API is the only place a rule lives. A field
  may carry the hints of the browser, `required` and attributes such as `maxlength`. The one exception is a field that is
  no data of the API: `ConfirmedNameType` of the `Access` module takes only the name of the member, typed to confirm an
  action that is hard to undo.
- A date is a `DateType` with the native date input (the default widget, `single_text`). A choice of one option is a
  native select, with the preferred choices first; `ChoiceType` with `multiple` or `expanded` falls back to the plain layout of Symfony, and a multiple
  choice reports an unknown value in the domain `validators`, which `web` does not have.

```php
$builder
    ->add('name', TextType::class, [
        'label' => new TranslatableMessage('plant.name.label', domain: 'garden'),
        'help' => new TranslatableMessage('plant.name.help', domain: 'garden'),
        'attr' => ['maxlength' => 40],
    ])
    ->add('zone', ChoiceType::class, [
        'label' => new TranslatableMessage('plant.zone.label', domain: 'garden'),
        'choices' => $zones,
        'choice_label' => static fn(Zone $zone): string => $zone->name,
        'placeholder' => new TranslatableMessage('plant.zone.placeholder', domain: 'garden'),
    ]);
```

### The controller

`FormSubmission::accepted()` submits the form with the request and, when it is valid, calls the API with its data. It
returns true when the API accepted the data; when the API answers 422, the violations become errors of the form and it
returns false. A failure that `web` presents as a toast, such as a 409, is an error toast over the form, which shows
again with the entered values, and it returns false too. Any other failure of the API is thrown, for the error handling
of `web`: [Errors](errors.md) describes both. After an accepted form the controller redirects with `303 See Other`;
otherwise it renders the form with the status of `FormSubmission::status()`, 422 once the form was submitted, as Turbo
expects of a form shown again. A form inside a Turbo Frame follows [Turbo](turbo.md#forms).

```php
$form = $this->forms->create(PlantType::class);
if ($this->submission->accepted($form, $request, fn(array $plant): array => $this->plants->add($plant))) {
    $flashes->add('success', new TranslatableMessage('plant.add.success', domain: 'garden'));

    return new RedirectResponse($this->urls->generate('garden_plants'), Response::HTTP_SEE_OTHER);
}

return new Response($this->twig->render('garden/plant_form.html.twig', ['form' => $form->createView()]), $this->submission->status($form));
```

### Violations

A violation of the API has a property path, a code and an English message.

- The property path names a field from the root of the form, by the property paths of the fields: `name`,
  `address.street`, `zones[0].name`. A violation that names no mapped field, or the whole object (an empty path), is an
  error of the form, which the theme shows above the fields. The error of a compound field, such as an entry of a
  collection, bubbles up to the form as Symfony Form lets it, unless the field sets `error_bubbling` to `false`.
- The text of a violation of a known Symfony Validator constraint, the cases of `ConstraintCode` of
  `platform-api-client`, is a key `validation.<rule>` of the domain `common`; it names the rule and no number, such
  as the limit of a length. Any other code, such as one of an own constraint of a service, shows the message of the
  API, which is English.
- A 422 without violations, such as the refusal of a domain rule of the service, is an error of the form with the
  text that a module registered for its problem type, else the `detail` of the problem, which is English, else
  `validation.refused` of `common`.
- The form keeps every value the user entered.

The errors that Symfony Form makes itself are keys of `common` too: `validation.csrf` when the CSRF check fails, and
`validation.date`, `validation.time`, `validation.number`, `validation.choice` or `validation.invalid` for a value the
form cannot read, chosen by the type of the field; the option `invalid_message` of a field is not used.

### A creation that is sent twice

A form that creates something has a hidden field `idempotencyKey` with an idempotency key, which its controller makes when it renders the
form, and sends it with the request. A form sent twice so creates one thing. After an answer that never arrived, the same
form with other values is refused at the form with the text of `idempotency-key-reused`.

A button of a row whose repetition would do something twice, such as the one that sends an invitation again, carries a
key too: the source of the table makes one for each row and button, and the page after the action has new ones.

### A change that someone else made meanwhile

A form that changes something has the hidden field `SavedVersion::FIELD` with the `ETag` that the page was rendered
with. When someone else changed the resource since then, the API answers 412 and `FormSubmission::view()` prepares the
form that shows again: it keeps the entered values, shows the saved value at each field where it differs, and takes the
saved version. The user compares and sends the form again, which replaces the saved values with theirs. The saved value of a
checkbox is a bool, as `EditRoleController` gives it.

```php
$saved = function () use ($tenant, $group): SavedVersion {
    $current = $this->api->group($tenant, $group);

    return new SavedVersion($current->etag, ['name' => $current->name, 'description' => $current->description]);
};

return new Response($this->twig->render('access/group_edit.html.twig', ['form' => $this->submission->view($form, $saved)]), $this->submission->status($form));
```

Read the version for the form from the page the user saw: a controller never takes a fresh one for a submitted form.

### A login that expired meanwhile

When the login expired, the page signs in again as a whole, as [Turbo](turbo.md#an-expired-session) describes. What the
user entered waits in the `sessionStorage` of the tab and comes back into the form after the login. The user submits it;
nothing is submitted on its own, and the API validates it as any other form. No screen does anything for that.

- `assets/kept_forms.js` keeps every form with `method="post"` in which a value differs from the rendered one, or which
  shows submitted values again (`data-keep-submitted`, set by the form theme), with all of its fields.
- The values come back on the same page (path and query), into the form of the same name and action, for the same user,
  once, and within 15 minutes. A toast says that they are back, or that some are missing. An error page in place of the
  page leaves them for the next try, and so does any other page that the login ends on.
- Hidden fields are not kept, but for those with `data-keep="true"`, which the form theme gives to `idempotencyKey` and
  `SavedVersion::FIELD`. So name the field of an idempotency key `idempotencyKey`. With them a creation that did arrive is
  not repeated, and a change of a record that someone else changed meanwhile ends in the conflict above.
- Passwords, files, the CSRF token and disabled fields are never kept. `data-keep="false"` on a field, or on any element
  around it such as the form, keeps it out too: use it for a secret in a text field, for what the user types to confirm
  an action, and for a form inside a dialog, which is closed after the login.
- A user who opens another page, filters a list or reloads gives the values up, as with a valid login.
- The values go when they are restored, when another user signs in, and at a logout in any tab. The browser deletes them
  only with the tab: old values are deleted by the next page of `web` in it, and are never restored. A login refused by
  a rate limit leaves them, so trying again within the 15 minutes restores them.
- The state of a Live Component is not kept.

### CSRF

A form passes the CSRF check when the request comes from the origin of `web`: the stateless check of Symfony reads
`Sec-Fetch-Site`, `Origin` and `Referer`, and keeps no token in the session. Every form uses the token id `submit`.

### The template

`form_row()` renders a field: its label, the control, the help, the errors and the value someone else saved meanwhile, with
`aria-describedby` on the control for them, and `aria-invalid` when it has errors. `form_errors(form)` renders the errors of the form.

```twig
{{ form_start(form) }}
    {{ form_errors(form) }}
    {{ form_row(form.name) }}
    {{ form_row(form.zone) }}
    {{ form_rest(form) }}
    <twig:ui:Button type="submit">{{ 'plant.add.submit'|trans }}</twig:ui:Button>
{{ form_end(form) }}
```

Outside a Symfony form, such as a field that a Live Component renders, the field components take the same place, with
translated texts: `DesignSystem:Field:Text` (with `type`), `DesignSystem:Field:Textarea`, `DesignSystem:Field:Select`
(with `options`, a list of `value` and `label`), `DesignSystem:Field:Checkbox` and `DesignSystem:Field:Date`. Each
takes `id`, `name`, `label`, `value`, `help`, `errors`, `required` and `disabled`; any other attribute goes to the
control. `DesignSystem:Field` is the frame they share, and `DesignSystem:FormErrors` shows the errors of a form.

## Tables

A list is a `DesignSystem:DataTable`, a Live Component, over a `TableSource` of the module.

### The list API

A list API answers a page as a JSON object: the items in order and the opaque cursors of the next and the previous
page, null at the ends.

```json
{"items": [{"name": "Basil", "zone": "Zone 1"}], "next": "b3BhcXVl", "previous": null}
```

It takes the order as `sort`, the name of a column with a minus sign before it when descending, and the page as
`cursor`: `GET v1/plants?sort=-plantedOn&cursor=b3BhcXVl`. `ApiClient::page()` of `platform-api-client` reads such a
page as a `CursorPage`.

### The source

A `TableSource` in the `Infrastructure` of the module names itself with `#[AsTaggedItem('<module>.<list>')]` and gives
the caption of the table, its columns, the default order and the page of an order, a cursor and the parameters of the
page. A `Column` has the member of a row it shows, a translatable header and whether the list sorts by it.

```php
#[AsTaggedItem('garden.plants')]
final readonly class Plants implements TableSource
{
    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('plant.list.caption', domain: 'garden');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('plant.name.label', domain: 'garden'), sortable: true),
            new Column('zone', new TranslatableMessage('plant.zone.label', domain: 'garden')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        return $this->api->page('v1/plants', ['query' => ['sort' => $sort->value(), 'cursor' => $cursor]]);
    }
}
```

### The page

```twig
<twig:DesignSystem:DataTable source="garden.plants" loading="defer">
    <twig:block name="row_actions">
        <twig:ui:Button as="a" href="{{ path('garden_plant', {name: row.name}) }}" size="xs" variant="ghost">{{ 'plant.edit.submit'|trans }}</twig:ui:Button>
    </twig:block>
    <twig:block name="empty">
        <twig:DesignSystem:EmptyState :title="'plant.list.empty'|trans">
            <twig:ui:Button as="a" href="{{ path('garden_plant_add') }}">{{ 'plant.add.submit'|trans }}</twig:ui:Button>
        </twig:DesignSystem:EmptyState>
    </twig:block>
</twig:DesignSystem:DataTable>
```

- A sortable header sorts by its column, and sorts the other way round when the list is already sorted by it; a new
  order starts at the first page. Previous and next go to the cursors of the API, never to page numbers.
- The order and the cursor are the query parameters `sort` and `cursor` of the page, so a reload or a link shows the
  same view. A page has one table with this state; two tables on one page would share it.
- The headers and the pager are links too, which work without JavaScript and keep the other parameters of the query of
  the page; with JavaScript, they re-render the table only.
- A page may override three blocks, written as `<twig:block name="…">`: `cell`, the content of a cell (with `row` and
  `column`; by default the member of the row as text, so a column names a string or a number, and a page overrides
  `cell` for any other member, such as a boolean or a list), `row_actions`, the actions of a row (with `row`), and `empty`,
  what an empty list shows (by default a generic empty state). In such a block, as in every block of a Live Component,
  the variables of the page are not available when the table renders again: only `row`, `column` and what the block
  sets itself. A `{% block %}` written inside a component tag keeps its body as it is, so a `<twig:…>` tag in it is not
  rendered; `<twig:block>` is.
- `loading="defer"` renders `DesignSystem:TableSkeleton` first and loads the rows after the page; while the table
  renders again, the skeleton takes the place of the rows.

### Parameters and filters

A page gives the source what selects its list with `:parameters`, a hash of strings, such as the tenant of the page and
the filters of a form. The table keeps them, unchanged and signed, across its re-renders, and `page()` receives them with
every page: a re-render answers on `/_live`, which belongs to no tenant, so a list of a tenant takes the tenant from its
parameters, never from the request.

```twig
<twig:DesignSystem:DataTable source="garden.plants" :parameters="{tenant: tenant.id ~ '', zone: zone}" />
```

- A filter is a Symfony form type of the module with the method `GET`, without CSRF and with `allow_extra_fields`, so
  the query of the page holds the filters next to `sort` and `cursor`; submitting it is a visit of Turbo Drive to the
  first page of the new filters. A filter the API refuses answers 422, which Turbo renders in place without changing
  the URL, so the address and the history keep the last view that was listed. Its fields are named as the query parameters of the list API, and the Stimulus
  controller `query-form` on the form leaves the empty fields out of the URL.
- The controller of the page submits the form, created without a name, with the request (`$form->submit([])` when the
  query holds none of its fields, which `handleRequest()` then leaves unsubmitted) and reads the page of the table
  through `FormSubmission`, so that a filter the API refuses shows at its field. Its API client keeps the page it read
  for the rest of the request, so the table renders it without a second call. When the form or the call fails, the page
  shows the form and an error state in place of the table, with the status of `FormSubmission::status()` and a link to
  the page without its query.
- The links of the rows that filter the list, such as a click on a name, are built by the source from the parameters,
  as the source of `AuditLog` does; a link to a filter keeps the other filters and starts at the first page.

### Access

The table answers its re-renders and actions on `/_live/<component>/<action>`, behind the login like every page. The
demo table of `/_components` is the component `DesignSystem:DemoDataTable`, which answers on
`/_components/live/<component>/<action>` in the dev and test environments only; each component answers only on its own
route.

## Empty states and skeletons

- `DesignSystem:EmptyState` takes a translated `title`, an optional `text` and an `icon`; its content is an optional
  primary action.
- `DesignSystem:TableSkeleton` (`rows`, `columns`) and `DesignSystem:FormSkeleton` (`fields`) are the placeholders of a
  table or a form that is loading, such as the placeholder of a lazy Turbo frame. Both announce themselves as a status
  that is busy.
