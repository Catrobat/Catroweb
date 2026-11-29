<?php

declare(strict_types=1);

namespace App\Utils;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class RequestHelper
{
  public function __construct(protected RequestStack $request_stack)
  {
  }

  public function getRequestStack(): RequestStack
  {
    return $this->request_stack;
  }

  public function getCurrentRequest(): ?Request
  {
    return $this->request_stack->getCurrentRequest();
  }

  /**
   * Checks if "BuildType/debug" is defined in the User-Agent string.
   */
  public function isDebugBuildRequest(): bool
  {
    $request = $this->request_stack->getCurrentRequest();
    if (!$request instanceof Request) {
      return false;
    }

    $user_agent = $request->headers->get('User-Agent');
    if (null === $user_agent || '' === $user_agent) {
      return false;
    }

    return 1 === preg_match('#(?:\b|[;/(\s])buildtype/debug(?:\b|[;/)\s]|$)#i', $user_agent);
  }

  /**
   * Checks if "theme/*" is defined in the User-Agent string.
   */
  public function getThemeDefinedInRequest(): string
  {
    $request = $this->request_stack->getCurrentRequest();
    if (!$request instanceof Request) {
      return '';
    }

    $user_agent = $request->headers->get('User-Agent');
    if (null === $user_agent || '' === $user_agent) {
      return '';
    }

    if (preg_match('#\btheme/([a-zA-Z0-9_\-]+)#i', $user_agent, $matches)) {
      return strtolower($matches[1]);
    }

    return '';
  }
}
