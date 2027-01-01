<?php

declare(strict_types=1);

namespace App\System\Log;

use Bugsnag\Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Ensures queued Bugsnag reports are flushed at PHP shutdown even when the error page itself throws
 * and Symfony's kernel.terminate event never runs.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, method: 'onKernelException', priority: 256)]
class BugsnagShutdownFallback
{
  private bool $registered = false;

  public function __construct(
    #[Autowire(service: 'bugsnag')]
    private readonly Client $bugsnag,
  ) {
  }

  public function onKernelException(): void
  {
    if ($this->registered) {
      return;
    }

    $this->registered = true;
    $this->registerShutdown(function (): void {
      if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
      }
      $this->bugsnag->flush();
    });
  }

  protected function registerShutdown(callable $callback): void
  {
    register_shutdown_function($callback);
  }
}
