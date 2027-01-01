<?php

declare(strict_types=1);

namespace App\Api;

use OpenAPI\Server\Controller\StudiosController as GeneratedStudiosController;

final class StudiosController extends GeneratedStudiosController
{
  use ValidatesCommentLength;
}
