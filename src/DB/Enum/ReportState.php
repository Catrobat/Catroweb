<?php

declare(strict_types=1);

namespace App\DB\Enum;

enum ReportState: int
{
  case New = 1;
  case Accepted = 2;
  case Rejected = 3;
  /** Nothing left to decide, the owner deleted the content. Counts neither for nor against the reporter. */
  case Closed = 4;
}
