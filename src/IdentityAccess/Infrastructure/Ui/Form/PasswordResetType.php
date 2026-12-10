<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form;

use App\IdentityAccess\Domain\User\PlainPassword;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * No es un Live Component a propósito: las contraseñas no deben viajar en
 * las props serializadas en el HTML.
 */
final class PasswordResetType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('plainPassword', RepeatedType::class, [
            'type' => PasswordType::class,
            'first_options' => ['label' => 'Nueva contraseña', 'attr' => ['autocomplete' => 'new-password']],
            'second_options' => ['label' => 'Repite la contraseña', 'attr' => ['autocomplete' => 'new-password']],
            'invalid_message' => 'Las contraseñas no coinciden.',
            'constraints' => [
                new Assert\NotBlank(message: 'Indica una contraseña.'),
                new Assert\Length(min: PlainPassword::MIN_LENGTH),
            ],
        ]);
    }
}
