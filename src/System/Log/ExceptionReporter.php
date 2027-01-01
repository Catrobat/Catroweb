<?php

declare(strict_types=1);

namespace App\System\Log;

use Bugsnag\Client;
use Bugsnag\Report;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Logs and reports an exception that is caught and turned into a response, so it never reaches kernel.exception, where
 * Symfony logs it and Bugsnag picks it up. Logging alone is not enough: Bugsnag does not listen to Monolog.
 *
 * Public: the generated API controllers fetch it from the container.
 */
#[Autoconfigure(public: true)]
final readonly class ExceptionReporter
{
  public function __construct(
    private LoggerInterface $logger,
    #[Autowire(service: 'bugsnag')]
    private Client $bugsnag,
  ) {
  }

  public function report(\Throwable $exception): void
  {
    $context = [
      'class' => $exception::class,
      'error' => $exception->getMessage(),
      'file' => $exception->getFile(),
      'line' => $exception->getLine(),
      'exception' => $exception,
    ];

    // Also for a 4xx: the client gets a 500 for it, and production drops everything below error.
    $this->logger->error('Caught {class}: {error} at {file}:{line}', $context);

    if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
      return;
    }

    try {
      $report = Report::fromPHPThrowable($this->bugsnag->getConfig(), $exception);
      $report->setSeverity('error');
      $this->bugsnag->notify($report);
    } catch (\Throwable $failure) {
      // The caller still has to answer the request.
      $this->logger->error('Reporting to Bugsnag failed: {error}', ['error' => $failure->getMessage(), 'exception' => $failure]);
    }
  }
}
