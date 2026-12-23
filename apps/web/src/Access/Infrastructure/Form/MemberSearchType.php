<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The search of the members, sent with GET as the query parameter of the page, which the API takes under the same name.
 * The table of the page adds its cursor to the query.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class MemberSearchType extends AbstractType
{
    public const string FIELD = 'search';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(self::FIELD, SearchType::class, [
            'label' => new TranslatableMessage('tenant_member.search.label', domain: 'access'),
            'help' => new TranslatableMessage('tenant_member.search.help', domain: 'access'),
            'required' => false,
            'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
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
     * The text to search for in the data of a submitted form, or null for every member.
     */
    public static function search(mixed $data): ?string
    {
        $search = is_array($data) && is_string($data[self::FIELD] ?? null) ? trim($data[self::FIELD]) : '';

        return '' === $search ? null : $search;
    }
}
