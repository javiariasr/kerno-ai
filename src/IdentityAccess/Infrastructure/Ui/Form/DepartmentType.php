<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form;

use App\IdentityAccess\Infrastructure\Ui\Form\Model\DepartmentFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class DepartmentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $builder
            ->add('code', TextType::class, [
                'label' => 'Código',
                // Un campo deshabilitado ignora lo que llegue en la petición:
                // el código no cambia aunque se manipule el formulario.
                'disabled' => $isEdit,
                'help' => $isEdit ? 'El código no se puede cambiar.' : 'Mayúsculas, números y guion bajo, de 2 a 32 caracteres.',
                'attr' => ['class' => 'is-code', 'maxlength' => 32, 'autocomplete' => 'off'],
            ])
            ->add('name', TextType::class, [
                'label' => 'Nombre',
                'attr' => ['maxlength' => 120],
            ]);

        // Se pasa a mayúsculas antes de validar para que escribir "taller"
        // no choque con la regla del dominio, que solo admite mayúsculas.
        $builder->get('code')->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $code = $event->getData();
            if (\is_string($code)) {
                $event->setData(mb_strtoupper(trim($code)));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DepartmentFormModel::class,
            'is_edit' => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
