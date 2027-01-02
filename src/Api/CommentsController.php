<?php

declare(strict_types=1);

namespace App\Api;

use OpenAPI\Server\Controller\CommentsController as GeneratedCommentsController;

final class CommentsController extends GeneratedCommentsController
{
  use ValidatesCommentLength;
}
