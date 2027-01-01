<?php

declare(strict_types=1);

namespace App\Api\Services\Base;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

abstract class AbstractApiController extends AbstractController implements BearerAuthenticationInterface
{
  use BearerAuthenticationTrait;

  private ?RequestStack $request_stack = null;

  #[Required]
  public function setRequestStack(RequestStack $request_stack): void
  {
    $this->request_stack = $request_stack;
  }

  protected function getCurrentRequest(): ?Request
  {
    return $this->request_stack?->getCurrentRequest();
  }

  /**
   * Whether the client already has the response with this ETag. nginx makes our ETags weak (W/"...") when it compresses
   * a response and the client sends them back like that, so If-None-Match needs the weak comparison Symfony does.
   * "*" matches any existing response, but callers ask before they know whether there is one, so it is ignored.
   */
  protected function isNotModified(?Request $request, string $etag): bool
  {
    return $request instanceof Request
      && !in_array('*', $request->getETags(), true)
      && new Response()->setEtag($etag)->isNotModified($request);
  }
}
