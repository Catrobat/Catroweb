<?php

declare(strict_types=1);

namespace App\Admin\Moderation;

use App\DB\Entity\Moderation\ContentReport;
use App\DB\Enum\ReportState;
use App\Moderation\ReportProcessor;
use Sonata\AdminBundle\Controller\CRUDController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * @phpstan-extends CRUDController<ContentReport>
 */
class ModerationQueueController extends CRUDController
{
  public function __construct(
    private readonly ReportProcessor $report_processor,
  ) {
  }

  public function acceptReportAction(Request $request): RedirectResponse
  {
    return $this->resolveReport($request, ReportProcessor::ACTION_ACCEPT);
  }

  public function rejectReportAction(Request $request): RedirectResponse
  {
    return $this->resolveReport($request, ReportProcessor::ACTION_REJECT);
  }

  public function rejectNotForKidsReportAction(Request $request): RedirectResponse
  {
    return $this->resolveReport($request, ReportProcessor::ACTION_REJECT_NOT_FOR_KIDS);
  }

  public function hideWarnReportAction(Request $request): RedirectResponse
  {
    return $this->resolveReport($request, ReportProcessor::ACTION_HIDE_WARN, $request->request->getString('message'));
  }

  public function warnReportAction(Request $request): RedirectResponse
  {
    return $this->resolveReport($request, ReportProcessor::ACTION_WARN, $request->request->getString('message'));
  }

  private function resolveReport(Request $request, string $action, ?string $message = null): RedirectResponse
  {
    $this->admin->checkAccess('edit');
    $this->validateCsrfToken($request, 'admin_action');

    /** @var ContentReport|null $report */
    $report = $this->admin->getSubject();
    if (null === $report) {
      $this->addFlash('sonata_flash_error', 'Report not found');

      return new RedirectResponse($this->admin->generateUrl('list'));
    }

    if (ReportState::New->value !== $report->getState()) {
      $this->addFlash('warning', 'Report #'.$report->getId().' is already resolved');

      return new RedirectResponse($this->admin->generateUrl('list'));
    }

    /** @var \App\DB\Entity\User\User $admin */
    $admin = $this->getUser();

    try {
      $this->report_processor->resolveReport($report, $admin, $action, $message);
    } catch (\InvalidArgumentException $e) {
      $this->addFlash('sonata_flash_error', 'Report #'.$report->getId().' not resolved: '.$this->escapeHtml($e->getMessage()));

      return new RedirectResponse($this->admin->generateUrl('list'));
    }

    $label = match ($action) {
      ReportProcessor::ACTION_ACCEPT => 'accepted - content hidden, owner banned',
      ReportProcessor::ACTION_HIDE_WARN => 'accepted - content hidden, owner warned',
      ReportProcessor::ACTION_WARN => 'accepted - visibility unchanged, owner warned',
      ReportProcessor::ACTION_REJECT_NOT_FOR_KIDS => 'rejected - project marked not for kids',
      default => 'rejected - content restored',
    };
    $this->addFlash('sonata_flash_success', 'Report #'.$report->getId().' '.$label);

    return new RedirectResponse($this->admin->generateUrl('list'));
  }
}
