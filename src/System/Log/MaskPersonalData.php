<?php

declare(strict_types=1);

namespace App\System\Log;

use Bugsnag\Report;

/**
 * Bugsnag callback for the values that `redacted_keys` (config/packages/bugsnag.php) can't reach, because the secret is
 * part of a longer text: URLs and exception messages. Must be registered after Bugsnag's own request callbacks.
 */
final readonly class MaskPersonalData
{
  private const string MASK = '[FILTERED]';

  public function __invoke(Report $report): void
  {
    $meta_data = $report->getMetaData();
    if (isset($meta_data['request']['url'])) {
      $meta_data['request']['url'] = $this->maskUrl($meta_data['request']['url']);
    }
    if (isset($meta_data['request']['headers']['referer'])) {
      $meta_data['request']['headers']['referer'] = array_map($this->maskUrl(...), $meta_data['request']['headers']['referer']);
    }
    $report->setMetaData($meta_data, false);
    if (null !== $context = $report->getContext()) {
      $report->setContext($this->maskUrl($context));
    }

    // Doctrine repeats the message of the PDOException it wraps; Report has no getter for the previous exceptions.
    $previous = new \ReflectionProperty(Report::class, 'previous');
    for ($current = $report; $current instanceof Report; $current = $previous->getValue($current)) {
      $current->setMessage($this->maskMessage((string) $current->getMessage()));
    }
  }

  /**
   * The query string is dropped: Bugsnag gets the parameters separately, where the keys are redacted.
   */
  private function maskUrl(string $url): string
  {
    $url = explode('?', $url, 2)[0];

    // Routes with a secret in the path: app_reset_password, studio_join_with_code, hwi_oauth_connect_registration;
    // and the search term, which may contain slashes.
    $url = preg_replace('~(/search/).+|(/reset-password/reset/|/studio/join/|/connect/registration/)[^/]+~s', '$1$2'.self::MASK, $url) ?? self::MASK;

    return $this->maskEmails($url);
  }

  private function maskMessage(string $message): string
  {
    // URLs and paths, up to the next space or quote
    $message = preg_replace_callback('~(?:https?:/)?/[^\s"\'<>]+~', fn (array $match): string => $this->maskUrl($match[0]), $message) ?? self::MASK;

    return $this->maskEmails($message);
  }

  private function maskEmails(string $text): string
  {
    $part = '[^\s@\'"<>()\[\],;:=&?/]';

    // %40 is an encoded @, %2540 one that was encoded twice
    return preg_replace("~{$part}{1,64}(?:@|%(?:25)*40){$part}{1,255}~", self::MASK, $text) ?? self::MASK;
  }
}
