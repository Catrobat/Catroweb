<?php

declare(strict_types=1);

namespace App\System\Log;

use Bugsnag\Report;

/**
 * Bugsnag callback: a failed background job that is tried again is not reported, only the one that is given up.
 * The attempts before are in the worker's log.
 */
final readonly class IgnoreRetriedJobFailure
{
  public function __invoke(Report $report): ?bool
  {
    // Set by Bugsnag's listener for WorkerMessageFailedEvent.
    return true === ($report->getMetaData()['Messenger']['willRetry'] ?? null) ? false : null;
  }
}
