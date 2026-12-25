<?php

namespace Vorlage\Handwerk\Runtime;

use Gaksash\Runtime\Task\QueuedTask;
use Gaksash\Runtime\Task\TaskHandler;
use Gaksash\Runtime\Task\TaskResult;

/**
 * Aufgabe angebot_status: Ergebnis ist die sortierte Liste der Profile,
 * deren Angebot angenommen wurde, ein Profil je Zeile (leer, wenn keines).
 */
final class AngebotStatusTaskHandler implements TaskHandler
{
    public const TYPE = 'angebot_status';

    public function types(): array
    {
        return [self::TYPE];
    }

    public function canHandle(string $type): bool
    {
        return $type === self::TYPE;
    }

    public function handle(QueuedTask $task, string $appRoot): TaskResult
    {
        $profiles = (new AngebotMarkierung($appRoot))->profiles();
        return TaskResult::ok(implode("\n", $profiles));
    }
}
