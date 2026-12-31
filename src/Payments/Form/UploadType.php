<?php

declare(strict_types=1);

namespace App\Payments\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One or several statement files (field `files`). Only size and number are checked here: what a
 * file is, its content decides (Service\Statement\StatementReader).
 */
final class UploadType extends AbstractType
{
    public const MAX_FILES = 12;
    public const MAX_SIZE = '5M';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('files', FileType::class, [
            'label' => 'upload.files.label',
            'help' => 'upload.files.help',
            'multiple' => true,
            'attr' => ['class' => 'input--file', 'accept' => '.xml,.csv,.txt,.zip,text/xml,application/xml,text/csv,text/plain,application/zip,application/octet-stream'],
            'constraints' => [
                new Assert\Count(min: 1, max: self::MAX_FILES, minMessage: 'payments.upload.none', maxMessage: 'payments.upload.too_many'),
                new Assert\All([new Assert\File(maxSize: self::MAX_SIZE, maxSizeMessage: 'payments.upload.too_large', uploadIniSizeErrorMessage: 'payments.upload.too_large')]),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'payments',
            'post_max_size_message' => 'payments.upload.too_large',
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'statement_upload';
    }
}
