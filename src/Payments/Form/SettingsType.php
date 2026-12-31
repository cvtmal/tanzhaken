<?php

declare(strict_types=1);

namespace App\Payments\Form;

use App\Credits\Form\GrantData;
use App\Payments\Entity\PaymentProfile;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The payment settings: the usual pass, the account, the address for the Swiss QR-bill. Bound to
 * {@see SettingsData}. The address fields are optional in the browser, because only the server
 * knows from the IBAN whether they are needed.
 */
final class SettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('price', TextType::class, [
                'label' => 'settings.price.label',
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => '180.00', 'maxlength' => 16],
            ])
            ->add('currency', ChoiceType::class, [
                'label' => 'settings.currency.label',
                'expanded' => true,
                'choices' => array_combine(SettingsData::CURRENCIES, SettingsData::CURRENCIES),
                'choice_translation_domain' => false,
                'invalid_message' => 'payments.settings.currency.blank',
            ])
            ->add('lessons', IntegerType::class, [
                'label' => 'settings.lessons.label',
                'invalid_message' => 'payments.settings.lessons.out_of_range',
                'invalid_message_parameters' => ['{{ min }}' => '1', '{{ max }}' => (string) GrantData::OTHER_MAX],
                'attr' => ['min' => 1, 'max' => GrantData::OTHER_MAX, 'inputmode' => 'numeric'],
            ])
            ->add('holder', TextType::class, [
                'label' => 'settings.holder.label',
                'help' => 'settings.holder.help',
                'attr' => ['autocomplete' => 'name', 'maxlength' => PaymentProfile::HOLDER_MAX],
            ])
            ->add('iban', TextType::class, [
                'label' => 'settings.iban.label',
                'attr' => ['autocomplete' => 'off', 'autocapitalize' => 'characters', 'spellcheck' => 'false', 'maxlength' => 60, 'class' => 'tabular'],
            ])
            ->add('street', TextType::class, [
                'label' => 'settings.street',
                'required' => false,
                'attr' => ['autocomplete' => 'address-line1', 'maxlength' => PaymentProfile::STREET_MAX],
            ])
            ->add('houseNumber', TextType::class, [
                'label' => 'settings.house_number',
                'required' => false,
                'attr' => ['autocomplete' => 'off', 'maxlength' => PaymentProfile::HOUSE_NUMBER_MAX],
            ])
            ->add('postalCode', TextType::class, [
                'label' => 'settings.postal_code',
                'required' => false,
                'attr' => ['autocomplete' => 'postal-code', 'maxlength' => PaymentProfile::POSTAL_CODE_MAX],
            ])
            ->add('town', TextType::class, [
                'label' => 'settings.town',
                'required' => false,
                'attr' => ['autocomplete' => 'address-level2', 'maxlength' => PaymentProfile::TOWN_MAX],
            ])
            ->add('country', ChoiceType::class, [
                'label' => 'settings.country.label',
                'choices' => array_combine(array_map(static fn (string $code): string => 'settings.country.'.$code, SettingsData::COUNTRIES), SettingsData::COUNTRIES),
                'invalid_message' => 'payments.settings.country.blank',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SettingsData::class,
            'translation_domain' => 'payments',
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'payment_settings';
    }
}
