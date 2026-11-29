<?php

declare(strict_types=1);

namespace Nex\Queue\Contracts;

/**
 * Marker interface for classes allowed to be deserialized and executed by QueueWorker.
 *
 * Concrete jobs should define a public handle() method (which may declare
 * dependencies resolved by the container).
 */
interface JobInterface
{
}
