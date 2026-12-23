<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use GardenManager\Web\Access\Application\View\Invitation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Whether the page lists the open or the closed invitations, sent with GET as its query parameter; the open ones
 * without it. The table of the page adds its cursor to the query.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class InvitationFilterType extends AbstractType
{
    public const string FIELD = 'state';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(self::FIELD, ChoiceType::class, [
            'label' => new TranslatableMessage('invitation.filter.label', domain: 'access'),
            'choices' => [Invitation::OPEN, Invitation::CLOSED],
            'choice_label' => static fn(string $state): TranslatableMessage => Invitation::OPEN === $state
                ? new TranslatableMessage('invitation.filter.open', domain: 'access')
                : new TranslatableMessage('invitation.filter.closed', domain: 'access'),
            'required' => false,
            'placeholder' => false,
            'empty_data' => Invitation::OPEN,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method' => 'GET',
            'csrf_protection' => false,
            'allow_extra_fields' => true,
        ]);
    }

    /**
     * The choice in the data of a submitted form.
     *
     * @return Invitation::OPEN|Invitation::CLOSED
     */
    public static function state(mixed $data): string
    {
        return is_array($data) && Invitation::CLOSED === ($data[self::FIELD] ?? null) ? Invitation::CLOSED : Invitation::OPEN;
    }
}
