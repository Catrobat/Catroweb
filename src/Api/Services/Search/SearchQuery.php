<?php

declare(strict_types=1);

namespace App\Api\Services\Search;

use App\Api\Exceptions\ApiErrorResponse;
use OpenAPI\Server\Model\ErrorResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits shared by every endpoint that sends a free-text query to the search backends.
 */
final class SearchQuery
{
  public const int MAX_LENGTH = 200;

  public const int MAX_WORDS = 20;

  /**
   * Splits the query into its whitespace-separated words, so backends splitting on spaces cannot count empty terms.
   *
   * @return list<string>|null null when the query is over the length or word limit
   */
  public static function words(string $query): ?array
  {
    if (mb_strlen($query) > self::MAX_LENGTH) {
      return null;
    }

    $words = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
    if (false === $words || count($words) > self::MAX_WORDS) {
      return null;
    }

    return $words;
  }

  /**
   * @param string $parameter the name of the query parameter, for the message
   */
  public static function invalidQueryResponse(string $parameter = 'query'): ErrorResponse
  {
    return ApiErrorResponse::createModel(
      Response::HTTP_BAD_REQUEST,
      'invalid_query',
      $parameter.' must have at most '.self::MAX_LENGTH.' characters and '.self::MAX_WORDS.' words.'
    );
  }
}
