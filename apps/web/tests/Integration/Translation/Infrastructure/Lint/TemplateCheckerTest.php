<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Translation\Infrastructure\Lint;

use GardenManager\Web\Translation\Infrastructure\Lint\KeyUse;
use GardenManager\Web\Translation\Infrastructure\Lint\Markup;
use GardenManager\Web\Translation\Infrastructure\Lint\TemplateChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * The template check on templates that the Twig environment of the app parses, Twig components included.
 */
#[CoversClass(TemplateChecker::class)]
#[CoversClass(Markup::class)]
final class TemplateCheckerTest extends KernelTestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/gm-template-checker-' . bin2hex(random_bytes(4)) . '.html.twig';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->file);
        parent::tearDown();
    }

    public function testALiteralSentenceIsFoundWithItsLine(): void
    {
        self::assertSame(['templates/example.html.twig:4: hard-coded text "Watering starts at dawn."'], $this->findings(<<<'TWIG'
            {% trans_default_domain 'home' for _self %}
            <div class="flex">
                <h1>{{ 'landing.title'|trans }}</h1>
                <p>Watering starts at dawn.</p>
            </div>
            TWIG));
    }

    public function testTextNodesVisibleAttributesPrintedLiteralsAndLiteralLabelsAreFound(): void
    {
        self::assertSame([
            'templates/example.html.twig:2: hard-coded text in label: "Close"',
            'templates/example.html.twig:7: hard-coded text in title: "Settings"',
            'templates/example.html.twig:9: hard-coded text in aria-label: "Open menu"',
            'templates/example.html.twig:10: hard-coded text "Alex"',
            'templates/example.html.twig:11: hard-coded text in aria-label: "breadcrumb"',
            'templates/example.html.twig:11: hard-coded text "More"',
            'templates/example.html.twig:12: hard-coded text in aria-label: "Open the menu"',
            'templates/example.html.twig:12: hard-coded text in title: "Menu"',
            'templates/example.html.twig:12: hard-coded text "Sign out"',
            'templates/example.html.twig:13: hard-coded text in label: "Toggle"',
            'templates/example.html.twig:14: hard-coded text "Anonymous"',
            'templates/example.html.twig:14: hard-coded text in the attribute title: "Hello"',
        ], $this->findings(<<<'TWIG'
            {%- props
                label = 'Close',
                closeLabel = 'dialog.close'|trans(domain: 'ui'),
                side = 'left'
            -%}
            {# A comment. #}
            {%- set title = 'Settings' -%}
            {%- set _id = 'menu-' ~ id -%}
            {%- set trigger_attrs = {'aria-haspopup': 'menu', 'aria-label': 'Open menu', title: 'menu.open'|trans(domain: 'ui')} -%}
            {%- set user_name = 'Alex' -%}
            <nav {{ attributes.defaults({'aria-label': 'breadcrumb', title: 'breadcrumb.label'|trans(domain: 'ui'), class: 'flex gap-2'}) }}>{{ 'More' }}</nav>
            <twig:ui:Button data-action="click->menu#close" aria-label="Open the menu" title="Menu" class="text-sm">{{ 'user_menu.sign_out'|trans(domain: 'shell') }} Sign out</twig:ui:Button>
            <twig:ui:Sidebar:Trigger :label="'Toggle'" :tooltip="entry.label" :title="'sidebar.toggle'|trans(domain: 'ui')" />
            <p title="Hello {{ name }}" class="{{ 'p-2 text-sm' }}" aria-current="{{ current ? 'page' : 'true' }}">{{ name|default('Anonymous') }}</p>
            TWIG));
    }

    public function testALiteralThatReadsLikeTextIsFoundWhereverTheTemplateUsesIt(): void
    {
        self::assertSame([
            'templates/example.html.twig:2: hard-coded text "Welcome to Garden Manager"',
            'templates/example.html.twig:4: hard-coded text "Tomatoes"',
            'templates/example.html.twig:4: hard-coded text "Basil"',
            'templates/example.html.twig:5: hard-coded text "Raised bed three"',
            'templates/example.html.twig:7: hard-coded text in label: "click me now"',
            'templates/example.html.twig:9: hard-coded text "Hello there, gardener"',
            'templates/example.html.twig:10: hard-coded text "Alex Gardener"',
            'templates/example.html.twig:11: hard-coded text "watering starts at dawn."',
            'templates/example.html.twig:11: hard-coded text "Saved!"',
            'templates/example.html.twig:12: hard-coded text "Sign-up"',
            'templates/example.html.twig:12: hard-coded text "Beds:"',
            'templates/example.html.twig:12: hard-coded text "(Optional)"',
        ], $this->findings(<<<'TWIG'
            {% trans_default_domain 'home' for _self %}
            {% set greeting = 'Welcome to Garden Manager' %}
            <h1>{{ greeting }}</h1>
            <ul>{% for item in ['Tomatoes', 'Basil'] %}<li>{{ item }}</li>{% endfor %}</ul>
            {% set beds = [{name: 'Raised bed three'}] %}
            <ul>{% for bed in beds %}<li>{{ bed.name }}</li>{% endfor %}</ul>
            {% macro button(label = 'click me now') %}<button>{{ label }}</button>{% endmacro %}
            {% macro field(text) %}<span>{{ text }}</span>{% endmacro %}
            {{ _self.button() }}{{ _self.field('Hello there, gardener') }}
            <twig:Shell:UserMenu name="Alex Gardener" />
            {{ x ? 'watering starts at dawn.' : 'Saved!' }}
            <ul>{% for word in ['Sign-up', 'Beds:', '(Optional)'] %}<li>{{ word }}</li>{% endfor %}</ul>
            TWIG));
    }

    public function testLiteralsThatAreNoTextPass(): void
    {
        self::assertSame([], $this->findings(<<<'TWIG'
            {% trans_default_domain 'home' for _self %}
            {% extends 'shell/layout.html.twig' %}
            {% set html_class = dark ? 'dark' : null %}
            {% block main %}
                {% include 'shell/_toast.stream.html.twig' with {type: 'info', message: t('landing.title', domain: 'home')} %}
                <twig:Shell:Toast type="success" :message="t('landing.title', domain: 'home')" />
                <twig:ui:Button variant="ghost" class="no-scrollbar flex min-h-0 overflow-hidden! [&_svg]:size-4" data-action="keydown.esc->dialog#close" />
                <a href="{{ path('home_landing', {view: 'all'}) }}" aria-current="{{ current ? 'page' : 'true' }}">{{ now|date('F j, Y') }}</a>
                <twig:ux:icon name="lucide:house" aria-hidden="true" />
                {% set method = 'GET' %}{{ entry.Label|trans }}
                <twig:Alert />{{ block('Sidebar') }}{{ app.request.headers.get('Accept') }}
                {% if member.role == 'Admin' or member.role in ['Owner'] or member.role is same as('Guest') or member.name starts with 'Al' %}{% endif %}
            {% endblock %}
            TWIG));
    }

    public function testFindingsBelowAMultiLineComponentTagNameTheirOwnLine(): void
    {
        self::assertSame([
            'templates/example.html.twig:2: hard-coded text in title: "Menu"',
            'templates/example.html.twig:8: hard-coded text "Start now"',
            'templates/example.html.twig:11: hard-coded text "Watering"',
        ], $this->findings(<<<'TWIG'
            {% trans_default_domain 'design_system' for _self %}
            <twig:ui:Button
                variant="ghost"
                {{ ...trigger_attrs }}
                data-action="click->menu#open"
                title="Menu"
            >
                Start now
            </twig:ui:Button>
            <twig:ui:Separator # a comment between the attributes
                orientation="vertical" />Watering
            TWIG));
    }

    public function testAMarkerWithAReasonIgnoresTheNextLine(): void
    {
        self::assertSame([
            'templates/example.html.twig:5: the marker needs a reason: {# i18n-ignore-next-line: <reason> #}',
            'templates/example.html.twig:6: hard-coded text "Esc"',
            'templates/example.html.twig:7: the marker ignores nothing: the next line has no hard-coded text',
        ], $this->findings(<<<'TWIG'
            {# i18n-ignore-next-line: the symbol of a keyboard shortcut #}
            <kbd>⌘S</kbd>
            {#- i18n-ignore-next-line: the name of a key -#}
            <twig:ui:Button title="Tab" />
            {# i18n-ignore-next-line #}
            <kbd>Esc</kbd>
            {# i18n-ignore-next-line: nothing below #}
            <span>&times;</span>
            TWIG));
    }

    public function testAKeyBuiltAtRuntimeIsFound(): void
    {
        self::assertSame([
            'templates/example.html.twig:2: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:3: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:4: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:5: the key of t() is not a literal: write the key as a string',
            'templates/example.html.twig:6: the domain of a translation is not a literal: write the domain as a string',
            'templates/example.html.twig:7: the trans tag translates its content as a message: use the trans filter with a key',
            'templates/example.html.twig:10: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:11: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:12: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:13: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:16: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:18: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
            'templates/example.html.twig:20: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
        ], $this->findings(<<<'TWIG'
            {% trans_default_domain 'design_system' for _self %}
            {{ ('shell.flash.' ~ type)|trans }}
            {{ "shell.flash.#{type}"|trans }}
            {{ (urgent ? 'shell.flash.error' : 'shell.flash.info')|trans }}
            {{ t(key)|trans }}
            {{ 'shell.title'|trans(domain: domain) }}
            {% trans %}shell.title{% endtrans %}
            {{ entry.label|trans }}{{ message|trans }}{{ t('shell.title', domain: 'design_system')|trans }}
            {% set key = 'shell.flash.' ~ type %}
            {{ key|trans }}
            {{ ['shell', 'flash', type]|join('.')|trans }}
            {% for part in ['shell.title', 'shell.intro'] %}{{ part|trans }}{% endfor %}
            {% set captured %}shell.title{% endset %}{{ captured|trans }}
            {% set label = t('shell.title', domain: 'design_system') %}{% set crumb = item.label %}{{ label|trans }}{{ crumb|trans }}
            {% set keys = ['shell.title', 'shell.flash.' ~ type] %}
            {% for listed in keys %}{{ listed|trans }}{% endfor %}
            {% set labels = {current: 'shell.title', archived: 'shell.flash.' ~ kind} %}
            {{ labels[status]|trans }}
            {% set built = 'shell.flash.' ~ type %}{% set again = built %}
            {{ again|trans }}
            {% set maybe = entry.label ?? null %}{{ maybe|trans }}
            {% set chosen = urgent ? t('shell.title', domain: 'design_system') : t('shell.intro', domain: 'design_system') %}{{ chosen|trans }}
            {% for item in [t('shell.title', domain: 'design_system')] %}{{ item|trans }}{% endfor %}
            {% set fallback = entry.label|default(t('shell.title', domain: 'design_system')) %}{{ fallback|trans }}
            {% set objects = {current: t('shell.title', domain: 'design_system')} %}{{ objects[status]|trans }}
            {% set nested = [nested] %}{{ nested|trans }}
            TWIG));
    }

    public function testTheKeysOfATemplateHaveTheDomainOfTheTemplateOrTheirOwn(): void
    {
        $checker = $this->checker(<<<'TWIG'
            {% trans_default_domain 'home' for _self %}
            <h1>{{ 'landing.title'|trans }}</h1>
            <twig:ui:Card>
                <twig:ui:Card:Title title="{{ 'landing.card'|trans }}">{{ 'landing.inside'|trans({name: name}) }}</twig:ui:Card:Title>
            </twig:ui:Card>
            {% set crumbs = [{label: t('navigation.landing', domain: 'home')}, {label: t('plant.name')}] %}
            {{ 'action.save'|trans(domain: 'common') }}{{ 'landing.html'|trans_html({link: 'a'}) }}
            TWIG);

        self::assertSame([], array_map(strval(...), $checker->findings()));
        self::assertSame([
            ['home', 'landing.title', 2],
            ['home', 'landing.card', 4],
            ['home', 'landing.inside', 4],
            ['home', 'navigation.landing', 6],
            ['messages', 'plant.name', 6],
            ['common', 'action.save', 7],
            ['home', 'landing.html', 7],
        ], array_map(static fn(KeyUse $use): array => [$use->domain, $use->key, $use->line], $checker->uses()));
    }

    public function testATemplateThatDoesNotParseIsFound(): void
    {
        $findings = $this->findings(<<<'TWIG'
            {% block main %}
            {% endif %}
            TWIG);

        self::assertCount(1, $findings);
        self::assertStringStartsWith('templates/example.html.twig:2: does not parse: Unexpected "endif" tag', $findings[0]);
    }

    /**
     * @return list<string>
     */
    private function findings(string $template): array
    {
        return array_map(strval(...), $this->checker($template)->findings());
    }

    private function checker(string $template): TemplateChecker
    {
        new Filesystem()->dumpFile($this->file, $template);
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $checker = new TemplateChecker($twig);
        $checker->check($this->file, 'templates/example.html.twig');

        return $checker;
    }
}
