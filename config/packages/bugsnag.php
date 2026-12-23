<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
  $containerConfigurator->extension('bugsnag', [
    'api_key' => '%env(BUGSNAG_API_KEY)%',
    'discard_classes' => [
      Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
      Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class,
    ],
    // Reports carry the session, headers, query and body of the request. Bugsnag itself only filters password, cookie
    // and authorization. Secrets inside URLs and exception messages: App\System\Log\MaskPersonalData.
    'redacted_keys' => [
      // The PHP session holds the serialized security token, password hash included.
      '/session|token|refresh|key|code|signature|credential|e-?mail|birth|(user|first|last)_?name/i',
      // WebAuthn (id, rawId, response), OAuth callbacks (state, user), search terms, profile fields, and the texts of
      // comments, reports, appeals and custom translations. Names, descriptions and credits of projects and studios stay.
      '/^(id|rawId|response|state|user|q|query|search|about|currently_working_on|picture|message|note|reason|text)$/i',
    ],
  ]);
};
