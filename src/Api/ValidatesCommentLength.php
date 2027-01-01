<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Exceptions\ApiErrorResponse;
use App\DB\Entity\User\Comment\UserComment;
use OpenAPI\Server\Model\CommentCreateRequest;
use OpenAPI\Server\Model\StudioCommentCreateRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The generated controllers reject a too long comment with the validator's generic text before the handler runs.
 * Commenters include children, so they get the same plain message as the handler's own length check.
 */
trait ValidatesCommentLength
{
  private TranslatorInterface $translator;

  public function setTranslator(TranslatorInterface $translator): void
  {
    $this->translator = $translator;
  }

  #[\Override]
  protected function validate(mixed $data, mixed $asserts = null): ?Response
  {
    if (($data instanceof CommentCreateRequest || $data instanceof StudioCommentCreateRequest)
      && mb_strlen((string) $data->getMessage()) > UserComment::MAX_TEXT_LENGTH) {
      return ApiErrorResponse::create(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation_error', 'Validation failed', [[
        'field' => 'message',
        'message' => $this->translator->trans('api.comment.messageTooLong', ['%limit%' => UserComment::MAX_TEXT_LENGTH], 'catroweb'),
      ]]);
    }

    return parent::validate($data, $asserts);
  }
}
