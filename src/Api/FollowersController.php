<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Exceptions\ApiErrorResponse;
use OpenAPI\Server\Controller\FollowersController as GeneratedFollowersController;
use Symfony\Component\HttpFoundation\Response;

final class FollowersController extends GeneratedFollowersController
{
  #[\Override]
  public function createBadRequestResponse(string $message = 'Bad Request.'): Response
  {
    return ApiErrorResponse::create(Response::HTTP_BAD_REQUEST, 'bad_request', trim($message));
  }
}
