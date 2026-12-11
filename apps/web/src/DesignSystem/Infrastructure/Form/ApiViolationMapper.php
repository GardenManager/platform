<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Problem\Violation;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Attaches the violations of a service API to the fields of a form. The property path of a violation names a field by
 * the property paths of the fields, from the root of the form: name, address.street, zones[0].name. A violation that
 * names no mapped field, or the whole object, is an error of the form. The error of a compound field, such as an entry
 * of a collection, bubbles up as Symfony Form lets it, unless the field sets error_bubbling to false.
 *
 * The text of a violation of a known Symfony Validator constraint is a key of the domain common; of any other
 * violation, the message of the API.
 */
final readonly class ApiViolationMapper
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param list<Violation>      $violations
     * @param FormInterface<mixed> $form
     */
    public function map(array $violations, FormInterface $form): void
    {
        foreach ($violations as $violation) {
            ($this->field($form, $violation->propertyPath) ?? $form)->addError($this->error($violation));
        }
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return FormInterface<mixed>|null
     */
    private function field(FormInterface $form, string $propertyPath): ?FormInterface
    {
        try {
            $elements = '' === $propertyPath ? [] : new PropertyPath($propertyPath)->getElements();
        } catch (InvalidPropertyPathException) {
            return null;
        }
        $field = $form;
        while ([] !== $elements) {
            [$field, $length] = $this->child($field, $elements) ?? [null, 0];
            if (null === $field) {
                return null;
            }
            $elements = array_slice($elements, $length);
        }

        return $field === $form ? null : $field;
    }

    /**
     * The mapped child whose property path starts $elements, the longest one first, with the length of its path.
     *
     * @param FormInterface<mixed> $form
     * @param list<string>         $elements
     *
     * @return array{FormInterface<mixed>, int}|null
     */
    private function child(FormInterface $form, array $elements): ?array
    {
        $found = null;
        foreach ($form as $child) {
            $path = $child->getConfig()->getMapped() ? $child->getPropertyPath() : null;
            $length = $path?->getLength() ?? 0;
            if (null !== $path && $length > ($found[1] ?? 0) && $path->getElements() === array_slice($elements, 0, $length)) {
                $found = [$child, $length];
            }
        }

        return $found;
    }

    private function error(Violation $violation): FormError
    {
        $code = $violation->constraintCode();
        if (null === $code) {
            return new FormError($violation->message, cause: $violation);
        }
        $message = ConstraintMessages::of($code);

        return new FormError($message->trans($this->translator), $message->getMessage(), cause: $violation);
    }
}
