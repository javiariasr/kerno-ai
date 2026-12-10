<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form;

use App\IdentityAccess\Infrastructure\Ui\Form\Model\UserFormModel;
use App\IdentityAccess\Infrastructure\Ui\RoleLabels;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Perfil editable. El email no se cambia desde aquí y los departamentos se
 * reasignan con su propio componente.
 */
final class UserEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('fullName', TextType::class, ['label' => 'Nombre completo', 'attr' => ['maxlength' => 150]])
            ->add('role', ChoiceType::class, [
                'label' => 'Rol',
                'choices' => RoleLabels::choices(),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => UserFormModel::class]);
    }
}
