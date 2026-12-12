<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Profiler\Profiler;

/**
 * El profiler guardaría en disco la pregunta, el prompt y los fragmentos
 * (D37). Se desactiva aquí y no en el controlador, que no llega a ejecutarse
 * si la petición se rechaza antes (sin sesión, pregunta demasiado larga) y la
 * pregunta ya iría en el perfil del error. La prioridad 16 es posterior al
 * router (32), que pone _route, y anterior al firewall (8). El profiler se
 * reactiva solo para la siguiente petición del worker.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 16)]
final readonly class DisableProfilerOnChatStream
{
    public function __construct(
        #[Autowire(service: 'profiler')]
        private ?Profiler $profiler = null,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if ('chat_stream' === $event->getRequest()->attributes->get('_route')) {
            $this->profiler?->disable();
        }
    }
}
