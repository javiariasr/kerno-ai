<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Scheduler;

use App\DocumentIngestion\Application\Source\SyncDueMappings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Cada DRIVE_SYNC_INTERVAL segundos, SyncDueMappings pide un escaneo de las
 * vinculaciones activas (D24). Con use_messenger_routing el tick no se
 * maneja en el proceso del scheduler: va a async_source_sync, como el resto
 * de mensajes de la sincronización.
 *
 * Una vinculación está vencida si su última sincronización correcta tiene
 * al menos medio intervalo: la del tick anterior siempre lo está, y una
 * manual de hace unos minutos no se repite.
 *
 * El estado (stateful, process_only_last_missed_run) se configura en
 * config/packages/scheduler.yaml. Con stateful, el servicio de esta clase
 * queda sustituido en el contenedor por el Schedule que devuelve: quien
 * necesite el intervalo lo recibe de DRIVE_SYNC_INTERVAL, no de aquí.
 */
#[AsSchedule(self::NAME)]
final class DocumentSyncSchedule implements ScheduleProviderInterface
{
    public const string NAME = 'document_sync';
    public const int MIN_INTERVAL_SECONDS = 60;

    private ?Schedule $schedule = null;

    public function __construct(
        #[Autowire(env: 'int:DRIVE_SYNC_INTERVAL')]
        private readonly int $intervalSeconds,
    ) {
        if ($intervalSeconds < self::MIN_INTERVAL_SECONDS) {
            throw new \InvalidArgumentException(\sprintf('DRIVE_SYNC_INTERVAL debe ser al menos %d segundos y es %d.', self::MIN_INTERVAL_SECONDS, $intervalSeconds));
        }
    }

    public function getSchedule(): Schedule
    {
        return $this->schedule ??= new Schedule()->add(
            RecurringMessage::every(\sprintf('%d seconds', $this->intervalSeconds), self::tick($this->intervalSeconds)),
        );
    }

    public static function tick(int $intervalSeconds, string $trigger = 'scheduled'): SyncDueMappings
    {
        return new SyncDueMappings($trigger, intdiv($intervalSeconds, 2));
    }
}
