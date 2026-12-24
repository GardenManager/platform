<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Infrastructure\Form;

use DateTimeImmutable;
use GardenManager\Web\AuditLog\Application\View\AuditEntry;
use GardenManager\Web\AuditLog\Application\View\AuditLogFilter;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The filters of the audit log, sent with GET as the query parameters of the page, which the API takes under the same
 * names; the times are in UTC. The table of the page adds its cursor to the query.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class AuditLogFilterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('actor', TextType::class, [
                'label' => new TranslatableMessage('filter.actor.label', domain: 'audit_log'),
                'help' => new TranslatableMessage('filter.actor.help', domain: 'audit_log'),
                'required' => false,
                'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add('kind', ChoiceType::class, [
                'label' => new TranslatableMessage('filter.kind.label', domain: 'audit_log'),
                'help' => new TranslatableMessage('filter.kind.help', domain: 'audit_log'),
                'choices' => [AuditLogFilter::READS, AuditLogFilter::SWITCHES, AuditLogFilter::EVERYTHING],
                'choice_label' => static fn(string $kind): TranslatableMessage => match ($kind) {
                    AuditLogFilter::READS => new TranslatableMessage('filter.kind.read', domain: 'audit_log'),
                    AuditLogFilter::SWITCHES => new TranslatableMessage('filter.kind.tenant_switch', domain: 'audit_log'),
                    default => new TranslatableMessage('filter.kind.all', domain: 'audit_log'),
                },
                'placeholder' => new TranslatableMessage('filter.kind.change', domain: 'audit_log'),
                'required' => false,
            ])
            ->add('action', ChoiceType::class, [
                'label' => new TranslatableMessage('filter.action.label', domain: 'audit_log'),
                'choices' => [AuditEntry::CREATE, AuditEntry::UPDATE, AuditEntry::DELETE, AuditEntry::ACCESS_DENIED, AuditEntry::GRANT, AuditEntry::REVOKE, AuditEntry::SENSITIVE_READ, AuditEntry::READ, AuditEntry::TENANT_SWITCH],
                'choice_label' => static fn(string $action): TranslatableMessage => match ($action) {
                    AuditEntry::CREATE => new TranslatableMessage('entry.action.create', domain: 'audit_log'),
                    AuditEntry::UPDATE => new TranslatableMessage('entry.action.update', domain: 'audit_log'),
                    AuditEntry::DELETE => new TranslatableMessage('entry.action.delete', domain: 'audit_log'),
                    AuditEntry::ACCESS_DENIED => new TranslatableMessage('entry.action.access_denied', domain: 'audit_log'),
                    AuditEntry::GRANT => new TranslatableMessage('entry.action.grant', domain: 'audit_log'),
                    AuditEntry::REVOKE => new TranslatableMessage('entry.action.revoke', domain: 'audit_log'),
                    AuditEntry::SENSITIVE_READ => new TranslatableMessage('entry.action.sensitive_read', domain: 'audit_log'),
                    AuditEntry::TENANT_SWITCH => new TranslatableMessage('entry.action.tenant_switch', domain: 'audit_log'),
                    default => new TranslatableMessage('entry.action.read', domain: 'audit_log'),
                },
                'placeholder' => new TranslatableMessage('filter.action.any', domain: 'audit_log'),
                'required' => false,
            ])
            ->add('resourceType', TextType::class, [
                'label' => new TranslatableMessage('filter.resource_type.label', domain: 'audit_log'),
                'help' => new TranslatableMessage('filter.resource_type.help', domain: 'audit_log'),
                'required' => false,
                'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add('resourceId', TextType::class, [
                'label' => new TranslatableMessage('filter.resource_id.label', domain: 'audit_log'),
                'help' => new TranslatableMessage('filter.resource_id.help', domain: 'audit_log'),
                'required' => false,
                'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add('from', DateTimeType::class, [
                'label' => new TranslatableMessage('filter.from.label', domain: 'audit_log'),
                'help' => new TranslatableMessage('filter.from.help', domain: 'audit_log'),
                'required' => false,
                'input' => 'datetime_immutable',
                'with_seconds' => true,
                'model_timezone' => 'UTC',
                'view_timezone' => 'UTC',
            ])
            ->add('to', DateTimeType::class, [
                'label' => new TranslatableMessage('filter.to.label', domain: 'audit_log'),
                'help' => new TranslatableMessage('filter.to.help', domain: 'audit_log'),
                'required' => false,
                'input' => 'datetime_immutable',
                'with_seconds' => true,
                'model_timezone' => 'UTC',
                'view_timezone' => 'UTC',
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
     * The filter of the data of a submitted form.
     */
    public static function filter(mixed $data): AuditLogFilter
    {
        $data = is_array($data) ? $data : [];
        $text = static fn(string $name): ?string => is_string($data[$name] ?? null) && '' !== trim($data[$name]) ? trim($data[$name]) : null;
        $time = static fn(string $name): ?DateTimeImmutable => ($data[$name] ?? null) instanceof DateTimeImmutable ? $data[$name] : null;

        return new AuditLogFilter($text('actor'), $text('action'), $text('resourceType'), $text('resourceId'), $time('from'), $time('to'), $text('kind'));
    }
}
