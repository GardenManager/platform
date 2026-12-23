<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Normalizer;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A field that takes only the name of the member in the option `member`, typed to confirm an action. It guards the user
 * against a slip and is no data of the API, so web checks it itself.
 *
 * @extends AbstractType<string>
 */
final class ConfirmedNameType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $name = is_string($options['member'] ?? null) ? $options['member'] : '';
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($name): void {
            $typed = $event->getData();
            if (!is_string($typed) || self::comparable($typed) !== self::comparable($name)) {
                $mismatch = new TranslatableMessage('owner.confirm.mismatch', domain: 'access');
                $event->getForm()->addError(new FormError($mismatch->trans($this->translator), $mismatch->getMessage()));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('member');
        $resolver->setAllowedTypes('member', 'string');
        $resolver->setDefaults([
            'label' => static fn(Options $options): TranslatableMessage => new TranslatableMessage('owner.confirm.label', ['name' => $options['member']], 'access'),
            'attr' => ['autocomplete' => 'off'],
        ]);
    }

    public function getParent(): string
    {
        return TextType::class;
    }

    /**
     * The name as a browser shows it, whose runs of space it collapses, in one of the forms in which Unicode writes it.
     */
    private static function comparable(string $name): string
    {
        $normalized = Normalizer::normalize($name);

        return trim(preg_replace('/\s+/u', ' ', is_string($normalized) ? $normalized : '') ?? '');
    }
}
