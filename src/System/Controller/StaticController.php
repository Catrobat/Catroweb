<?php

declare(strict_types=1);

namespace App\System\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class StaticController extends AbstractController
{
  public function robotsTxt(): Response
  {
    return new Response(
      $this->renderView('Static/robots.txt.twig'),
      Response::HTTP_OK,
      ['Content-Type' => 'text/plain']
    );
  }

  /**
   * Digital Asset Links: the Android app may open share links and use this site's sign-in credentials. Restore keys
   * (SHARE-620) don't need it, passkeys and password autofill do. Without configured certificates it lists nothing.
   *
   * @param list<string> $packages
   * @param list<string> $cert_fingerprints
   */
  public function assetLinks(
    #[Autowire('%env(csv:RESTORE_CREDENTIALS_ANDROID_PACKAGES)%')]
    array $packages,
    #[Autowire('%env(csv:RESTORE_CREDENTIALS_ANDROID_CERT_SHA256)%')]
    array $cert_fingerprints,
  ): JsonResponse {
    $fingerprints = [];
    foreach ($cert_fingerprints as $fingerprint) {
      $hex = strtoupper(str_replace(':', '', trim($fingerprint)));
      if (64 === \strlen($hex) && ctype_xdigit($hex)) {
        $fingerprints[] = implode(':', str_split($hex, 2));
      }
    }

    $statements = [];
    foreach ([] === $fingerprints ? [] : array_filter(array_map(trim(...), $packages)) as $package) {
      $statements[] = [
        'relation' => ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.get_login_creds'],
        'target' => ['namespace' => 'android_app', 'package_name' => $package, 'sha256_cert_fingerprints' => $fingerprints],
      ];
    }

    $response = new JsonResponse($statements);
    $response->setPublic();
    $response->setMaxAge(3600);

    return $response;
  }
}
