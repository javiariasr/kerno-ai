<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form;

use App\IdentityAccess\Infrastructure\Ui\Form\Model\UserFormModel;
use App\IdentityAccess\Infrastructure\Ui\RoleLabels;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class UserCreateType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, ['label' => 'Email'])
            ->add('fullName', TextType::class, ['label' => 'Nombre completo', 'attr' => ['maxlength' => 150]])
            ->add('role', ChoiceType::class, [
                'label' => 'Rol',
                'choices' => RoleLabels::choices(),
                'placeholder' => 'Elige un rol',
            ])
            ->add('departmentIds', ChoiceType::class, [
                'label' => 'Departamentos',
                'choices' => $options['department_choices'],
                'multiple' => true,
                'expanded' => true,
            ])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'first_options' => ['label' => 'Contraseña', 'attr' => ['autocomplete' => 'new-password']],
                'second_options' => ['label' => 'Repite la contraseña', 'attr' => ['autocomplete' => 'new-password']],
                'invalid_message' => 'Las contraseñas no coinciden.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => UserFormModel::class,
            'validation_groups' => ['Default', 'create'],
        ]);
        $resolver->setRequired('department_choices');
        $resolver->setAllowedTypes('department_choices', 'array');
    }
}
