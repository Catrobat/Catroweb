<?php

declare(strict_types=1);

namespace App\Api\Services\Base;

use App\Api\Services\ValidationWrapper;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Class AbstractRequestValidator.
 */
abstract class AbstractRequestValidator implements TranslatorAwareInterface
{
  use TranslatorAwareTrait;
  private ?ValidationWrapper $validationWrapper = null;

  public function __construct(protected readonly ValidatorInterface $validator, TranslatorInterface $translator)
  {
    $this->initTranslator($translator);
  }

  public function getValidationWrapper(): ValidationWrapper
  {
    if (is_null($this->validationWrapper)) {
      $this->validationWrapper = new ValidationWrapper();
    }

    return $this->validationWrapper;
  }

  // HTML maxlength counts UTF-16 code units, including two for supplementary characters.
  public static function textLength(string $text): int
  {
    // A character outside the BMP is four UTF-8 bytes with a lead byte of F0-F4, and two UTF-16 code units.
    $supplementary = strlen($text) - strlen(str_replace(["\xF0", "\xF1", "\xF2", "\xF3", "\xF4"], '', $text));

    return mb_strlen($text, 'UTF-8') + $supplementary;
  }
}
