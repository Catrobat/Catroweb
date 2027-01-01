<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

/**
 * The zip of a project changed while its files were repaired: an upload replaced it, and its files are newer.
 */
final class ProjectZipChangedException extends \RuntimeException
{
}
