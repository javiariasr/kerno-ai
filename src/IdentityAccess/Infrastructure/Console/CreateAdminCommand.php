<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Console;

use App\IdentityAccess\Application\User\Command\CreateInitialAdmin;
use App\IdentityAccess\Domain\User\Exception\EmailAlreadyInUse;
use App\IdentityAccess\Domain\User\Exception\InvalidEmail;
use App\IdentityAccess\Domain\User\Exception\InvalidFullName;
use App\IdentityAccess\Domain\User\Exception\PasswordTooWeak;
use App\IdentityAccess\Domain\User\PlainPassword;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Interact;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'kerno:identity:create-admin',
    description: 'Crea un usuario administrador, por ejemplo el inicial en el primer arranque.',
    help: <<<'HELP'
        Crea un usuario con ROLE_ADMIN y sin departamentos. Lo que falte de
        --email, --name o --password se pregunta en modo interactivo; la
        contraseña se pide sin mostrarla y dos veces.

        --password deja la contraseña en el historial del shell y en la lista
        de procesos: úsalo solo en instalaciones automatizadas.

        El alta queda en audit_logs como USER_REGISTERED con actor anónimo.
        HELP,
)]
final readonly class CreateAdminCommand
{
    public function __construct(
        private CommandBus $commands,
        private IdGenerator $ids,
    ) {
    }

    #[Interact]
    public function askMissingOptions(InputInterface $input, SymfonyStyle $io): void
    {
        if (null === $input->getOption('email')) {
            $input->setOption('email', $io->ask('Email del administrador'));
        }

        if (null === $input->getOption('name')) {
            $input->setOption('name', $io->ask('Nombre completo'));
        }

        if (null === $input->getOption('password')) {
            $password = $io->askHidden(\sprintf('Contraseña (mínimo %d caracteres)', PlainPassword::MIN_LENGTH));
            if ($password !== $io->askHidden('Repite la contraseña')) {
                throw new InvalidArgumentException('Las contraseñas no coinciden.');
            }
            $input->setOption('password', $password);
        }
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Email del administrador')]
        ?string $email = null,
        #[Option('Nombre completo')]
        ?string $name = null,
        #[Option('Contraseña; si se omite, se pide sin mostrarla')]
        ?string $password = null,
    ): int {
        $missing = array_keys(array_filter(
            ['--email' => $email, '--name' => $name, '--password' => $password],
            static fn (?string $value): bool => null === $value || '' === trim($value),
        ));
        if ([] !== $missing) {
            $io->error(\sprintf('Faltan datos: %s.', implode(', ', $missing)));

            return Command::INVALID;
        }
        \assert(null !== $email && null !== $name && null !== $password);

        $userId = $this->ids->next();

        try {
            $this->commands->dispatch(new CreateInitialAdmin($userId, $email, trim($name), $password));
        } catch (EmailAlreadyInUse|InvalidEmail|InvalidFullName|PasswordTooWeak $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Administrador %s creado (id %s).', mb_strtolower(trim($email)), $userId));

        return Command::SUCCESS;
    }
}
