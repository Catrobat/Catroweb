<?php

declare(strict_types=1);

namespace App\Api\Services\Notifications;

use App\Api\Services\AuthenticationManager;
use App\Api\Services\Base\AbstractApiFacade;

class NotificationsApiFacade extends AbstractApiFacade
{
  public function __construct(
    AuthenticationManager $authentication_manager,
    private readonly NotificationsResponseManager $response_manager,
    private readonly NotificationsApiLoader $loader,
    private readonly NotificationsApiProcessor $processor,
    private readonly NotificationsRequestValidator $request_validator,
  ) {
    parent::__construct($authentication_manager);
  }

  #[\Override]
  public function getResponseManager(): NotificationsResponseManager
  {
    return $this->response_manager;
  }

  #[\Override]
  public function getLoader(): NotificationsApiLoader
  {
    return $this->loader;
  }

  #[\Override]
  public function getProcessor(): NotificationsApiProcessor
  {
    return $this->processor;
  }

  #[\Override]
  public function getRequestValidator(): NotificationsRequestValidator
  {
    return $this->request_validator;
  }
}
