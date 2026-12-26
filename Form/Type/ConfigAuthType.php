<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Keys of the Teneo integration, stored encrypted by Mautic.
 *
 * @extends AbstractType<array<mixed>>
 */
final class ConfigAuthType extends AbstractType
{
    public const FIELD_WEBHOOK_SECRET = 'webhook_secret';
    public const FIELD_API_KEY        = 'api_key';
    public const FIELD_CONSOLE_URL    = 'console_url';
    public const FIELD_RELAY_ACCOUNT  = 'relay_account';

    /**
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(self::FIELD_WEBHOOK_SECRET, PasswordType::class, [
            'label'      => 'mautic.teneo.config.webhook_secret',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'        => 'form-control',
                'tooltip'      => 'mautic.teneo.config.webhook_secret.tooltip',
                'autocomplete' => 'off',
            ],
            'required'     => false,
            'always_empty' => false,
        ]);

        $builder->add(self::FIELD_API_KEY, PasswordType::class, [
            'label'      => 'mautic.teneo.config.api_key',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'        => 'form-control',
                'tooltip'      => 'mautic.teneo.config.api_key.tooltip',
                'autocomplete' => 'off',
            ],
            'required'     => false,
            'always_empty' => false,
        ]);

        $builder->add(self::FIELD_CONSOLE_URL, TextType::class, [
            'label'      => 'mautic.teneo.config.console_url',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'       => 'form-control',
                'placeholder' => 'https://console.teneo.be',
                'tooltip'     => 'mautic.teneo.config.console_url.tooltip',
            ],
            'required' => false,
        ]);

        $builder->add(self::FIELD_RELAY_ACCOUNT, TextType::class, [
            'label'      => 'mautic.teneo.config.relay_account',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'       => 'form-control',
                'placeholder' => 'orders',
                'tooltip'     => 'mautic.teneo.config.relay_account.tooltip',
            ],
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefined(['integration']);
    }
}
