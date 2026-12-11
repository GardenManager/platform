<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\BirthdayType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\PercentType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\ResolvedFormTypeInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The error of a value the form cannot read, such as a date that is none, with a text of the domain common chosen by
 * the type of the field. It replaces the listener of Symfony Form, which translates the option invalid_message in the
 * default domain; services.yaml aliases its service to this one. A form whose data class has a constructor with
 * arguments gets one error for the whole form when a field it needs is empty, so the data of a form of web is an array
 * or an object without them.
 */
final class TransformationFailureMessages extends AbstractTypeExtension
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {}

    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, $this->addError(...), -1024);
    }

    public function addError(FormEvent $event): void
    {
        $form = $event->getForm();
        $failure = $form->getTransformationFailure();
        if (null === $failure || !$form->isValid()) {
            return;
        }
        foreach ($form as $child) {
            if (!$child->isSynchronized()) {
                return;
            }
        }
        $form->addError($this->error(self::message($form), $failure));
    }

    private function error(TranslatableMessage $message, TransformationFailedException $failure): FormError
    {
        return new FormError($message->trans($this->translator), $message->getMessage(), cause: $failure);
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function message(FormInterface $form): TranslatableMessage
    {
        for ($type = $form->getConfig()->getType(); $type instanceof ResolvedFormTypeInterface; $type = $type->getParent()) {
            $message = match ($type->getInnerType()::class) {
                DateType::class, DateTimeType::class, BirthdayType::class => new TranslatableMessage('validation.date', domain: 'common'),
                TimeType::class => new TranslatableMessage('validation.time', domain: 'common'),
                NumberType::class, IntegerType::class, MoneyType::class, PercentType::class => new TranslatableMessage('validation.number', domain: 'common'),
                ChoiceType::class => new TranslatableMessage('validation.choice', domain: 'common'),
                default => null,
            };
            if (null !== $message) {
                return $message;
            }
        }

        return new TranslatableMessage('validation.invalid', domain: 'common');
    }
}
