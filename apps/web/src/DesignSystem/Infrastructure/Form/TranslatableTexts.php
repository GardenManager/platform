<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\ChoiceList\View\ChoiceGroupView;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every text a form of web shows is a translatable object, which this extension translates into the view, so that
 * the form theme prints texts and never a key: the label of a field, unless it is false, its help, its placeholder and
 * title attributes, and the placeholder of a choice. A field with another label, or with a string where a text
 * belongs, fails to render. A choice label may be a string: it is data, such as the name of a zone, shown as it is;
 * so may the label of an option of an expanded choice, which is a choice label.
 *
 * It runs after the CSRF extension of Symfony Form, whose default message it replaces.
 */
#[AsTaggedItem(after: 'form.type_extension.csrf')]
final class TranslatableTexts extends AbstractTypeExtension
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {}

    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('translation_domain', false);
        // The CSRF listener translates this key in the domain of the parameter validator.translation_domain.
        $resolver->setDefault('csrf_message', new TranslatableMessage('validation.csrf', domain: 'common')->getMessage());
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if (null === $view->parent || in_array('hidden', self::blockPrefixes($view), true)) {
            return;
        }
        $view->vars['label'] = self::isOptionOfExpandedChoice($view) && is_string($view->vars['label'] ?? null)
            ? $view->vars['label']
            : $this->text($view, 'label', allowed: [false]);
        $view->vars['help'] = $this->text($view, 'help', allowed: [null]);
        if (array_key_exists('placeholder', $view->vars)) {
            $view->vars['placeholder'] = $this->text($view, 'placeholder', allowed: [null, false, '']);
        }
        $attributes = is_array($view->vars['attr'] ?? null) ? $view->vars['attr'] : [];
        foreach (['placeholder', 'title'] as $attribute) {
            if (array_key_exists($attribute, $attributes)) {
                $attributes[$attribute] = $this->translated($view, sprintf('attribute %s', $attribute), $attributes[$attribute], []);
            }
        }
        $view->vars['attr'] = $attributes;
        foreach (['choices', 'preferred_choices'] as $list) {
            if (is_array($view->vars[$list] ?? null)) {
                $view->vars[$list] = $this->choices($view->vars[$list]);
            }
        }
    }

    /**
     * @param list<mixed> $allowed the values that stay as they are
     */
    private function text(FormView $view, string $name, array $allowed): mixed
    {
        return $this->translated($view, $name, $view->vars[$name] ?? null, $allowed);
    }

    /**
     * @param list<mixed> $allowed
     */
    private function translated(FormView $view, string $text, mixed $value, array $allowed): mixed
    {
        if ($value instanceof TranslatableInterface) {
            return $value->trans($this->translator);
        }
        if (in_array($value, $allowed, true)) {
            return $value;
        }
        $name = $view->vars['full_name'] ?? null;

        throw new LogicException(sprintf(
            'The %s of the field "%s" is no TranslatableInterface: every text of a form of web is a translation key.',
            $text,
            is_string($name) ? $name : '?',
        ));
    }

    /**
     * Copies of the choice views with their translatable labels translated; the views themselves may be cached.
     *
     * @param array<array-key, mixed> $choices
     *
     * @return array<array-key, mixed>
     */
    private function choices(array $choices): array
    {
        foreach ($choices as $key => $choice) {
            $choices[$key] = match (true) {
                $choice instanceof ChoiceGroupView => new ChoiceGroupView(
                    $choice->label instanceof TranslatableInterface ? $choice->label->trans($this->translator) : $choice->label,
                    $this->choiceViews($choice->choices),
                ),
                $choice instanceof ChoiceView => new ChoiceView(
                    $choice->data,
                    $choice->value,
                    $choice->label instanceof TranslatableInterface ? $choice->label->trans($this->translator) : $choice->label,
                    $choice->attr,
                    $choice->labelTranslationParameters,
                    $choice->help instanceof TranslatableInterface ? $choice->help->trans($this->translator) : $choice->help,
                ),
                default => $choice,
            };
        }

        return $choices;
    }

    /**
     * @param array<ChoiceGroupView|ChoiceView> $choices
     *
     * @return array<ChoiceGroupView|ChoiceView>
     */
    private function choiceViews(array $choices): array
    {
        $views = [];
        foreach ($this->choices($choices) as $key => $choice) {
            if ($choice instanceof ChoiceGroupView || $choice instanceof ChoiceView) {
                $views[$key] = $choice;
            }
        }

        return $views;
    }

    private static function isOptionOfExpandedChoice(FormView $view): bool
    {
        return null !== $view->parent
            && true === ($view->parent->vars['expanded'] ?? null)
            && in_array('choice', self::blockPrefixes($view->parent), true);
    }

    /**
     * @return list<string>
     */
    private static function blockPrefixes(FormView $view): array
    {
        $prefixes = $view->vars['block_prefixes'] ?? [];

        return is_array($prefixes) ? array_values(array_filter($prefixes, is_string(...))) : [];
    }
}
