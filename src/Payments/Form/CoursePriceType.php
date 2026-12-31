<?php

declare(strict_types=1);

namespace App\Payments\Form;

use App\Credits\Form\GrantData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Price and lessons of one course's pass; the placeholders show the usual pass.
 */
final class CoursePriceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('price', TextType::class, [
                'label' => 'settings.price.label',
                'required' => false,
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => $options['usual_price'], 'maxlength' => 16],
            ])
            ->add('lessons', IntegerType::class, [
                'label' => 'settings.lessons.label',
                'required' => false,
                'invalid_message' => 'payments.settings.lessons.out_of_range',
                'invalid_message_parameters' => ['{{ min }}' => '1', '{{ max }}' => (string) GrantData::OTHER_MAX],
                'attr' => ['min' => 1, 'max' => GrantData::OTHER_MAX, 'inputmode' => 'numeric', 'placeholder' => $options['usual_lessons']],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CoursePriceData::class,
            'translation_domain' => 'payments',
        ]);
        $resolver->setRequired(['usual_price', 'usual_lessons']);
        $resolver->setAllowedTypes('usual_price', 'string');
        $resolver->setAllowedTypes('usual_lessons', 'int');
    }
}
