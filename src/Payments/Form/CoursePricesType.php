<?php

declare(strict_types=1);

namespace App\Payments\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * All own course prices on one form: `courses`, keyed by course id (RFC 4122). The keys come from
 * the teacher's own active courses; any other key arrives as extra data.
 */
final class CoursePricesType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('courses', CollectionType::class, [
            'label' => false,
            'entry_type' => CoursePriceType::class,
            'entry_options' => ['label' => false, 'usual_price' => $options['usual_price'], 'usual_lessons' => $options['usual_lessons']],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'payments']);
        $resolver->setRequired(['usual_price', 'usual_lessons']);
        $resolver->setAllowedTypes('usual_price', 'string');
        $resolver->setAllowedTypes('usual_lessons', 'int');
    }

    public function getBlockPrefix(): string
    {
        return 'course_prices';
    }
}
