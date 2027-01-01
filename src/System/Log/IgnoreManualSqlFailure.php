<?php

declare(strict_types=1);

namespace App\System\Log;

use Bugsnag\Report;

/**
 * Bugsnag callback: dbal:run-sql only runs SQL somebody typed by hand, who sees the error in the terminal. No cron job,
 * deploy or application code uses it, so its failures are not reported. Every other console command still is.
 */
final readonly class IgnoreManualSqlFailure
{
  public function __invoke(Report $report): ?bool
  {
    // Set by Bugsnag's listener for ConsoleErrorEvent.
    return 'dbal:run-sql' === ($report->getMetaData()['command']['name'] ?? null) ? false : null;
  }
}
