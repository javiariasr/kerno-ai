<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\User;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Adaptador del agregado User para Symfony Security. Es lo que se guarda en
 * la sesión, así que no lleva departamentos: el SecurityContext se lee de la
 * base de datos en cada petición.
 */
final readonly class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    private function __construct(
        private string $id,
        private string $email,
        private ?string $password,
        private string $role,
        private bool $active,
    ) {
    }

    public static function fromUser(User $user): self
    {
        return new self(
            $user->id()->value,
            $user->email()->value,
            $user->passwordHash()->value,
            $user->role()->value,
            $user->isActive(),
        );
    }

    public function id(): string
    {
        return $this->id;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getUserIdentifier(): string
    {
        // Viene de un Email validado: nunca está vacío.
        \assert('' !== $this->email);

        return $this->email;
    }

    /**
     * Jerarquía ya expandida desde el dominio: security.yaml no define
     * role_hierarchy.
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        return Role::from($this->role)->grantedRoles();
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * Se compara en cada petición con el usuario recargado de la base de
     * datos. Cualquier diferencia cierra la sesión: desactivación, cambio de
     * rol o cambio de contraseña surten efecto en la siguiente petición.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->id === $this->id
            && $user->role === $this->role
            && $user->active === $this->active
            && self::samePassword($this->password, $user->password);
    }

    /**
     * En la sesión se guarda una huella crc32c del hash y no el hash, igual
     * que hace Symfony con sus usuarios: basta para detectar un cambio de
     * contraseña y no expone el hash si se filtra el almacén de sesiones.
     *
     * @return array{id: string, email: string, password: ?string, role: string, active: bool}
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'password' => null === $this->password ? null : hash('crc32c', $this->password),
            'role' => $this->role,
            'active' => $this->active,
        ];
    }

    /**
     * @param array{id: string, email: string, password: ?string, role: string, active: bool} $data
     */
    public function __unserialize(array $data): void
    {
        $this->id = $data['id'];
        $this->email = $data['email'];
        $this->password = $data['password'];
        $this->role = $data['role'];
        $this->active = $data['active'];
    }

    private static function samePassword(?string $original, ?string $refreshed): bool
    {
        if ($original === $refreshed) {
            return true;
        }

        // original puede ser la huella de 8 caracteres que viene de la sesión.
        return null !== $original && null !== $refreshed
            && 8 === \strlen($original) && hash('crc32c', $refreshed) === $original;
    }
}
