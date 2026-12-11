<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui\Form;

use App\DocumentIngestion\Infrastructure\Ui\Form\Model\DocumentUploadFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class DocumentUploadType extends AbstractType
{
    /** Extensiones que ofrece el selector de archivos; el servidor comprueba el contenido. */
    private const string ACCEPT = '.pdf,.docx,.xlsx,.pptx';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('departmentId', ChoiceType::class, [
                'label' => 'Departamento',
                'choices' => $options['departments'],
                'placeholder' => \count($options['departments']) > 1 ? 'Elige un departamento' : false,
            ])
            ->add('files', FileType::class, [
                'label' => 'Archivos (PDF, DOCX, XLSX o PPTX, hasta 50 MB cada uno)',
                'multiple' => true,
                'attr' => ['accept' => self::ACCEPT],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => DocumentUploadFormModel::class]);
        // nombre => id: solo los departamentos del usuario.
        $resolver->setRequired('departments');
        $resolver->setAllowedTypes('departments', 'array');
    }
}
