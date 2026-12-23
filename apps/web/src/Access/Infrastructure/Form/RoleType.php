<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\DesignSystem\Application\View\SavedVersion;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The name of a role and a checkbox for each permission that a role may hold, named by the permission, with the
 * idempotency key of a creation or the version of the role that a change was made on, as the form was rendered.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class RoleType extends AbstractType
{
    public const string KEY = 'idempotencyKey';
    public const int MAX_NAME_LENGTH = 255;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => new TranslatableMessage('role.name.label', domain: 'access'),
            'attr' => ['maxlength' => self::MAX_NAME_LENGTH, 'autocomplete' => 'off'],
        ]);
        foreach (AccessTexts::ROLE_PERMISSIONS as $permission) {
            $builder->add($permission, CheckboxType::class, [
                'label' => AccessTexts::permission($permission),
                'help' => AccessTexts::description($permission),
                'required' => false,
            ]);
        }
        $builder->add(true === ($options['creates'] ?? false) ? self::KEY : SavedVersion::FIELD, HiddenType::class, ['label' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('creates');
        $resolver->setAllowedTypes('creates', 'bool');
    }

    /**
     * The value of a field in the data of the form, empty for none.
     */
    public static function text(mixed $data, string $field): string
    {
        $value = is_array($data) ? $data[$field] ?? null : null;

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string> the permissions whose checkbox is checked, in the order of the catalog
     */
    public static function permissions(mixed $data): array
    {
        return array_values(array_filter(AccessTexts::ROLE_PERMISSIONS, static fn(string $permission): bool => is_array($data) && true === ($data[$permission] ?? null)));
    }
}
