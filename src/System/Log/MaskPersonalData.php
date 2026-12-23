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
      $current->setMessage($this->maskEmails((string) $current->getMessage()));
    }
  }

  /**
   * The query string is dropped: Bugsnag gets the parameters separately, where the keys are redacted.
   */
  private function maskUrl(string $url): string
  {
    $url = explode('?', $url, 2)[0];

    // Routes with a secret in the path: app_reset_password, studio_join_with_code, hwi_oauth_connect_registration
    return preg_replace('~(/reset-password/reset/|/studio/join/|/connect/registration/)[^/]+~', '$1'.self::MASK, $url) ?? self::MASK;
  }

  private function maskEmails(string $message): string
  {
    $part = '[^\s@\'"<>()\[\],;:=&?/]';

    return preg_replace("~{$part}{1,64}(?:@|%40){$part}{1,255}~", self::MASK, $message) ?? self::MASK;
  }
}
